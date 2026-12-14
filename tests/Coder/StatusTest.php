<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Status;
use GpsLab\WorkspaceAssistant\Coder\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Status::class)]
#[CoversClass(Store::class)]
final class StatusTest extends TestCase
{
    /** @var list<Store> */
    private array $stores = [];

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->stores as $store) {
            $store->disconnect();
        }
        $this->stores = [];
        foreach ($this->dirs as $dir) {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        $this->dirs = [];
    }

    private function dir(): string
    {
        $dir = sys_get_temp_dir().'/coder-status-'.uniqid('', true);
        $this->dirs[] = $dir;

        return $dir;
    }

    private function rwStore(string $dir): Store
    {
        $store = new Store($dir);
        $this->stores[] = $store;

        return $store;
    }

    private function report(string $dir, ?int $now = null): string
    {
        $store = Store::readOnly($dir);
        $this->stores[] = $store;

        return (new Status($store, $now))->report();
    }

    /** @return list<string> */
    private function dirEntries(string $dir): array
    {
        $entries = array_map('basename', glob($dir.'/*') ?: []);
        sort($entries);

        return $entries;
    }

    public function testReadOnlyOpenNeverCreatesAMissingStore(): void
    {
        $dir = $this->dir();

        try {
            Store::readOnly($dir);
            self::fail('A read-only open of a missing store must fail.');
        } catch (\RuntimeException $e) {
            self::assertSame('no coder state', $e->getMessage());
        }

        self::assertDirectoryDoesNotExist($dir);
    }

    public function testReadOnlyReportsAnUnreadableStore(): void
    {
        $dir = $this->dir();
        mkdir($dir);
        file_put_contents($dir.'/coder.sqlite', 'not a database');

        try {
            Store::readOnly($dir);
            self::fail('A read-only open of a non-database file must fail.');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('coder state unreadable: ', $e->getMessage());
            self::assertStringContainsString('file is not a database', $e->getMessage());
        }
    }

    public function testReadOnlyConnectionRejectsWrites(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $rw->enqueue('example/one', 'branch');
        $rw->disconnect();

        $ro = Store::readOnly($dir);
        $this->stores[] = $ro;
        try {
            $ro->enqueue('example/two', 'branch');
            self::fail('A write on the read-only connection must fail.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('readonly', $e->getMessage());
        }
    }

    public function testReadOnlyOpenDoesNotRunMigrations(): void
    {
        $dir = $this->dir();
        mkdir($dir);
        $pdo = new \PDO('sqlite:'.$dir.'/coder.sqlite');
        $pdo->exec('CREATE TABLE marker (x INTEGER)');
        $pdo = null;

        $ro = Store::readOnly($dir);
        $this->stores[] = $ro;
        $ro->disconnect();

        $pdo = new \PDO('sqlite:'.$dir.'/coder.sqlite');
        $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name");
        self::assertNotFalse($stmt);
        $tables = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['marker'], array_values($tables));
    }

    public function testReadOnlyOpenDoesNotChangeJournalModeOrPermissions(): void
    {
        $dir = $this->dir();
        mkdir($dir, 0755);
        $pdo = new \PDO('sqlite:'.$dir.'/coder.sqlite');
        $pdo->exec('CREATE TABLE marker (x INTEGER)');
        $pdo = null;
        chmod($dir.'/coder.sqlite', 0644);

        $ro = Store::readOnly($dir);
        $this->stores[] = $ro;
        $ro->disconnect();

        self::assertSame(0755, fileperms($dir) & 0777);
        self::assertSame(0644, fileperms($dir.'/coder.sqlite') & 0777);
        $pdo = new \PDO('sqlite:'.$dir.'/coder.sqlite');
        $stmt = $pdo->query('PRAGMA journal_mode');
        self::assertNotFalse($stmt);
        self::assertNotSame('wal', strtolower((string) $stmt->fetchColumn()));
        $pdo = null;
    }

    public function testReadOnlyLeavesNoSideFilesOnAWALStore(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $rw->enqueue('example/one', 'branch', 311);
        $rw->disconnect();

        // A clean close checkpoints the WAL and removes the side files.
        self::assertSame(['coder.sqlite'], $this->dirEntries($dir));
        $mainMode = fileperms($dir.'/coder.sqlite') & 0777;

        $store = Store::readOnly($dir);
        $this->stores[] = $store;
        $report = (new Status($store))->report();
        self::assertStringContainsString('example/one issue 311', $report);
        $store->disconnect();

        self::assertSame(['coder.sqlite'], $this->dirEntries($dir));
        self::assertSame($mainMode, fileperms($dir.'/coder.sqlite') & 0777);
    }

    public function testReportShowsActiveAndIdleWorkers(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();
        $rw->registerWorker();
        $jobId = $rw->enqueue('example/one', 'branch', 311);
        $rw->assign($worker);
        $rw->disconnect();

        $report = $this->report($dir);

        self::assertStringContainsString('worker 1: active (job '.$jobId.')', $report);
        self::assertStringContainsString('worker 2: free (liveness unknown; check `systemctl status workspace-assistant-coder.service`)', $report);
    }

    public function testReportDistinguishesAResourceRefusedWorkerSlot(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();
        self::assertTrue($rw->recordWorkerRefusal($worker, 'Coder admission refused: insufficient free RAM (512 bytes available, 1024 required).', 100));
        $rw->disconnect();

        $report = $this->report($dir);

        self::assertStringContainsString('worker '.$worker.': refused (insufficient free RAM (512 bytes available, 1024 required).)', $report);
        self::assertStringNotContainsString('worker '.$worker.': free', $report);
    }

    public function testReportShowsTheWaitReasonForAwaitingAndReconcilingJobs(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();

        $publication = $rw->enqueue('example/one', 'branch', 311, null, null, null, null, ['local_result' => ['kind' => 'publication_request']]);
        $lease = $rw->assign($worker, 300, 1000);
        self::assertNotNull($lease);
        $rw->transition($publication, Store::AWAITING_ACTION, $worker, $lease['lease_token'], 1000, 300);

        $reconciling = $rw->enqueue('example/two', 'branch', 312);
        $lease = $rw->assign($worker, 1, 1000);
        self::assertNotNull($lease);
        $rw->reconcileExpiredLeases(2000);
        $rw->disconnect();

        $report = $this->report($dir, 1200);

        self::assertStringContainsString('wait: awaiting controller publication', $report);
        self::assertStringContainsString('wait: reconciliation required', $report);
    }

    public function testReportShowsPerJobFields(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();
        $jobId = $rw->enqueue(
            'example/one',
            'branch',
            311,
            null,
            null,
            null,
            'abcdef1234567890',
            ['phase' => 'engine', 'engine_pid' => 12345, 'pgid' => 12344],
        );
        $lease = $rw->assign($worker);
        self::assertNotNull($lease);
        $rw->updateContext($jobId, $worker, $lease['lease_token'], progress: 'Coder engine running', lastError: 'boom');
        $rw->disconnect();

        $report = $this->report($dir);

        self::assertStringContainsString('#'.$jobId.' example/one issue 311 (starting)', $report);
        self::assertStringContainsString('progress: Coder engine running', $report);
        self::assertStringContainsString('phase: engine', $report);
        self::assertStringContainsString('engine_pid: 12345', $report);
        self::assertStringContainsString('pgid: 12344', $report);
        self::assertStringContainsString('head: abcdef1', $report);
        self::assertStringContainsString('last_error: boom', $report);
        self::assertStringContainsString('lease: alive (heartbeat ', $report);
    }

    public function testReportCountsAcrossAllNineStates(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();

        $done = $rw->enqueue('example/one', 'branch', 313);
        $lease = $rw->assign($worker);
        self::assertNotNull($lease);
        $rw->complete($done, $worker, $lease['lease_token']);

        $failed = $rw->enqueue('example/one', 'branch', 314);
        $lease = $rw->assign($worker);
        self::assertNotNull($lease);
        $rw->fail($failed, $worker, $lease['lease_token'], 'nope');

        $rw->enqueue('example/one', 'branch', 311);
        $rw->enqueue('example/one', 'branch', 312);
        $rw->disconnect();

        $report = $this->report($dir);

        self::assertStringContainsString(
            'queued 2, starting 0, running 0, reconciling 0, waiting_ci_review 0, awaiting_action 0, cancelled 0, failed 1, done 1',
            $report,
        );
    }

    public function testReportListsRecentTerminalJobs(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();

        $done = $rw->enqueue('example/one', 'branch', 311);
        $lease = $rw->assign($worker, 300, 1_700_000_000);
        self::assertNotNull($lease);
        $rw->complete($done, $worker, $lease['lease_token'], null, 1_700_000_100);

        $failed = $rw->enqueue('example/one', 'branch', 312);
        $lease = $rw->assign($worker, 300, 1_700_000_000);
        self::assertNotNull($lease);
        $rw->fail($failed, $worker, $lease['lease_token'], 'the engine blew up', null, 1_700_000_200);
        $rw->disconnect();

        $report = $this->report($dir);

        self::assertStringContainsString('#'.$done.' example/one issue 311 done at 2023-11-14 22:15:00 UTC', $report);
        self::assertStringContainsString('#'.$failed.' example/one issue 312 failed at 2023-11-14 22:16:40 UTC: the engine blew up', $report);
    }

    public function testTerminalJobsAreOrderedByCompletionTimeNotId(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();

        // The lower-id job (enqueued first) completes last; the higher-id job completes first.
        // Ordering by id would list the higher id first, so only ordering by completed_at desc puts
        // the later-completing lower id first.
        $lowId = $rw->enqueue('example/one', 'branch', 311);
        $lease = $rw->assign($worker, 3600, 1_700_000_000);
        self::assertNotNull($lease);
        $rw->complete($lowId, $worker, $lease['lease_token'], null, 1_700_001_100);

        $highId = $rw->enqueue('example/one', 'branch', 312);
        $lease = $rw->assign($worker, 3600, 1_700_000_000);
        self::assertNotNull($lease);
        $rw->complete($highId, $worker, $lease['lease_token'], null, 1_700_000_100);
        $rw->disconnect();

        $report = $this->report($dir);

        $lowIdPos = strpos($report, '#'.$lowId.' ');
        $highIdPos = strpos($report, '#'.$highId.' ');
        self::assertIsInt($lowIdPos);
        self::assertIsInt($highIdPos);
        self::assertLessThan($highIdPos, $lowIdPos, $report);
    }

    public function testWorkerOwnedLivenessIsAliveThenStale(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();
        $rw->enqueue('example/one', 'branch', 311);
        $rw->assign($worker, 300, 1000);
        $rw->disconnect();

        $alive = $this->report($dir, 1200);
        self::assertStringContainsString('alive (heartbeat ', $alive);
        self::assertStringContainsString(' remaining)', $alive);

        $stale = $this->report($dir, 1400);
        self::assertStringContainsString('STALE (worker dead or stuck; will reconcile)', $stale);
    }

    public function testQueuedJobWaitsForAFreeWorker(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $rw->enqueue('example/one', 'branch', 311);
        $rw->disconnect();

        $report = $this->report($dir);

        self::assertStringContainsString('lease: waiting for a free worker', $report);
    }

    public function testControllerOwnedLivenessIsAliveThenDead(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();
        $jobId = $rw->enqueue('example/one', 'branch', 311, null, null, null, null, ['local_result' => ['kind' => 'publication_request']]);
        $lease = $rw->assign($worker, 300, 1000);
        self::assertNotNull($lease);
        $rw->transition($jobId, Store::AWAITING_ACTION, $worker, $lease['lease_token'], 1000, 300);
        $rw->disconnect();

        $alive = $this->report($dir, 1200);
        self::assertStringContainsString('controller alive (', $alive);

        $dead = $this->report($dir, 1400);
        self::assertStringContainsString('controller dead (Bot poll stopped)', $dead);
    }

    public function testWorkerOwnedAwaitingActionUsesTheWorkerLeaseNotTheStateName(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();
        $jobId = $rw->enqueue('example/one', 'branch', 311);
        $lease = $rw->assign($worker, 300, 1000);
        self::assertNotNull($lease);
        $rw->transition($jobId, Store::AWAITING_ACTION, $worker, $lease['lease_token'], 1000);
        $rw->disconnect();

        $report = $this->report($dir, 1400);

        self::assertStringContainsString('STALE (worker dead or stuck; will reconcile)', $report);
        self::assertStringNotContainsString('controller', $report);
    }

    public function testReportNeverRendersLeaseTokens(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();
        $worker2 = $rw->registerWorker();

        $rw->enqueue('example/one', 'branch', 311);
        $lease = $rw->assign($worker);
        self::assertNotNull($lease);
        $workerToken = $lease['lease_token'];

        $controller = $rw->enqueue('example/two', 'branch', 312, null, null, null, null, ['local_result' => ['kind' => 'publication_request']]);
        $lease = $rw->assign($worker2, 300, 1000);
        self::assertNotNull($lease);
        $rw->transition($controller, Store::AWAITING_ACTION, $worker2, $lease['lease_token'], 1000, 300);
        $controllerLease = $rw->controllerLease($controller, $worker2);
        self::assertNotNull($controllerLease);
        $controllerToken = $controllerLease['token'];
        $rw->disconnect();

        $report = $this->report($dir, 1200);

        self::assertStringNotContainsString($workerToken, $report);
        self::assertStringNotContainsString($controllerToken, $report);
    }
}
