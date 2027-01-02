<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Epic;

use GpsLab\WorkspaceAssistant\Coder\EpicFixRunPrompt;
use GpsLab\WorkspaceAssistant\Coder\IssuePrompt;
use GpsLab\WorkspaceAssistant\Coder\PinnedBase;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Database;
use GpsLab\WorkspaceAssistant\ForgeOwners;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Log;

/**
 * Epic orchestrator, part 3: the GitHub change detector, deterministic actions
 * and tick scheduling. It makes no judgements — a tick is enqueued only where one
 * is needed; everything decided by facts (the do-it label, clearing draft, starting the hot
 * review) it does itself. Merges, releases and ceilings live in {@see Gates}.
 */
final class Orchestrator
{
    public const string LABEL_DO_IT = 'coder:do-it';
    public const string LABEL_IN_PROGRESS = 'coder:in-progress';
    public const string LABEL_AWAITING_ANSWER = 'coder:awaiting-answer';
    public const string LABEL_AWAITING_ACTION = 'coder:awaiting-action';

    /**
     * @param \Closure(string, string, ?string): bool $enqueue        enqueue an epic run (slug, kind, PR) into the shared queue
     * @param \Closure(string, string): void          $block          the single epic transition to blocked (slug, reason)
     * @param \Closure(): int                         $now
     * @param int                                     $pollBudget     seconds for one poll() pass: polling must not hang the bot's main loop
     * @param ?\Closure(string, string): void         $notify         message to the epic topic (slug, text)
     * @param ?Card                                   $card           epic status card: edited after every successful poll
     * @param ?string                                 $stateDir       state directory: the cold reviewer's findings are saved there before the hot review; null — do not collect
     * @param int                                     $masterRedHours how many hours a confirmed red master is tolerated before the epic is blocked
     */
    public function __construct(
        private readonly Database $db,
        private readonly Forge $github,
        private readonly \Closure $enqueue,
        private readonly \Closure $block,
        private readonly int $tickInterval = 1800,
        private readonly int $stallTicks = 6,
        private readonly int $quietSec = 600,
        private readonly int $answerTimeout = 7200,
        private readonly ?\Closure $now = null,
        private readonly int $pollBudget = 20,
        private readonly ?\Closure $notify = null,
        private readonly ?Card $card = null,
        private readonly ?string $stateDir = null,
        private readonly int $masterRedHours = 6,
        private readonly ForgeOwners $owners = new ForgeOwners(),
        private readonly Locale $locale = new Locale(),
        private readonly ?Routing $coderRouting = null,
        private readonly ?Store $coderStore = null,
        private readonly bool $multiRepoReady = false,
        private readonly string $coderBaseBranch = 'master',
    ) {
    }

    /** How many consecutive epic polls must fail before the topic is told about it. */
    private const int NOTIFY_AFTER_FAILURES = 5;
    private const int EXECUTOR_GRACE_SEC = 60;
    /** Timeout for the bot-side title/body read that builds an epic task's coder prompt. */
    private const int ISSUE_CONTENT_TIMEOUT_SEC = 10;

    private int $cursor = 0;

    /** PR (repo#N) of the review enqueued in the current pass; its task is excluded from the merge gate. */
    private ?string $reviewEnqueued = null;
    /** @var array<string, int> */
    private array $failures = [];
    /** @var array<string, string> external part of the fingerprint from the last poll with no epic run */
    private array $external = [];
    /** @var array<string, true> a run has finished, the fingerprint is remembered on the next poll */
    private array $remember = [];

    /**
     * Poll `running` epics; paused/blocked/done get no ticks. The pass
     * is bounded by a time budget and starts from the epic where the previous one stopped.
     *
     * @return int the number of epics polled
     */
    public function poll(): int
    {
        $epics = $this->db->epicsRunning();
        $n = count($epics);
        $deadline = microtime(true) + $this->pollBudget;
        for ($i = 0; $i < $n; ++$i) {
            if ($i > 0 && microtime(true) > $deadline) {
                break;
            }
            $epic = $epics[($this->cursor + $i) % $n];
            $slug = $epic['slug'];
            try {
                $states = $this->pollEpic($slug, $epic['fingerprint'], $epic['attention'], $epic['last_tick_at'], $epic['stale_ticks']);
                unset($this->failures[$slug]);
                $now = ($this->now ?? time(...))();
                $this->db->epicPolled($slug, $now);
                $this->card?->update($slug, $states, true, $now);
            } catch (ForgeNotFound $e) {
                // A task or a repository of the epic does not exist (or is not visible to the token):
                // polling the rest of the tasks would be a guess, so the epic is blocked instead.
                Log::line("epic {$slug}: {$e->getMessage()}");
                ($this->block)($slug, $this->locale->t('orchestrator.task_not_found', ['task' => $e->ref, 'repo' => $e->repo]));
            } catch (\Throwable $e) {
                Log::line("epic {$slug}: GitHub poll failed — ".$e->getMessage());
                $this->failures[$slug] = ($this->failures[$slug] ?? 0) + 1;
                if ($this->failures[$slug] === self::NOTIFY_AFTER_FAILURES && $this->notify !== null) {
                    ($this->notify)($slug, $this->locale->t('orchestrator.poll_failing', ['count' => self::NOTIFY_AFTER_FAILURES, 'error' => $e->getMessage()]));
                }
            }
        }
        if ($n > 0) {
            $this->cursor = ($this->cursor + $i) % $n;
        }

        return $i;
    }

    /**
     * An epic run has finished: the fingerprint is remembered on the next poll — but only
     * if nothing changed during the run that the run itself does not touch (red CI
     * on a PR, third-party comments, closing without a merge). Otherwise the external change yields a tick.
     */
    public function rememberAfterRun(string $slug): void
    {
        $this->remember[$slug] = true;
    }

    /**
     * Cancel every active `source=epic` job of the epic's tasks. It is the single seam for the
     * epic's stop transitions: the block transition (the bot's wrapped block closure), and the
     * external pause/cancel transitions (ChatSurface and JobRunner). Idempotent — a task with no
     * active job is a no-op, and a terminal job is never touched again.
     */
    public function stopEpicJobs(string $slug): void
    {
        if ($this->coderStore === null) {
            return;
        }
        $now = ($this->now ?? time(...))();
        foreach ($this->db->epicTasks($slug) as $task) {
            $number = $this->owners->parse($task['task'])[2];
            if ($number === null) {
                continue;
            }
            $repository = $this->owners->slug($task['task']);
            if (!$this->coderStore->hasActiveEpicJob($repository, $number)) {
                continue;
            }
            $this->coderStore->terminateEpic($repository, $number, Store::CANCELLED, $now);
        }
    }

    /**
     * @return array{fingerprint:string, attention:string, external:string, states:array<string, TaskState>, master:array<string, array{state: string, oid: string, branch: string}>}
     */
    private function snapshot(string $slug): array
    {
        $marker = Run::marker($slug);
        $states = [];
        $repos = [];
        foreach ($this->db->epicTasks($slug) as $task) {
            $states[$task['task']] = $this->github->taskState($task['task'], $marker, (string) ($task['counters']['coverage_head'] ?? '') ?: null);
            $repos[$this->owners->repoKey($task['task'])] = true;
        }
        // Read every branch after all dependency states. act() only dispatches against these
        // observed merges, never a merge requested later in this poll.
        $master = [];
        $names = array_keys($repos);
        sort($names);
        foreach ($names as $repo) {
            $master[$repo] = $this->github->masterCi($repo);
        }
        $events = $this->gates()->masterEvents($slug, $master);

        return [
            'fingerprint' => $this->fingerprint($states, $master),
            'attention' => $this->attentionHash($states, false, $events),
            'external' => $this->attentionHash($states, true, $events),
            'states' => $states,
            'master' => $master,
        ];
    }

    /**
     * @param array<string, TaskState>                                         $states
     * @param array<string, array{state: string, oid: string, branch: string}> $master
     */
    private function fingerprint(array $states, array $master): string
    {
        $data = ['tasks' => [], 'master' => $master];
        $refs = array_keys($states);
        sort($refs);
        foreach ($refs as $ref) {
            $data['tasks'][$ref] = $states[$ref]->fingerprintData();
        }

        return sha1(json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * Whether the new attention fingerprint has something bad the old one lacked:
     * a false → true transition (label, red CI, closing) or a growing number of third-party comments.
     * Reverse transitions (CI no longer red, label removed) are progress, not an event.
     * An unparseable old fingerprint (null or not JSON) — assume there are no events.
     */
    private function attentionRaised(?string $old, string $new): bool
    {
        $oldData = $old === null ? null : json_decode($old, true);
        if (!is_array($oldData)) {
            return false;
        }
        $newData = json_decode($new, true);
        if (!is_array($newData)) {
            return false;
        }
        foreach ($newData as $ref => $fields) {
            foreach ($fields as $key => $value) {
                $was = $oldData[$ref][$key] ?? ($key === 'foreign' ? 0 : false);
                if ($key === 'foreign' ? $value > $was : ($value === true && $was !== true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, TaskState>                        $states
     * @param bool                                            $external external part only (without awaiting-* labels, which the run sets itself)
     * @param array<string, array{flaky: bool, broken: bool}> $events   master CI events per repository: key `master:<repo>`; external and in both parts
     */
    private function attentionHash(array $states, bool $external, array $events): string
    {
        $data = [];
        foreach ($states as $ref => $state) {
            $data[$ref] = $external ? $state->externalData() : $state->attentionData();
        }
        foreach ($events as $repo => $event) {
            $data["master:{$repo}"] = $event;
        }
        ksort($data);

        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, TaskState> task states of this poll (including the bot's actions)
     */
    private function pollEpic(string $slug, ?string $stored, ?string $storedAttention, int $lastTickAt, int $staleTicks): array
    {
        $now = ($this->now ?? time(...))();
        $snap = $this->snapshot($slug);
        $states = $snap['states'];

        // Confirmed merges are processed before the failure projection: a block on a failed task must
        // never cancel the already-merged sibling's active job before it is marked done.
        $this->terminateMergedEpicJobs($slug, $states, $now);

        // A failed epic job blocks the epic with the job's own diagnostic reason — never the generic
        // `no_movement` timeout — so a real failure stays distinguishable from stagnation.
        if ($this->blockOnFailedEpicJob($slug, $states)) {
            return $states;
        }

        if ($this->blockOnStaleAnswer($slug, $states, $now)) {
            return $states;
        }

        $busy = $this->db->epicRunPending($slug);
        $forceTick = false;
        if (!$busy) {
            if (isset($this->remember[$slug])) {
                unset($this->remember[$slug]);
                if (($this->external[$slug] ?? null) === $snap['external']) {
                    $this->db->epicSetFingerprint($slug, $snap['fingerprint'], $snap['attention']);
                    $stored = $snap['fingerprint'];
                    $storedAttention = $snap['attention'];
                } else {
                    $this->db->epicSetFingerprint($slug, $snap['fingerprint']);
                    $stored = $snap['fingerprint'];
                    // No attention fingerprint (a pre-migration record): nothing to compare with, do not swallow the external event.
                    $forceTick = $storedAttention === null;
                }
            }
            $this->external[$slug] = $snap['external'];
        }
        $acted = $this->act($slug, $states, $now, $busy, $snap['master']);
        if ($acted === 'routing') {
            return $states;
        }
        if ($acted === 'review') {
            $busy = true;
        }
        $gates = $this->gates();
        $reviewPrs = $this->db->epicReviewPrs($slug);
        if ($this->reviewEnqueued !== null) {
            $reviewPrs[] = $this->reviewEnqueued;
        }
        if ($gates->run($slug, $states, $snap['master'], $busy, $reviewPrs)) {
            $acted ??= 'other';
        }
        // After the review ceiling (which blocks the third REQUEST_CHANGES): drive the coder's epic
        // fix run for a REQUEST_CHANGES that sits on the current head. The ceiling has already marked a
        // task that reached the cap as blocked, so it is never handed a further fix run here.
        $this->requestEpicFixRuns($slug, $states);

        $after = $this->fingerprint($states, $snap['master']);
        if (!$busy) {
            if ($stored === null || $forceTick || $this->attentionRaised($storedAttention, $snap['attention'])) {
                $this->tick($slug, 0, $now);

                return $states;
            }
            if ($snap['fingerprint'] !== $stored || $after !== $stored || $snap['attention'] !== $storedAttention) {
                // What changed (including by this pass's own actions) does not call for judgement (or attention subsided): progress, not a reason for a tick.
                $this->db->epicProgress($slug, $after, $snap['attention'], $now);
                $lastTickAt = $now;
                $staleTicks = 0;
            }
            $inProgress = array_any($states, static fn (TaskState $s): bool => $s->hasLabel(self::LABEL_IN_PROGRESS));
            if ($inProgress && $now - $lastTickAt >= $this->tickInterval * $this->stallTicks) {
                // the coder may have crashed and left the label: with no activity for longer than the stagnation budget — block.
                ($this->block)($slug, $this->locale->t('orchestrator.stalled_in_progress', ['minutes' => intdiv($this->tickInterval * $this->stallTicks, 60)]));

                return $states;
            }
            if (!$inProgress && $now - $lastTickAt >= $this->tickInterval) {
                // A confirmed master breakage is not stagnation: it is bounded by EPIC_MASTER_RED_HOURS (otherwise stagnation would fire after K ticks).
                $broken = $gates->masterBroken($slug);
                if (!$broken && $staleTicks >= $this->stallTicks) {
                    ($this->block)($slug, $this->locale->t('orchestrator.no_movement', ['ticks' => $this->stallTicks]));

                    return $states;
                }
                $this->tick($slug, $broken ? $staleTicks : $staleTicks + 1, $now);

                return $states;
            }
        }
        if ($acted !== null && !$busy) {
            // Our own actions must not wake the next tick: remember the state after them.
            $this->db->epicSetFingerprint($slug, $after, $this->attentionHash($states, false, $gates->masterEvents($slug, $snap['master'])));
        }

        return $states;
    }

    private function gates(): Gates
    {
        return new Gates($this->db, $this->github, $this->enqueue, $this->block, $this->notify, $this->masterRedHours, $this->now, $this->owners, $this->locale);
    }

    private function tick(string $slug, int $stale, int $now): void
    {
        if (($this->enqueue)($slug, Run::TICK, null)) {
            $this->db->epicTickQueued($slug, $now, $stale);
        }
    }

    /**
     * The failure projection: a `failed` `source=epic` job blocks the epic with the reason taken from
     * the job's diagnostics (last error / failure reason), not the `no_movement` timeout. The first
     * unprojected failed task wins; the epic stops on the next poll after the job failed. Once the
     * failure is projected it is recorded on the job, so a resume never re-blocks the epic on it.
     *
     * @param array<string, TaskState> $states
     */
    private function blockOnFailedEpicJob(string $slug, array $states): bool
    {
        if ($this->coderStore === null) {
            return false;
        }
        foreach ($this->db->epicTasks($slug) as $task) {
            // A task whose PR has since merged is no longer failing: its work landed another way.
            if (($states[$task['task']]->prState ?? null) === TaskState::MERGED) {
                continue;
            }
            $number = $this->owners->parse($task['task'])[2];
            if ($number === null) {
                continue;
            }
            $job = $this->coderStore->unprojectedEpicFailure($this->owners->slug($task['task']), $number);
            if ($job === null) {
                continue;
            }
            ($this->block)($slug, $this->epicFailureReason($job));
            $this->coderStore->projectEpicFailure($job['id']);

            return true;
        }

        return false;
    }

    /**
     * A merged task's active epic job is done. The job may already be terminal (an earlier poll, or a
     * task the orchestrator dispatched and the coder then abandoned); `terminateEpic()` is idempotent
     * and returns null for a non-active job, so the call is always safe.
     *
     * @param array<string, TaskState> $states
     */
    private function terminateMergedEpicJobs(string $slug, array $states, int $now): void
    {
        if ($this->coderStore === null) {
            return;
        }
        foreach ($this->db->epicTasks($slug) as $task) {
            if (($states[$task['task']]->prState ?? null) !== TaskState::MERGED) {
                continue;
            }
            $number = $this->owners->parse($task['task'])[2];
            if ($number === null) {
                continue;
            }
            $repository = $this->owners->slug($task['task']);
            if (!$this->coderStore->hasActiveEpicJob($repository, $number)) {
                continue;
            }
            $this->coderStore->terminateEpic($repository, $number, Store::DONE, $now);
        }
    }

    /**
     * The block reason projected from a failed epic job: the durable failure reason the worker wrote
     * centrally, then the diagnosed reason, then the last error. A real failure must be
     * distinguishable from the generic `no_movement` stagnation timeout.
     *
     * @param array<string, mixed> $job
     */
    private function epicFailureReason(array $job): string
    {
        $diagnostics = $job['diagnostics'];
        $reason = $diagnostics['failure']['reason'] ?? null;
        if (is_string($reason) && $reason !== '') {
            return $reason;
        }
        $reason = $diagnostics['failure']['diagnosis']['reason'] ?? null;
        if (is_string($reason) && $reason !== '') {
            return $reason;
        }
        $error = $job['last_error'] ?? null;
        if (is_string($error) && $error !== '') {
            return $error;
        }

        return (string) ($diagnostics['error'] ?? '');
    }

    /**
     * The awaiting-answer label has been up longer than the timeout since the last comment with
     * the epic marker (no such comment — nothing to count from).
     *
     * @param array<string, TaskState> $states
     */
    private function blockOnStaleAnswer(string $slug, array $states, int $now): bool
    {
        foreach ($this->db->epicTasks($slug) as $task) {
            $s = $states[$task['task']] ?? null;
            if ($s === null || $task['status'] === 'blocked' || !$s->hasLabel(self::LABEL_AWAITING_ANSWER) || $s->lastEpicComment === null) {
                continue;
            }
            if ($now - $s->lastEpicComment > $this->answerTimeout) {
                $this->db->epicSetTaskStatus($slug, $task['task'], 'blocked');
                ($this->block)($slug, $this->locale->t('orchestrator.answer_timeout', ['task' => $task['task'], 'minutes' => intdiv($this->answerTimeout, 60)]));

                return true;
            }
        }

        return false;
    }

    /**
     * Deterministic actions by facts, without a tick.
     *
     * @param array<string, TaskState>                                      $states mutated: reflects our actions
     * @param array<string, array{state:string, oid:string, branch:string}> $master
     *
     * @return string|null 'review' — hot review enqueued, 'routing' — a coder-routed task was stopped,
     *                     'other' — another action, null — nothing
     */
    private function act(string $slug, array &$states, int $now, bool $busy, array $master): ?string
    {
        $result = null;
        $this->reviewEnqueued = null;
        $routingErrors = [];
        foreach ($this->db->epicTasks($slug) as $task) {
            $s = $states[$task['task']] ?? null;
            if ($s === null || $task['status'] === 'blocked') {
                continue;
            }

            if (!$task['hold'] && $s->issueOpen && $s->prState === TaskState::NO_PR && !$this->hasCoderLabel($s)
                && $this->afterMerged($task['after'], $states)) {
                $repository = $this->owners->slug($task['task']);
                $coderRouted = $this->coderRouting?->isCoderRouted($repository) ?? false;
                if ($coderRouted) {
                    if (!$this->multiRepoReady || $this->coderStore === null) {
                        // The epic dispatch is off: keep the loud stop instead of labelling an issue
                        // into duplicate ownership (intake would otherwise admit it as standalone work).
                        $reason = "Stopped {$task['task']}: {$repository} is routed to the standalone coder but the epic dispatch is off (CODER_MULTI_REPO_READY); refusing to apply ".self::LABEL_DO_IT.'.';
                        $this->db->epicSetTaskStatus($slug, $task['task'], 'blocked');
                        ($this->block)($slug, $reason);

                        return 'routing';
                    }
                    // The epic job must be durable before the labels: when intake next polls the
                    // labelled issue, it already sees an epic job and enqueues no duplicate standalone job.
                    $ref = $master[$this->owners->repoKey($repository)];
                    if ($ref['branch'] === '' || $ref['branch'] !== $this->coderBaseBranch) {
                        $actual = $ref['branch'] ?: '(missing)';
                        $routingErrors[$task['task']] = "Stopped {$task['task']}: {$repository} expected base branch {$this->coderBaseBranch}, actual {$actual}.";
                        continue;
                    }
                    $this->enqueueEpicJob($slug, $task['task'], $repository, $now, $ref['oid']);
                }
                $this->github->addLabel($task['task'], self::LABEL_DO_IT);
                $states[$task['task']] = $s->withLabel(self::LABEL_DO_IT);
                if ($coderRouted) {
                    $this->github->addLabel($task['task'], self::LABEL_IN_PROGRESS);
                    $states[$task['task']] = $states[$task['task']]->withLabel(self::LABEL_IN_PROGRESS);
                }
                $result ??= 'other';
            }

            // The orchestrator owns the epic task's labels: it set `coder:in-progress` when it enqueued
            // the epic job, and it removes it once the coder's draft PR exists. This is what unblocks
            // the merge gate, which still waits on the `coder:in-progress` removal. The removal is scoped
            // to the orchestrator's own `source=epic` job: a standalone job on the same issue owns its
            // `coder:in-progress` label through the standalone terminal lifecycle, so the orchestrator
            // must not strip it while that job is still running.
            if ($s->prState !== TaskState::NO_PR && $s->hasLabel(self::LABEL_IN_PROGRESS)) {
                $repository = $this->owners->slug($task['task']);
                $number = $this->owners->parse($task['task'])[2];
                if ($number !== null && $this->coderStore?->hasActiveEpicJob($repository, $number) === true) {
                    $this->github->removeLabel($task['task'], self::LABEL_IN_PROGRESS);
                    $s = $s->withoutLabel(self::LABEL_IN_PROGRESS);
                    $states[$task['task']] = $s;
                    $result ??= 'other';
                }
            }

            if ($s->prState === TaskState::DRAFT && $s->checks === TaskState::CHECKS_GREEN && $s->prNumber !== null) {
                $this->github->markReady($task['task'], $s->prNumber);
                $states[$task['task']] = $s->withPrState(TaskState::OPEN);
                $result ??= 'other';
            }

            if (!$busy && $result !== 'review' && $this->readyForReview($s, $task['counters'], $now)) {
                $pr = $this->owners->repoKey($task['task']).'#'.$s->prNumber;
                if ($this->stateDir !== null) {
                    // Collect before enqueueing: the signal parser reads this file and re-collects nothing.
                    ColdFindings::save(ColdFindings::path($this->stateDir, $slug, $pr), [
                        'task' => $task['task'],
                        'pr' => $pr,
                        'head' => (string) $s->head,
                        'findings' => $this->github->coldFindings($pr),
                    ]);
                }
                if (($this->enqueue)($slug, Run::REVIEW, $pr)) {
                    $this->db->epicSetTaskCounter($slug, $task['task'], 'reviewed_head', (string) $s->head);
                    $result = 'review';
                    $this->reviewEnqueued = $pr;
                }
            }
        }

        // The block callback stops active epic jobs. Finish unrelated actions first.
        if ($routingErrors !== []) {
            foreach (array_keys($routingErrors) as $refName) {
                $this->db->epicSetTaskStatus($slug, $refName, 'blocked');
            }
            ($this->block)($slug, implode("\n", $routingErrors));

            return 'routing';
        }

        return $result;
    }

    /**
     * Enqueue the durable `source=epic` coder job for a ready task in a coder-routed repository, once.
     * The branch and diagnostics carry the issue number, the epic slug, the task reference and the
     * coder prompt built from the issue's current title and body; execution semantics for epic jobs
     * arrive in later tasks. The active-job check keeps a failed label write (or a later label removal)
     * from enqueueing a second job for the same issue. A title/body read failure writes no job and no
     * labels: it is re-thrown as a safe `repo#N` diagnostic and retried by the next poll.
     */
    private function enqueueEpicJob(string $slug, string $task, string $repository, int $now, string $oid): void
    {
        $number = $this->owners->parse($task)[2];
        if ($number === null || $this->coderStore?->hasActiveEpicJob($repository, $number) === true) {
            return;
        }
        if (!PinnedBase::valid($oid)) {
            throw new \RuntimeException("Missing valid base commit for {$repository}:{$this->coderBaseBranch}.");
        }
        $prompt = $this->issuePrompt($repository, $number);
        $this->coderStore?->enqueue(
            repository: $repository,
            branch: "coder/issue-{$number}",
            issueNumber: $number,
            diagnostics: ['epic' => $slug, 'task' => $task, 'prompt' => $prompt, 'initial_base_head' => $oid],
            source: Store::SOURCE_EPIC,
            now: $now,
        );
    }

    /**
     * The coder prompt for an epic task, built from the issue's current title and body through the
     * shared {@see IssuePrompt} formatter. The title and body are data for the coder — never a signal
     * for the orchestrator, which does not parse them. A read failure is re-thrown as a safe `repo#N`
     * diagnostic: the raw `gh` output may carry the (untrusted) issue body, which must not leak into
     * logs or the topic notification.
     */
    private function issuePrompt(string $repository, int $number): string
    {
        try {
            $content = $this->github->issueContent($repository, $number, self::ISSUE_CONTENT_TIMEOUT_SEC);
        } catch (\Throwable) {
            throw new \RuntimeException("cannot read issue content for {$repository}#{$number}");
        }

        return IssuePrompt::format($repository, $number, $content['title'], $content['body']);
    }

    /**
     * Drive the coder's epic fix run for a task whose hot review requested changes on the current head.
     * The epic job that executed the task is found by `(repository, issue)` and re-leased through the
     * worker's durable fix-run machinery; the prompt source is the only difference from a standalone
     * fix run. The request is idempotent per reviewed head: once a fix run for a head is requested the
     * job leaves `awaiting_action`, and a no-commit run is detected by the recorded round marker (see
     * {@see self::requestEpicFixRun()}) instead of being re-requested forever.
     *
     * @param array<string, TaskState> $states
     */
    private function requestEpicFixRuns(string $slug, array $states): void
    {
        if ($this->coderStore === null) {
            return;
        }
        foreach ($this->db->epicTasks($slug) as $task) {
            if ($task['status'] === 'blocked') {
                continue;
            }
            $s = $states[$task['task']] ?? null;
            if ($s === null || $s->epicVerdict !== 'CHANGES_REQUESTED' || $s->prNumber === null
                || $s->epicReviewHead === null || $s->head === null || $s->epicReviewHead !== $s->head) {
                continue;
            }
            $number = $this->owners->parse($task['task'])[2];
            if ($number === null) {
                continue;
            }
            $this->requestEpicFixRun($slug, $task['task'], $this->owners->slug($task['task']), $number, $s->head);
        }
    }

    /**
     * Request the epic fix run for the issue's active `source=epic` job, only while the job is still
     * parked in `awaiting_action` on the exact head the review requested changes on. A job that is back
     * in `awaiting_action` with that same head already recorded as the requested round made no commit
     * (the engine found nothing to change): the task is blocked instead of re-requesting a run that
     * can never advance the head.
     */
    private function requestEpicFixRun(string $slug, string $task, string $repository, int $number, string $head): void
    {
        $job = $this->coderStore?->jobForIssue($repository, $number);
        if ($job === null || ($job['source'] ?? null) !== Store::SOURCE_EPIC
            || $job['state'] !== Store::AWAITING_ACTION
            || !is_string($job['current_head'] ?? null)
            || !hash_equals(strtolower($job['current_head']), strtolower($head))) {
            return;
        }
        if (($job['diagnostics']['epic_review']['head'] ?? null) === $head) {
            // The previous fix run for this exact head already ran and left the head unchanged.
            $this->db->epicSetTaskStatus($slug, $task, 'blocked');
            if ($this->notify !== null) {
                ($this->notify)($slug, $this->locale->t('gate.epic_fix_stalled', ['task' => $task]));
            }

            return;
        }
        $diagnostics = $job['diagnostics'];
        $diagnostics['epic_review'] = ['verdict' => 'request_changes', 'head' => $head, 'at' => ($this->now ?? time(...))()];
        $this->coderStore->requestEpicFixRun(
            $job['id'],
            $head,
            ['kind' => EpicFixRunPrompt::KIND, 'head' => $head, 'epic' => $slug],
            $diagnostics,
            'Epic review: request_changes',
            ($this->now ?? time(...))(),
        );
    }

    private function hasCoderLabel(TaskState $s): bool
    {
        return array_any($s->labels, static fn (string $l): bool => str_starts_with($l, 'coder:'));
    }

    /**
     * @param list<string>             $after
     * @param array<string, TaskState> $states
     */
    private function afterMerged(array $after, array $states): bool
    {
        return array_all($after, static fn (string $ref): bool => ($states[$ref]->prState ?? null) === TaskState::MERGED);
    }

    /**
     * The epic review on the current head is APPROVED but there is no coverage on that head (a commit
     * arrived between enqueueing and the run): without a retry the gate would wait forever. After
     * REQUEST_CHANGES there is no retry: the gate waits for a new commit from the coder, and a repeat
     * review would only publish a duplicate. The retry is one-off — enqueueing writes `reviewed_head` = head.
     *
     * @param array<string, mixed> $counters
     */
    private function coverageStale(TaskState $s, array $counters): bool
    {
        return $s->epicReviewHead !== null
            && $s->epicReviewHead === $s->head
            && $s->epicVerdict === 'APPROVED'
            && ($counters['coverage_head'] ?? '') !== $s->head
            && !$s->headAccepted((string) ($counters['coverage_head'] ?? ''));
    }

    /**
     * The event path next to the quiet window: the coder's comment is the last activity on the PR and
     * issue, CI is green, there are no conflicts, the cold reviewer (if there is one) has left its summary,
     * and a short grace period has passed (a second push, CI run registration).
     */
    private function executorSpoke(TaskState $s, int $now): bool
    {
        return $s->executorLastWord
            && $s->checks === TaskState::CHECKS_GREEN
            && $s->mergeable !== TaskState::MERGEABLE_NO
            && ($s->coldReviewDone === null || $s->coldSummary)
            && $now - (int) $s->lastActivityAt >= self::EXECUTOR_GRACE_SEC;
    }

    /**
     * The PR "went quiet": not draft, the cold reviewer has finished (if there is one), no
     * in-progress, checks non-empty and not pending, no commits or comments
     * younger than T (or the event path, {@see executorSpoke()}), no epic review on this head yet (and none enqueued), or one exists but the cold reviewer's findings coverage
     * is not recorded for this head ({@see coverageStale()}). Never for a head already accepted on the review side
     * ({@see TaskState::headAccepted()}): the merge gate merges it without a new review. Exception — a retry
     * after a findings-coverage failure (`cold_retry` = head): a review on the head exists but is not counted.
     *
     * @param array<string, mixed> $counters
     */
    private function readyForReview(TaskState $s, array $counters, int $now): bool
    {
        return $s->prState === TaskState::OPEN
            && $s->prNumber !== null
            && $s->coldReviewDone !== false
            && !$s->hasLabel(self::LABEL_IN_PROGRESS)
            && !in_array($s->checks, [TaskState::CHECKS_NONE, TaskState::CHECKS_PENDING], true)
            && $s->lastActivityAt !== null
            && ($now - $s->lastActivityAt >= $this->quietSec || $this->executorSpoke($s, $now))
            && (
                ($counters['cold_retry'] ?? '') === $s->head
                || (!$s->headAccepted((string) ($counters['coverage_head'] ?? '')) && (!$s->epicReviewedHead || $this->coverageStale($s, $counters)))
            )
            && ($counters['reviewed_head'] ?? null) !== $s->head;
    }
}
