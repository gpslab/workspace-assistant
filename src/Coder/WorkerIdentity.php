<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * One persisted worker identity per pool slot, reused across restarts.
 *
 * Without it every restart of the worker command would register a fresh worker row (and thus a
 * fresh identity for publication routing). The identity lives as a small file in the state
 * directory, one per pool slot, and is re-registered idempotently, so the durable worker id never
 * changes. Slot 1 keeps the historical `coder-worker.id` file; every further slot uses a
 * slot-suffixed file (`coder-worker-2.id`, ...), so a pool upgrade never reuses or clobbers the
 * original single-worker identity.
 */
final class WorkerIdentity
{
    public function __construct(
        private readonly string $stateDir,
        private readonly int $slot = 1,
    ) {
        if ($slot < 1) {
            throw new \InvalidArgumentException('A worker slot must be positive.');
        }
    }

    public function load(Store $store, ?\Closure $clock = null): int
    {
        $path = self::path($this->stateDir, $this->slot);
        $id = null;
        if (is_file($path)) {
            $raw = trim((string) @file_get_contents($path));
            if ($raw !== '' && ctype_digit($raw) && (int) $raw > 0) {
                $id = (int) $raw;
            }
        }
        $id = $store->registerWorker($id, now: $clock === null ? time() : $clock());
        if (file_put_contents($path, (string) $id, LOCK_EX) === false) {
            throw new \RuntimeException('Unable to persist the coder worker identity.');
        }

        return $id;
    }

    public static function path(string $stateDir, int $slot = 1): string
    {
        return rtrim($stateDir, '/').'/coder-worker'.($slot > 1 ? '-'.$slot : '').'.id';
    }
}
