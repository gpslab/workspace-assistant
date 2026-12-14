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
 * runs its own {@see WorkerRunner} loop against the shared durable store. The parent forwards
 * SIGTERM/SIGINT to the children, aggregates their exit codes, and fails fast (stopping the siblings
 * and exiting non-zero) when a child dies unexpectedly so the service manager restarts the whole pool
 * instead of silently degrading to fewer workers.
 *
 * The store is disconnected before fork, so no child inherits a live SQLite handle (an open
 * connection across fork is a corruption hazard); each child opens its own connection after fork.
 * The transactional assignment in {@see Store::assign()} is what makes the shared store safe under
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

    /** @return int the process exit code (0 clean stop, non-zero when a child died unexpectedly) */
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
        // Never fork with an open SQLite handle: each child opens its own connection after fork, and
        // carrying the parent's live PDO across fork() (then closing it in the child) is a
        // corruption hazard. The children's reconnect() then just opens a fresh connection.
        $this->store->disconnect();

        /** @var array<int, int> $children pid => slot */
        $children = [];
        $stopped = false;
        pcntl_async_signals(true);
        $forward = static function (int $signal) use (&$children, &$stopped): void {
            $stopped = true;
            foreach (array_keys($children) as $pid) {
                posix_kill($pid, $signal);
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
            $children[$pid] = $slot;
        }

        // Poll with WNOHANG so a SIGTERM/SIGINT is forwarded promptly: a blocking waitpid would
        // restart under the async-signal SA_RESTART flag and never run the forward handler, leaving
        // the children orphaned when the parent is signalled to stop.
        $exit = 0;
        while ($children !== []) {
            foreach ($children as $pid => $slot) {
                $wait = pcntl_waitpid($pid, $status, WNOHANG);
                if ($wait !== $pid) {
                    continue;
                }
                unset($children[$pid]);
                $code = self::childExitCode($status);
                if ($code !== 0) {
                    Log::line('warning: coder worker slot '.$slot.' exited with code '.$code.($stopped ? ' (during stop)' : ''));
                    if (!$stopped) {
                        // A child died unexpectedly (a crash, an OOM kill, or a slot lock already
                        // held). Fail fast instead of degrading to fewer workers: signal the remaining
                        // siblings and exit non-zero so the service manager restarts the whole pool.
                        $exit = $code;
                        foreach (array_keys($children) as $sibling) {
                            posix_kill($sibling, SIGTERM);
                        }
                    }
                }
            }
            usleep(50_000);
        }

        return $exit;
    }

    private function runChild(int $slot): void
    {
        try {
            // The parent disconnected before fork, so this child inherits no SQLite handle; open its own.
            $this->store->reconnect();

            exit($this->runWorker($slot));
        } catch (\Throwable $e) {
            Log::line('fatal error: coder worker slot '.$slot.' failed: '.$e->getMessage());
            exit(1);
        }
    }

    /** @return int the conventional exit code: the exit status, or 128 + signal for a signal kill */
    private static function childExitCode(int $status): int
    {
        if (pcntl_wifexited($status)) {
            $code = pcntl_wexitstatus($status);

            return $code === false ? 1 : $code;
        }
        if (pcntl_wifsignaled($status)) {
            $signal = pcntl_wtermsig($status);

            return 128 + ($signal === false ? 0 : $signal);
        }

        return 1;
    }
}
