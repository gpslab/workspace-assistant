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

    private static function inside(string $path, string $parent): bool
    {
        return $path === $parent || str_starts_with(rtrim($path, '/').'/', rtrim($parent, '/').'/');
    }
}
