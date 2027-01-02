<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubClient;
use GpsLab\WorkspaceAssistant\GitManager;
use GpsLab\WorkspaceAssistant\Log;

/**
 * Bounded standalone issue intake. This controller is the only owner of polling cursors;
 * the execution worker only leases the durable jobs created here.
 */
final class IntakeController
{
    private const int ISSUE_PAGE_SIZE = 50;
    private const int MAX_ISSUE_PAGES = 20;
    private const string LABEL_DO_IT = 'coder:do-it';
    private const int TIMEOUT_FLOOR = 2;

    private float $lastPollAt = 0.0;
    /** @var \Closure():float */
    private readonly \Closure $clock;
    /** The shared checkout was already refreshed during the current poll pass (at most one pull per pass). */
    private bool $refreshedThisPass = false;

    /** @param \Closure():float|null $clock @param \Closure():bool|null $refreshAllowed null disables the refresh */
    public function __construct(
        private readonly IntakeConfig $config,
        private readonly Store $store,
        private readonly IntakeApi $github,
        ?\Closure $clock = null,
        private readonly ?GithubClient $reactor = null,
        private readonly ?GitManager $git = null,
        private readonly ?\Closure $refreshAllowed = null,
        private readonly string $managedRepository = '',
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** Unix time of the next scheduled pass, or null when the explicit allowlist is empty. */
    public function pollDueAt(): ?int
    {
        if ($this->config->routing->coderRepositories() === []) {
            return null;
        }

        return (int) $this->lastPollAt + $this->config->pollSeconds;
    }

    /**
     * Poll at most the configured number of issues and never start a worker.
     * Returns the number of issue records examined in this pass.
     */
    public function poll(): int
    {
        $repositories = $this->config->routing->coderRepositories();
        $now = ($this->clock)();
        if ($repositories === [] || $now < $this->lastPollAt + $this->config->pollSeconds) {
            return 0;
        }
        $this->lastPollAt = $now;
        $this->refreshedThisPass = false;
        $deadline = $now + $this->config->tickBudgetSeconds;
        $after = $this->store->intakeSchedule();
        $start = 0;
        if ($after !== null) {
            foreach ($repositories as $index => $repository) {
                if (strcasecmp($repository, $after) === 0) {
                    $start = ($index + 1) % count($repositories);
                    break;
                }
            }
        }

        $examined = 0;
        $attempted = 0;
        $count = count($repositories);
        for ($i = 0; $i < $count; ++$i) {
            if ($attempted > 0 && ($attempted >= $this->config->workBudget || $examined >= $this->config->workBudget || ($this->clock)() >= $deadline)) {
                break;
            }
            $repository = $repositories[($start + $i) % $count];
            ++$attempted;
            try {
                $examined += $this->pollRepository($repository, $this->config->workBudget - $examined, $deadline);
            } catch (\Throwable $e) {
                // One repository never prevents another repository or the Telegram loop from progressing.
                Log::line("warning: coder intake {$repository} failed; its cursor is retained for the next scheduled pass: ".$e->getMessage());
            } finally {
                $this->store->saveIntakeSchedule($repository);
            }
            if ($attempted >= $this->config->workBudget || $examined >= $this->config->workBudget || ($this->clock)() >= $deadline) {
                break;
            }
        }

        return $examined;
    }

    private function pollRepository(string $repository, int $workLeft, float $deadline): int
    {
        $cursor = $this->store->intakeCursor($repository);
        $after = $cursor['issue_number'];
        $examined = 0;
        $restarted = false;
        for ($page = $cursor['page'], $fetchedPages = 0; $fetchedPages < self::MAX_ISSUE_PAGES && $examined < $workLeft; ++$page, ++$fetchedPages) {
            if (($this->clock)() + 1 > $deadline) {
                break;
            }
            $issues = $this->github->openIssues(
                $repository,
                $page,
                self::ISSUE_PAGE_SIZE,
                $this->requestTimeout($deadline),
            );
            if ($issues === []) {
                $this->store->saveIntakeCursor($repository, 0);
                $restarted = true;
                break;
            }

            $count = count($issues);
            $completedPage = true;
            foreach ($issues as $issue) {
                $number = $issue['number'] ?? null;
                $number = is_int($number) || (is_string($number) && ctype_digit($number)) ? (int) $number : null;
                if ($number !== null && $number <= $after) {
                    continue;
                }
                // Allow one attempt even on short ticks. Before starting another issue, leave
                // a second for its trust reads and a full second for the base lookup.
                if (($this->clock)() + ($examined === 0 ? 1 : 2) > $deadline) {
                    $completedPage = false;
                    break;
                }
                ++$examined;
                $this->admit($repository, $issue, $deadline);
                if ($number !== null) {
                    $after = $number;
                    $this->store->saveIntakeCursor($repository, $after);
                }
                if ($examined >= $workLeft) {
                    $completedPage = false;
                    break;
                }
            }
            if (!$completedPage) {
                break;
            }
            if ($count < self::ISSUE_PAGE_SIZE) {
                // The ordered scan reached its end; the next pass also considers older re-labelled issues.
                $this->store->saveIntakeCursor($repository, 0);
                $restarted = true;
                break;
            }
        }
        if (!$restarted && $examined === 0) {
            // Continue a capped scan of already-cursored records on the next pass. Examining new work
            // saves page one above, so closing an earlier issue cannot shift a persisted offset past it.
            $this->store->saveIntakeCursor($repository, $after, page: $page);
        }

        return $examined;
    }

    /** @param array<string, mixed> $issue */
    private function admit(string $repository, array $issue, float $deadline): void
    {
        $number = $issue['number'] ?? null;
        if ((!is_int($number) && !(is_string($number) && ctype_digit($number)))
            || ($issue['state'] ?? 'open') !== 'open'
            || isset($issue['pull_request'])
            || !$this->hasDoItLabel($issue['labels'] ?? [])
            || ($this->clock)() >= $deadline) {
            return;
        }
        $number = (int) $number;
        $previous = $this->store->latestIssueJob($repository, $number);
        if ($previous !== null && ($previous['source'] ?? null) === Store::SOURCE_EPIC) {
            // The issue is owned by an epic through its own `source=epic` job. Intake must never admit
            // it — or turn a terminal epic job into a standalone retry — even after that job has ended:
            // the orchestrator applies `coder:do-it` under the identity that coincides with
            // CODER_INTAKE_AUTHOR. This is a source invariant, not an author gate.
            return;
        }
        $events = $this->github->issueEvents($repository, $number, $this->requestTimeout($deadline));
        // One bounded page is fail-closed: without later events the current label's provenance is unknown.
        if (count($events) >= 100) {
            return;
        }
        $approval = $this->currentApproval($events);
        if ($approval === null) {
            return;
        }
        $content = $this->github->issueContent($repository, $number, $this->requestTimeout($deadline));
        if (!$this->approvalCoversContent($content['lastEditedAt'], $approval)) {
            return;
        }
        $eventId = $approval['id'];
        $url = is_string($issue['html_url'] ?? null) ? $issue['html_url'] : IssuePrompt::canonicalUrl($repository, $number);
        $prompt = IssuePrompt::format($repository, $number, $content['title'], $content['body'], $url);
        $eventKey = "standalone-issue:{$number}:label-event:{$eventId}";
        if (!$this->store->intakeWouldAdmit($repository, $number, $eventKey)) {
            return;
        }
        // Unlike the issue reads, never round this additional request up past the deadline.
        $timeout = min($this->config->requestTimeoutSeconds, (int) floor($deadline - ($this->clock)()));
        if ($timeout < 1) {
            throw new \RuntimeException("Issue #{$number}: no budget for publication base lookup.");
        }
        try {
            $sha = $this->github->publicationHead($repository, $this->config->baseBranch, $timeout);
        } catch (\Throwable) {
            Log::line("warning: coder intake {$repository}#{$number} deferred: publication base lookup failed.");

            return;
        }
        if (($this->clock)() >= $deadline || !preg_match('/^[0-9a-f]{40}$/iD', $sha) || $sha === str_repeat('0', 40)) {
            Log::line("warning: coder intake {$repository}#{$number} deferred: no valid publication base within the tick budget.");

            return;
        }
        $diagnostics = [
            'base_head' => strtolower($sha),
            'publication_base' => $this->config->baseBranch,
            'prompt' => $prompt,
            'source' => 'standalone_issue_intake',
            'issue_url' => $url,
            'label_event_id' => (string) $eventId,
            'approved_by' => $this->config->trustedAuthor,
        ];
        // Best-effort object delivery only for the Bot's own managed repository.
        if (!$this->refreshedThisPass
            && $this->git !== null
            && strcasecmp($repository, $this->managedRepository) === 0
            && $this->refreshAllowed !== null
            && ($this->refreshAllowed)()
            && floor($deadline - ($this->clock)()) >= $this->config->requestTimeoutSeconds
        ) {
            $this->refreshedThisPass = true;
            $pullError = '';
            if (!$this->git->pullRebase($pullError, false, $this->config->requestTimeoutSeconds)) {
                Log::line("warning: coder intake refresh failed for {$repository}#{$number}: {$pullError}");
            }
        }
        $created = false;
        if ($previous !== null && in_array($previous['state'], [Store::CANCELLED, Store::FAILED, Store::DONE], true)) {
            // A fresh trusted label event is an explicit author retry, never revival of processed keys.
            $created = $this->store->retryIntake($previous['id'], $eventKey, "coder/issue-{$number}", $diagnostics) !== null;
        } else {
            $created = $this->store->enqueueIntake(
                repository: $repository,
                eventKey: $eventKey,
                branch: "coder/issue-{$number}",
                issueNumber: $number,
                diagnostics: $diagnostics,
            ) !== null;
        }
        if ($created) {
            $this->react($repository, $number, $deadline);
        }
    }

    /**
     * Best-effort confirmation that intake admitted the issue. Runs only when a job was actually
     * created, never on an ordinary poll; a failure is logged, not thrown, and never blocks intake.
     * The reaction is also skipped (and logged) when the remaining tick budget cannot cover a full
     * reaction timeout, so a slow reaction endpoint never holds the loop past the intake budget.
     */
    private function react(string $repository, int $number, float $deadline): void
    {
        if ($this->reactor === null) {
            return;
        }
        // The skip threshold reuses `requestTimeoutSeconds` (also the reactor's timeout), so a reaction
        // starts only when a full request timeout still fits in the tick budget.
        if (floor($deadline - ($this->clock)()) < $this->config->requestTimeoutSeconds) {
            Log::line("warning: coder intake reaction skipped for {$repository}#{$number}: the time budget is exhausted.");

            return;
        }
        try {
            $this->reactor->reactToIssue($repository, $number);
        } catch (\Throwable $e) {
            Log::line("warning: coder intake reaction failed for {$repository}#{$number}: ".$e->getMessage());
        }
    }

    /**
     * The latest label/unlabel event must be the trusted approval. An older approval cannot
     * authorize a later re-label by somebody else.
     *
     * @param list<array<string, mixed>> $events
     *
     * @return array<string, mixed>|null
     */
    private function currentApproval(array $events): ?array
    {
        $latest = null;
        foreach ($events as $event) {
            if (($event['label']['name'] ?? null) === self::LABEL_DO_IT
                && in_array($event['event'] ?? null, ['labeled', 'unlabeled'], true)) {
                $latest = $event;
            }
        }
        if ($latest === null || $latest['event'] !== 'labeled') {
            return null;
        }
        $eventId = $latest['id'] ?? null;
        $actor = $latest['actor']['login'] ?? null;

        return (is_int($eventId) || (is_string($eventId) && $eventId !== ''))
            && is_string($actor)
            && strcasecmp($actor, $this->config->trustedAuthor) === 0
            ? $latest
            : null;
    }

    /**
     * The trusted label must approve the current title and body, not a later edit. Applying a label
     * updates the issue's generic `updated_at`, so only the content-specific edit timestamp can
     * establish this order. Null means the original content. With one-second timestamps, an edit at
     * the same time as approval remains ambiguous and fails closed.
     *
     * @param array<string, mixed> $approval
     */
    private function approvalCoversContent(?string $contentLastEditedAt, array $approval): bool
    {
        $approvedAt = $approval['created_at'] ?? null;
        if (!is_string($approvedAt)) {
            return false;
        }
        $approvedTimestamp = strtotime($approvedAt);
        if ($approvedTimestamp === false) {
            return false;
        }
        if ($contentLastEditedAt === null) {
            return true;
        }
        $contentTimestamp = strtotime($contentLastEditedAt);

        return $contentTimestamp !== false && $contentTimestamp < $approvedTimestamp;
    }

    private function hasDoItLabel(mixed $labels): bool
    {
        if (!is_array($labels)) {
            return false;
        }
        foreach ($labels as $label) {
            if (is_array($label) && ($label['name'] ?? null) === self::LABEL_DO_IT) {
                return true;
            }
        }

        return false;
    }

    private function requestTimeout(float $deadline): int
    {
        $remaining = (int) floor($deadline - ($this->clock)());
        if ($remaining < 1) {
            throw new \RuntimeException('The coder intake time budget is exhausted.');
        }

        // The floor stops `remaining` from collapsing to ~1 s as the tick deadline approaches, which made
        // a fast `gh` call (~0.9 s) time out on variance. It deliberately lets a single request overshoot
        // the tick deadline by at most TIMEOUT_FLOOR - 1 seconds: an accepted trade-off against the
        // "bounded intake" guarantee. The floor never exceeds the configured ceiling, so
        // `requestTimeoutSeconds = 1` still yields 1.
        return min($this->config->requestTimeoutSeconds, max(self::TIMEOUT_FLOOR, $remaining));
    }
}
