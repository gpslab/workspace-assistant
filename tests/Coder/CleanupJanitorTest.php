<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\CleanupJanitor;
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
    private Store $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-janitor-'.uniqid('', true);
        $this->repository = $this->root.'/repository';
        $this->worktreeRoot = $this->root.'/worktrees';
        $this->stateDir = $this->root.'/state';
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

    public function testJanitorRefusesANonDeterministicWorktreePath(): void
    {
        $workerId = $this->store->registerWorker(null, 100);
        $id = $this->store->enqueue('acme/repo', 'fixture', diagnostics: ['prompt' => 'x'], now: 100);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, $workerId, $lease['lease_token'], 'boom', [], 101));
        self::assertTrue($this->store->scheduleCleanup($id, $this->root.'/elsewhere', 102));

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame([], $janitor->run(), 'A non-deterministic path is skipped, not fatal.');
        self::assertNull($this->store->job($id)['cleanup_completed_at'] ?? null, 'The rejected row stays pending for a later retry.');
    }

    public function testBadRowDoesNotBlockLaterCleanups(): void
    {
        $workerId = $this->store->registerWorker(null, 100);
        $bad = $this->store->enqueue('acme/repo', 'fixture', diagnostics: ['prompt' => 'x'], now: 100);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($bad, $workerId, $lease['lease_token'], 'boom', [], 101));
        self::assertTrue($this->store->scheduleCleanup($bad, $this->root.'/elsewhere', 102));

        $good = $this->terminalJob('failed');

        $janitor = new CleanupJanitor($this->store, $this->repository, $this->worktreeRoot);
        self::assertSame([$good], $janitor->run(), 'A rejected row must not block the good one.');
        self::assertDirectoryDoesNotExist($this->worktreeRoot.'/job-'.$good);
        self::assertNull($this->store->job($bad)['cleanup_completed_at'] ?? null, 'The rejected row stays pending.');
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
        self::assertTrue($this->store->scheduleCleanup($id, $path, 102));

        return $id;
    }
}
