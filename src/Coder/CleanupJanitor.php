<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Log;

/**
 * Safe terminal cleanup. It deletes only the deterministic worktree/cache path of a terminal
 * (failed, cancelled or merged) job and never touches the managed repository or the retained
 * execution diagnostics in the state directory.
 */
final readonly class CleanupJanitor
{
    public function __construct(
        private Store $store,
        private string $repository,
        private string $worktreeRoot,
    ) {
    }

    /** @return list<int> the ids of the worktrees actually removed */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $cleaned = [];
        foreach ($this->store->pendingCleanups() as $job) {
            $jobId = (int) $job['id'];
            try {
                // Re-check at removal time: a job resumed since the snapshot must not lose its
                // worktree. The claim succeeds only while the job is still terminal and its cleanup
                // is still scheduled-but-incomplete.
                if (!$this->store->claimCleanup($jobId, $now)) {
                    continue;
                }
                if (!$this->removeWorktree($jobId, (string) ($job['cleanup_path'] ?? ''))) {
                    $this->store->releaseCleanupClaim($jobId, $now);
                    continue;
                }
                $this->store->completeCleanup($jobId, $now);
                $cleaned[] = $jobId;
            } catch (\Throwable $e) {
                // One rejected row must not block the other terminal worktrees. Leave it pending:
                // it is retried on the next run and may become valid if the root is restored.
                $this->store->releaseCleanupClaim($jobId, $now);
                Log::line('warning: coder cleanup skipped for job '.$jobId.': '.$e->getMessage());
            }
        }

        return $cleaned;
    }

    /** Remove run diagnostics only after the retention period; required recent diagnostics are kept. */
    public function removeExpiredDiagnostics(string $runRoot, int $retentionSeconds, ?int $now = null): int
    {
        $now ??= time();
        if ($retentionSeconds < 1) {
            throw new \InvalidArgumentException('The coder diagnostic retention must be positive.');
        }
        if (!is_dir($runRoot)) {
            return 0;
        }
        $removed = 0;
        foreach (glob($runRoot.'/*') ?: [] as $path) {
            if (!is_dir($path) || str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
                continue;
            }
            $mtime = @filemtime($path);
            if (is_int($mtime) && $mtime > 0 && $mtime + $retentionSeconds <= $now) {
                self::removeTree($path);
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * Remove stale scratch from the coder's own tmpDir. It touches only direct children of the
     * tmpDir (regular and dot entries alike), never the managed repository or the worktrees, and it
     * leaves the `phpstan` cache entry alone: that cache is bounded by size, not age, so its
     * eviction is handled by {@see removeOversizedPhpstanCache()}. The live directories any worker
     * caches for its whole lifetime — the credential-free config directory and the empty git hooks
     * directory — are never removed either: the process-local ones by exact path, and every sibling
     * worker's by the shared filename prefix (they are per-process statics, so a pool-aware janitor
     * must not rely on this process's own path alone).
     */
    public function removeExpiredTmpDir(string $tmpDir, int $retentionSeconds, ?int $now = null): int
    {
        $now ??= time();
        if ($retentionSeconds < 1) {
            throw new \InvalidArgumentException('The coder tmp retention must be positive.');
        }
        if (!is_dir($tmpDir)) {
            return 0;
        }
        $live = array_values(array_filter(
            [ExecutionEnvironment::configDirectory(), GitNeutralizer::emptyHooksDirectory()],
            static fn (?string $path): bool => $path !== null,
        ));
        $removed = 0;
        // scandir lists regular and dot entries without treating the tmpDir path as a glob pattern
        // (a `*`/`?`/`[`/`{` in CODER_TMPDIR must not match children of other directories), and it
        // does not depend on GLOB_BRACE, which is unavailable on non-GNU libc.
        foreach (scandir($tmpDir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === 'phpstan') {
                continue;
            }
            $path = $tmpDir.'/'.$name;
            if (in_array($path, $live, true) || self::isLiveDirectory($name)) {
                continue;
            }
            $mtime = @filemtime($path);
            if (is_int($mtime) && $mtime > 0 && $mtime + $retentionSeconds <= $now) {
                if (is_dir($path) && !is_link($path)) {
                    self::removeTree($path);
                } else {
                    @unlink($path);
                }
                ++$removed;
            }
        }

        return $removed;
    }

    /** True when the tmpDir entry is the live credential-free config or empty hooks dir of any worker. */
    private static function isLiveDirectory(string $name): bool
    {
        return str_starts_with($name, ExecutionEnvironment::CONFIG_DIR_PREFIX)
            || str_starts_with($name, GitNeutralizer::EMPTY_HOOKS_DIR_PREFIX);
    }

    /** Remove the PHPStan cache when it outgrows the configured size cap; returns whether it was removed. */
    public function removeOversizedPhpstanCache(string $tmpDir, int $maxBytes): bool
    {
        // The phpstan cache is shared by every worker; evict it only while no job holds a worker slot
        // with an executing engine, so a sibling worker's phpstan run never loses its cache mid-run.
        if ($this->store->hasRunningJobs()) {
            return false;
        }
        $phpstan = $tmpDir.'/phpstan';
        if (is_link($phpstan)) {
            // A symlink is not a real cache: unlink the link itself, never the target it points at.
            @unlink($phpstan);

            return true;
        }
        if (!is_dir($phpstan) || self::dirSize($phpstan) <= $maxBytes) {
            return false;
        }
        self::removeTree($phpstan);

        return true;
    }

    private function removeWorktree(int $jobId, string $path): bool
    {
        $root = realpath($this->worktreeRoot);
        $repository = realpath($this->repository);
        if ($root === false || $repository === false || $path !== $root.'/job-'.$jobId) {
            throw new \RuntimeException('Coder cleanup rejected: the worktree is not the deterministic job path.');
        }
        if (self::inside($root, $repository) || self::inside($repository, $root)) {
            throw new \RuntimeException('Coder cleanup rejected: worktrees and the managed repository overlap.');
        }
        // Drop the linked-worktree registration first so git does not hold a stale reference,
        // then remove the directory tree including its installed dependency cache.
        if (is_file($path.'/.git')) {
            Process::run(['git', 'worktree', 'remove', '--force', $path], $repository, 60, ExecutionEnvironment::sanitize());
        }
        self::removeTree($path);

        return !is_dir($path);
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }

    private static function dirSize(string $path): int
    {
        if (!is_dir($path)) {
            return 0;
        }
        $size = 0;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($items as $item) {
            if ($item->isFile()) {
                $size += (int) $item->getSize();
            }
        }

        return $size;
    }

    private static function inside(string $path, string $parent): bool
    {
        return $path === $parent || str_starts_with(rtrim($path, '/').'/', rtrim($parent, '/').'/');
    }
}
