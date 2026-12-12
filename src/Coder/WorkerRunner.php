<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\Log;

/**
 * The standalone coder worker loop: one explicitly invoked long-running process that leases and
 * executes at most one job at a time, runs the cleanup janitor periodically, and idles with a
 * bounded sleep between leasing attempts.
 *
 * It owns the single-instance lock, the persisted worker identity and the wiring of the
 * ResourceAdmission preflight into the Worker. The credential refusal happens before this class is
 * constructed (see {@see WorkerGuard}), so the Worker it builds only ever sees a clean environment.
 */
final class WorkerRunner
{
    private InstanceLock $lock;

    /**
     * @param \Closure(string):AgentRunner|null $runnerFactory
     */
    public function __construct(
        private readonly Config $config,
        private readonly Store $store,
        private readonly ?ResourceAdmission $admission,
        private readonly ?\Closure $runnerFactory = null,
        private readonly ?\Closure $stopFlag = null,
        private readonly ?\Closure $clock = null,
        private readonly int $sleepSeconds = 5,
        private readonly int $janitorIntervalSeconds = 60,
    ) {
        $this->lock = new InstanceLock($this->config->stateDir);
    }

    /** @return int the process exit code (0 clean stop, 2 a second instance is already running) */
    public function run(): int
    {
        if (!$this->lock->acquire()) {
            fwrite(STDERR, "workspace-assistant: another coder worker is already running for state directory {$this->config->stateDir}.\n");

            return 2;
        }

        try {
            $workerId = (new WorkerIdentity($this->config->stateDir))->load($this->store, $this->clock);
            $stop = $this->stopFlag ?? (static fn (): bool => false);
            $worker = new Worker(
                $this->config,
                $this->store,
                $this->runnerFactory,
                admission: $this->admission,
                workerId: $workerId,
                stopFlag: $stop,
                clock: $this->clock,
            );
            $janitor = new CleanupJanitor($this->store, $this->config->repository, $this->config->worktreeDir);
            $lastJanitor = 0.0;
            while (!$stop()) {
                try {
                    $worker->runNext();
                } catch (\Throwable $e) {
                    // A transient failure in one iteration (a locked store, a git failure during
                    // recovery, a /proc read error in admission) must not end the worker: it is
                    // logged and the loop retries after the bounded sleep.
                    Log::line('warning: coder worker iteration failed: '.$e->getMessage());
                }
                if (microtime(true) - $lastJanitor >= $this->janitorIntervalSeconds) {
                    $this->janitor($janitor);
                    $lastJanitor = microtime(true);
                }
                usleep($this->sleepSeconds * 1_000_000);
            }
            Log::line('coder worker stopped');

            return 0;
        } finally {
            $this->lock->release();
        }
    }

    private function janitor(CleanupJanitor $janitor): void
    {
        try {
            $janitor->run($this->now());
            $janitor->removeExpiredDiagnostics(
                $this->config->stateDir.'/coder-runs',
                $this->config->retentionSeconds,
                $this->now(),
            );
            $janitor->removeExpiredTmpDir(
                $this->config->tmpDir,
                $this->config->tmpRetentionSeconds,
                $this->now(),
            );
            $janitor->removeOversizedPhpstanCache(
                $this->config->tmpDir,
                $this->config->phpstanCacheMaxBytes,
            );
        } catch (\Throwable $e) {
            Log::line('warning: coder cleanup janitor failed: '.$e->getMessage());
        }
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
