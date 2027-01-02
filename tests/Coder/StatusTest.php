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

    public function testFixRunWaitsForClaimEvenWithOldWorkerAndControllerLeases(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();
        $id = $rw->enqueue('example/one', 'branch', 311);
        $lease = $rw->assign($worker, 300, 100);
        self::assertNotNull($lease);

        // Model a retained worker slot from before the request, with no generation advance.
        $pdo = new \PDO('sqlite:'.$dir.'/coder.sqlite');
        $pdo->exec("UPDATE coder_jobs SET state = 'running', fix_run_requested = 1,
            fix_run_base_generation = lease_generation, controller_worker_id = worker_id,
            controller_lease_expires_at = 350 WHERE id = ".$id);

        self::assertStringContainsString('lease: waiting for a free worker', $this->report($dir, 410));
        $claim = $rw->assignFixRun($worker, 300, 420);
        self::assertNotNull($claim);
        self::assertStringContainsString('lease: alive (heartbeat 1m ago, 4m remaining)', $this->report($dir, 480));
        self::assertTrue($rw->transition($id, Store::RUNNING, $worker, $claim['lease_token'], 481));
        self::assertStringContainsString('lease: alive (heartbeat 1m 10s ago, 3m 50s remaining)', $this->report($dir, 490));

        $pdo->exec('UPDATE coder_jobs SET worker_id = NULL');
        self::assertStringContainsString('lease: waiting for a free worker', $this->report($dir, 491));
        $pdo->exec('UPDATE coder_jobs SET worker_id = controller_worker_id, lease_expires_at = NULL');
        self::assertStringContainsString('lease: waiting for a free worker', $this->report($dir, 492));
    }

    public function testFixRunExpiryRetryAndControllerHandoff(): void
    {
        $dir = $this->dir();
        $rw = $this->rwStore($dir);
        $worker = $rw->registerWorker();
        $publication = ['local_result' => ['kind' => 'publication_request']];
        $id = $rw->enqueue('example/one', 'branch', 311);
        $lease = $rw->assign($worker, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($rw->updateContext($id, $worker, $lease['lease_token'], currentHead: 'head', diagnostics: $publication, now: 101));
        self::assertTrue($rw->transition($id, Store::AWAITING_ACTION, $worker, $lease['lease_token'], 102));
        $controller = $rw->controllerLease($id, $worker);
        self::assertNotNull($controller);
        self::assertTrue($rw->transitionToWaitingCiReview($id, $worker, $controller['token'], 103));
        self::assertTrue($rw->requestFixRun($id, $worker, $controller['token'], 'head', [], [], now: 104));

        $claim = $rw->assignFixRun($worker, 30, 110);
        self::assertNotNull($claim);
        self::assertTrue($rw->transition($id, Store::RUNNING, $worker, $claim['lease_token'], 111));
        self::assertTrue($rw->fail($id, $worker, $claim['lease_token'], 'failed checks', null, 112));
        self::assertTrue($rw->resumeJob($id, 113));
        self::assertStringContainsString('lease: waiting for a free worker', $this->report($dir, 114));

        $retry = $rw->assignFixRun($worker, 60, 120);
        self::assertNotNull($retry);
        $report = $this->report($dir, 130);
        self::assertStringContainsString('lease: alive (heartbeat 10s ago, 50s remaining)', $report);
        self::assertStringNotContainsString($retry['lease_token'], $report);
        self::assertStringNotContainsString($controller['token'], $report);
        self::assertStringContainsString('lease: STALE (worker lease expired)', $this->report($dir, 180));

        $next = $rw->assignFixRun($worker, 60, 181);
        self::assertNotNull($next);
        self::assertTrue($rw->transition($id, Store::RUNNING, $worker, $next['lease_token'], 182));
        self::assertStringContainsString('lease: STALE (worker lease expired)', $this->report($dir, 242));

        $last = $rw->assignFixRun($worker, 60, 243);
        self::assertNotNull($last);
        self::assertTrue($rw->updateContext($id, $worker, $last['lease_token'], diagnostics: $publication, now: 244));
        self::assertTrue($rw->transition($id, Store::AWAITING_ACTION, $worker, $last['lease_token'], 245, 60));
        self::assertStringContainsString('lease: controller alive (50s remaining)', $this->report($dir, 255));
        self::assertStringContainsString('lease: controller dead (Bot poll stopped)', $this->report($dir, 305));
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
