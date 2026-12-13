<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\Log;

/**
 * The configurable standalone coder worker pool.
 *
 * With the default `CODER_WORKERS=1` it runs one worker exactly as before (one process, one slot,
 * the historical `coder-worker.id`/`coder-worker.lock` files). With a larger pool it forks one
 * process per slot; each child owns its slot-scoped instance lock and persisted worker identity and
 * runs its own {@see WorkerRunner} loop against the shared durable store. The parent only forwards
 * SIGTERM/SIGINT to the children and aggregates their exit codes.
 *
 * Each child reconnects the store after fork (a fork inherits the parent's PDO connection, which must
 * never be shared), installs its own stop handler, and exits with the worker's exit code. The
 * transactional assignment in {@see Store::assign()} is what makes the shared store safe under
 * simultaneous dispatch: each worker leases a distinct job or gets none, and the global/per-repository
 * limits are enforced atomically.
 */
final class WorkerPool
{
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
    ) {
    }

    /** @return int the process exit code (0 clean stop) */
    public function run(): int
    {
        $workers = $this->config->workers;
        if ($workers < 1) {
            throw new \RuntimeException('The coder worker pool needs at least one worker.');
        }
        if ($workers === 1) {
            return $this->runWorker(1);
        }

        return $this->runPool($workers);
    }

    /** Install the stop signal handler and run one worker loop in this process. */
    private function runWorker(int $slot): int
    {
        $stopped = false;
        $injected = $this->stopFlag;
        $handler = static function () use (&$stopped): void {
            $stopped = true;
        };
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGINT, $handler);
        $stop = static function () use (&$stopped, $injected): bool {
            return $stopped || ($injected !== null && $injected());
        };

        return (new WorkerRunner(
            $this->config,
            $this->store,
            $this->admission,
            $this->runnerFactory,
            stopFlag: $stop,
            clock: $this->clock,
            slot: $slot,
        ))->run();
    }

    private function runPool(int $workers): int
    {
        if (!function_exists('pcntl_fork')) {
            throw new \RuntimeException('The coder worker pool requires pcntl.');
        }
        /** @var list<int> $children */
        $children = [];
        pcntl_async_signals(true);
        $forward = static function (int $signal) use (&$children): void {
            foreach ($children as $pid) {
                if ($pid > 0) {
                    posix_kill($pid, $signal);
                }
            }
        };
        pcntl_signal(SIGTERM, $forward);
        pcntl_signal(SIGINT, $forward);

        for ($slot = 1; $slot <= $workers; ++$slot) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('Unable to fork the coder worker pool.');
            }
            if ($pid === 0) {
                $this->runChild($slot);
            }
            $children[] = $pid;
        }

        // The parent never leases or executes; drop its inherited connection so it cannot hold the
        // WAL write lock while the children work.
        $this->store->disconnect();

        // Poll with WNOHANG so a SIGTERM/SIGINT is forwarded promptly: a blocking waitpid would
        // restart under the async-signal SA_RESTART flag and never run the forward handler, leaving
        // the children orphaned when the parent is signalled to stop.
        $exit = 0;
        while ($children !== []) {
            foreach ($children as $index => $pid) {
                if (pcntl_waitpid($pid, $status, WNOHANG) === $pid) {
                    $code = pcntl_wexitstatus($status);
                    if ($code !== false && $code !== 0) {
                        $exit = $code;
                    }
                    unset($children[$index]);
                }
            }
            usleep(50_000);
        }

        return $exit;
    }

    private function runChild(int $slot): void
    {
        try {
            // A fork inherits the parent's PDO connection; each child opens its own.
            $this->store->reconnect();

            exit($this->runWorker($slot));
        } catch (\Throwable $e) {
            Log::line('fatal error: coder worker slot '.$slot.' failed: '.$e->getMessage());
            exit(1);
        }
    }
}
