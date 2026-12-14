<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\CleanupJanitor;
use GpsLab\WorkspaceAssistant\Coder\ExecutionEnvironment;
use GpsLab\WorkspaceAssistant\Coder\GitNeutralizer;
use GpsLab\WorkspaceAssistant\Coder\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CleanupJanitor::class)]
#[CoversClass(Store::class)]
final class CleanupJanitorTest extends TestCase
{
    private string $root;
    private string $repository;
    private string $worktreeRoot;
    private string $stateDir;
    private string $tmpDir;
    private Store $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-janitor-'.uniqid('', true);
        $this->repository = $this->root.'/repository';
        $this->worktreeRoot = $this->root.'/worktrees';
        $this->stateDir = $this->root.'/state';
        $this->tmpDir = $this->root.'/tmp';
        mkdir($this->repository, 0700, true);
        mkdir($this->worktreeRoot, 0700, true);
        $this->store = new Store($this->stateDir);
    }

    protected function tearDown(): void
    {
        $this->store->disconnect();
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testJanitorCleansFailedCancelledAndMergedWorktreesAndPreservesDiagnostics(): void
    {
        $diagnostic = $this->stateDir.'/coder-runs/run-1/status.json';
        mkdir(dirname($diagnostic), 0700, true);
        file_put_contents($diagnostic, '{"phase":"done"}');

        $failed = $this->terminalJob('failed');
        $cancelled = $this->terminalJob('cancelled');
        $merged = $this->terminalJob('done');

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame([$failed, $cancelled, $merged], $janitor->run());

        foreach ([$failed, $cancelled, $merged] as $id) {
            self::assertDirectoryDoesNotExist($this->worktreeRoot.'/job-'.$id, 'The terminal worktree and its cache must be removed.');
            self::assertNotNull($this->store->job($id)['cleanup_completed_at'] ?? null, 'The cleanup must be recorded.');
        }
        self::assertFileExists($diagnostic, 'Required execution diagnostics must survive cleanup.');
    }

    public function testJanitorRemovesOnlyExpiredDiagnosticsAndRetainsRecentOnes(): void
    {
        $runRoot = $this->stateDir.'/coder-runs';
        $old = $runRoot.'/old-run';
        $recent = $runRoot.'/recent-run';
        mkdir($old, 0700, true);
        mkdir($recent, 0700, true);
        file_put_contents($old.'/status.json', '{}');
        file_put_contents($recent.'/status.json', '{}');
        touch($old, time() - 3600);
        touch($recent, time());

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame(1, $janitor->removeExpiredDiagnostics($runRoot, 1800));
        self::assertDirectoryDoesNotExist($old, 'Expired diagnostics must be removed.');
        self::assertDirectoryExists($recent, 'Recent diagnostics are retained.');
    }

    public function testRemoveExpiredTmpDirRemovesStaleChildrenAndPreservesFreshAndPhpstan(): void
    {
        mkdir($this->tmpDir, 0700, true);
        $stale = $this->tmpDir.'/claude-run-stale';
        $fresh = $this->tmpDir.'/claude-run-fresh';
        $phpstan = $this->tmpDir.'/phpstan';
        mkdir($stale, 0700, true);
        mkdir($fresh, 0700, true);
        mkdir($phpstan, 0700, true);
        file_put_contents($stale.'/x', 'x');
        file_put_contents($fresh.'/x', 'x');
        file_put_contents($phpstan.'/resultCache.php', 'cache');
        touch($stale, time() - 7200);
        touch($fresh, time());
        touch($phpstan, time() - 7200);

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame(1, $janitor->removeExpiredTmpDir($this->tmpDir, 3600));
        self::assertDirectoryDoesNotExist($stale, 'A stale direct child must be removed.');
        self::assertDirectoryExists($fresh, 'A fresh direct child is retained.');
        self::assertDirectoryExists($phpstan, 'The phpstan entry is size-capped, not age-evicted.');
    }

    public function testRemoveExpiredTmpDirRemovesStaleFileAndDotEntryChildren(): void
    {
        mkdir($this->tmpDir, 0700, true);
        $staleFile = $this->tmpDir.'/claude-run-stale.txt';
        $staleDot = $this->tmpDir.'/.bun-stale';
        $freshFile = $this->tmpDir.'/fresh.txt';
        file_put_contents($staleFile, 'x');
        file_put_contents($staleDot, 'x');
        file_put_contents($freshFile, 'x');
        touch($staleFile, time() - 7200);
        touch($staleDot, time() - 7200);
        touch($freshFile, time());

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame(2, $janitor->removeExpiredTmpDir($this->tmpDir, 3600));
        self::assertFileDoesNotExist($staleFile, 'A stale plain file child must be removed.');
        self::assertFileDoesNotExist($staleDot, 'A stale dot-entry child must be removed.');
        self::assertFileExists($freshFile, 'A fresh child is retained.');
    }

    public function testRemoveExpiredTmpDirReturnsZeroForAMissingTmpDir(): void
    {
        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame(0, $janitor->removeExpiredTmpDir($this->root.'/missing', 3600));
    }

    public function testRemoveExpiredTmpDirRejectsANonPositiveRetention(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        $janitor->removeExpiredTmpDir($this->tmpDir, 0);
    }

    public function testRemoveOversizedPhpstanCacheRemovesItWhenOverTheCap(): void
    {
        mkdir($this->tmpDir, 0700, true);
        $phpstan = $this->tmpDir.'/phpstan';
        mkdir($phpstan.'/cache/ab/cd', 0700, true);
        file_put_contents($phpstan.'/resultCache.php', str_repeat('x', 1000));
        file_put_contents($phpstan.'/cache/ab/cd/blob', str_repeat('x', 1000));

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertTrue($janitor->removeOversizedPhpstanCache($this->tmpDir, 1500));
        self::assertDirectoryDoesNotExist($phpstan, 'An oversized PHPStan cache must be removed.');
    }

    public function testRemoveOversizedPhpstanCacheKeepsItUnderTheCap(): void
    {
        mkdir($this->tmpDir, 0700, true);
        $phpstan = $this->tmpDir.'/phpstan';
        mkdir($phpstan.'/cache/ab/cd', 0700, true);
        file_put_contents($phpstan.'/resultCache.php', str_repeat('x', 100));
        file_put_contents($phpstan.'/cache/ab/cd/blob', str_repeat('x', 100));

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertFalse($janitor->removeOversizedPhpstanCache($this->tmpDir, 100000));
        self::assertDirectoryExists($phpstan, 'A PHPStan cache under the cap is kept.');
    }

    public function testRemoveOversizedPhpstanCacheReturnsFalseForAMissingCache(): void
    {
        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertFalse($janitor->removeOversizedPhpstanCache($this->root.'/missing', 100));
    }

    public function testRemoveOversizedPhpstanCacheUnlinksASymlinkWithoutFollowingIt(): void
    {
        mkdir($this->tmpDir, 0700, true);
        $outside = $this->root.'/outside';
        mkdir($outside, 0700, true);
        $precious = $outside.'/precious.txt';
        file_put_contents($precious, str_repeat('x', 1000));
        $link = $this->tmpDir.'/phpstan';
        self::assertTrue(symlink($outside, $link));

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertTrue($janitor->removeOversizedPhpstanCache($this->tmpDir, 10));
        self::assertFalse(is_link($link), 'The phpstan symlink must be removed, not followed.');
        self::assertSame(str_repeat('x', 1000), file_get_contents($precious), 'The symlink target must survive.');
    }

    public function testRemoveExpiredTmpDirPreservesTheLiveWorkerDirectories(): void
    {
        mkdir($this->tmpDir, 0700, true);
        $configDir = $this->tmpDir.'/workspace-assistant-coder-config-live';
        $hooksDir = $this->tmpDir.'/workspace-assistant-empty-hooks-live';
        mkdir($configDir.'/gh', 0700, true);
        mkdir($hooksDir, 0700, true);
        touch($configDir, time() - 7200);
        touch($hooksDir, time() - 7200);
        $stale = $this->tmpDir.'/claude-run-stale';
        mkdir($stale, 0700, true);
        touch($stale, time() - 7200);

        $configProperty = new \ReflectionProperty(ExecutionEnvironment::class, 'configDirectory');
        $hooksProperty = new \ReflectionProperty(GitNeutralizer::class, 'emptyHooks');
        $configProperty->setValue(null, $configDir);
        $hooksProperty->setValue(null, $hooksDir);
        try {
            $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
            self::assertSame(1, $janitor->removeExpiredTmpDir($this->tmpDir, 3600));
            self::assertDirectoryExists($configDir, 'The live credential-free config directory must survive.');
            self::assertDirectoryExists($hooksDir, 'The live empty git hooks directory must survive.');
            self::assertDirectoryDoesNotExist($stale, 'Ordinary stale scratch is still removed.');
        } finally {
            $configProperty->setValue(null, null);
            $hooksProperty->setValue(null, null);
        }
    }

    public function testRemoveExpiredTmpDirPreservesEveryWorkersLiveDirectories(): void
    {
        mkdir($this->tmpDir, 0700, true);
        // A sibling worker's live directories carry a different random suffix than this process's
        // statics; only the shared filename prefix marks them as live, so the janitor must skip them
        // by prefix, not by this process's exact path.
        $siblingConfig = $this->tmpDir.'/workspace-assistant-coder-config-'.bin2hex(random_bytes(16));
        $siblingHooks = $this->tmpDir.'/workspace-assistant-empty-hooks-'.bin2hex(random_bytes(16));
        mkdir($siblingConfig.'/gh', 0700, true);
        mkdir($siblingHooks, 0700, true);
        touch($siblingConfig, time() - 7200);
        touch($siblingHooks, time() - 7200);
        $stale = $this->tmpDir.'/claude-run-stale';
        mkdir($stale, 0700, true);
        touch($stale, time() - 7200);

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame(1, $janitor->removeExpiredTmpDir($this->tmpDir, 3600));
        self::assertDirectoryExists($siblingConfig, 'A sibling worker\'s live credential-free config directory must survive.');
        self::assertDirectoryExists($siblingHooks, 'A sibling worker\'s live empty git hooks directory must survive.');
        self::assertDirectoryDoesNotExist($stale, 'Ordinary stale scratch is still removed.');
    }

    public function testRemoveOversizedPhpstanCacheIsSkippedWhileAJobIsRunning(): void
    {
        mkdir($this->tmpDir, 0700, true);
        $phpstan = $this->tmpDir.'/phpstan';
        mkdir($phpstan.'/cache/ab/cd', 0700, true);
        file_put_contents($phpstan.'/resultCache.php', str_repeat('x', 1000));
        file_put_contents($phpstan.'/cache/ab/cd/blob', str_repeat('x', 1000));

        // A running job holds a worker slot with an executing engine; the shared phpstan cache must
        // not be evicted from under it (a sibling worker may be running phpstan in it).
        $workerId = $this->store->registerWorker(null, 100);
        $id = $this->store->enqueue('acme/repo', 'fixture', diagnostics: ['prompt' => 'x'], now: 100);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, $workerId, $lease['lease_token'], 101));

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertFalse($janitor->removeOversizedPhpstanCache($this->tmpDir, 1500));
        self::assertDirectoryExists($phpstan, 'The shared PHPStan cache must survive while a job is running.');
    }

    public function testRemoveExpiredTmpDirTreatsTheTmpDirPathLiterallyNotAsAGlob(): void
    {
        // A tmpDir path containing a glob metacharacter must not leak the age cleanup into sibling
        // directories whose names happen to match the pattern.
        $tmpDir = $this->root.'/tmp*d';
        mkdir($tmpDir, 0700, true);
        $stale = $tmpDir.'/claude-run-stale';
        mkdir($stale, 0700, true);
        touch($stale, time() - 7200);

        $sibling = $this->root.'/tmpVICTIMd';
        mkdir($sibling, 0700, true);
        $victim = $sibling.'/precious.txt';
        file_put_contents($victim, 'precious');
        touch($victim, time() - 7200);

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame(1, $janitor->removeExpiredTmpDir($tmpDir, 3600));
        self::assertDirectoryDoesNotExist($stale, 'The stale child of the tmpDir itself is removed.');
        self::assertFileExists($victim, 'A sibling directory matching the glob must not be touched.');
    }

    public function testJanitorCompletesCleanupWhenTheStoredPathIsNonCanonical(): void
    {
        $id = $this->terminalJobWithCleanupPath('failed', $this->root.'/elsewhere');
        self::assertDirectoryExists($this->worktreeRoot.'/job-'.$id);

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame([$id], $janitor->run(), 'A non-canonical stored path is still completed via the canonical worktree.');
        self::assertDirectoryDoesNotExist($this->worktreeRoot.'/job-'.$id, 'The canonical worktree must be removed.');
        self::assertNotNull($this->store->job($id)['cleanup_completed_at'] ?? null, 'The cleanup must be recorded.');
    }

    public function testJanitorNeverDeletesTheNonCanonicalStoredPath(): void
    {
        // Positive control: the stored cleanup_path is only a hint. A non-canonical path pointing at a
        // precious location must never be deleted — trusting the stored path as the deletion target
        // (i.e. removing the canonical-path guard) would delete this file and redden the test.
        $precious = $this->root.'/elsewhere/precious.txt';
        mkdir($this->root.'/elsewhere', 0700, true);
        file_put_contents($precious, 'precious');

        $id = $this->terminalJobWithCleanupPath('failed', $this->root.'/elsewhere');

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame([$id], $janitor->run());
        self::assertDirectoryDoesNotExist($this->worktreeRoot.'/job-'.$id, 'The canonical worktree must be removed.');
        self::assertFileExists($precious, 'The non-canonical stored path must never be deleted.');
        self::assertNotNull($this->store->job($id)['cleanup_completed_at'] ?? null, 'The cleanup must be recorded.');
    }

    public function testANonCanonicalStoredPathDoesNotBlockLaterCleanups(): void
    {
        $nonCanonical = $this->terminalJobWithCleanupPath('failed', $this->root.'/elsewhere');
        $good = $this->terminalJob('failed');

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame([$nonCanonical, $good], $janitor->run(), 'A non-canonical stored path must not block the canonical ones.');
        self::assertDirectoryDoesNotExist($this->worktreeRoot.'/job-'.$nonCanonical);
        self::assertDirectoryDoesNotExist($this->worktreeRoot.'/job-'.$good);
        self::assertNotNull($this->store->job($nonCanonical)['cleanup_completed_at'] ?? null, 'The non-canonical row is also completed.');
        self::assertNotNull($this->store->job($good)['cleanup_completed_at'] ?? null);
    }

    public function testJanitorDefersCleanupWhileTheBranchIsCheckedOutElsewhere(): void
    {
        $this->initGitRepository();

        $workerId = $this->store->registerWorker(null, 100);
        $id = $this->store->enqueue('acme/repo', 'fixture', diagnostics: ['prompt' => 'x'], now: 100);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, $workerId, $lease['lease_token'], 'boom', [], 101));

        // A second worker created the job's linked worktree under its own non-canonical temp root with
        // the deterministic branch checked out; the canonical <worktreeRoot>/job-<id> never existed.
        $tempPath = $this->root.'/coder-worker-cmd-tmp/job-'.$id;
        mkdir(dirname($tempPath), 0700, true);
        exec('git -C '.escapeshellarg($this->repository).' worktree add -q -b coder/job-'.$id.' '.escapeshellarg($tempPath).' 2>&1', $out, $code);
        self::assertSame(0, $code, 'Failed to create the non-canonical linked worktree: '.implode("\n", $out));
        self::assertFileExists($tempPath.'/.git', 'The non-canonical worktree must be a registered linked worktree.');
        self::assertTrue($this->store->scheduleCleanup($id, $tempPath, 102));

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame([], $janitor->run(), 'Cleanup must be deferred while the branch is checked out elsewhere.');
        self::assertNull($this->store->job($id)['cleanup_completed_at'] ?? null, 'Cleanup is not complete while the non-canonical worktree exists.');
        self::assertNull($this->store->job($id)['cleanup_claimed_at'] ?? null, 'The deferred cleanup must release its claim for a later retry.');
        self::assertDirectoryExists($tempPath, 'The non-canonical worktree is never deleted by the janitor.');
    }

    public function testAFailingCleanupDoesNotBlockLaterCleanups(): void
    {
        $this->initGitRepository();

        // A row whose branch is still checked out in a non-canonical worktree cannot be cleaned yet;
        // it must not stop the good row next to it.
        $workerId = $this->store->registerWorker(null, 100);
        $bad = $this->store->enqueue('acme/repo', 'fixture', diagnostics: ['prompt' => 'x'], now: 100);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($bad, $workerId, $lease['lease_token'], 'boom', [], 101));
        $tempPath = $this->root.'/coder-worker-cmd-tmp/job-'.$bad;
        mkdir(dirname($tempPath), 0700, true);
        exec('git -C '.escapeshellarg($this->repository).' worktree add -q -b coder/job-'.$bad.' '.escapeshellarg($tempPath).' 2>&1', $out, $code);
        self::assertSame(0, $code, 'Failed to create the non-canonical linked worktree: '.implode("\n", $out));
        self::assertTrue($this->store->scheduleCleanup($bad, $tempPath, 102));

        $good = $this->terminalJob('failed');

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame([$good], $janitor->run(), 'A deferred cleanup must not block the good row.');
        self::assertDirectoryDoesNotExist($this->worktreeRoot.'/job-'.$good, 'The good worktree must be removed.');
        self::assertNotNull($this->store->job($good)['cleanup_completed_at'] ?? null, 'The good cleanup must be recorded.');
        self::assertNull($this->store->job($bad)['cleanup_completed_at'] ?? null, 'The deferred cleanup stays pending.');
        self::assertNull($this->store->job($bad)['cleanup_claimed_at'] ?? null, 'The deferred cleanup must release its claim for a later retry.');
    }

    public function testJanitorSkipsANonTerminalJobWithStaleCleanupMarkers(): void
    {
        $id = $this->terminalJob('failed');
        self::assertDirectoryExists($this->worktreeRoot.'/job-'.$id);

        // Simulate a revival that left the cleanup markers behind: the job is no longer terminal but
        // the cleanup is still scheduled-but-incomplete. The claim re-check must protect the worktree.
        $this->store->disconnect();
        $pdo = new \PDO('sqlite:'.$this->stateDir.'/coder.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("UPDATE coder_jobs SET state = 'queued', worker_id = NULL WHERE id = {$id}");
        $pdo = null;

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame([], $janitor->run(), 'A revived job\'s stale cleanup must not be claimed.');
        self::assertDirectoryExists($this->worktreeRoot.'/job-'.$id, 'The revived worktree must survive the janitor.');
        self::assertNull($this->store->job($id)['cleanup_completed_at'] ?? null, 'The skipped cleanup stays incomplete.');
    }

    private function terminalJob(string $state): int
    {
        return $this->terminalJobWithCleanupPath($state, null);
    }

    /**
     * Terminal job whose canonical worktree exists, but whose cleanup is recorded under $cleanupPath
     * (the canonical path when null) — mirroring a second worker that scheduled cleanup under its own
     * temp transient root.
     */
    private function terminalJobWithCleanupPath(string $state, ?string $cleanupPath): int
    {
        $workerId = $this->store->registerWorker(null, 100);
        $id = $this->store->enqueue('acme/repo', 'fixture', diagnostics: ['prompt' => 'Implement fixture'], now: 100);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        match ($state) {
            'failed' => $this->store->fail($id, $workerId, $lease['lease_token'], 'boom', [], 101),
            'done' => $this->store->complete($id, $workerId, $lease['lease_token'], null, 101),
            'cancelled' => $this->store->cancel($id, 101),
            default => self::fail('Unknown terminal state '.$state),
        };
        $path = $this->worktreeRoot.'/job-'.$id;
        mkdir($path, 0700, true);
        mkdir($path.'/vendor', 0700, true);
        file_put_contents($path.'/vendor/cache.bin', 'cache');
        self::assertTrue($this->store->scheduleCleanup($id, $cleanupPath ?? $path, 102));

        return $id;
    }

    /** Turn the plain setUp repository directory into a real git checkout with one commit. */
    private function initGitRepository(): void
    {
        exec('git init -q '.escapeshellarg($this->repository));
        exec('git -C '.escapeshellarg($this->repository).' config user.email t@t.t');
        exec('git -C '.escapeshellarg($this->repository).' config user.name test');
        file_put_contents($this->repository.'/README.md', 'fixture');
        exec('git -C '.escapeshellarg($this->repository).' add -A');
        exec('git -C '.escapeshellarg($this->repository).' commit -qm init');
    }
}
