<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubTransientException;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Github\StartupValidation;
use GpsLab\WorkspaceAssistant\Coder\Publication\LabelReconciler;
use GpsLab\WorkspaceAssistant\Coder\Publication\LifecycleController;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationRefused;
use GpsLab\WorkspaceAssistant\Coder\Review\MentionReactor;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewController;
use GpsLab\WorkspaceAssistant\Env;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Log;
use GpsLab\WorkspaceAssistant\SecretScanner;
use GpsLab\WorkspaceAssistant\TelegramClient;

/**
 * Bounded standalone controller pass, driven by the Bot loop.
 *
 * The publication, lifecycle, CI and trusted-review controllers are composed once at startup and this
 * driver walks every controller-owned job (an `awaiting_action` job holding a publication request, a
 * `waiting_ci_review` job, and an `awaiting_action` job after escalation) towards its terminal state.
 * Each pass is capped by a job-count and a wall-clock budget because the loop is single-threaded and
 * GitHub calls block it; leftover work resumes on the next pass through the existing idempotency keys.
 *
 * Before every gated write the driver reclaims or extends the controller lease through
 * {@see Store::renewControllerLease()}. A controller-owned job no longer holds the worker slot: the
 * slot is released when the publication request is recorded, so the controller lease only guards the
 * publication/CI/review flow itself, never the worker capacity. One job's failure is isolated and
 * logged; a deterministic publication refusal terminates the job immediately, a transient publish
 * failure is bounded by a consecutive retry ceiling, and a polling failure on an already-published job
 * is only logged and retried on the next pass.
 *
 * The startup self/probe validation is deferred to the first pass: a transient GitHub outage skips the
 * pass with a single warning and is retried with backoff, while a permanent refusal (a bad token, a lost
 * repository or a reviewer/coder alias) hard-disables the pass with a single log. The drivers are still
 * composed at startup without network, so the only fail-fast startup failure is an empty
 * `CODER_INTAKE_AUTHOR`.
 *
 * Deploy note: this pass runs in `bin/bot.php` while the slot release runs in the coder worker
 * (`bin/coder-worker.php`), so an upgrade must restart both processes with the bot first (or together
 * with the worker). An older bot still reads the worker slot (`worker_id`) and, once the new worker
 * has released it to `NULL`, resolves the controller lease against id `0`: the publish gate fails and
 * the job is refused after the retry ceiling. The new bot reads `controller_worker_id`, so it is safe
 * against an older worker that still holds the slot.
 */
final class ControllerDriver
{
    private const string REFUSAL_RETRY_CEILING = 'retry ceiling exhausted';

    /**
     * Author-visible, idempotent comment posted on the pull request when the engine could not resolve a
     * merge conflict without dropping a side (or used a rebase), and a human must merge the base instead.
     */
    private const string MERGE_CONFLICT_UNRESOLVABLE_MESSAGE = 'The coder could not resolve this pull request\'s merge conflict without dropping a side. Merge the latest base branch into this branch, resolve the conflicts, and push the result; CI will then run on the new head.';

    /** Upper bound of the whole PR body, in bytes (summary plus the `Closes #N` trailer). */
    private const int PR_BODY_MAX_BYTES = 65536;
    /** Sentinel appended when the summary is truncated to fit within {@see self::PR_BODY_MAX_BYTES}. */
    private const string PR_BODY_TRUNCATED = '…[truncated]';

    /**
     * Per-pass budget of the notification dispatch. Notifications are cheap (one sendText each) but
     * time-sensitive (a quota/long-limit stop must reach the author), so they get their own small
     * budget instead of sharing the controller job budget, where a backlog of awaiting/published jobs
     * could starve them on every pass.
     */
    private const int NOTIFICATION_MAX_PER_PASS = 10;

    /** Minimum delay between startup self/probe re-attempts after a transient failure. */
    private const int VALIDATION_RETRY_SECONDS = 180;

    private float $lastPollAt = 0.0;
    /** @var \Closure():int */
    private readonly \Closure $clock;

    /** Sticky, whole-pass disable set once a permanent startup failure is observed. */
    private bool $disabled = false;
    /** Startup self/probe validation has passed (or is absent, e.g. in tests that compose directly). */
    private bool $validated;
    /** Unix time of the next allowed self/probe re-attempt after a transient failure. */
    private int $nextValidationAttemptAt = 0;
    /** The transient-failure warning has already been logged for the current outage. */
    private bool $transientWarned = false;

    /** @var \Closure(string):void */
    private readonly \Closure $logger;

    /**
     * Consecutive transient publish failures per job, used only to bound the publish branch. Polling
     * failures on an already-published job are never counted here. The counter resets on the first
     * successful publish, so unrelated blips separated by success cannot add up to a terminal state.
     *
     * @var array<int, int>
     */
    private array $publishFailures = [];

    /** @param \Closure():int|null $clock
     *  @param \Closure(string):void|null $logger */
    public function __construct(
        private readonly Store $store,
        private readonly ControllerConfig $config,
        private readonly IdentityRouter $clients,
        private readonly PublicationController $publication,
        private readonly LifecycleController $lifecycle,
        private readonly CiController $ci,
        private readonly ReviewController $review,
        private readonly MentionReactor $mentions,
        private readonly LabelReconciler $labels,
        private readonly ?NotificationDispatcher $notifications = null,
        private readonly ?StartupValidation $validation = null,
        ?\Closure $clock = null,
        ?\Closure $logger = null,
        private readonly ?Locale $locale = null,
    ) {
        $this->clock = $clock ?? time(...);
        $this->logger = $logger ?? static function (string $message): void {
            Log::line($message);
        };
        $this->validated = $validation === null;
    }

    /**
     * Compose the controllers once and return a driver, or null when coder routing is empty or a
     * configuration failure (an empty `CODER_INTAKE_AUTHOR` or missing credentials) disables the pass.
     * A failure is logged as an operator-visible warning and never stops the rest of the Bot. The
     * network-bound self/probe validation is deferred to the first {@see self::poll()}.
     */
    public static function fromEnv(Env $env, string $repository, string $stateDirectory, string $coderStateDirectory, string $worktreeDirectory, ?TelegramClient $telegram = null, int $chatId = 0, ?Locale $locale = null): ?self
    {
        $routing = Routing::fromEnv($env);
        if ($routing->coderRepositories() === []) {
            return null;
        }
        $store = new Store($coderStateDirectory);
        try {
            $controllers = Publication\ControllerFactory::fromEnv(
                $env, $store, $repository, $stateDirectory, $worktreeDirectory,
            );
        } catch (\Throwable $e) {
            $store->disconnect();
            Log::line('warning: coder controller pass disabled: '.$e->getMessage());

            return null;
        }
        $notifications = $telegram !== null && $chatId > 0
            ? new NotificationDispatcher($store, $telegram, $chatId)
            : null;

        return new self(
            $store,
            ControllerConfig::fromEnv($env),
            $controllers['clients'],
            $controllers['publication'],
            $controllers['lifecycle'],
            $controllers['ci'],
            $controllers['review'],
            $controllers['mentions'],
            $controllers['labels'],
            $notifications,
            $controllers['validation'],
            locale: $locale,
        );
    }

    /** Unix time of the next scheduled pass, or null when the allowlist is empty or the pass is disabled. */
    public function pollDueAt(): ?int
    {
        if ($this->config->routing->coderRepositories() === [] || $this->disabled) {
            return null;
        }

        return (int) $this->lastPollAt + $this->config->pollSeconds;
    }

    /**
     * Drive at most the configured number of controller-owned jobs within the wall-clock budget.
     * Returns the number of jobs processed in this pass.
     */
    public function poll(): int
    {
        $now = ($this->clock)();
        if ($this->disabled) {
            return 0;
        }
        if ($this->config->routing->coderRepositories() === [] || $now < $this->lastPollAt + $this->config->pollSeconds) {
            return 0;
        }
        $this->lastPollAt = $now;
        // Resolve the deferred self/probe validation before touching GitHub: a transient failure skips
        // this pass (with a single warning and backoff), a permanent one hard-disables the pass.
        if (!$this->validated && !$this->validateStartup($now)) {
            return 0;
        }
        $deadline = $now + $this->config->tickBudgetSeconds;
        $processed = 0;
        $notified = 0;
        $mentioned = 0;
        // Durable Telegram notifications run first and on their own small budget: the worker records
        // requests, never sends. A quota or long-limit stop is already terminal, so it must not wait
        // behind a backlog of controller jobs that would exhaust `maxJobs` on every pass. Each send
        // marks the request sent only after success, so a failed send retries on the next pass and a
        // re-run never duplicates a sent request.
        if ($this->notifications !== null) {
            foreach ($this->notifications->unsent() as $notification) {
                if ($notified >= self::NOTIFICATION_MAX_PER_PASS || ($this->clock)() >= $deadline) {
                    break;
                }
                ++$notified;
                try {
                    $this->notifications->dispatch($notification);
                } catch (\Throwable $e) {
                    Log::line("warning: coder notification {$notification['id']} failed: ".$e->getMessage());
                }
            }
        }
        foreach ($this->epicJobs() as $job) {
            if ($processed >= $this->config->maxJobs || ($this->clock)() >= $deadline) {
                break;
            }
            ++$processed;
            try {
                $this->publishEpic($this->publicationRequest($job), $job);
            } catch (\Throwable $e) {
                // A transient epic publish failure is bounded by the retry ceiling; a permanent
                // refusal is handled inside publishEpic() and never reaches here. Either way the job
                // is never cancelled with a comment or label change: the orchestrator owns those.
                Log::line("warning: coder epic job {$job['id']} publish failed: ".$e->getMessage());
                $this->publishEpicFailure($job, $e);
            }
        }
        foreach ($this->controllerJobs() as $job) {
            if ($processed >= $this->config->maxJobs || ($this->clock)() >= $deadline) {
                break;
            }
            ++$processed;
            try {
                $this->process($job, $deadline);
            } catch (\Throwable $e) {
                // One job never blocks another job or the Telegram loop. Only a failed publish attempt
                // (an awaiting_action job with no PR) is bounded by the retry ceiling; a polling failure
                // on an already-published job is merely logged and retried on the next pass.
                Log::line("warning: coder controller job {$job['id']} failed: ".$e->getMessage());
                if ($this->isPublishCandidate($job)) {
                    $this->publishFailure($job, $e);
                }
            }
        }
        // Terminal label reconciliation: worker-terminal jobs (`failed`/`cancelled`) without a PR hold
        // no controller lease, so they are never visited by controllerJobs(). This lease-free pass removes
        // the stale `coder:do-it` label once the job's own label event is still the latest.
        foreach ($this->labels->candidates() as $job) {
            if ($processed >= $this->config->maxJobs || ($this->clock)() >= $deadline) {
                break;
            }
            ++$processed;
            try {
                $this->labels->reconcile($job);
            } catch (\Throwable $e) {
                Log::line("warning: coder label reconciliation job {$job['id']} failed: ".$e->getMessage());
            }
        }
        // Trusted @mention acknowledgement: a lease-free pass over every active job with a PR, including
        // the worker-owned `running`/`starting`/`reconciling` states controllerJobs() never sees, so a
        // trusted commenter's `@coder` ping on the PR is acknowledged with a 👀 reaction even while the
        // fix-run is in flight. The durable comment-reacted marker makes the pass idempotent across polls.
        // Each candidate is a cheap read plus an idempotent reaction, so it is bounded only by the
        // wall-clock deadline, never the shared `maxJobs` budget: a backlog of controller or label jobs
        // must never starve an acknowledgement, and a bounded slot would otherwise keep re-selecting the
        // same `ORDER BY id` prefix and leave newer PRs unanswered for good.
        foreach ($this->store->reactionCandidates() as $job) {
            if (($this->clock)() >= $deadline) {
                break;
            }
            ++$mentioned;
            try {
                $this->mentions->react($job);
            } catch (\Throwable $e) {
                Log::line("warning: coder mention reaction job {$job['id']} failed: ".$e->getMessage());
            }
        }

        return $processed + $notified + $mentioned;
    }

    /**
     * Resolve the deferred self/probe validation exactly once, then never again. A transient failure is
     * warned about once per outage and re-attempted no more often than {@see self::VALIDATION_RETRY_SECONDS};
     * a permanent failure hard-disables the pass with a single log. Returns true when the pass may proceed.
     */
    private function validateStartup(int $now): bool
    {
        $validation = $this->validation;
        if ($validation === null) {
            $this->validated = true;

            return true;
        }
        if ($now < $this->nextValidationAttemptAt) {
            return false;
        }
        try {
            $validation->validate();
            $this->validated = true;
            $this->transientWarned = false;

            return true;
        } catch (GithubTransientException $e) {
            if (!$this->transientWarned) {
                ($this->logger)('warning: coder controller pass is waiting for GitHub to answer (transient failure): '.$e->getMessage());
                $this->transientWarned = true;
            }
            $this->nextValidationAttemptAt = $now + self::VALIDATION_RETRY_SECONDS;

            return false;
        } catch (\Throwable $e) {
            $this->disabled = true;
            ($this->logger)('warning: coder controller pass disabled: '.$e->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $job */
    private function process(array $job, int $deadline): void
    {
        $request = $this->publicationRequest($job);
        // Renew the controller lease before every gated write and on every pass for polled jobs. This
        // also reclaims a lease that expired while the job waited, so the single worker slot cannot be
        // held past CODER_LEASE_SECONDS and an unrenewed lease still fails closed.
        $this->renew($job);

        if ($job['state'] === Store::AWAITING_ACTION) {
            if ($this->isPublishCandidate($job)) {
                $this->publish($request, $job, $deadline);

                return;
            }
            // A no-commit fix run on an already-published pull request (the engine found nothing to act
            // on, e.g. an empty finding body) leaves the head unchanged, so its publication request is
            // not publishable and it would otherwise wedge in `awaiting_action` forever. Short-circuit it
            // back to `waiting_ci_review` so the review pass can collect fresh findings against the same
            // head. The worker still emits `publication_request`: it is what established controller
            // ownership here, and only a fix run — never a fresh run, whose `pull_request_number` is null —
            // reaches this branch with a stored commit marker. The transition consumes the `local_commit`
            // marker in the same write, so a later CI escalation that reuses these diagnostics is not
            // undone on the next poll.
            if ($job['pull_request_number'] !== null
                && ($job['diagnostics']['local_commit']['committed'] ?? null) === false) {
                $this->store->transitionNoCommitFixRunToWaitingCiReview(
                    $job['id'], (int) $job['controller_worker_id'], $this->controllerToken($job), ($this->clock)(), $this->locale,
                );

                return;
            }
            // A merge-conflict fix run the engine could not resolve parks the job for a human. Post one
            // idempotent author-visible comment before polling lifecycle, so the author is told exactly
            // once that manual base-merge work is required. The terminal-cleanup flag skips the diff
            // validation: the escalated worktree holds the engine's rejected (rebased) head, not a clean
            // publishable diff, but the comment is a fixed notification, not a diff publication.
            if (($job['diagnostics']['ci']['classification'] ?? null) === 'merge_conflict_unresolvable') {
                $this->publication->respondToPullRequest($request, self::MERGE_CONFLICT_UNRESOLVABLE_MESSAGE, true);
            }
            // An escalated `awaiting_action` keeps its publication request but has a PR; poll lifecycle
            // so a merged or closed PR still reaches its terminal state and releases the slot.
            $this->lifecycle->poll($request);

            return;
        }

        if ($job['state'] === Store::WAITING_CI_REVIEW) {
            if ($this->lifecycle->poll($request) !== null) {
                return;
            }
            // The trusted review loop runs only once the current head's CI is actually ready, not
            // merely because the pull request is non-draft. A pending check, an in-flight rerun, an
            // empty check list or a new not-yet-checked head must not let a trusted finding start a
            // fix run before CI has resolved.
            if ($this->ci->poll($request) === CiController::READY) {
                $this->review->poll($request);
            }

            return;
        }
    }

    /** @param array<string, mixed> $job */
    private function publish(PublicationRequest $request, array $job, int $deadline): void
    {
        $repository = (string) $job['repository'];
        $number = $job['issue_number'];
        if (!is_int($number)) {
            throw new \RuntimeException('A standalone controller publication requires an issue.');
        }
        // The PR title comes from the current issue title; the body carries the engine's change summary
        // (masked and capped) and closes the issue.
        $issue = $this->clients->polling()->issue($repository, $number);
        $title = (string) ($issue['title'] ?? "Implement {$repository}#{$number}");
        $body = $this->prBody($job, $repository, $number);
        try {
            $this->publication->publish($request, $title, $body);
            unset($this->publishFailures[$job['id']]);
        } catch (PublicationRefused $e) {
            $this->refuse($request, $e->reason);

            return;
        }
    }

    /**
     * Publish an epic job's draft pull request and leave it: only the push + draft PR, with no label
     * change, no comment and no state transition. The orchestrator owns the epic task's labels and
     * terminal lifecycle, so this is the whole controller-side responsibility for an epic job. A
     * permanent publication refusal terminates the job without labels or a comment, so it stops
     * consuming the shared budget ahead of standalone work.
     *
     * @param array<string, mixed> $job
     */
    private function publishEpic(PublicationRequest $request, array $job): void
    {
        $this->renew($job);
        $repository = (string) $job['repository'];
        $number = $job['issue_number'];
        if (!is_int($number)) {
            throw new \RuntimeException('An epic coder publication requires an issue.');
        }
        $issue = $this->clients->polling()->issue($repository, $number);
        $title = (string) ($issue['title'] ?? "Implement {$repository}#{$number}");
        $body = $this->prBody($job, $repository, $number);
        try {
            $this->publication->publishEpic($request, $title, $body);
            unset($this->publishFailures[$job['id']]);
        } catch (PublicationRefused $e) {
            $this->refuseEpic($job, $e->reason);
        }
    }

    /**
     * Bound a transient epic publish failure by the same consecutive retry ceiling as standalone
     * publication; exhausting it terminates the job without labels or a comment.
     *
     * @param array<string, mixed> $job
     */
    private function publishEpicFailure(array $job, \Throwable $e): void
    {
        $this->store->recordRetry($job['id'], 'controller epic publish: '.$e->getMessage(), ['at' => ($this->clock)()]);
        $failures = ($this->publishFailures[$job['id']] ?? 0) + 1;
        $this->publishFailures[$job['id']] = $failures;
        if ($failures >= $this->config->maxAttempts) {
            $this->refuseEpic($job, self::REFUSAL_RETRY_CEILING);
        }
    }

    /**
     * Terminate a refused epic job without touching its labels or posting a comment, so it leaves
     * {@see self::epicJobs()} and stops consuming the shared budget. The orchestrator owns the epic
     * task's labels and comments; the recorded terminal reason is all it needs to block the task.
     *
     * @param array<string, mixed> $job
     */
    private function refuseEpic(array $job, string $reason): void
    {
        unset($this->publishFailures[$job['id']]);
        if (!$this->store->terminate(
            $job['id'],
            (int) $job['controller_worker_id'],
            $this->controllerToken($job),
            Store::CANCELLED,
            $reason,
            ($this->clock)(),
        )) {
            throw new \RuntimeException('The epic controller lease was lost before terminal release.');
        }
    }

    /**
     * Build the draft PR body from the engine's change summary.
     *
     * The source is the FIRST run's engine summary (`first_run_answer`, preserved across fix runs so a
     * scanty fix-run answer cannot overwrite the full one), falling back to the current run's `answer`,
     * then to the boilerplate. The engine summary is untrusted: its closing keywords and @mentions are
     * neutralised before the summary is masked and capped alone, and the controller's own single
     * `Closes #N` trailer is appended last, so an oversized summary can never truncate it away.
     *
     * @param array<string, mixed> $job
     */
    private function prBody(array $job, string $repository, int $number): string
    {
        $summary = $job['diagnostics']['first_run_answer'] ?? $job['diagnostics']['answer'] ?? null;
        if (is_string($summary) && trim($summary) !== '') {
            $summary = self::neutralise(trim($summary));
        } else {
            $summary = "Implements {$repository}#{$number}.";
        }
        // Cap the summary to the ceiling that leaves room for the trailer, so the whole PR body stays
        // at or under {@see self::PR_BODY_MAX_BYTES} and can never reach GitHub oversized.
        $trailer = "\n\nCloses #{$number}";

        return self::capBody(SecretScanner::shared()->mask($summary), self::PR_BODY_MAX_BYTES - strlen($trailer)).$trailer;
    }

    /**
     * Neutralise the GitHub side effects an untrusted engine summary could otherwise trigger at merge.
     *
     * A closing keyword (`close`/`closes`/`closed`/`fix`/`fixes`/`fixed`/`resolve`/`resolves`/
     * `resolved`, any case) followed by an issue reference (`#N` or `owner/repo#N`) closes that issue,
     * and an `@username` mention notifies and can auto-assign a user. The trailing closing trailer is
     * dropped (so the controller's own trailer is not duplicated) and every remaining issue reference
     * and mention is broken with a zero-width space, which GitHub does not parse but a human does not see.
     */
    private static function neutralise(string $summary): string
    {
        $summary = self::stripClosingTrailer($summary);
        // Break an `@mention`, but not the `@` inside an email address (`foo@bar.com`).
        $summary = preg_replace('/(?<![\w])@(?=[A-Za-z0-9])/', "@\u{200B}", $summary) ?? $summary;
        // Break every `#N` reference (also the `owner/repo#N` form) so no closing keyword can close it.
        $summary = preg_replace('/#(?=\d)/', "#\u{200B}", $summary) ?? $summary;

        return $summary;
    }

    /**
     * Remove a trailing issue-closing trailer the engine may have appended — any closing keyword, any
     * case, same-repo (`#N`) or cross-repo (`owner/repo#N`) — so the controller's own single `Closes #N`
     * trailer is not duplicated.
     */
    private static function stripClosingTrailer(string $summary): string
    {
        $keyword = '(?:close|closes|closed|fix|fixes|fixed|resolve|resolves|resolved)';
        $reference = '(?:#\d+|[\w.-]+/[\w.-]+#\d+)';
        $summary = rtrim($summary);
        $stripped = preg_replace('~(?:(?:\r?\n|^)[ \t]*'.$keyword.'[ \t]+'.$reference.'[ \t]*)+$~i', '', $summary);

        return rtrim($stripped ?? $summary);
    }

    /**
     * Truncate an oversized body to a fixed byte ceiling so GitHub never receives an oversized body. The
     * caller reserves room for the trailing `Closes #N` trailer, so the whole PR body stays within the ceiling.
     */
    private static function capBody(string $body, int $maxBytes): string
    {
        if (strlen($body) <= $maxBytes) {
            return $body;
        }

        return mb_strcut($body, 0, $maxBytes - strlen(self::PR_BODY_TRUNCATED)).self::PR_BODY_TRUNCATED;
    }

    /** @param array<string, mixed> $job */
    private function publishFailure(array $job, \Throwable $e): void
    {
        $this->store->recordRetry($job['id'], 'controller publish: '.$e->getMessage(), ['at' => ($this->clock)()]);
        $failures = ($this->publishFailures[$job['id']] ?? 0) + 1;
        $this->publishFailures[$job['id']] = $failures;
        if ($failures >= $this->config->maxAttempts) {
            $this->refuse($this->publicationRequest($job), self::REFUSAL_RETRY_CEILING);
        }
    }

    /** @param array<string, mixed> $job */
    private function isPublishCandidate(array $job): bool
    {
        if ($job['state'] !== Store::AWAITING_ACTION
            || ($job['diagnostics']['local_result']['kind'] ?? null) !== 'publication_request') {
            return false;
        }
        // First publication has no associated pull request yet.
        if ($job['pull_request_number'] === null) {
            return true;
        }
        // A follow-up fix run records a fresh publication request for a new head that has not been
        // published yet and must be pushed to the existing PR. An escalated `awaiting_action` keeps its
        // already-published head, so no publication row exists for the new head only after a fix run.
        $head = $job['current_head'];

        return is_string($head) && $head !== ''
            && $this->store->publicationCount((string) $job['repository'], "coder-publication:{$job['id']}:{$head}:") === 0;
    }

    /** A terminal refusal ends the job with a fixed, safe comment, cancellation and cleanup. */
    private function refuse(PublicationRequest $request, string $reason): void
    {
        unset($this->publishFailures[$request->jobId]);
        $this->renewFor($request);
        $this->publication->respond($request, 'The standalone coder publication was refused and the job was cancelled: '.$reason, true);
        $this->lifecycle->cancel($request, $reason);
    }

    /** @param array<string, mixed> $job */
    private function renew(array $job): void
    {
        $renewed = $this->store->renewControllerLease(
            $job['id'], (int) $job['controller_worker_id'], $this->controllerToken($job), $this->config->leaseSeconds, ($this->clock)(),
        );
        if (!$renewed) {
            // A failed renewal is never silent: the stale expiry would keep the job at the front of
            // the round-robin sort forever while the gated writes still fail closed beneath it.
            Log::line("warning: coder controller job {$job['id']} lease renewal failed");
        }
    }

    private function renewFor(PublicationRequest $request): void
    {
        $this->store->renewControllerLease(
            $request->jobId, $request->workerId, $this->controllerTokenFor($request), $this->config->leaseSeconds, ($this->clock)(),
        );
    }

    /** @param array<string, mixed> $job */
    private function controllerToken(array $job): string
    {
        return $this->store->controllerLease($job['id'], (int) $job['controller_worker_id'])['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
    }

    private function controllerTokenFor(PublicationRequest $request): string
    {
        return $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
    }

    /** @param array<string, mixed> $job */
    private function publicationRequest(array $job): PublicationRequest
    {
        $local = $job['diagnostics']['local_result'] ?? [];

        return new PublicationRequest(
            $job['id'],
            (string) ($local['run_id'] ?? ''),
            (string) $job['branch'],
            (string) $job['worktree'],
            (string) $job['current_head'],
            (string) $job['session_id'],
            (int) $job['controller_worker_id'],
            '', // The worker lease token is never handed to the controller; it uses its own token.
            (int) ($local['lease_generation'] ?? 0),
        );
    }

    /**
     * Controller-owned jobs, least-recently-renewed first.
     *
     * Ordering by `controller_lease_expires_at` (ascending) puts the job closest to expiring — the
     * one least recently processed — first. `process()` renews the lease on every pass, so a
     * just-processed job gets a fresh expiry and moves to the back. The poll therefore round-robins
     * across a backlog instead of re-processing the lowest ids forever and starving the newest job
     * under a `maxJobs` smaller than the backlog. The job id is only the deterministic tiebreaker
     * for jobs that share an expiry.
     *
     * @return list<array<string, mixed>>
     */
    private function controllerJobs(): array
    {
        $jobs = [];
        foreach ([Store::AWAITING_ACTION, Store::WAITING_CI_REVIEW] as $state) {
            foreach ($this->store->jobs($state) as $job) {
                // Epic jobs are handed off to the orchestrator after their draft PR is published: the
                // standalone controller never drives CI, readiness, review or the terminal lifecycle on
                // them. Their draft PR is published by the separate {@see self::epicJobs()} pass.
                if ($job['controller_worker_id'] !== null && ($job['source'] ?? Store::SOURCE_STANDALONE) !== Store::SOURCE_EPIC) {
                    $jobs[] = $job;
                }
            }
        }
        usort($jobs, static fn (array $a, array $b): int => [$a['controller_lease_expires_at'] ?? 0, $a['id']]
            <=> [$b['controller_lease_expires_at'] ?? 0, $b['id']]);

        return $jobs;
    }

    /**
     * Epic-owned jobs awaiting their pull request, least-recently-renewed first. The standalone
     * controller publishes only the push + draft PR for these (no labels, comment or transition), then
     * leaves the job in `awaiting_action` for the orchestrator to terminate. `controllerJobs()` excludes
     * them, so the standalone CI/review/terminal lifecycle never touches an epic job.
     *
     * A follow-up epic fix run re-records a `publication_request` for a new head that must be pushed to
     * the already-bound draft pull request, so the candidate check is {@see self::isPublishCandidate()}
     * (a fresh run has no PR yet; a fix run has a PR and a not-yet-published head) rather than the
     * stricter `pull_request_number === null` the first publish needed.
     *
     * @return list<array<string, mixed>>
     */
    private function epicJobs(): array
    {
        $jobs = [];
        foreach ($this->store->jobs(Store::AWAITING_ACTION) as $job) {
            if ($job['controller_worker_id'] !== null && ($job['source'] ?? Store::SOURCE_STANDALONE) === Store::SOURCE_EPIC
                && $this->isPublishCandidate($job)) {
                $jobs[] = $job;
            }
        }
        usort($jobs, static fn (array $a, array $b): int => [$a['controller_lease_expires_at'] ?? 0, $a['id']]
            <=> [$b['controller_lease_expires_at'] ?? 0, $b['id']]);

        return $jobs;
    }
}
