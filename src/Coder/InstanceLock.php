<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Exclusive, non-blocking single-instance lock in the state directory.
 *
 * The coder worker is a single-consumer service: a second instance must exit non-zero instead of
 * running a second engine and registering a second worker identity. The lock is advisory and held
 * for the life of the process; the operating system releases it if the process dies.
 */
final class InstanceLock
{
    /** @var resource|null */
    private $handle;

    public function __construct(
        private readonly string $stateDir,
    ) {
    }

    /** @return bool true when the lock was acquired; false when another instance holds it */
    public function acquire(): bool
    {
        $path = self::path($this->stateDir);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create the coder instance lock directory.');
        }
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new \RuntimeException('Unable to open the coder instance lock.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public static function path(string $stateDir): string
    {
        return rtrim($stateDir, '/').'/coder-worker.lock';
    }
}
