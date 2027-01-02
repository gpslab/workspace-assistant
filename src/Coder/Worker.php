<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\ClaudeErrorText;
use GpsLab\WorkspaceAssistant\Coder\Publication\CleanupScheduler;
use GpsLab\WorkspaceAssistant\Codex\CodexErrorClass;
use GpsLab\WorkspaceAssistant\Config as BotConfig;
use GpsLab\WorkspaceAssistant\EngineRunnerFactory;
use GpsLab\WorkspaceAssistant\EngineRunnerParams;
use GpsLab\WorkspaceAssistant\GitHooks;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Log;
use GpsLab\WorkspaceAssistant\SystemPrompt;

/** Explicit one-job worker. It has no polling daemon and performs no forge writes. */
final class Worker
{
    /** How often the pinned-base wait re-checks the checkout between heartbeats. */
    private const int PINNED_BASE_POLL_USEC = 1_000_000;

    /** @var \Closure(string):AgentRunner */
    private readonly \Closure $runnerFactory;
    /** @var \Closure(string):AgentRunner */
    private readonly \Closure $diagnosisRunnerFactory;
    /** @var \Closure():int */
    private readonly \Closure $clock;
    private readonly Checkout $checkoutResolver;
    private readonly ProcessSupervisor $supervisor;
    private readonly CheckRunner $checks;
    private readonly ?ResourceAdmission $admission;
    private readonly FailureHandler $failures;
    private readonly FailureRetry $retry;
    /** @var \Closure():bool|null set by the signal handlers; a stop is never a job failure */
    private readonly ?\Closure $stopFlag;
    private int $workerId = 0;
    /** @var resource|null */
    private $jobLock;

    /**
     * @param \Closure(string):AgentRunner|null $runnerFactory
     * @param \Closure(string):AgentRunner|null $diagnosisRunnerFactory
     * @param \Closure():bool|null              $stopFlag               external stop flag set by the signal handlers
     */
    public function __construct(
        private readonly Config $config,
        private readonly Store $store,
        ?\Closure $runnerFactory = null,
        ?ProcessSupervisor $supervisor = null,
        ?CheckRunner $checks = null,
        ?ResourceAdmission $admission = null,
        ?\Closure $clock = null,
        ?int $workerId = null,
        ?\Closure $stopFlag = null,
        ?\Closure $diagnosisRunnerFactory = null,
        ?FailureRetry $retry = null,
    ) {
        if ($workerId !== null && $workerId < 1) {
            throw new \InvalidArgumentException('A worker id must be positive.');
        }
        // Worker is an explicitly invoked process, unlike the long-lived Bot that constructs runners.
        // Prepare the disk-backed TMPDIR first: ExecutionEnvironment::apply() derives the
        // credential-free config directory from sys_get_temp_dir(), which reads (and caches) TMPDIR.
        $this->prepareTmpDir();
        ExecutionEnvironment::apply();
        $this->clock = $clock ?? time(...);
        $this->runnerFactory = $runnerFactory ?? fn (string $worktree): AgentRunner => $this->runner($worktree);
        $this->diagnosisRunnerFactory = $diagnosisRunnerFactory ?? fn (string $worktree): AgentRunner => $this->runner($worktree, true);
        $this->checkoutResolver = new Checkout($config->checkoutsDirectory());
        $this->supervisor = $supervisor ?? new ProcessSupervisor();
        $this->checks = $checks ?? new CheckRunner($config->checkTimeout);
        $this->admission = $admission;
        $this->failures = new FailureHandler();
        $this->retry = $retry ?? new FailureRetry($config->maxRetries);
        $this->stopFlag = $stopFlag;
        $this->workerId = $workerId ?? 0;
    }

    /** Recover expired local runs, then lease and execute at most one queued job. */
    public function runNext(): ?LocalResult
    {
        if ($this->stopRequested()) {
            return null;
        }
        // Recovery always runs first: it frees resources (it never starts a job), so resource
        // admission must not block it. Orphaned processes are often what is exhausting the RAM and
        // CPU the admission check is protecting, so refusing before recovery could refuse forever.
        $this->recoverExpired();
        $this->recoverEpicTerminals();
        if ($this->stopRequested()) {
            return null;
        }
        if ($this->workerId === 0) {
            $this->workerId = $this->store->registerWorker(now: ($this->clock)());
        } else {
            // The persisted identity was registered by the entry point; make the row durable here
            // too so a Worker constructed by hand with an injected id still owns a worker slot.
            $this->store->registerWorker($this->workerId, now: ($this->clock)());
        }
        // Resource admission is a preflight: a refused job never starts and stays queued. The
        // one-worker setting is a concurrency limit only, not a substitute for these budgets.
        $refusal = $this->admission?->admit();
        if ($refusal !== null) {
            Log::line('warning: coder job admission refused: '.$refusal);
            // Record the refusal on the worker slot so the read-only status report distinguishes a
            // healthy idle worker from one refused by the resource budget.
            $this->store->recordWorkerRefusal($this->workerId, $refusal, ($this->clock)());

            return null;
        }
        $this->store->clearWorkerRefusal($this->workerId, ($this->clock)());
        $lease = $this->store->assignFixRun($this->workerId, $this->config->leaseSeconds, now: ($this->clock)())
            ?? $this->store->assign(
                $this->workerId,
                $this->config->leaseSeconds,
                now: ($this->clock)(),
                globalLimit: $this->config->maxConcurrentJobs,
                repositoryLimit: $this->config->maxConcurrentJobsPerRepository,
            );
        if ($lease === null) {
            return null;
        }
        $jobId = $lease['job_id'];
        $runId = 'job-'.$jobId.'-lease-'.$lease['lease_generation'];
        $lock = $this->lock($jobId);
        if ($lock === null) {
            // A recovery pass may hold the lock briefly. Never turn that healthy race into a terminal failure.
            $this->store->releaseLease($jobId, $this->workerId, $lease['lease_token'], now: ($this->clock)());

            return null;
        }

        $this->jobLock = $lock;
        try {
            $job = $this->store->job($jobId);
            if ($job === null) {
                throw new \RuntimeException('The leased coder job disappeared.');
            }

            return $this->execute($job, $lease, $runId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            $this->jobLock = null;
        }
    }

    /** blocked, pause and author cancellation all use the same durable terminal gate. */
    public function cancel(int $jobId, string $reason = 'author'): LocalResult
    {
        if (!in_array($reason, ['blocked', 'pause', 'author'], true)) {
            throw new \InvalidArgumentException('Unknown coder cancellation reason.');
        }
        $job = $this->store->job($jobId);
        if ($job === null) {
            throw new \InvalidArgumentException('Coder job does not exist.');
        }
        if (!$this->store->cancel($jobId, ($this->clock)(), $reason)) {
            throw new \RuntimeException('Only an active or queued coder job can be cancelled.');
        }
        $diagnostics = $job['diagnostics'];
        try {
            $this->reconcileProcesses($diagnostics);
        } catch (\Throwable $e) {
            // The terminal state is already durable; cleanup failure must not hide that outcome.
            $this->store->recordCancellationError($jobId, $e->getMessage(), ($this->clock)());
        }
        $this->scheduleCleanup($jobId, $this->worktreePath($jobId));

        return new LocalResult(
            LocalResult::CANCELLED, $jobId, (string) ($diagnostics['run_id'] ?? ''),
            Worktree::branch($jobId), (string) ($job['worktree'] ?? $this->config->worktreeDir.'/job-'.$jobId),
            self::nullableString($job['current_head']), self::nullableString($job['session_id']),
        );
    }

    /**
     * @param array<string, mixed>                                                                         $job
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     */
    private function execute(array $job, array $lease, string $runId): LocalResult
    {
        $jobId = $job['id'];
        $diagnostics = $job['diagnostics'];
        $isFixRun = (bool) ($job['fix_run_requested'] ?? false);
        $fixRunKind = $job['fix_run_evidence']['kind'] ?? null;
        $isMergeConflictRun = $isFixRun && $fixRunKind === FixRunPrompt::KIND_MERGE_CONFLICT;
        $path = $this->config->worktreeDir.'/job-'.$jobId;
        $branch = Worktree::branch($jobId);
        // The stored id crosses the worker/store boundary once: a Codex id is marked, and only the
        // native id (prefix stripped) ever reaches the CLI. A stored id of the other engine kind is
        // never resumed — the run starts fresh.
        $sessionId = EngineSession::native($this->config->engine, self::nullableString($job['session_id']));
        $head = self::nullableString($job['current_head']);
        $baseUnavailable = false;
        $nextHeartbeat = 0.0;
        $tick = function () use ($jobId, $lease, &$nextHeartbeat): void {
            $this->assertLease($jobId, $lease, $nextHeartbeat);
        };

        try {
            // Fail closed at the job level: a job without an issue number must reach ``store->fail()``
            // below, never an uncaught exception that would leave it leased in STARTING forever.
            $worktrees = $this->worktreesFor($job);
            $issueNumber = self::issueNumber($job);
            $this->reconcileProcesses($diagnostics);
            if ($isFixRun) {
                $diagnostics = $this->resetForFixRun($job, $diagnostics);
            }
            $baseHead = self::nullableString($diagnostics['base_head'] ?? null);
            // A recovered merge-conflict job resumes from the human's pushed head, not the stale local
            // branch: reset the branch to the stored head and scope the run to it, so the human's
            // foreign commits stay below the author/subject gate and the DiffGuard, and the follow-up
            // fix run can actually publish (the pushed head is then an ancestor of its new head).
            $targetHead = $this->recoveredHead($job);
            $initialPin = $baseHead !== null && isset($diagnostics['publication_base'])
                && $job['source'] === Store::SOURCE_STANDALONE && !$isFixRun
                && self::nullableString($job['current_head']) === null && $targetHead === null;
            if ($initialPin) {
                $this->awaitPinnedBase($job, $worktrees, $baseHead, $tick);
            } else {
                $baseHead = $this->fixRunResumeBaseHead($job, $baseHead, $tick);
            }
            $initialEpic = $job['source'] === Store::SOURCE_EPIC && $targetHead === null && $baseHead === null;
            if ($initialEpic) {
                $baseUnavailable = true;
                $baseHead = self::nullableString($diagnostics['initial_base_head'] ?? null);
                if ($isFixRun || $baseHead === null || !EpicBase::valid($baseHead)) {
                    throw new \RuntimeException('Missing valid epic base commit; refusing to prepare from HEAD.');
                }
                if (!EpicBase::available($this->checkout($job), $baseHead, min(180, $this->config->runTimeout), $tick)) {
                    $diagnostics['error'] = "Timed out waiting for pinned epic base commit {$baseHead} in {$job['repository']}.";
                    $diagnostics['failure'] = ['class' => Failure::ENVIRONMENTAL, 'reason' => 'checkout_refresh'];

                    return $this->parkFailure(
                        $job, $lease, $diagnostics,
                        new FailureAction(FailureAction::PARK, parkUntil: ($this->clock)() + 60, humanReason: $diagnostics['error']),
                        $runId, $branch, $path, $head, $sessionId,
                    );
                }
                if (($diagnostics['failure']['reason'] ?? null) === 'checkout_refresh') {
                    unset($diagnostics['failure'], $diagnostics['error']);
                }
            }
            $prepared = $worktrees->prepare($jobId, $issueNumber, $targetHead ?? $baseHead, $tick, $targetHead, $initialPin ? $baseHead : null);
            $path = $prepared['path'];
            $head = $worktrees->reconcile($path, $branch, $prepared['base_head'], $issueNumber, $jobId, $tick)['head'];
            if ($initialPin && $head !== $baseHead) {
                throw new PinnedBaseUnavailable("Prepared HEAD does not match pinned base {$baseHead}.", PinnedBaseUnavailable::MISMATCH);
            }
            if ($initialEpic && $head !== $baseHead) {
                throw new \RuntimeException('Initial epic worktree does not match the pinned commit.');
            }
            // Only a verified checkout may publish base_head: resumeJob retains diagnostics.
            $baseUnavailable = false;
            $diagnostics = array_merge($diagnostics, $prepared, [
                'run_id' => $runId, 'phase' => 'prepared', 'engine_pid' => null, 'pgid' => null,
                'timeouts' => [
                    'overall_run_seconds' => $this->config->runTimeout,
                    'bash_default_ms' => Config::BASH_DEFAULT_TIMEOUT_MS,
                    'bash_max_ms' => Config::BASH_MAX_TIMEOUT_MS,
                ],
            ]);
            $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Preparing isolated checkout');
            if (!$this->store->transition($jobId, Store::RUNNING, $this->workerId, $lease['lease_token'], ($this->clock)())) {
                throw new \RuntimeException('The coder lease was lost before execution.');
            }

            $contract = CheckContract::forRepository($path, $diagnostics, $tick);
            $runDirectory = $this->config->stateDir.'/coder-runs/'.$runId;
            if (($diagnostics['engine_complete'] ?? false) !== true) {
                $prompt = $diagnostics['prompt'] ?? null;
                if (!is_string($prompt) || trim($prompt) === '') {
                    throw new \RuntimeException('A leased fixture job must carry a non-empty diagnostics.prompt.');
                }
                // The worker owns the deterministic merge for a merge-conflict fix run: it brings the
                // branch up to the already-fetched `origin/<base>` before the engine runs, so the engine
                // receives an already-merged worktree and only resolves conflict markers. This also
                // aborts and re-runs a stale in-progress merge left by a crash between the merge and the
                // commit, so a retry cannot wedge on `fatal: You have not concluded your merge`.
                if ($isMergeConflictRun) {
                    $worktrees->mergeBaseNoCommit($path, self::mergeConflictEvidence($job)['base_ref'], $tick);
                }
                $implementationChecks = ImplementationChecks::start(
                    $contract['targeted'],
                    $contract['composer'],
                    $runDirectory,
                    $path,
                    $this->config->checkTimeout,
                    $runId,
                    fn () => $this->releaseInheritedJobLock(),
                );
                $diagnostics['process_groups']['targeted'] = $implementationChecks->identity($runId);
                $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Targeted check broker running');
                $prompt = $implementationChecks->prompt($prompt);
                $diagnostics['phase'] = 'engine';
                $diagnostics['run_id'] = $runId;
                try {
                    $status = $this->supervisor->run(
                        fn (): AgentRunner => ($this->runnerFactory)($path),
                        $prompt,
                        $sessionId,
                        $runId,
                        $runDirectory,
                        $this->config->runTimeout,
                        function (array $update) use (&$diagnostics, &$sessionId, $jobId, $lease, $path, $head): void {
                            $diagnostics = array_merge($diagnostics, $update);
                            $sessionId = self::nullableString($update['session_id'] ?? null) ?? $sessionId;
                            $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Coder engine running');
                        },
                        function () use ($jobId, $lease, &$nextHeartbeat): bool {
                            return $this->shouldStop($jobId, $lease, $nextHeartbeat);
                        },
                        fn () => $this->releaseInheritedJobLock(),
                    );
                } finally {
                    $implementationChecks->stop();
                    $diagnostics['process_groups']['targeted']['active'] = false;
                }
                $diagnostics = array_merge($diagnostics, $status);
                $sessionId = self::nullableString($status['session_id'] ?? null) ?? $sessionId;
                if ($status['phase'] === 'cancelled') {
                    return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
                }
                if ($status['phase'] !== 'done') {
                    return $this->handleEngineFailure(
                        $job, $lease, $diagnostics, $runId, $branch, $path, $head, $sessionId, $issueNumber, $tick,
                    );
                }
                if ($sessionId === null) {
                    throw new \RuntimeException('The coder engine returned no resumable session id.');
                }
                // A merge-conflict fix run leaves the merge to the worker end to end: the worker merged
                // the base before the engine, the engine resolved the markers and staged them, and now
                // the worker commits the merge with the deterministic subject (skipping the secret scan,
                // which would scan the whole base delta and false-positive a base-commit token-like
                // string), then runs the topology guard and advances the diff scope to the merged base
                // head so reconcile(), changedFiles() and DiffGuard diff only the coder's own commits
                // plus the merge commit — never the foreign base commits the merge brought in.
                if ($isMergeConflictRun) {
                    // The worker owns the commit; the engine only resolved and staged. Fail closed
                    // first: an unresolved conflict (an unmerged path or a staged leftover marker) must
                    // never be committed verbatim — the topology guard below checks parents, not content.
                    $mergeEvidence = self::mergeConflictEvidence($job);
                    try {
                        $worktrees->assertMergeResolved($path, $tick);
                        // The secret scan is skipped for the merge commit: its staged diff is the whole
                        // base delta, which was already scanned when the base's commits were published.
                        $mergeCommit = $worktrees->commit($path, '#'.$issueNumber.': resolve merge conflict with '.$mergeEvidence['base_ref'], $tick, skipSecretScan: true);
                        $head = $mergeCommit['head'];
                        $diagnostics['local_commit'] = $mergeCommit;
                        $merge = $worktrees->verifyMergeConflictResolution($path, $mergeEvidence['head'], $mergeEvidence['base'], $mergeEvidence['base_ref'], 'HEAD', $tick);
                    } catch (MergeConflictUnresolvable $e) {
                        // A conflict the engine cannot resolve without dropping a side (or a rebase/reset,
                        // or a leftover marker) falls back to `awaiting_action`; only there does a human
                        // decide. A transient git failure is a plain RuntimeException and propagates to the
                        // retry path, never here.
                        return $this->escalateUnresolvableMerge($lease, $diagnostics, $e->getMessage(), $runId, $branch, $path, $head, $sessionId, $jobId);
                    }
                    $prepared['base_head'] = $merge['base_head'];
                    $diagnostics['base_head'] = $merge['base_head'];
                    $diagnostics['merge_conflict'] = [
                        'merge_commit' => $merge['merge_commit'],
                        'base_head' => $merge['base_head'],
                        'pre_merge_head' => $mergeEvidence['head'],
                    ];
                    // Persist the advanced scope immediately, so a crash between here and the next
                    // reconcile cannot leave a resumed run reconciling over the foreign base commits.
                    $head = $worktrees->reconcile($path, $branch, $prepared['base_head'], $issueNumber, $jobId, $tick)['head'];
                    $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Merge-conflict base advanced');
                } elseif ($isFixRun) {
                    // A finding/CI fix run may merge the base to reference a tool or resolve a conflict;
                    // the merge is optional, so a run that never merged keeps the stored base head. The
                    // base ref is the configured base branch, the pre-merge head is the head the fix run
                    // started from (the coder's side must survive the merge), and the stored base head is
                    // the "did not go backwards" anchor. A foreign merge (whose second parent is not on
                    // the fetched base lineage) is rejected.
                    $preMergeHead = $job['fix_run_head'] ?? null;
                    if (!is_string($preMergeHead) || $preMergeHead === '') {
                        throw new \RuntimeException('A fix run requires its starting head to verify a base merge.');
                    }
                    try {
                        $merge = $worktrees->advancedMergeBase($branch, $preMergeHead, $prepared['base_head'], $this->config->baseBranch, $tick);
                    } catch (MergeConflictUnresolvable $e) {
                        // A smuggled second parent or a backwards base is a deterministic topology
                        // violation, never a retryable code failure; escalate to `awaiting_action` where a
                        // human decides, exactly like a merge-conflict fix run.
                        return $this->escalateUnresolvableMerge($lease, $diagnostics, $e->getMessage(), $runId, $branch, $path, $head, $sessionId, $jobId);
                    }
                    if ($merge !== null) {
                        $prepared['base_head'] = $merge['base_head'];
                        $diagnostics['base_head'] = $merge['base_head'];
                        // Persist the advanced scope immediately, so a crash between here and the next
                        // reconcile cannot leave a resumed run reconciling over the foreign base commits.
                        $head = $worktrees->reconcile($path, $branch, $prepared['base_head'], $issueNumber, $jobId, $tick)['head'];
                        $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Fix-run base advanced');
                    }
                }
                // A plain fast-forward (the engine brought the branch up to a newer base without merging)
                // leaves foreign base commits at the base of base_head..HEAD. Advance the scope past the
                // proven foreign prefix so reconcile never rejects them as an unexpected author, exactly
                // like the merge advance above.
                if ($this->fastForwardBaseHead($worktrees, $prepared, $tick)) {
                    $diagnostics['base_head'] = $prepared['base_head'];
                    // Persist the advanced scope immediately, so a crash between here and the next
                    // reconcile cannot leave a resumed run reconciling over the foreign base commits.
                    $head = $worktrees->reconcile($path, $branch, $prepared['base_head'], $issueNumber, $jobId, $tick)['head'];
                    $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Fast-forward base advanced');
                }
                // Untrusted engine work may switch branches or create commits with another identity.
                $head = $worktrees->reconcile($path, $branch, $prepared['base_head'], $issueNumber, $jobId, $tick)['head'];
                // Pin the gates again after untrusted engine work and before accepting its check report.
                $contract = CheckContract::forRepository($path, $diagnostics, $tick);
                $diagnostics['checks']['targeted'] = $implementationChecks->results($contract['targeted']);
                $diagnostics['phase'] = 'targeted_done';
                $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Targeted implementation checks recorded');
                $this->assertChecksPassed($diagnostics['checks']['targeted']);
                $diagnostics['engine_complete'] = true;
                $diagnostics['phase'] = 'engine_done';
                $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Coder engine finished');
            }

            // A commit is needed when the engine left its changes uncommitted (a fresh run, or a crash
            // between the engine and the commit that a resume must finish). The full final checks run
            // whenever they have not yet been recorded, so a merge-conflict run (which commits inside the
            // engine block) and a resume that committed before recording them both still run them; a
            // resume that already committed and recorded them skips both. The guards are idempotent.
            if (!isset($diagnostics['local_commit']) && !isset($diagnostics['checks']['targeted'])) {
                throw new \RuntimeException('The completed engine run has no targeted implementation check report.');
            }
            if (!isset($diagnostics['checks']['full'])) {
                $diagnostics['phase'] = 'full_checks';
                $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Running full final checks');
                $fullGroup = 0;
                $full = CheckContract::scopedFull($this->changedFiles($path, $prepared['base_head']), $path);
                $diagnostics['checks']['full'] = $this->checks->run(
                    $full,
                    $path,
                    $tick,
                    true,
                    function (int $pgid) use (&$diagnostics, &$fullGroup, $jobId, $lease, $runId, $head, $sessionId, $path): void {
                        $diagnostics['process_groups']['full-'.$fullGroup++] = ProcessSupervisor::identity($pgid, $runId) + [
                            'kind' => 'full', 'active' => true,
                        ];
                        $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Full check process group running');
                    },
                    $runId,
                );
                foreach (array_keys($diagnostics['process_groups'] ?? []) as $key) {
                    if (($diagnostics['process_groups'][$key]['kind'] ?? null) === 'full') {
                        $diagnostics['process_groups'][$key]['active'] = false;
                    }
                }
                $diagnostics['phase'] = 'full_done';
                $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Full final checks recorded');
                $this->assertFullChecksPassed($diagnostics['checks']['full']);
            }
            if (!isset($diagnostics['local_commit'])) {
                $tick();
                $diagnostics['phase'] = 'commit';
                $commit = $worktrees->commit($path, self::fallbackSubject($job, $diagnostics), $tick);
                $head = $commit['head'];
                $diagnostics['local_commit'] = $commit;
                $diagnostics['phase'] = 'committed';
                $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Local commit created');
            }
            // When `local_commit` is already present (a merge-conflict run commits inside the engine
            // block, or a resume honours an earlier attempt's commit), `$head` is already the committed
            // head — reconcile() read it from the worktree, or the merge block set it. Never fall back to
            // the stale `$job['current_head']` captured before this execution, which would clobber a
            // freshly created merge head.

            if ($sessionId === null) {
                throw new \RuntimeException('A publication request requires a session and a local head.');
            }
            $request = new PublicationRequest(
                $jobId, $runId, $branch, $path, $head, $sessionId,
                $this->workerId, $lease['lease_token'], $lease['lease_generation'],
            );
            $diagnostics['local_result'] = $request->toArray();
            $diagnostics['phase'] = 'publication_requested';
            $this->persist($jobId, $lease, $diagnostics, $head, $sessionId, $path, 'Local commit awaits controller publication');
            if (!$this->store->transition($jobId, Store::AWAITING_ACTION, $this->workerId, $lease['lease_token'], ($this->clock)(), $this->config->leaseSeconds)) {
                return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
            }

            return new LocalResult(
                LocalResult::PUBLICATION_REQUESTED, $jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics,
                $this->workerId, $lease['lease_token'], $lease['lease_generation'],
            );
        } catch (PinnedBaseUnavailable $e) {
            // Object delivery and checkout mismatches must not start even the diagnosis engine.
            $diagnostics['error'] = $e->getMessage();
            $diagnostics['failure'] = ['reason' => $e->getCode() === PinnedBaseUnavailable::MISMATCH ? 'pinned_base_mismatch' : 'pinned_base_timeout'];
            if ($this->store->fail($jobId, $this->workerId, $lease['lease_token'], $e->getMessage(), $diagnostics, ($this->clock)())) {
                if ($e->getCode() === PinnedBaseUnavailable::MISMATCH) {
                    $this->scheduleCleanup($jobId, $this->worktreePath($jobId));
                }

                return new LocalResult(LocalResult::FAILED, $jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
            }

            return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
        } catch (\Throwable $e) {
            $current = $this->store->job($jobId);
            if (($current['state'] ?? null) === Store::CANCELLED) {
                return $this->cancelledResult($jobId, $runId, $branch, $path, $head, $sessionId);
            }
            if ($this->stopRequested()) {
                // A stop (SIGTERM/SIGINT) leaves the job to the existing lease reconciliation: it is
                // never recorded as a failure or a cancellation.
                return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
            }
            $diagnostics['error'] = $e->getMessage();
            // Never diagnose or self-heal against a missing or mismatched dispatch base.
            if ($baseUnavailable) {
                if (!$this->store->fail($jobId, $this->workerId, $lease['lease_token'], $e->getMessage(), $diagnostics, ($this->clock)())) {
                    return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
                }

                return new LocalResult(LocalResult::FAILED, $jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
            }
            // A worker-side failure (a git/composer/check error before or after the engine) carries no
            // engine signal, so it is classified from the message text alone. An environmental failure
            // self-heals; a code/unknown failure is diagnosed and bounded-retried.
            $failure = Failure::classify($this->config->engine, null, null, $e->getMessage(), new ClaudeErrorText(new Locale()));
            // Same-class failure state carries forward (a prior `self_healed` survives a second
            // environmental failure), mirroring the engine-failure path's `$carry` handling.
            $previous = is_array($diagnostics['failure'] ?? null) ? $diagnostics['failure'] : [];
            $carry = ($previous['class'] ?? null) === $failure->class ? $previous : [];
            $action = $this->failures->action($failure, $this->config->engine, ($this->clock)(), $carry);
            $diagnostics['failure'] = array_merge(['class' => $failure->class], $action->state);
            if ($action->kind === FailureAction::SELF_HEAL) {
                return $this->selfHealFailure(
                    $job, $lease, $diagnostics, $runId, $branch, $path, $head, $sessionId, self::issueNumber($job), $tick,
                );
            }
            if ($action->kind === FailureAction::DIAGNOSE) {
                return $this->handleDiagnosableFailure(
                    $job, $lease, $diagnostics, $failure, $e->getMessage(), $runId, $branch, $path, $head, $sessionId, $tick,
                );
            }
            if ($this->store->fail($jobId, $this->workerId, $lease['lease_token'], $e->getMessage(), $diagnostics, ($this->clock)())) {
                $this->scheduleCleanup($jobId, $this->worktreePath($jobId));

                return new LocalResult(LocalResult::FAILED, $jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
            }

            return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
        }
    }

    /**
     * Classify a failed engine run and apply the rule layer before any further engine (LLM) work.
     *
     * `quota`/`long_limit`/`window`/`rate`/`environmental` are all handled by fixed rules (terminal,
     * park or self-heal); only `code`/`unknown` fall through to the ordinary failure path.
     *
     * @param array<string, mixed>                                                                         $job
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     * @param array<string, mixed>                                                                         $diagnostics
     * @param \Closure():void                                                                              $tick
     */
    private function handleEngineFailure(
        array $job,
        array $lease,
        array $diagnostics,
        string $runId,
        string $branch,
        string $path,
        ?string $head,
        ?string $sessionId,
        int $issueNumber,
        \Closure $tick,
    ): LocalResult {
        $jobId = $job['id'];
        // A Codex resume whose rollout is gone (session_not_found) must clear the stale persisted id
        // and rerun fresh — never diagnose it as a code failure. The clear is explicit: the store's
        // COALESCE would retain the stale id when null is passed through updateContext().
        if ($this->config->engine === BotConfig::ENGINE_CODEX
            && self::nullableString($diagnostics['error_class'] ?? null) === CodexErrorClass::SessionNotFound->value) {
            if ($this->store->resetSession($jobId, $this->workerId, $lease['lease_token'], ($this->clock)())) {
                return new LocalResult(LocalResult::RETRIED, $jobId, $runId, $branch, $path, $head, null, $diagnostics);
            }

            return $this->interruptedResult($jobId, $runId, $branch, $path, $head, null, $diagnostics);
        }
        // The engine's own error text, falling back to the status `error` (which is `errorText ?? text`):
        // the default Claude runner never sets `error_text`, so its limit message arrives only in
        // `error`. Without the fallback the default engine would classify every limit as `unknown`.
        $errorText = self::nullableString($diagnostics['error_text'] ?? null)
            ?? self::nullableString($diagnostics['error'] ?? null);
        $failure = Failure::classify(
            $this->config->engine,
            self::nullableString($diagnostics['limit_class'] ?? null),
            self::nullableString($diagnostics['error_class'] ?? null),
            $errorText,
            new ClaudeErrorText(new Locale()),
        );
        $previous = is_array($diagnostics['failure'] ?? null) ? $diagnostics['failure'] : [];
        // Only the failure state of the same class carries forward, so a rate counter never survives a
        // window failure (and vice versa): "consecutive" is genuinely consecutive.
        $carry = ($previous['class'] ?? null) === $failure->class ? $previous : [];
        $action = $this->failures->action($failure, $this->config->engine, ($this->clock)(), $carry);
        $diagnostics['failure'] = array_merge(['class' => $failure->class], $action->state);

        if ($action->kind === FailureAction::DIAGNOSE) {
            return $this->handleDiagnosableFailure($job, $lease, $diagnostics, $failure, $errorText ?? '', $runId, $branch, $path, $head, $sessionId, $tick);
        }

        return match ($action->kind) {
            FailureAction::TERMINAL => $this->terminalFailure($job, $lease, $diagnostics, $action, $runId, $branch, $path, $head, $sessionId),
            FailureAction::PARK => $this->parkFailure($job, $lease, $diagnostics, $action, $runId, $branch, $path, $head, $sessionId),
            FailureAction::SELF_HEAL => $this->selfHealFailure($job, $lease, $diagnostics, $runId, $branch, $path, $head, $sessionId, $issueNumber, $tick),
            default => throw new \RuntimeException((string) ($diagnostics['error'] ?? 'The coder engine failed.')),
        };
    }

    /**
     * Diagnose a `code`/`unknown` failure with one single-shot engine call, then apply the bounded
     * resume-retry rule: requeue (continuing the same session and worktree) unless the same signature
     * repeated (plateau) or the retry ceiling is exhausted — either stop is terminal with a Telegram
     * request. A limit hit during the diagnosis is re-classified and handled by the rule layer, never as
     * a `code` retry.
     *
     * @param array<string, mixed>                                                                         $job
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     * @param array<string, mixed>                                                                         $diagnostics
     * @param \Closure():void                                                                              $tick
     */
    private function handleDiagnosableFailure(
        array $job,
        array $lease,
        array $diagnostics,
        Failure $failure,
        string $errorText,
        string $runId,
        string $branch,
        string $path,
        ?string $head,
        ?string $sessionId,
        \Closure $tick,
    ): LocalResult {
        $jobId = $job['id'];
        $now = ($this->clock)();

        $diagnosis = $this->runDiagnosis($job, $lease, $errorText, $diagnostics, $runId);

        // A cancellation (or lease loss) during the diagnosis is never a failure to diagnose.
        if (($diagnosis['phase'] ?? null) === 'cancelled') {
            return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
        }

        // A failed diagnosis is re-classified from its own error. A limit (quota/window/rate) goes back
        // through the rule layer — fail-closed, never a code retry — while a non-limit diagnosis error
        // fails closed with no retry and no recursion into another diagnosis.
        if (($diagnosis['phase'] ?? null) === 'failed') {
            $diagnosisError = self::nullableString($diagnosis['error_text'] ?? null)
                ?? self::nullableString($diagnosis['error'] ?? null);
            $limit = Failure::classify(
                $this->config->engine,
                self::nullableString($diagnosis['limit_class'] ?? null),
                self::nullableString($diagnosis['error_class'] ?? null),
                $diagnosisError,
                new ClaudeErrorText(new Locale()),
            );
            if (!in_array($limit->class, [Failure::CODE, Failure::UNKNOWN], true)) {
                $carry = ($diagnostics['failure']['class'] ?? null) === $limit->class ? $diagnostics['failure'] : [];
                $action = $this->failures->action($limit, $this->config->engine, $now, $carry);
                $diagnostics['failure'] = array_merge(['class' => $limit->class, 'diagnosis_failed' => true], $action->state);

                return $this->applyRuleAction($job, $lease, $diagnostics, $action, $runId, $branch, $path, $head, $sessionId);
            }
            $diagnostics['failure']['diagnosis_failed'] = true;
            $this->store->recordNotification(
                $jobId, 'code', $this->codeNotificationText($job, $diagnosisError ?? $errorText, null, false), $now,
            );

            return $this->terminalFailure(
                $job, $lease, $diagnostics,
                new FailureAction(FailureAction::TERMINAL, reason: 'diagnosis_failed', humanReason: $diagnosisError ?? $errorText),
                $runId, $branch, $path, $head, $sessionId,
            );
        }

        $parsed = ($diagnosis['phase'] ?? null) === 'done' && is_string($diagnosis['answer'] ?? null)
            ? FailureDiagnosis::parse((string) $diagnosis['answer'])
            : null;
        if ($parsed === null) {
            $diagnostics['failure']['diagnosis_failed'] = true;
            $this->store->recordNotification($jobId, 'code', $this->codeNotificationText($job, $errorText, null, false), $now);

            return $this->terminalFailure(
                $job, $lease, $diagnostics,
                new FailureAction(FailureAction::TERMINAL, reason: 'diagnosis_failed', humanReason: $errorText),
                $runId, $branch, $path, $head, $sessionId,
            );
        }

        $diagnostics['failure']['diagnosis'] = [
            'reason' => $parsed->reason, 'verdict' => $parsed->verdict, 'fix' => $parsed->fixHint,
            'original_verdict' => $parsed->originalVerdict,
        ];

        // A not_retryable verdict stops immediately and says why; no retry is attempted.
        if ($parsed->verdict === Diagnosis::NOT_RETRYABLE) {
            $this->store->recordNotification($jobId, 'code', $this->codeNotificationText($job, $parsed->reason, null, false), $now);

            return $this->terminalFailure(
                $job, $lease, $diagnostics,
                new FailureAction(FailureAction::TERMINAL, reason: 'not_retryable', humanReason: $parsed->reason),
                $runId, $branch, $path, $head, $sessionId,
            );
        }

        // Retryable: compare normalized signatures (never the class) against the previous attempt.
        $signature = FailureSignature::compute($errorText, $failure->class);
        $previous = $this->store->lastAttempt($jobId);
        $retriesDone = $this->store->attemptCount($jobId);
        $attemptNumber = $retriesDone + 1;
        $decision = $this->retry->decide($previous['signature'] ?? null, $signature, $retriesDone);

        $diagnostics['failure']['diagnosis'] += ['signature' => $signature, 'attempt' => $attemptNumber];

        if ($decision->kind === FailureRetryDecision::RETRY) {
            // Clear the completion markers so the retry really re-runs the engine and every gate (it
            // never publishes code that failed a blocking check), and carry the diagnosis reason + fix
            // hint into the resumed prompt so the retry is guided.
            $diagnostics = $this->resetForDiagnosisRetry($diagnostics, $parsed->reason, $parsed->fixHint);
            if ($this->store->retryFailure(
                $jobId, $this->workerId, $lease['lease_token'], $attemptNumber, $signature, $failure->class, $parsed->reason, $diagnostics, $now, EngineSession::persisted($this->config->engine, $sessionId),
            )) {
                return new LocalResult(LocalResult::RETRIED, $jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
            }

            return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
        }

        // Plateau or ceiling: terminal, with the attempt recorded as durable provenance.
        $this->store->recordAttempt($jobId, $attemptNumber, $signature, $failure->class, $parsed->reason, $now);
        $previousReason = $decision->kind === FailureRetryDecision::PLATEAU ? ($previous['reason'] ?? null) : null;
        $this->store->recordNotification(
            $jobId, 'code', $this->codeNotificationText($job, $parsed->reason, $previousReason, true), $now,
        );

        return $this->terminalFailure(
            $job, $lease, $diagnostics,
            new FailureAction(FailureAction::TERMINAL, reason: $decision->kind, humanReason: $parsed->reason),
            $runId, $branch, $path, $head, $sessionId,
        );
    }

    /**
     * Run the single-shot diagnosis engine call. It uses a fresh, one-shot session (never the job
     * session and never a transcript replay) and returns the supervisor status array.
     *
     * The prompt carries untrusted failure text, so the diagnosis runs in an empty scratch directory
     * (never the job worktree): a prompt-injected tool call cannot change the files or commits the
     * retry would then resume over, and `reconcile()` never has to undo it.
     *
     * @param array<string, mixed>                                                                         $job
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     * @param array<string, mixed>                                                                         $diagnostics
     *
     * @return array<string, mixed>
     */
    private function runDiagnosis(array $job, array $lease, string $errorText, array $diagnostics, string $runId): array
    {
        $jobId = $job['id'];
        $directory = $this->config->stateDir.'/coder-runs/'.$runId.'-diagnosis';
        $scratch = $directory.'/scratch';
        if (!is_dir($scratch) && !mkdir($scratch, 0700, true) && !is_dir($scratch)) {
            throw new \RuntimeException('Unable to create the diagnosis scratch directory.');
        }
        $prompt = FailureDiagnosis::prompt($errorText, $diagnostics);
        $nextHeartbeat = 0.0;

        return $this->supervisor->run(
            fn (): AgentRunner => ($this->diagnosisRunnerFactory)($scratch),
            $prompt,
            null,
            $runId.'-diagnosis',
            $directory,
            Config::DIAGNOSIS_TIMEOUT,
            static function (array $update): void {
            },
            function () use ($jobId, $lease, &$nextHeartbeat): bool {
                return $this->shouldStop($jobId, $lease, $nextHeartbeat);
            },
            fn () => $this->releaseInheritedJobLock(),
        );
    }

    /**
     * Clear the completion markers of the failed attempt so a diagnosis-guided retry really re-runs the
     * engine, the targeted and full checks and the local commit — it never publishes code that failed a
     * blocking gate. The original prompt is captured once (so repeated retries append only the latest
     * diagnosis), and the resumed prompt carries the failure reason and fix hint.
     *
     * @param array<string, mixed> $diagnostics
     *
     * @return array<string, mixed>
     */
    private function resetForDiagnosisRetry(array $diagnostics, string $reason, string $fixHint): array
    {
        // Capture the original prompt once, so repeated retries append only the latest diagnosis
        // instead of stacking the whole failure history into the prompt.
        $basePrompt = array_key_exists('retry_base_prompt', $diagnostics) && is_string($diagnostics['retry_base_prompt'])
            ? $diagnostics['retry_base_prompt']
            : (is_string($diagnostics['prompt'] ?? null) ? (string) $diagnostics['prompt'] : '');
        $diagnostics['retry_base_prompt'] = $basePrompt;
        $diagnostics['prompt'] = FailureDiagnosis::retryPrompt($basePrompt, $reason, $fixHint);

        unset(
            $diagnostics['engine_complete'],
            $diagnostics['local_commit'],
            $diagnostics['local_result'],
            $diagnostics['process_groups'],
            $diagnostics['checks'],
            $diagnostics['phase'],
        );

        return $diagnostics;
    }

    /**
     * Apply a rule-layer action to a failure (used when the diagnosis call itself hit a limit). The
     * limit classes are terminal or park only; a self-heal cannot arise from a diagnosis, so anything
     * else fails closed.
     *
     * @param array<string, mixed>                                                                         $job
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     * @param array<string, mixed>                                                                         $diagnostics
     */
    private function applyRuleAction(array $job, array $lease, array $diagnostics, FailureAction $action, string $runId, string $branch, string $path, ?string $head, ?string $sessionId): LocalResult
    {
        if ($action->kind === FailureAction::TERMINAL) {
            return $this->terminalFailure($job, $lease, $diagnostics, $action, $runId, $branch, $path, $head, $sessionId);
        }
        if ($action->kind === FailureAction::PARK) {
            return $this->parkFailure($job, $lease, $diagnostics, $action, $runId, $branch, $path, $head, $sessionId);
        }

        return $this->terminalFailure(
            $job, $lease, $diagnostics,
            new FailureAction(
                FailureAction::TERMINAL,
                reason: 'diagnosis_failed',
                humanReason: self::nullableString($diagnostics['error_text'] ?? null) ?? self::nullableString($diagnostics['error'] ?? null),
            ),
            $runId, $branch, $path, $head, $sessionId,
        );
    }

    /**
     * A rule terminal stop: record the durable failure reason and, when the action carries a
     * notification, the Telegram request. No retry, no further engine work.
     *
     * @param array<string, mixed>                                                                         $job
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     * @param array<string, mixed>                                                                         $diagnostics
     */
    private function terminalFailure(array $job, array $lease, array $diagnostics, FailureAction $action, string $runId, string $branch, string $path, ?string $head, ?string $sessionId): LocalResult
    {
        $jobId = $job['id'];
        // The machine token is written centrally here, so every classified terminal stop (including a
        // `diagnosis_failed` that reaches this method) keeps its stable identifier in
        // `diagnostics.failure.reason`. `last_error` is the human-readable sentence; fall back to the
        // token when no sentence is set (or it is empty), so `last_error` is never empty.
        $diagnostics['failure']['reason'] = $action->reason;
        $error = ($action->humanReason !== null && $action->humanReason !== '')
            ? $action->humanReason
            : (string) $action->reason;
        if ($action->notifyKind !== null) {
            $this->store->recordNotification($jobId, $action->notifyKind, $this->notificationText($job, $action->notifyKind), ($this->clock)());
        }
        if ($this->store->fail($jobId, $this->workerId, $lease['lease_token'], $error, $diagnostics, ($this->clock)())) {
            $this->scheduleCleanup($jobId, $this->worktreePath($jobId));

            return new LocalResult(LocalResult::FAILED, $jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
        }

        return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
    }

    /**
     * Park a limit failure back on the queue until the cooldown/reset moment, without counting it
     * against the retry ceiling. The failure state is persisted before parking so the next lease
     * reads the updated counters.
     *
     * @param array<string, mixed>                                                                         $job
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     * @param array<string, mixed>                                                                         $diagnostics
     */
    private function parkFailure(array $job, array $lease, array $diagnostics, FailureAction $action, string $runId, string $branch, string $path, ?string $head, ?string $sessionId): LocalResult
    {
        $jobId = $job['id'];
        $now = ($this->clock)();
        $parkUntil = $action->parkUntil ?? $now + FailureHandler::WINDOW_FALLBACK_SEC;
        if (!$this->store->updateContext(
            $jobId, $this->workerId, $lease['lease_token'], diagnostics: $diagnostics,
            progress: ($action->humanReason ?? 'Provider limit').'; parked until '.date('H:i d.m', $parkUntil), now: $now,
        )) {
            return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
        }
        if ($action->notifyKind !== null) {
            $this->store->recordNotification($jobId, $action->notifyKind, $this->notificationText($job, $action->notifyKind), $now);
        }
        if (!$this->store->park($jobId, $this->workerId, $lease['lease_token'], $parkUntil, $now)) {
            return $this->interruptedResult($jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
        }

        return new LocalResult(LocalResult::PARKED, $jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
    }

    /**
     * Self-heal an environmental failure by restoring the worker-owned worktree and its dependencies.
     * The shared `.git` is never chowned or chmodded (out of scope). A failed self-heal is fail-closed:
     * terminal plus a Telegram notification. A successful self-heal parks the job for an immediate
     * re-run, which is a restore, not a retry.
     *
     * @param array<string, mixed>                                                                         $job
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     * @param array<string, mixed>                                                                         $diagnostics
     * @param \Closure():void                                                                              $tick
     */
    private function selfHealFailure(array $job, array $lease, array $diagnostics, string $runId, string $branch, string $path, ?string $head, ?string $sessionId, int $issueNumber, \Closure $tick): LocalResult
    {
        $jobId = $job['id'];
        // A single self-heal per job: a second environmental failure after a restore is terminal.
        if (($diagnostics['failure']['self_healed'] ?? false) === true) {
            $diagnostics['failure']['reason'] = 'environmental';

            return $this->terminalFailure(
                $job, $lease, $diagnostics,
                new FailureAction(FailureAction::TERMINAL, reason: 'environmental', humanReason: 'Could not self-heal the environment after a restore.', notifyKind: Failure::ENVIRONMENTAL),
                $runId, $branch, $path, $head, $sessionId,
            );
        }
        try {
            $baseHead = self::nullableString($diagnostics['base_head'] ?? null);
            if ($job['source'] === Store::SOURCE_EPIC && $baseHead === null) {
                throw new \RuntimeException('Cannot restore an epic worktree without a saved base.');
            }
            $this->worktreesFor($job)->prepare(
                $jobId, $issueNumber, $baseHead, $tick,
            );
            $diagnostics['failure']['self_healed'] = true;
        } catch (\Throwable $e) {
            $diagnostics['failure']['self_heal_error'] = $e->getMessage();
            $diagnostics['failure']['reason'] = 'self_heal_failed';

            return $this->terminalFailure(
                $job, $lease, $diagnostics,
                new FailureAction(FailureAction::TERMINAL, reason: 'self_heal_failed', humanReason: 'Could not self-heal the environment: '.$e->getMessage(), notifyKind: Failure::ENVIRONMENTAL),
                $runId, $branch, $path, $head, $sessionId,
            );
        }

        return $this->parkFailure(
            $job, $lease, $diagnostics,
            new FailureAction(FailureAction::PARK, parkUntil: ($this->clock)()),
            $runId, $branch, $path, $head, $sessionId,
        );
    }

    /**
     * The fixed notification body for a failure kind. The worker never sends Telegram itself: it only
     * records the request; the controller sends it through the credential-bearing Telegram client.
     *
     * @param array<string, mixed> $job
     */
    private function notificationText(array $job, string $kind): string
    {
        $task = $this->taskLabel($job);

        return match ($kind) {
            Failure::QUOTA => "The coder task {$task} hit a provider quota/budget limit. Top up the balance to resume.",
            Failure::LONG_LIMIT => "The coder task {$task} hit a long-term provider limit (weekly/monthly). The limit is exhausted — there is no point waiting for the reset.",
            Failure::WINDOW => "The coder task {$task} hit a rolling usage window that did not reset in time and was stopped.",
            Failure::RATE => "The coder task {$task} is repeatedly rate-limited (429). It will keep retrying with a cooldown.",
            Failure::ENVIRONMENTAL => "The coder task {$task} could not self-heal its environment and was stopped.",
            Failure::FORGE => "The coder task {$task} could not authenticate to the forge and was stopped after repeated retries.",
            default => throw new \InvalidArgumentException("Unknown coder notification kind '{$kind}'."),
        };
    }

    /**
     * The Telegram body of a diagnosed `code`/`unknown` stop. The plateau carries the two-part shape:
     * the first sentence names the first failure, and the second (present only when a retry was actually
     * attempted and also failed) names the retry that failed the same way. The ceiling and the
     * not_retryable stop carry a single sentence.
     *
     * @param array<string, mixed> $job
     */
    private function codeNotificationText(array $job, string $reason, ?string $previousReason, bool $retryAttempted): string
    {
        $task = $this->taskLabel($job);
        if ($retryAttempted && $previousReason !== null) {
            return "The coder task {$task} failed: {$previousReason}. A retry with context failed for the same reason: {$reason}.";
        }
        if ($retryAttempted) {
            return "The coder task {$task} kept failing with different errors and reached the retry ceiling. Last failure: {$reason}.";
        }

        return "The coder task {$task} stopped: {$reason}.";
    }

    /** @param array<string, mixed> $job */
    private function taskLabel(array $job): string
    {
        $repository = (string) $job['repository'];
        $issue = $job['issue_number'];

        return is_int($issue) && $issue > 0 ? $repository.'#'.$issue : $repository;
    }

    private function recoverExpired(): void
    {
        foreach ($this->store->reconcileExpiredLeases(($this->clock)()) as $jobId) {
            $lock = $this->lock($jobId);
            if ($lock === null) {
                continue;
            }
            $requeue = false;
            try {
                $job = $this->store->job($jobId);
                $diagnostics = $job['diagnostics'] ?? [];
                $this->reconcileProcesses($diagnostics);
                if ($job !== null && isset($diagnostics['base_head'], $diagnostics['branch']) && is_string($diagnostics['base_head']) && is_string($diagnostics['branch'])) {
                    $baseHead = $this->fixRunResumeBaseHead($job, $diagnostics['base_head']);
                    $worktrees = $this->worktreesFor($job);
                    $prepared = $worktrees->prepare($jobId, self::issueNumber($job), $baseHead);
                    $worktrees->reconcile($prepared['path'], $diagnostics['branch'], $prepared['base_head'], self::issueNumber($job), $jobId);
                }
                $requeue = true;
            } catch (\Throwable $e) {
                if ($this->store->failReconciliation($jobId, $e->getMessage(), ($this->clock)())) {
                    $this->scheduleCleanup($jobId, $this->worktreePath($jobId));
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            if ($requeue) {
                // Publish the queued state only after releasing the local lock.
                $this->store->requeue($jobId, ($this->clock)());
            }
        }
    }

    /**
     * Recover pending live epic terminal handoffs a previous worker left behind: `terminateEpic()`
     * reserved the worker slot but the worker died before `completeEpicTerminal()` ran. Reconcile the
     * orphaned process first (under the job lock), then free the slot and schedule cleanup for both
     * outcomes.
     */
    private function recoverEpicTerminals(): void
    {
        foreach ($this->store->pendingEpicTerminals() as $jobId) {
            $lock = $this->lock($jobId);
            if ($lock === null) {
                continue;
            }
            try {
                $job = $this->store->job($jobId);
                if ($job !== null) {
                    $this->reconcileProcesses($job['diagnostics'] ?? []);
                    $this->store->completeEpicTerminal($jobId, ($this->clock)());
                }
            } catch (\Throwable $e) {
                Log::line('warning: coder epic terminal recovery failed for job '.$jobId.': '.$e->getMessage());
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Compute the base head for a fix-run resume. If the branch already contains a merge commit (a previous
     * run was interrupted after the engine committed it, and its worktree may already be cleaned up), verify
     * it against the branch ref in the shared `.git` and return the advanced base head; otherwise return the
     * stored base head, so the first reconcile never runs over the foreign base commits the merge brought
     * in. A merge-conflict fix run carries the conflicted head, recorded base and base ref in its stored
     * evidence; any other fix run computes the pre-merge head as the merge's first parent and verifies
     * against the configured base branch and the stored base head.
     *
     * @param array<string, mixed> $job
     * @param \Closure():void|null $onTick
     */
    private function fixRunResumeBaseHead(array $job, ?string $storedBaseHead, ?\Closure $onTick = null): ?string
    {
        $branch = Worktree::branch((int) $job['id']);
        $worktrees = $this->worktreesFor($job);
        $evidence = $job['fix_run_evidence'] ?? [];
        if (($evidence['kind'] ?? null) === FixRunPrompt::KIND_MERGE_CONFLICT) {
            $base = $evidence['base'] ?? null;
            $preMergeHead = $evidence['head'] ?? null;
            $baseRef = $evidence['base_ref'] ?? null;
            if (is_string($base) && $base !== '' && is_string($preMergeHead) && $preMergeHead !== ''
                && is_string($baseRef) && $baseRef !== '') {
                $advanced = $worktrees->advancedMergeConflictBase($branch, $preMergeHead, $base, $baseRef, $onTick);

                return $advanced['base_head'] ?? $storedBaseHead;
            }

            return $storedBaseHead;
        }
        // A finding/CI fix run may merge the base: detect a merge the engine already committed and advance
        // past it, using the configured base branch, the fix-run head as the pre-merge head (the coder's
        // side must survive the merge) and the stored base head as the "did not go backwards" anchor. The
        // merge is optional, so a fresh run with no merge keeps the stored base head.
        if ($storedBaseHead === null || $storedBaseHead === '') {
            return $storedBaseHead;
        }
        if ($job['fix_run_requested'] ?? false) {
            $preMergeHead = $job['fix_run_head'] ?? null;
            if (is_string($preMergeHead) && $preMergeHead !== '') {
                $advanced = $worktrees->advancedMergeBase($branch, $preMergeHead, $storedBaseHead, $this->config->baseBranch, $onTick);
                $storedBaseHead = $advanced['base_head'] ?? $storedBaseHead;
            }
        }

        // A plain fast-forward (the engine brought the branch up to a newer base without merging) leaves a
        // continuous foreign prefix at the base of base_head..HEAD. Advance past it before prepare()
        // reconciles, so a resumed run never re-validates the foreign base commits as an unexpected author.
        // The advance is gated on provenance and never skips a coder commit, so it is safe on every run kind.
        return $worktrees->advancedFastForwardBase($branch, $storedBaseHead, $this->config->baseBranch, $onTick) ?? $storedBaseHead;
    }

    /**
     * Advance a prepared base head past a continuous foreign fast-forward prefix (a plain fast-forward
     * onto a newer base), so the following {@see Worktree::reconcile()} never re-validates the foreign
     * base commits as an unexpected author. The advance is gated on provenance and refuses an
     * engine-forged commit, so it is safe to apply on every run kind. Returns whether the base advanced.
     *
     * @param array{path:string, branch:string, base_head:string, created:bool} $prepared
     * @param \Closure():void|null                                              $tick
     */
    private function fastForwardBaseHead(Worktree $worktrees, array &$prepared, ?\Closure $tick = null): bool
    {
        $advanced = $worktrees->advancedFastForwardBase($prepared['branch'], $prepared['base_head'], $this->config->baseBranch, $tick);
        if ($advanced === null) {
            return false;
        }
        $prepared['base_head'] = $advanced;

        return true;
    }

    /**
     * The head a recovered fix run must adopt. A merge-conflict job that a human unblocked by pushing a
     * new head keeps its worktree branch on the stale (or engine-rejected) local head, so the stored
     * `current_head` has advanced past the branch. Detected by SHA inequality between the stored head and
     * the shared repository's branch head; the controller fetched the stored head into the object store,
     * so the caller can reset the branch to it and scope the run to it.
     *
     * @param array<string, mixed> $job
     */
    private function recoveredHead(array $job): ?string
    {
        if (!($job['fix_run_requested'] ?? false)) {
            return null;
        }
        $current = self::nullableString($job['current_head']);
        if ($current === null || $current === '') {
            return null;
        }
        $worktrees = $this->worktreesFor($job);
        $branchHead = $worktrees->branchHead(Worktree::branch((int) $job['id']));
        if ($branchHead === null || hash_equals(strtolower($current), $branchHead)) {
            return null;
        }
        // A branch that is ahead of the stored head (an engine merge or fix commit interrupted before it
        // was persisted) is resumed by the base-advance path, never reset backwards. Only a stale branch
        // that is behind — or diverged from — the stored head is a recovered conflict the worker adopts.
        if ($worktrees->isAncestor(strtolower($current), $branchHead)) {
            return null;
        }

        return strtolower($current);
    }

    /**
     * Wait for the pinned base commit to appear in the checkout's object store before the first
     * prepare. The wait is bounded, keeps the lease alive (heartbeat) and aborts on cancellation; on
     * timeout it fails with an explicit diagnostic instead of starting the engine from a stale HEAD.
     *
     * @param array<string, mixed> $job
     */
    private function awaitPinnedBase(array $job, Worktree $worktrees, string $commit, \Closure $tick): void
    {
        $deadline = ($this->clock)() + $this->config->pinnedBaseTimeoutSeconds;
        while (true) {
            if ($worktrees->hasCommit($commit, $tick)) {
                return;
            }
            $tick();
            if (($this->clock)() >= $deadline) {
                throw new PinnedBaseUnavailable("The coder task {$this->taskLabel($job)} could not start: the pinned base commit {$commit} is not available in the local checkout after {$this->config->pinnedBaseTimeoutSeconds}s; ".'the checkout refresh has not imported it.');
            }
            // Very short leases need intermediate heartbeats even between one-second Git probes.
            $slice = $this->config->leaseSeconds <= 3 ? 100_000 : self::PINNED_BASE_POLL_USEC;
            for ($remaining = self::PINNED_BASE_POLL_USEC; $remaining > $slice; $remaining -= $slice) {
                usleep($slice);
                $tick();
            }
            usleep($remaining);
        }
    }

    /**
     * Escalate a fix run whose engine produced a structurally invalid merge (a rebase/squash/reset, a
     * dropped side or a smuggled second parent) to `awaiting_action`, where a human decides. A
     * deterministic topology violation is never retried: a retry would fail the same way before the
     * engine even runs.
     *
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     * @param array<string, mixed>                                                                         $diagnostics
     */
    private function escalateUnresolvableMerge(array $lease, array $diagnostics, string $message, string $runId, string $branch, string $path, ?string $head, ?string $sessionId, int $jobId): LocalResult
    {
        $ci = is_array($diagnostics['ci'] ?? null) ? $diagnostics['ci'] : [];
        $ci['classification'] = 'merge_conflict_unresolvable';
        $diagnostics['ci'] = $ci;
        $diagnostics['merge_conflict_error'] = $message;
        if ($this->store->escalateFixRunToAwaitingAction(
            $jobId, $this->workerId, $lease['lease_token'], $lease['lease_generation'], $diagnostics, 'Coder CI: merge_conflict_unresolvable', ($this->clock)(),
        )) {
            return new LocalResult(LocalResult::ESCALATED, $jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
        }

        throw new MergeConflictUnresolvable($message);
    }

    /** @param array<string, mixed> $diagnostics */
    private function reconcileProcesses(array $diagnostics): void
    {
        foreach ($diagnostics['process_groups'] ?? [] as $identity) {
            if (!is_array($identity)) {
                continue;
            }
            ProcessSupervisor::reconcile(
                self::nullableInt($identity['pgid'] ?? null),
                self::nullableString($identity['run_id'] ?? null),
                $identity,
            );
        }
        ProcessSupervisor::reconcile(
            self::nullableInt($diagnostics['pgid'] ?? null),
            self::nullableString($diagnostics['run_id'] ?? null),
            $diagnostics,
        );
    }

    /**
     * Clear the completion markers of the previous run so the fix run really re-runs the engine, the
     * targeted and full checks, and produces a fresh local commit and publication request. The prompt is
     * rebuilt from the stored evidence ids, never from the previous run's prompt or an arbitrary comment.
     *
     * The reset happens once per request, not on every activation: it records the request's lease
     * generation (`fix_run_base_generation`) and is skipped when that marker is already present, so a
     * resumed fix run honours `engine_complete`, `checks` and `local_commit` of its own interrupted
     * attempt instead of re-running the engine.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $diagnostics
     *
     * @return array<string, mixed>
     */
    private function resetForFixRun(array $job, array $diagnostics): array
    {
        $generation = (int) ($job['fix_run_base_generation'] ?? 0);
        if (($diagnostics['fix_run_reset'] ?? null) === $generation) {
            // This request was already reset once: resume its own interrupted attempt as-is.
            return $diagnostics;
        }
        // Preserve the first run's engine summary for the immutable PR body before the fix run's own
        // scanty answer overwrites `answer` via the engine status merge. An empty first-run answer is
        // preserved too, so a fix run never replaces a boilerplate body with its own scanty summary.
        if (!array_key_exists('first_run_answer', $diagnostics) && is_string($diagnostics['answer'] ?? null)) {
            $diagnostics['first_run_answer'] = $diagnostics['answer'];
        }
        unset(
            $diagnostics['engine_complete'],
            $diagnostics['local_commit'],
            $diagnostics['local_result'],
            $diagnostics['process_groups'],
            $diagnostics['checks'],
        );
        $diagnostics['prompt'] = FixRunPrompt::build($this->store, $job, $diagnostics);
        $diagnostics['fix_run_reset'] = $generation;

        return $diagnostics;
    }

    private function stopRequested(): bool
    {
        return $this->stopFlag !== null && ($this->stopFlag)();
    }

    /** @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease */
    private function shouldStop(int $jobId, array $lease, float &$nextHeartbeat): bool
    {
        if ($this->stopRequested()) {
            return true;
        }
        $current = $this->store->job($jobId);
        if ($current === null || $current['state'] === Store::CANCELLED) {
            return true;
        }
        if (microtime(true) >= $nextHeartbeat) {
            $nextHeartbeat = microtime(true) + max(0.1, $this->config->leaseSeconds / 3);
            if (!$this->store->heartbeat($jobId, $this->workerId, $lease['lease_token'], $this->config->leaseSeconds, ($this->clock)())) {
                return true;
            }
        }

        return !in_array($current['state'], [Store::STARTING, Store::RUNNING], true);
    }

    /** @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease */
    private function assertLease(int $jobId, array $lease, float &$nextHeartbeat): void
    {
        if ($this->shouldStop($jobId, $lease, $nextHeartbeat)) {
            throw new \RuntimeException('The coder lease was lost or cancellation was requested.');
        }
    }

    /**
     * @param array<string, mixed>                                                                         $diagnostics
     * @param array{job_id:int,worker_id:int,lease_token:string,lease_generation:int,lease_expires_at:int} $lease
     */
    private function persist(int $jobId, array $lease, array $diagnostics, ?string $head, ?string $sessionId, string $path, string $progress): void
    {
        if (!$this->store->updateContext(
            $jobId, $this->workerId, $lease['lease_token'], $head, EngineSession::persisted($this->config->engine, $sessionId), $path, $diagnostics, $progress,
            now: ($this->clock)(),
            branch: is_string($diagnostics['branch'] ?? null) ? $diagnostics['branch'] : null,
        )) {
            throw new \RuntimeException('The coder lease was lost while persisting execution state.');
        }
    }

    /** @param list<array{argv:list<string>,exit:int,seconds:float,timed_out:bool}> $records */
    private function assertChecksPassed(array $records): void
    {
        foreach ($records as $record) {
            if ($record['exit'] !== 0) {
                throw new \RuntimeException('Local check failed: '.implode(' ', $record['argv']).' (exit '.$record['exit'].').');
            }
        }
    }

    /**
     * Gate the full check set. ``composer cs:check`` and ``composer stan`` stay blocking — a non-zero
     * exit fails the job exactly as before — while the diff-scoped ``composer test`` is advisory: it
     * still runs and is recorded in ``diagnostics.checks.full``, but a non-zero exit only logs a
     * warning. The full CI run in the published PR is the authoritative test gate.
     *
     * @param list<array{argv:list<string>,exit:int,seconds:float,timed_out:bool}> $records
     */
    private function assertFullChecksPassed(array $records): void
    {
        $blocking = [];
        foreach ($records as $record) {
            if (CheckContract::isFullTestRecord($record)) {
                if ($record['exit'] !== 0) {
                    Log::line('warning: full-check diff-scoped composer test failed (advisory): '.implode(' ', $record['argv']).' (exit '.$record['exit'].').');
                }
            } else {
                $blocking[] = $record;
            }
        }
        $this->assertChecksPassed($blocking);
    }

    /**
     * The files the engine changed relative to the base head, used to scope the final checks.
     *
     * @return list<string>
     */
    private function changedFiles(string $worktree, string $baseHead): array
    {
        $environment = ExecutionEnvironment::sanitize();
        $diff = Process::run(
            ['git', 'diff', '--name-only', '--no-renames', '-z', $baseHead],
            $worktree,
            30,
            $environment,
        );
        if ($diff['exit'] !== 0) {
            throw new \RuntimeException('The coder diff could not be read: '.trim($diff['stderr']));
        }
        $others = Process::run(
            ['git', 'ls-files', '--others', '--exclude-standard', '-z'],
            $worktree,
            30,
            $environment,
        );
        if ($others['exit'] !== 0) {
            throw new \RuntimeException('The coder untracked files could not be read: '.trim($others['stderr']));
        }
        $files = array_filter(
            [...explode("\0", $diff['stdout']), ...explode("\0", $others['stdout'])],
            static fn (string $file): bool => $file !== '',
        );

        return array_values(array_unique($files));
    }

    /** @param array<string, mixed> $diagnostics */
    private function interruptedResult(int $jobId, string $runId, string $branch, string $path, ?string $head, ?string $sessionId, array $diagnostics = []): LocalResult
    {
        // Complete a requested live epic terminal transition now that the engine has stopped: free
        // the reserved slot and schedule cleanup. It is a no-op for a non-epic interruption.
        $this->store->completeEpicTerminal($jobId, ($this->clock)());
        if (($this->store->job($jobId)['state'] ?? null) === Store::CANCELLED) {
            return $this->cancelledResult($jobId, $runId, $branch, $path, $head, $sessionId);
        }
        $diagnostics['error'] ??= 'The coder lease is no longer owned by this worker.';

        return new LocalResult(LocalResult::LEASE_LOST, $jobId, $runId, $branch, $path, $head, $sessionId, $diagnostics);
    }

    private function cancelledResult(int $jobId, string $runId, string $branch, string $path, ?string $head, ?string $sessionId): LocalResult
    {
        // Complete a requested live epic terminal transition now that the engine has stopped.
        $this->store->completeEpicTerminal($jobId, ($this->clock)());

        return new LocalResult(LocalResult::CANCELLED, $jobId, $runId, $branch, $path, $head, $sessionId);
    }

    /** @return resource|null */
    private function lock(int $jobId)
    {
        $dir = $this->config->stateDir.'/coder-locks';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create the coder lock directory.');
        }
        $lock = fopen($dir.'/job-'.$jobId.'.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open the coder run lock.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return null;
        }

        return $lock;
    }

    private function releaseInheritedJobLock(): void
    {
        if (is_resource($this->jobLock)) {
            flock($this->jobLock, LOCK_UN);
            fclose($this->jobLock);
            $this->jobLock = null;
        }
    }

    /** Create and export the disk-backed TMPDIR so engine temp files never fill a small /tmp. */
    private function prepareTmpDir(): void
    {
        if ($this->config->tmpDir === '') {
            return;
        }
        if (!is_dir($this->config->tmpDir) && !mkdir($this->config->tmpDir, 0700, true) && !is_dir($this->config->tmpDir)) {
            throw new \RuntimeException('Unable to create the disk-backed coder TMPDIR.');
        }
        putenv('TMPDIR='.$this->config->tmpDir);
        $_ENV['TMPDIR'] = $this->config->tmpDir;
        $_SERVER['TMPDIR'] = $this->config->tmpDir;
    }

    /** Deterministic, canonical worktree path that matches CleanupScheduler's realpath check. */
    private function worktreePath(int $jobId): string
    {
        $root = realpath($this->config->worktreeDir);

        return ($root === false ? $this->config->worktreeDir : $root).'/job-'.$jobId;
    }

    /** @param array<string, mixed> $job
     *  The checkout path a job runs from: the managed repository reuses `REPO_PATH` (which already
     *  owns any in-flight worktrees and refs), every other repository maps to its pre-provisioned
     *  checkout under `CODER_CHECKOUTS_DIR`. The worker never clones or fetches — it is
     *  credential-free, so checkout freshness is the deployment's job. */
    private function checkout(array $job): string
    {
        $repository = (string) ($job['repository'] ?? '');
        if ($this->config->forgeRepo !== '' && $repository === $this->config->forgeRepo) {
            return $this->config->repository;
        }

        return $this->checkoutResolver->path($repository);
    }

    /** A fresh {@see Worktree} over the given checkout, sharing the worker's worktree root and identity. */
    private function worktrees(string $checkout): Worktree
    {
        return new Worktree($checkout, $this->config->worktreeDir, $this->config->authorName, $this->config->authorEmail, $this->config->commitTrailers);
    }

    /** @param array<string, mixed> $job
     *  The per-job {@see Worktree} for a job's repository checkout. */
    private function worktreesFor(array $job): Worktree
    {
        return $this->worktrees($this->checkout($job));
    }

    /** Best-effort: a cleanup scheduling failure must never hide the durable terminal outcome. */
    private function scheduleCleanup(int $jobId, string $path): void
    {
        try {
            $job = $this->store->job($jobId);
            $checkout = $job === null ? $this->config->repository : $this->checkout($job);
            (new CleanupScheduler($this->store, $checkout, $this->config->worktreeDir))->schedule($jobId, $path);
        } catch (\Throwable $e) {
            Log::line('warning: coder cleanup scheduling failed for job '.$jobId.': '.$e->getMessage());
        }
    }

    /**
     * The runner of the effective coder engine (see {@see Config::$engine}), built by the shared
     * {@see EngineRunnerFactory}. Isolation holds for every engine: the secret guard runs through
     * Claude's PreToolUse hook, OpenCode's always-on plugin, Kimi's `bin/kimi-hook.php` or Codex's
     * native `hooks.json`, and `GitHooks::ENV_FILE_ENV` is passed on every engine so the guard reads
     * the coder env, never the bot's secret-bearing `.env`. The PM gate stays off because no gate-kind
     * variable is set, and web tools and custom agents are disabled.
     *
     * `$readOnly` (the failure-diagnosis runner) forces the read-only mode: Claude runs under
     * `--permission-mode plan`, and OpenCode and Kimi carry the {@see GitHooks::DIAGNOSIS_ENV} marker,
     * which makes the OpenCode plugin and the Kimi gate shim deny every tool call. Codex does not read
     * that marker: its read-only diagnosis profile is the Codex runner's read-only argv and config
     * (read-only sandbox, approval policy `never`, shell and apps disabled, and web tools disabled via
     * `web_search = false`; MCP and collaboration cannot be removed on 0.180.0 and are accepted/kept
     * visible) plus the verified-version gate. A diagnosis whose prompt carries untrusted failure text
     * can therefore change neither files nor commits.
     */
    private function runner(string $worktree, bool $readOnly = false): AgentRunner
    {
        $extraEnv = [...$this->config->engineEnvironment(), GitHooks::ENV_FILE_ENV => $this->config->envFile];
        if ($readOnly) {
            // The OpenCode plugin and the Kimi gate shim deny every tool call when this marker is set.
            $extraEnv[GitHooks::DIAGNOSIS_ENV] = '1';
        }
        $params = match ($this->config->engine) {
            BotConfig::ENGINE_OPENCODE => new EngineRunnerParams(
                bin: $this->config->opencodeBin,
                repoPath: $worktree,
                timeout: 0,
                extraEnv: $extraEnv,
                mode: SystemPrompt::MODE_ARCH,
                stateDir: $this->config->stateDir,
                withAgents: false,
                disableWebTools: true,
                homeDir: '',
                model: $this->config->opencodeModel,
            ),
            BotConfig::ENGINE_KIMI => new EngineRunnerParams(
                bin: $this->config->kimiBin,
                repoPath: $worktree,
                timeout: 0,
                extraEnv: $extraEnv,
                mode: SystemPrompt::MODE_ARCH,
                stateDir: $this->config->stateDir,
                withAgents: false,
                homeDir: '',
                model: $this->config->kimiModel,
                home: $this->config->kimiHome,
            ),
            BotConfig::ENGINE_CODEX => new EngineRunnerParams(
                bin: $this->config->codexBin,
                repoPath: $worktree,
                timeout: 0,
                extraEnv: $extraEnv,
                mode: SystemPrompt::MODE_ARCH,
                stateDir: $this->config->stateDir,
                withAgents: false,
                disableWebTools: true,
                homeDir: '',
                model: $this->config->codexModel,
                home: $this->config->codexHome,
                readOnly: $readOnly,
            ),
            default => new EngineRunnerParams(
                bin: $this->config->claudeBin,
                repoPath: $worktree,
                timeout: 0,
                extraArgs: $readOnly ? ['--permission-mode', 'plan'] : $this->config->claudeExtraArgs,
                mode: SystemPrompt::MODE_ARCH,
                settingsJson: $this->secretGuardSettings(),
                extraEnv: $extraEnv,
                stateDir: $this->config->stateDir,
                withAgents: false,
                homeDir: '',
                providerEnv: $this->config->providerEnv,
            ),
        };

        return EngineRunnerFactory::create($this->config->engine, $params);
    }

    /** The Claude PreToolUse hook that runs the secret guard on every Bash command. */
    private function secretGuardSettings(): string
    {
        $hook = PHP_BINARY.' '.escapeshellarg(dirname(__DIR__, 2).'/bin/secret-guard-hook.php');

        return (string) json_encode(['hooks' => ['PreToolUse' => [[
            'matcher' => 'Bash', 'hooks' => [['type' => 'command', 'command' => $hook]],
        ]]]], JSON_THROW_ON_ERROR);
    }

    /**
     * A standalone coder job always originates from an issue intake, so its issue number is the
     * ``<N>`` of every commit subject it may produce. Missing it is a broken job, not a licence to
     * skip the subject gate.
     *
     * @param array<string, mixed> $job
     */
    private static function issueNumber(array $job): int
    {
        $issue = (int) ($job['issue_number'] ?? 0);
        if ($issue < 1) {
            throw new \RuntimeException('A standalone coder job requires an issue number for its commit subject.');
        }

        return $issue;
    }

    /**
     * The immutable evidence a merge-conflict fix run needs to run its deterministic merge and verify
     * the resolution. The base ref (the PR's actual base branch) is what the worker merges against and
     * what the topology guard verifies; the recorded base head and conflicted head anchor the guard.
     *
     * @param array<string, mixed> $job
     *
     * @return array{base:string, head:string, base_ref:string}
     */
    private static function mergeConflictEvidence(array $job): array
    {
        $evidence = $job['fix_run_evidence'] ?? [];
        $base = $evidence['base'] ?? null;
        $head = $evidence['head'] ?? null;
        $baseRef = $evidence['base_ref'] ?? null;
        if (!is_string($base) || $base === '') {
            throw new \RuntimeException('A merge-conflict fix run requires the recorded base head.');
        }
        if (!is_string($head) || $head === '') {
            throw new \RuntimeException('A merge-conflict fix run requires the recorded conflicted head.');
        }
        if (!is_string($baseRef) || $baseRef === '') {
            throw new \RuntimeException('A merge-conflict fix run requires the recorded base branch ref.');
        }

        return ['base' => $base, 'head' => $head, 'base_ref' => $baseRef];
    }

    /**
     * The deterministic subject the worker uses when the engine left its changes uncommitted. The
     * run goal supplies the description; the issue number is the only gated part, and this never
     * derives a description from the diff.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $diagnostics
     */
    private static function fallbackSubject(array $job, array $diagnostics): string
    {
        $prefix = '#'.self::issueNumber($job).': ';
        if (!($job['fix_run_requested'] ?? false)) {
            return $prefix.'implement';
        }
        $evidence = $job['fix_run_evidence'] ?? [];
        if (($evidence['kind'] ?? null) === FixRunPrompt::KIND_FINDING) {
            $ids = $evidence['finding_ids'] ?? [];

            return $prefix.'address findings '.implode(', ', $ids);
        }
        $check = is_string($diagnostics['ci']['check']['name'] ?? null) && $diagnostics['ci']['check']['name'] !== ''
            ? $diagnostics['ci']['check']['name']
            : 'unknown';

        return $prefix.'fix '.$check;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }
}
