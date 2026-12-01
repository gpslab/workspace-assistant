<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * One persisted worker identity, reused across restarts.
 *
 * Without it every restart of the worker command would register a fresh worker row (and thus a
 * fresh identity for publication routing). The identity lives as a small file in the state
 * directory and is re-registered idempotently, so the durable worker id never changes.
 */
final class WorkerIdentity
{
    public function __construct(
        private readonly string $stateDir,
    ) {
    }

    public function load(Store $store, ?\Closure $clock = null): int
    {
        $path = self::path($this->stateDir);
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

    public static function path(string $stateDir): string
    {
        return rtrim($stateDir, '/').'/coder-worker.id';
    }
}
