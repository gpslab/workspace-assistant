<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\NotificationDispatcher;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Database;
use GpsLab\WorkspaceAssistant\Exception\TelegramApiException;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Tests\FakeTelegram;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Store::class)]
#[CoversClass(Database::class)]
final class StoreTest extends TestCase
{
    private string $dir;
    private Store $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/coder-store-'.uniqid('', true);
        $this->store = new Store($this->dir);
    }

    protected function tearDown(): void
    {
        $this->store->disconnect();
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testStoreIsIndependentMigratedAndConfiguredForMultipleProcesses(): void
    {
        new Database($this->dir);
        $other = new Store($this->dir, 4321);

        self::assertFileExists($this->dir.'/state.sqlite');
        self::assertFileExists($this->dir.'/coder.sqlite');
        self::assertSame($this->dir.'/coder.sqlite', $other->path());
        self::assertSame(17, $other->schemaVersion());
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17], $other->migrationVersions());
        self::assertSame(
            ['journal_mode' => 'wal', 'busy_timeout' => 4321, 'foreign_keys' => 1],
            $other->connectionSettings()
        );

        $other->enqueue('example/one', 'coder/one');
        $other->enqueue('example/two', 'coder/two');
        self::assertCount(2, $this->store->jobs());
        $other->disconnect();
    }

    public function testStateDirectoryAndDatabaseAreCreatedWithRestrictivePermissions(): void
    {
        $dir = sys_get_temp_dir().'/coder-store-perms-'.uniqid('', true);
        $old = umask(0022);
        try {
            $store = new Store($dir);
        } finally {
            umask($old);
        }

        try {
            self::assertSame(02770, fileperms($dir) & 07777);
            self::assertSame(0660, fileperms($dir.'/coder.sqlite') & 0777);
        } finally {
            $store->disconnect();
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function testPreExistingStateDirectoryAndDatabaseAreTightened(): void
    {
        $dir = sys_get_temp_dir().'/coder-store-perms-'.uniqid('', true);
        mkdir($dir, 0755);
        chmod($dir, 0755);
        touch($dir.'/coder.sqlite');
        chmod($dir.'/coder.sqlite', 0644);

        $store = new Store($dir);

        try {
            self::assertSame(02770, fileperms($dir) & 07777);
            self::assertSame(0660, fileperms($dir.'/coder.sqlite') & 0777);
        } finally {
            $store->disconnect();
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function testMigrationsAreOrderedIdempotentAndResumeAnOlderVersion(): void
    {
        $this->store->enqueue('example/repo', 'coder/one');
        $this->store->reconnect();
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17], $this->store->migrationVersions());
        self::assertCount(1, $this->store->jobs());
        self::assertSame(Store::SOURCE_STANDALONE, $this->store->jobs()[0]['source']);

        $this->store->disconnect();
        $pdo = new \PDO('sqlite:'.$this->dir.'/coder.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('DROP INDEX coder_one_active_pr_per_worker');
        $pdo->exec('ALTER TABLE coder_intake_cursors DROP COLUMN issue_number');
        $pdo->exec('DROP TABLE coder_publications');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN cursor_closed_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN cleanup_scheduled_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN cleanup_path');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN controller_worker_id');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN controller_lease_token');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN controller_lease_expires_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN cleanup_completed_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN cleanup_claimed_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_requested');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_head');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_base_head');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_evidence');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_base_generation');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN do_it_label_resolved_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN retry_after');
        $pdo->exec('DROP TABLE coder_notifications');
        $pdo->exec('ALTER TABLE coder_workers DROP COLUMN refusal_reason');
        $pdo->exec('ALTER TABLE coder_workers DROP COLUMN refused_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN source');
        $pdo->exec('DELETE FROM coder_schema_migrations WHERE version >= 2');
        $pdo = null;

        $upgraded = new Store($this->dir);
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17], $upgraded->migrationVersions());
        $index = $upgraded->connectionSettings();
        self::assertSame('wal', $index['journal_mode']);
        $pdo = new \PDO('sqlite:'.$this->dir.'/coder.sqlite');
        $stmt = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'coder_one_active_pr_per_worker'");
        self::assertNotFalse($stmt);
        $found = $stmt->fetchColumn();
        self::assertSame(1, (int) $found);
        $upgraded->disconnect();
    }

    public function testMigrationNineBackfillsControllerLeaseExpiryForExistingOwnedRows(): void
    {
        $this->store->disconnect();
        $pdo = new \PDO('sqlite:'.$this->dir.'/coder.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN controller_lease_expires_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_requested');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_head');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_base_head');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_evidence');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN fix_run_base_generation');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN do_it_label_resolved_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN retry_after');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN cleanup_claimed_at');
        $pdo->exec('DROP TABLE coder_notifications');
        $pdo->exec('ALTER TABLE coder_workers DROP COLUMN refusal_reason');
        $pdo->exec('ALTER TABLE coder_workers DROP COLUMN refused_at');
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN source');
        $pdo->exec('DELETE FROM coder_schema_migrations WHERE version >= 9');
        $pdo->exec("INSERT INTO coder_jobs (repository, branch, state, current_head, controller_worker_id, controller_lease_token, lease_expires_at, created_at, updated_at) VALUES ('example/repo', 'coder/owned', 'waiting_ci_review', 'head-sha', 1, 'controller-token', 400, 100, 100)");
        $pdo = null;

        $upgraded = new Store($this->dir);
        self::assertSame(17, $upgraded->schemaVersion());
        $backfilled = $upgraded->controllerLease(1, 1);
        self::assertNotNull($backfilled, 'Migration 9 must backfill the controller lease for an owned row.');
        self::assertSame(1, $backfilled['worker_id']);
        self::assertSame('controller-token', $backfilled['token']);
        self::assertSame(400, $backfilled['expires_at']);

        // The controller reclaims the backfilled lease and the publication gates accept it.
        self::assertTrue($upgraded->renewControllerLease(1, 1, 'controller-token', 300, 450));
        $renewed = $upgraded->controllerLease(1, 1);
        self::assertNotNull($renewed);
        self::assertSame(750, $renewed['expires_at']);
        self::assertSame(
            Store::WAITING_CI_REVIEW,
            $upgraded->assertPublicationLease(1, 1, 'controller-token', 'head-sha', 450)['state'] ?? null,
        );
        $upgraded->disconnect();
    }

    public function testExistingRowsReadBackAsStandaloneAfterTheSourceMigration(): void
    {
        $this->store->disconnect();
        $pdo = new \PDO('sqlite:'.$this->dir.'/coder.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('ALTER TABLE coder_jobs DROP COLUMN source');
        $pdo->exec('DELETE FROM coder_schema_migrations WHERE version >= 16');
        $pdo->exec("INSERT INTO coder_jobs (repository, branch, state, created_at, updated_at) VALUES ('example/repo', 'coder/pre', 'queued', 100, 100)");
        $pdo = null;

        $migrated = new Store($this->dir);

        self::assertSame(17, $migrated->schemaVersion());
        self::assertCount(1, $migrated->jobs());
        self::assertSame(Store::SOURCE_STANDALONE, $migrated->jobs()[0]['source']);
        $migrated->disconnect();
    }

    public function testConcurrentProcessesMigrateFreshStoreAndRecoverConnections(): void
    {
        $dir = $this->dir.'/fresh';
        mkdir($dir);
        $open = static function () use ($dir): array {
            $store = new Store($dir, 2345);
            $version = $store->schemaVersion();
            $store->disconnect();
            $settings = $store->connectionSettings();
            $store->disconnect();

            return ['version' => $version, 'settings' => $settings];
        };

        try {
            $results = $this->concurrently([$open, $open]);
            self::assertSame([17, 17], array_column($results, 'version'));
            self::assertSame(['wal', 'wal'], array_column(array_column($results, 'settings'), 'journal_mode'));
            self::assertSame([2345, 2345], array_column(array_column($results, 'settings'), 'busy_timeout'));

            $store = new Store($dir);
            $id = $store->enqueue('example/repo', 'coder/concurrent-migration');
            $store->disconnect();
            self::assertSame($id, $store->job($id)['id'] ?? null);
            $store->disconnect();
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function testForcedDisconnectAndExplicitReconnectPreserveJobs(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/reconnect');

        $this->store->disconnect();
        self::assertSame($id, $this->store->jobs()[0]['id']);
        $this->store->reconnect();
        self::assertSame('example/repo', $this->job($id)['repository']);
    }

    public function testCollectionsIdentityFieldsAndLifecycleSurviveMultipleJobsAndWorkers(): void
    {
        self::assertSame(11, $this->store->registerWorker(11, 10));
        self::assertSame(22, $this->store->registerWorker(22, 10));
        $first = $this->store->enqueue(
            repository: 'example/repo',
            branch: 'coder/issue-7',
            issueNumber: 7,
            pullRequestNumber: 70,
            worktree: '/tmp/worktree-7',
            sessionId: 'session-7',
            currentHead: 'aaa111',
            diagnostics: ['source' => 'test'],
            now: 20,
        );
        $second = $this->store->enqueue('example/other', 'coder/issue-8', issueNumber: 8, now: 21);

        $lease = $this->store->assign(11, 60, 30);
        self::assertNotNull($lease);
        self::assertSame(['job_id' => $first, 'worker_id' => 11, 'lease_generation' => 1, 'lease_expires_at' => 90], [
            'job_id' => $lease['job_id'],
            'worker_id' => $lease['worker_id'],
            'lease_generation' => $lease['lease_generation'],
            'lease_expires_at' => $lease['lease_expires_at'],
        ]);
        self::assertSame($first, $this->worker(11)['active_job_id']);
        self::assertNull($this->store->assign(11, 60, 31), 'A busy worker cannot take a second job.');

        self::assertTrue($this->store->updateContext(
            $first,
            11,
            $lease['lease_token'],
            currentHead: 'bbb222',
            sessionId: 'session-70',
            worktree: '/tmp/worktree-70',
            diagnostics: ['step' => 'tests', 'attempt' => 1],
            progress: 'Running tests',
            now: 32,
        ));
        self::assertFalse($this->store->transition($first, Store::STARTING, 11, $lease['lease_token'], 33));
        self::assertTrue($this->store->transition($first, Store::RUNNING, 11, $lease['lease_token'], 33));
        self::assertTrue($this->store->transition($first, Store::WAITING_CI_REVIEW, 11, $lease['lease_token'], 34));
        self::assertTrue($this->store->transition($first, Store::AWAITING_ACTION, 11, $lease['lease_token'], 35));

        $job = $this->job($first);
        self::assertSame('example/repo', $job['repository']);
        self::assertSame(7, $job['issue_number']);
        self::assertSame(70, $job['pull_request_number']);
        self::assertSame('coder/issue-7', $job['branch']);
        self::assertSame('/tmp/worktree-70', $job['worktree']);
        self::assertSame('session-70', $job['session_id']);
        self::assertSame('bbb222', $job['current_head']);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertSame(['step' => 'tests', 'attempt' => 1], $job['diagnostics']);
        self::assertSame('Running tests', $job['progress']);
        self::assertArrayNotHasKey('lease_token', $job);
        self::assertArrayNotHasKey('lease_token', $this->store->jobs()[0]);

        $secondLease = $this->store->assign(22, 60, 40);
        self::assertNotNull($secondLease);
        self::assertSame($second, $secondLease['job_id']);
        self::assertCount(2, $this->store->workers());
        self::assertCount(2, $this->store->jobs());
        self::assertSame([$second], array_column($this->store->jobs(Store::STARTING), 'id'));
        self::assertSame([$first], array_column($this->store->jobs(Store::AWAITING_ACTION), 'id'));
    }

    public function testHeartbeatRequiresCurrentOwnershipAndExtendsTheLease(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/heartbeat');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);

        self::assertFalse($this->store->heartbeat($id, 2, $lease['lease_token'], 20, 101));
        self::assertFalse($this->store->heartbeat($id, 1, 'wrong-token', 20, 101));
        self::assertTrue($this->store->heartbeat($id, 1, $lease['lease_token'], 30, 105));
        self::assertSame(105, $this->job($id)['heartbeat_at']);
        self::assertSame(135, $this->job($id)['lease_expires_at']);
        self::assertFalse($this->store->heartbeat($id, 1, $lease['lease_token'], 30, 135));
    }

    public function testControllerOwnershipSurvivesExpiryAndRequiresExactIdentity(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/controller-lease');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));

        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertNotSame($lease['lease_token'], $controller['token'], 'The controller token is distinct from the worker lease token.');
        self::assertSame(402, $controller['expires_at']);
        self::assertArrayNotHasKey('controller_lease_token', $this->job($id));
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));

        self::assertSame([], $this->store->reconcileExpiredLeases(120), 'A controller-owned job must not be reconciled.');
        self::assertSame(Store::WAITING_CI_REVIEW, $this->job($id)['state']);
        self::assertNull($this->job($id)['worker_id'], 'A controller-owned job releases its worker slot.');
        self::assertNull($this->worker(1)['active_job_id'], 'The worker slot is freed when the job becomes controller-owned.');
        self::assertSame($controller['token'], $this->store->controllerLease($id, 1)['token'] ?? null, 'The controller token does not rotate.');
        self::assertFalse($this->store->requestCancellation($id, 2, $controller['token'], 'wrong worker', 121));
        self::assertFalse($this->store->requestCancellation($id, 1, 'wrong-token', 'wrong token', 121));
        self::assertTrue($this->store->requestCancellation($id, 1, $controller['token'], 'author', 121));
        self::assertTrue($this->store->terminate($id, 1, $controller['token'], Store::CANCELLED, 'author', 122));
        self::assertSame(Store::CANCELLED, $this->job($id)['state']);
    }

    public function testPublicationRequestReleasesTheWorkerSlotButKeepsControllerOwnership(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/release-slot');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertSame($id, $this->worker(1)['active_job_id']);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));

        $job = $this->job($id);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertNull($job['worker_id'], 'The worker slot is released at the publication-request boundary.');
        self::assertNull($job['leased_at']);
        self::assertNull($job['heartbeat_at']);
        self::assertNull($job['lease_expires_at']);
        self::assertNull($this->worker(1)['active_job_id'], 'The worker is free once its slot is released.');
        self::assertSame(1, $job['controller_worker_id'], 'The controller identity is preserved.');
        self::assertNotNull($this->store->controllerLease($id, 1), 'The controller lease is preserved.');
    }

    public function testWorkerIsFreeToLeaseTheNextJobWhileThePreviousWaitsForReview(): void
    {
        $this->store->registerWorker(1);
        $first = $this->store->enqueue('example/repo', 'coder/job-a');
        $second = $this->store->enqueue('example/repo', 'coder/job-b');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertSame($first, $lease['job_id']);
        self::assertTrue($this->store->updateContext($first, 1, $lease['lease_token'], currentHead: 'head-a', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($first, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($first, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($first, 1, $controller['token'], 103));
        self::assertSame(Store::WAITING_CI_REVIEW, $this->job($first)['state']);

        $next = $this->store->assign(1, 20, 104);
        self::assertNotNull($next, 'A worker with a job in waiting_ci_review must be free to lease the next queued job.');
        self::assertSame($second, $next['job_id']);
        self::assertSame(1, $next['worker_id']);
        self::assertSame($second, $this->worker(1)['active_job_id']);
    }

    public function testAStuckControllerOwnedJobDoesNotBlockOtherWorkersInAPool(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $this->store->registerWorker(3);
        $first = $this->store->enqueue('example/repo', 'coder/a');
        $second = $this->store->enqueue('example/repo', 'coder/b');
        $third = $this->store->enqueue('example/repo', 'coder/c');

        // Worker 1 takes the first job, records a publication request and becomes controller-owned
        // (its PR now "waits"); the worker slot is released at that boundary.
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertSame($first, $lease['job_id']);
        self::assertTrue($this->store->updateContext($first, 1, $lease['lease_token'], currentHead: 'head-a', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($first, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        self::assertSame(Store::AWAITING_ACTION, $this->job($first)['state']);
        self::assertNull($this->job($first)['worker_id']);

        // The stuck first job does not block the other two free workers from progressing.
        $b = $this->store->assign(2, 20, 103);
        $c = $this->store->assign(3, 20, 103);
        self::assertNotNull($b);
        self::assertNotNull($c);
        self::assertSame($second, $b['job_id']);
        self::assertSame($third, $c['job_id']);
        self::assertSame(Store::AWAITING_ACTION, $this->job($first)['state'], 'The waiting job is untouched by sibling dispatch.');
    }

    public function testReleasedControllerOwnedJobIsNotReconciled(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/released');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        self::assertNull($this->job($id)['worker_id']);
        self::assertSame(1, $this->job($id)['controller_worker_id']);

        // Far past the controller lease expiry, the released job still has no worker lease to recover.
        self::assertSame([], $this->store->reconcileExpiredLeases(10000), 'A released controller-owned job must not be reconciled.');
        self::assertSame(Store::AWAITING_ACTION, $this->job($id)['state']);
        self::assertSame(1, $this->job($id)['controller_worker_id']);
    }

    public function testControllerLeaseIsRenewableAndReclaimableOnlyByTheController(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/controller-renew');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);

        self::assertFalse($this->store->renewControllerLease($id, 1, 'wrong-token', 300, 300), 'Only the controller token renews.');
        self::assertTrue($this->store->renewControllerLease($id, 1, $controller['token'], 300, 300));
        self::assertSame(600, $this->store->controllerLease($id, 1)['expires_at'] ?? null);

        // The controller lease can be reclaimed after expiry by the controller alone.
        self::assertTrue($this->store->renewControllerLease($id, 1, $controller['token'], 300, 700));
        self::assertSame(1000, $this->store->controllerLease($id, 1)['expires_at'] ?? null);
        self::assertSame([], $this->store->reconcileExpiredLeases(750), 'Worker recovery never reclaims the controller lease.');
        self::assertSame(Store::AWAITING_ACTION, $this->job($id)['state']);
    }

    public function testReviewReminderMigrationKeepsPendingAndDeliveredFailures(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/test');
        $this->store->disconnect();
        $pdo = new \PDO('sqlite:'.$this->store->path());
        $pdo->exec(<<<'SQL'
            DROP TABLE coder_notifications;
            CREATE TABLE coder_notifications (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id     INTEGER NOT NULL REFERENCES coder_jobs(id) ON DELETE CASCADE,
                kind       TEXT NOT NULL CHECK (kind IN ('quota', 'window', 'long_limit', 'rate', 'environmental', 'code')),
                text       TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                sent_at    INTEGER
            );
            CREATE INDEX coder_notifications_unsent ON coder_notifications(sent_at, id);
            CREATE UNIQUE INDEX coder_notifications_one_per_job_kind ON coder_notifications(job_id, kind);
            SQL);
        $pdo->prepare(<<<'SQL'
            INSERT INTO coder_notifications (id, job_id, kind, text, created_at, sent_at)
            VALUES (11, :job, 'quota', 'sent', 100, 101), (12, :job, 'code', 'pending', 102, NULL)
            SQL)->execute(['job' => $id]);
        $pdo->exec('DELETE FROM coder_schema_migrations WHERE version = 17');
        $this->store = new Store($this->dir);
        self::assertSame(11, $this->store->recordNotification($id, 'quota', 'duplicate'));
        self::assertSame(12, $this->store->recordNotification($id, 'code', 'duplicate'));
        self::assertSame([[
            'id' => 12, 'job_id' => $id, 'kind' => 'code', 'text' => 'pending', 'created_at' => 102, 'sent_at' => null,
        ]], $this->store->unsentNotifications());
        $statement = $pdo->query('SELECT sent_at FROM coder_notifications WHERE id = 11');
        self::assertNotFalse($statement);
        self::assertSame(101, $statement->fetchColumn());
        $statement = $pdo->query("SELECT name, sql FROM sqlite_master WHERE tbl_name = 'coder_notifications'");
        self::assertNotFalse($statement);
        $schema = $statement->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertStringContainsString('WHERE review_key IS NULL', $schema['coder_notifications_one_per_job_kind']);
        self::assertMatchesRegularExpression("/CHECK \(kind IN \([^)]*'review_no_commit'/", $schema['coder_notifications']);
    }

    private function publishedJob(string $source = Store::SOURCE_STANDALONE): int
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/test', 7, 42, currentHead: 'abc',
            diagnostics: ['local_result' => ['kind' => 'publication_request']], source: $source);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 101));
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $this->controllerTokenForFix($id), 102));

        return $id;
    }

    private function controllerTokenForFix(int $id): string
    {
        $lease = $this->store->controllerLease($id, 1);
        self::assertNotNull($lease);

        return $lease['token'];
    }

    /** @param list<string> $ids */
    private function finishFix(int $id, array $ids, string $kind = 'finding', bool $committed = false, string $head = 'abc'): string
    {
        $job = $this->job($id);
        self::assertTrue($this->store->requestFixRun($id, 1, $this->controllerTokenForFix($id), $job['current_head'],
            ['kind' => $kind, 'finding_ids' => $ids], $job['diagnostics'], now: 103));
        $lease = $this->store->assignFixRun(1, 300, 104);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: $head, diagnostics: [
            'local_result' => ['kind' => 'publication_request', 'head' => $head],
            'local_commit' => ['head' => $head, 'committed' => $committed],
            'review' => ['finding_ids' => ['stale']],
        ], now: 105));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 106));

        return $this->controllerTokenForFix($id);
    }

    public function testReviewReminderSurvivesRestartAndRetriesDeliveryPerFindingSet(): void
    {
        $id = $this->publishedJob();
        $token = $this->finishFix($id, ['b', 'a', 'b']);
        self::assertFalse($this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, 'wrong', 107));
        self::assertSame([], $this->store->unsentNotifications());
        self::assertTrue($this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, $token, 107, new Locale('de')));
        $pending = $this->store->unsentNotifications();
        self::assertCount(1, $pending);
        self::assertStringContainsString('example/repo#42 (abc): Es wurde kein Commit erstellt.', $pending[0]['text']);
        $telegram = new FakeTelegram();
        $telegram->sendFailures[] = new TelegramApiException('sendMessage', 'boom');
        try {
            (new NotificationDispatcher($this->store, $telegram, 100))->dispatch($pending[0]);
            self::fail('Expected a delivery failure');
        } catch (TelegramApiException) {
            self::assertSame($pending, $this->store->unsentNotifications());
        }
        $this->store->disconnect();
        $this->store = new Store($this->dir);
        (new NotificationDispatcher($this->store, $telegram, 100))->dispatch($this->store->unsentNotifications()[0]);
        foreach ([['a', 'b'], ['a', 'c']] as $ids) {
            $token = $this->finishFix($id, $ids);
            self::assertTrue($this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, $token, 107));
        }
        self::assertCount(1, $this->store->unsentNotifications());
        self::assertStringContainsString('No commit was made.', $this->store->unsentNotifications()[0]['text']);
    }

    public function testReviewReminderExcludesEmptyCiCommittedAndMismatchedHeads(): void
    {
        $id = $this->publishedJob();
        $token = $this->finishFix($id, []);
        self::assertTrue($this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, $token, 107));
        self::assertSame([], $this->store->unsentNotifications());

        // Keep valid evidence and a matching head to isolate the insert's committed guard.
        $token = $this->finishFix($id, ['a']);
        $pdo = new \PDO('sqlite:'.$this->store->path());
        $pdo->prepare("UPDATE coder_jobs SET diagnostics = json_set(diagnostics, '$.local_commit.committed', json('true')) WHERE id = ?")
            ->execute([$id]);
        self::assertTrue($this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, $token, 107));
        self::assertSame([], $this->store->unsentNotifications());

        $token = $this->finishFix($id, ['a'], committed: true, head: 'def');
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $token, 107));
        self::assertSame([], $this->store->unsentNotifications());

        $token = $this->finishFix($id, ['a'], 'ci', head: 'def');
        self::assertTrue($this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, $token, 107));
        self::assertSame([], $this->store->unsentNotifications());

        $token = $this->finishFix($id, ['a'], head: 'ghi');
        self::assertTrue($this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, $token, 107));
        self::assertSame([], $this->store->unsentNotifications());
    }

    public function testResumeDropsPendingRemindersButRetainsDeliveredKeys(): void
    {
        $id = $this->publishedJob();
        foreach (['a', 'b'] as $finding) {
            $token = $this->finishFix($id, [$finding]);
            self::assertTrue($this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, $token, 107));
        }
        $pending = $this->store->unsentNotifications();
        self::assertCount(2, $pending);
        self::assertTrue($this->store->markNotificationSent($pending[0]['id'], 108));
        $pdo = new \PDO('sqlite:'.$this->store->path());
        $pdo->prepare("UPDATE coder_jobs SET state = 'failed' WHERE id = ?")->execute([$id]);
        self::assertTrue($this->store->resumeJob($id, 109));
        self::assertSame([], $this->store->unsentNotifications());
        $statement = $pdo->query('SELECT id FROM coder_notifications WHERE review_key IS NOT NULL');
        self::assertNotFalse($statement);
        self::assertSame([$pending[0]['id']], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testEpicDoesNotQueueReviewReminder(): void
    {
        $id = $this->publishedJob(Store::SOURCE_EPIC);
        $token = $this->finishFix($id, ['a']);
        self::assertTrue($this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, $token, 107));
        self::assertSame([], $this->store->unsentNotifications());
    }

    public function testReminderInsertFailureRollsBackMarkerConsumption(): void
    {
        $id = $this->publishedJob();
        $token = $this->finishFix($id, ['a']);
        $pdo = new \PDO('sqlite:'.$this->store->path());
        $pdo->exec("CREATE TRIGGER reject_notice BEFORE INSERT ON coder_notifications BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        try {
            $this->store->transitionNoCommitFixRunToWaitingCiReview($id, 1, $token, 107);
            self::fail('Expected a rollback');
        } catch (\PDOException) {
            self::assertSame(Store::AWAITING_ACTION, $this->job($id)['state']);
            self::assertArrayHasKey('local_commit', $this->job($id)['diagnostics']);
            self::assertSame([], $this->store->unsentNotifications());
        }
    }

    public function testRequestedFixRunIsReleasableByItsOwningWorkerAndNotReconciled(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        // The controller requests a fix run (waiting_ci_review -> running) with durable evidence ids.
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha',
            ['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'],
            ['ci' => ['classification' => 'regression']], 'Coder CI: regression', 104,
        ));
        $job = $this->job($id);
        self::assertSame(Store::RUNNING, $job['state']);
        self::assertTrue($job['fix_run_requested']);
        self::assertSame('head-sha', $job['fix_run_head']);
        self::assertSame('head-sha', $job['fix_run_base_head'], 'The base head is the head the job had when the run was requested.');
        self::assertSame(['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'], $job['fix_run_evidence']);
        self::assertSame(1, $job['fix_run_base_generation'], 'The request captures the lease generation it had when it was requested.');

        // Worker recovery must not reconcile a requested fix run: the owning worker re-leases it.
        self::assertSame([], $this->store->reconcileExpiredLeases(120));
        self::assertSame(Store::RUNNING, $this->job($id)['state']);

        $released = $this->store->assignFixRun(1, 20, 121);
        self::assertNotNull($released);
        self::assertSame($id, $released['job_id']);
        self::assertSame(1, $released['worker_id']);
        self::assertSame(2, $released['lease_generation']);
        self::assertSame(Store::STARTING, $this->job($id)['state']);
        $worker = $this->store->worker(1);
        self::assertNotNull($worker);
        self::assertSame($id, $worker['active_job_id']);

        // A live fix-run lease is not re-leased by its owning worker: a second activation must not kill
        // a running engine. Only once the lease expires (a crash in `starting`) is it re-leasable.
        self::assertNull($this->store->assignFixRun(1, 20, 122), 'A live fix-run lease must not be re-leased.');
        self::assertSame(Store::STARTING, $this->job($id)['state']);
        self::assertSame(2, $this->job($id)['lease_generation']);
        $again = $this->store->assignFixRun(1, 20, 142);
        self::assertNotNull($again);
        self::assertSame(3, $again['lease_generation']);
        self::assertSame(Store::STARTING, $this->job($id)['state']);
    }

    public function testEpicFixRunSucceedsOnAnEpicJobWithoutWaitingCiOrControllerIdentity(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/issue-7', 7, diagnostics: ['epic' => 'epic', 'task' => 'a#7'], source: Store::SOURCE_EPIC);
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', now: 101));
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 102));

        // The job is `running` (not `waiting_ci_review`) and carries no controller identity: the epic
        // fix-run request still succeeds, because it has neither precondition.
        self::assertTrue($this->store->requestEpicFixRun(
            $id, 'head-sha',
            ['kind' => 'epic', 'head' => 'head-sha'],
            ['epic' => 'epic', 'task' => 'a#7', 'epic_review' => ['verdict' => 'request_changes', 'head' => 'head-sha']],
            'Epic review: request_changes', 103,
        ));
        $job = $this->job($id);
        self::assertSame(Store::RUNNING, $job['state']);
        self::assertTrue($job['fix_run_requested']);
        self::assertSame('head-sha', $job['fix_run_head']);
        self::assertSame('head-sha', $job['fix_run_base_head']);
        self::assertSame(['kind' => 'epic', 'head' => 'head-sha'], $job['fix_run_evidence']);

        // The epic fix run reuses the worker's durable fix-run machinery: it is re-leased, never reconciled.
        self::assertSame([], $this->store->reconcileExpiredLeases(120));
        $released = $this->store->assignFixRun(1, 20, 121);
        self::assertNotNull($released);
        self::assertSame($id, $released['job_id']);
    }

    public function testEpicFixRunRejectsAStandaloneJob(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/issue-7', 7);
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));

        self::assertFalse($this->store->requestEpicFixRun(
            $id, 'head-sha', ['kind' => 'epic', 'head' => 'head-sha'], [], null, 102,
        ));
        self::assertFalse($this->job($id)['fix_run_requested']);
    }

    public function testLiveFixRunLeaseIsNotReleasableByItsOwningWorker(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha', ['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));

        // The owning worker activates the fix run (a fresh generation) and moves it to running.
        $first = $this->store->assignFixRun(1, 300, 110);
        self::assertNotNull($first);
        self::assertSame(2, $first['lease_generation']);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $first['lease_token'], 111));

        // A second activation with the same worker id must not steal the live lease, or it would kill a
        // running engine whose first token no longer heartbeats.
        self::assertNull($this->store->assignFixRun(1, 300, 110), 'A live fix-run lease is not re-leased by its owning worker.');
        self::assertSame(Store::RUNNING, $this->job($id)['state']);
        self::assertSame(2, $this->job($id)['lease_generation']);
        self::assertTrue($this->store->heartbeat($id, 1, $first['lease_token'], 300, 111), 'The live lease still belongs to the first activation.');
    }

    public function testFixRunLeaseRequiresTheLeasableFlagAndTheOwningWorker(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha', ['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));
        self::assertTrue($this->job($id)['fix_run_requested']);

        // A released fix run is re-acquired by a free worker; its live lease is then not stealable by
        // a different worker until it expires.
        $first = $this->store->assignFixRun(1, 20, 105);
        self::assertNotNull($first, 'A released fix run is re-acquired by a free worker.');
        self::assertSame(1, $first['worker_id']);
        self::assertNull($this->store->assignFixRun(2, 20, 106), 'A non-expired fix-run lease held by one worker cannot be leased by a different worker.');
        self::assertSame(Store::STARTING, $this->job($id)['state']);

        // A running job without the leasable flag is not leased, and is reconciled normally.
        $other = $this->store->enqueue('example/repo', 'coder/plain');
        $otherLease = $this->store->assign(2, 20, 100);
        self::assertNotNull($otherLease);
        self::assertTrue($this->store->transition($other, Store::RUNNING, 2, $otherLease['lease_token'], 101));
        self::assertFalse($this->job($other)['fix_run_requested']);
        self::assertNull($this->store->assignFixRun(2, 20, 105), 'A running job without the leasable flag is not leased.');
        self::assertSame([$other], $this->store->reconcileExpiredLeases(120), 'A non-fix-run running job is still reconciled.');
    }

    public function testStaleHeadFixRunIsConsumedWithoutALease(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'new-head', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        // Requested against an older head; the job has since moved on.
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'old-head', ['kind' => 'ci', 'event_key' => 'ci:regression:1:old-head:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));

        self::assertNull($this->store->assignFixRun(1, 20, 105), 'A stale-head fix run must not start.');
        $job = $this->job($id);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        self::assertFalse($job['fix_run_requested']);
        self::assertSame('regression', $job['diagnostics']['ci']['classification'] ?? null, 'The recorded evidence stays.');
    }

    public function testExpiredFixRunLeaseIsTakenOverByAnyFreeWorker(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha', ['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));

        // The owning worker activates the run, then crashes before completing it.
        $first = $this->store->assignFixRun(1, 20, 105);
        self::assertNotNull($first, 'The owning worker activates the fix run.');
        self::assertSame(2, $first['lease_generation']);

        // After the owning worker crashes, its lease expires and a different free worker takes the run over.
        $taken = $this->store->assignFixRun(2, 20, 200);
        self::assertNotNull($taken, 'An expired fix-run lease must be taken over by any free worker.');
        self::assertSame($id, $taken['job_id']);
        self::assertSame(2, $taken['worker_id']);
        self::assertSame(3, $taken['lease_generation']);
        self::assertSame(Store::STARTING, $this->job($id)['state']);
        self::assertSame(2, $this->job($id)['worker_id']);
        $oldWorker = $this->store->worker(1);
        self::assertNotNull($oldWorker);
        self::assertNull($oldWorker['active_job_id'], 'The old worker slot is released.');
        $newWorker = $this->store->worker(2);
        self::assertNotNull($newWorker);
        self::assertSame($id, $newWorker['active_job_id'], 'The new worker slot points at the job.');
    }

    public function testReleasedFixRunIsReacquiredByAFreeWorker(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha', ['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));
        self::assertNull($this->job($id)['worker_id'], 'The released fix run has no worker slot.');

        // A free worker other than the one that originally held the job re-acquires the released run.
        $reacquired = $this->store->assignFixRun(2, 20, 105);
        self::assertNotNull($reacquired, 'A released fix run must be re-acquired by a free worker.');
        self::assertSame($id, $reacquired['job_id']);
        self::assertSame(2, $reacquired['worker_id']);
        self::assertSame(2, $reacquired['lease_generation']);
        self::assertSame(Store::STARTING, $this->job($id)['state']);
        self::assertSame(2, $this->job($id)['worker_id']);
        self::assertSame($id, $this->worker(2)['active_job_id'], 'The re-acquiring worker captures the slot itself.');
    }

    public function testReleasedFixRunDoesNotStealABusyWorkersSlot(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha', ['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));
        self::assertNull($this->job($id)['worker_id']);

        // Worker 2 is busy with another job, so the released fix run must not steal its slot.
        $other = $this->store->enqueue('example/repo', 'coder/busy');
        $otherLease = $this->store->assign(2, 20, 100);
        self::assertNotNull($otherLease);

        self::assertNull($this->store->assignFixRun(2, 20, 105), 'A released fix run must not steal a busy worker\'s slot.');
        self::assertNull($this->job($id)['worker_id'], 'The released fix run stays unassigned.');
        self::assertSame($other, $this->worker(2)['active_job_id'], 'The busy worker keeps its slot.');
    }

    public function testReleasedFixRunWithAStaleHeadIsConsumedWithoutALease(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'new-head', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        // Requested against an older head while the job has since moved on, and its slot is released.
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'old-head', ['kind' => 'ci', 'event_key' => 'ci:regression:1:old-head:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));
        self::assertNull($this->job($id)['worker_id']);

        self::assertNull($this->store->assignFixRun(2, 20, 105), 'A stale-head fix run must not start on re-acquisition.');
        $job = $this->job($id);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'], 'The stale-head guard returns the job to waiting_ci_review.');
        self::assertFalse($job['fix_run_requested']);
        self::assertNull($job['fix_run_head']);
        self::assertSame('regression', $job['diagnostics']['ci']['classification'] ?? null, 'The recorded evidence stays.');
    }

    public function testFixRunResumeAfterItsOwnCommitIsNotStale(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha', ['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));
        $fixRunLease = $this->store->assignFixRun(1, 20, 105);
        self::assertNotNull($fixRunLease);

        // The fix run commits its own fix (advancing current_head) and crashes before AWAITING_ACTION.
        self::assertTrue($this->store->updateContext($id, 1, $fixRunLease['lease_token'], currentHead: 'fix-head-sha', diagnostics: [
            'prompt' => 'Fix', 'local_commit' => ['head' => 'fix-head-sha', 'committed' => true],
        ], now: 106));

        // A different worker resumes after the lease expires; the run's own commit is not a stale head.
        $resumed = $this->store->assignFixRun(2, 20, 200);
        self::assertNotNull($resumed, 'The fix run must resume after its own commit, not be discarded as stale.');
        self::assertSame($id, $resumed['job_id']);
        self::assertSame(2, $resumed['worker_id']);
        self::assertSame(Store::STARTING, $this->job($id)['state']);
        self::assertTrue($this->job($id)['fix_run_requested']);
    }

    public function testRecordingANewPublicationRequestClearsTheFixRunRequest(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha', ['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));
        $fixRunLease = $this->store->assignFixRun(1, 20, 105);
        self::assertNotNull($fixRunLease);
        // The fix run finishes with a new local publication request.
        self::assertTrue($this->store->updateContext($id, 1, $fixRunLease['lease_token'], currentHead: 'new-head-sha', diagnostics: [
            'prompt' => 'Fix', 'local_result' => ['kind' => 'publication_request'],
        ], now: 106));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $fixRunLease['lease_token'], 107));
        $job = $this->job($id);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertFalse($job['fix_run_requested']);
        self::assertNull($job['fix_run_head']);
        self::assertSame([], $job['fix_run_evidence']);
    }

    public function testExpiredLeaseRejectsCompletionFailureAndTransitionBeforeReconciliation(): void
    {
        $ids = [];
        foreach (['complete', 'fail', 'transition'] as $index => $operation) {
            $workerId = $index + 1;
            $this->store->registerWorker($workerId, 100);
            $id = $this->store->enqueue('example/repo', 'coder/expired-'.$operation, now: 100);
            $ids[] = $id;
            $lease = $this->store->assign($workerId, 10, 100);
            self::assertNotNull($lease);
            $before = $this->job($id);

            $updated = match ($operation) {
                'complete' => $this->store->complete($id, $workerId, $lease['lease_token'], now: 110),
                'fail' => $this->store->fail($id, $workerId, $lease['lease_token'], 'late failure', now: 110),
                'transition' => $this->store->transition($id, Store::RUNNING, $workerId, $lease['lease_token'], 110),
            };
            self::assertFalse($updated, "An expired lease cannot {$operation} a job before reconciliation.");
            self::assertSame($before, $this->job($id));
            self::assertSame($id, $this->worker($workerId)['active_job_id']);
        }

        self::assertSame($ids, $this->store->reconcileExpiredLeases(110));
    }

    public function testExpiredLeaseNeedsReconciliationAndOldTokenCannotTakeOver(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $id = $this->store->enqueue('example/repo', 'coder/expiry');
        $old = $this->store->assign(1, 10, 100);
        self::assertNotNull($old);

        self::assertFalse($this->store->heartbeat($id, 1, $old['lease_token'], 10, 110));
        self::assertSame([$id], $this->store->reconcileExpiredLeases(110));
        self::assertSame([$id], $this->store->reconcileExpiredLeases(111), 'Unfinished reconciliation must remain discoverable.');
        self::assertSame(Store::RECONCILING, $this->job($id)['state']);
        self::assertNull($this->job($id)['worker_id']);
        self::assertNull($this->worker(1)['active_job_id']);
        self::assertNull($this->store->assign(2, 10, 110), 'Reconciling is not assignable without requeue.');
        self::assertFalse($this->store->complete($id, 1, $old['lease_token'], [], 110));

        self::assertTrue($this->store->requeue($id, 111));
        $new = $this->store->assign(2, 10, 112);
        self::assertNotNull($new);
        self::assertSame(2, $new['lease_generation']);
        self::assertNotSame($old['lease_token'], $new['lease_token']);
        self::assertFalse($this->store->heartbeat($id, 1, $old['lease_token'], 10, 113));
        self::assertFalse($this->store->transition($id, Store::RUNNING, 1, $old['lease_token'], 113));
        self::assertFalse($this->store->fail($id, 1, $old['lease_token'], 'stale', [], 113));
        self::assertTrue($this->store->heartbeat($id, 2, $new['lease_token'], 10, 113));
    }

    public function testCompletionAndFailureReleaseCapacityAndNeverResurrectTerminalJobs(): void
    {
        $this->store->registerWorker(1);
        $done = $this->store->enqueue('example/repo', 'coder/done');
        $failed = $this->store->enqueue('example/repo', 'coder/failed');
        $doneLease = $this->store->assign(null, 30, 100);
        self::assertNotNull($doneLease);
        self::assertSame(1, $doneLease['worker_id']);
        self::assertTrue($this->store->complete($done, 1, $doneLease['lease_token'], ['result' => 'ok'], 110));
        self::assertSame(Store::DONE, $this->job($done)['state']);
        self::assertSame(['result' => 'ok'], $this->job($done)['diagnostics']);
        self::assertNull($this->worker(1)['active_job_id']);

        $failedLease = $this->store->assign(1, 30, 111);
        self::assertNotNull($failedLease);
        self::assertSame($failed, $failedLease['job_id']);
        self::assertTrue($this->store->updateContext(
            $failed,
            1,
            $failedLease['lease_token'],
            diagnostics: ['step' => 'test'],
            now: 112,
        ));
        self::assertTrue($this->store->fail($failed, 1, $failedLease['lease_token'], 'tests failed', now: 113));
        self::assertSame(Store::FAILED, $this->job($failed)['state']);
        self::assertSame('tests failed', $this->job($failed)['last_error']);
        self::assertSame(['step' => 'test'], $this->job($failed)['diagnostics']);
        self::assertFalse($this->store->requeue($done, 114));
        self::assertFalse($this->store->requeue($failed, 114));
        self::assertNull($this->store->assign(1, 30, 114));
        self::assertFalse($this->store->complete($done, 1, $doneLease['lease_token'], [], 115));
    }

    public function testCancellationIsDurableTerminalAndObservedAfterReload(): void
    {
        $this->store->registerWorker(5);
        $id = $this->store->enqueue('example/repo', 'coder/cancel');
        $lease = $this->store->assign(5, 30, 100);
        self::assertNotNull($lease);

        self::assertTrue($this->store->cancel($id, 105, 'blocked'));
        $reloaded = new Store($this->dir);
        $job = $reloaded->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertSame(['reason' => 'blocked', 'requested_at' => 105], $job['diagnostics']['cancellation']);
        self::assertTrue($job['cancellation_requested']);
        self::assertSame(105, $job['cancellation_requested_at']);
        self::assertSame(105, $job['cancelled_at']);
        $worker = $reloaded->worker(5);
        self::assertNotNull($worker);
        self::assertNull($worker['active_job_id']);
        self::assertFalse($reloaded->heartbeat($id, 5, $lease['lease_token'], 30, 106));
        self::assertFalse($reloaded->cancel($id, 107));
        self::assertNull($reloaded->assign(5, 30, 108));
        $reloaded->disconnect();
    }

    public function testTerminateEpicMarksAControllerOwnedJobDoneAndSchedulesCleanup(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/issue-7', 7, worktree: '/tmp/worktree-7', diagnostics: ['epic' => 'epic', 'task' => 'r#7'], source: Store::SOURCE_EPIC, now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertSame($id, $lease['job_id']);
        // The draft PR was published: the worker released its slot and the job is controller-owned.
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head', diagnostics: [
            'epic' => 'epic', 'task' => 'r#7', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));

        self::assertSame($id, $this->store->terminateEpic('example/repo', 7, Store::DONE, 110));

        $job = $this->job($id);
        self::assertSame(Store::DONE, $job['state']);
        self::assertNull($job['worker_id']);
        self::assertSame(110, $job['completed_at']);
        self::assertSame(110, $job['cleanup_scheduled_at'], 'A parked job with a worktree schedules cleanup.');
        self::assertSame('/tmp/worktree-7', $job['cleanup_path']);

        // A second terminate is a no-op: the job is already terminal.
        self::assertNull($this->store->terminateEpic('example/repo', 7, Store::DONE, 111));
    }

    public function testTerminateEpicCancelsAQueuedJobWithoutCleanup(): void
    {
        $queued = $this->store->enqueue('example/repo', 'coder/issue-8', 8, source: Store::SOURCE_EPIC, now: 120);
        self::assertSame($queued, $this->store->terminateEpic('example/repo', 8, Store::CANCELLED, 130));

        $job = $this->job($queued);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertTrue($job['cancellation_requested']);
        self::assertSame(130, $job['cancelled_at']);
        self::assertNull($job['cleanup_scheduled_at'], 'A job that never prepared a worktree schedules no cleanup.');
    }

    public function testTerminateEpicPreservesDoneForALiveJob(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/issue-9', 9, worktree: '/tmp/worktree-9', source: Store::SOURCE_EPIC, now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));
        $other = $this->store->enqueue('example/repo', 'coder/issue-10', 10, source: Store::SOURCE_EPIC, now: 102);

        self::assertSame($id, $this->store->terminateEpic('example/repo', 9, Store::DONE, 110));

        $job = $this->job($id);
        self::assertSame(Store::DONE, $job['state'], 'a merge outcome is preserved through worker reconciliation.');
        self::assertSame(1, $job['worker_id'], 'A live job keeps its worker_id so the worker reconciles the engine process.');
        self::assertNull($job['cleanup_scheduled_at'], 'A live job schedules no cleanup before the engine stops.');
        self::assertSame(['state' => 'done', 'reason' => 'merged', 'at' => 110], $job['diagnostics']['terminal']);
        self::assertSame(1, $this->worker(1)['active_job_id'], 'the worker slot stays reserved until the engine stops.');
        self::assertSame([$id], $this->store->pendingEpicTerminals(), 'the handoff is pending until the worker reconciles.');
        self::assertNull($this->store->assign(1, 300, 112), 'no reassignment before reconciliation.');

        // Worker reconciliation completes the handoff: free the slot and schedule cleanup.
        self::assertTrue($this->store->completeEpicTerminal($id, 120));
        $after = $this->job($id);
        self::assertSame(Store::DONE, $after['state']);
        self::assertSame([], $this->store->pendingEpicTerminals(), 'the handoff marker is cleared.');
        self::assertNull($this->worker(1)['active_job_id'], 'the slot is freed after reconciliation.');
        self::assertSame(120, $after['cleanup_scheduled_at'], 'cleanup is scheduled after reconciliation.');
        self::assertSame('/tmp/worktree-9', $after['cleanup_path']);
        // The freed worker takes the next queued job.
        $next = $this->store->assign(1, 300, 113);
        self::assertNotNull($next);
        self::assertSame($other, $next['job_id']);
    }

    public function testTerminateEpicCancelsALiveJob(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/issue-9', 9, worktree: '/tmp/worktree-9', source: Store::SOURCE_EPIC, now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));

        self::assertSame($id, $this->store->terminateEpic('example/repo', 9, Store::CANCELLED, 110));

        $job = $this->job($id);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertTrue($job['cancellation_requested']);
        self::assertSame(110, $job['cancelled_at']);
        self::assertSame(1, $job['worker_id'], 'A live job keeps its worker_id so the worker reconciles the engine process.');
        self::assertNull($job['cleanup_scheduled_at'], 'A live job schedules no cleanup before the engine stops.');
        self::assertSame(1, $this->worker(1)['active_job_id'], 'the worker slot stays reserved until the engine stops.');

        self::assertTrue($this->store->completeEpicTerminal($id, 120));
        $after = $this->job($id);
        self::assertSame(Store::CANCELLED, $after['state']);
        self::assertNull($this->worker(1)['active_job_id'], 'the slot is freed after reconciliation.');
        self::assertSame(120, $after['cleanup_scheduled_at'], 'cleanup is scheduled after reconciliation.');
    }

    public function testPendingEpicTerminalIsRecoverableAfterWorkerDeath(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/issue-9', 9, worktree: '/tmp/worktree-9', source: Store::SOURCE_EPIC, now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));
        $other = $this->store->enqueue('example/repo', 'coder/issue-10', 10, source: Store::SOURCE_EPIC, now: 102);

        self::assertSame($id, $this->store->terminateEpic('example/repo', 9, Store::DONE, 110));

        // The worker died before completing the handoff. A restarted worker re-registers its
        // identity and reconciles expired leases; neither frees the reserved slot.
        $restarted = new Store($this->dir);
        try {
            $restarted->registerWorker(1, 999);
            self::assertSame([], $restarted->reconcileExpiredLeases(999), 'a done job is not an expired lease.');
            self::assertSame([$id], $restarted->pendingEpicTerminals(), 'the pending handoff survives a restart.');
            self::assertNull($restarted->assign(1, 300, 999), 'the reserved slot is not reassigned before recovery.');

            // The restarted worker's recovery reconciles the process and completes the handoff.
            self::assertTrue($restarted->completeEpicTerminal($id, 1000));
            self::assertSame([], $restarted->pendingEpicTerminals());
            $after = $restarted->job($id);
            self::assertNotNull($after);
            $worker = $restarted->worker(1);
            self::assertNotNull($worker);
            self::assertNull($worker['active_job_id'], 'the slot is freed after recovery.');
            self::assertSame(1000, $after['cleanup_scheduled_at'], 'cleanup is scheduled after recovery.');
            $next = $restarted->assign(1, 300, 1001);
            self::assertNotNull($next);
            self::assertSame($other, $next['job_id']);
        } finally {
            $restarted->disconnect();
        }
    }

    public function testCompleteEpicTerminalIsANoOpWithoutARequestedTerminal(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/issue-9', 9, worktree: '/tmp/worktree-9', source: Store::SOURCE_EPIC, now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));

        self::assertFalse($this->store->completeEpicTerminal($id, 110), 'a job without a requested epic terminal is not handed off.');
        self::assertSame(1, $this->worker(1)['active_job_id']);
        self::assertNull($this->job($id)['cleanup_scheduled_at']);
    }

    public function testTerminateEpicDoesNotReleaseAConcurrentlyAssignedWorker(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/issue-9', 9, worktree: '/tmp/worktree-9', source: Store::SOURCE_EPIC, now: 100);

        // assign() and terminateEpic() race: whichever wins, a leased worker is never silently
        // released or cleaned up under by the terminal transition.
        $results = $this->concurrently([
            fn (): ?array => (new Store($this->dir))->assign(1, 300, 100),
            fn (): ?int => (new Store($this->dir))->terminateEpic('example/repo', 9, Store::CANCELLED, 100),
        ]);

        $job = $this->job($id);
        self::assertSame(Store::CANCELLED, $job['state']);
        if ($results[0] !== null) {
            // assign() won the lease: terminateEpic() must have observed the live state and kept the
            // worker assignment, never releasing or cleaning up a worker it did not see.
            self::assertSame(1, $job['worker_id'], 'A concurrently leased worker keeps its assignment.');
            self::assertNull($job['cleanup_scheduled_at'], 'A concurrently leased worker schedules no cleanup.');
        } else {
            self::assertNull($job['worker_id']);
        }
    }

    public function testTerminateEpicLeavesStandaloneJobsAndQueuedWorktreesAlone(): void
    {
        // A standalone job is never matched by the epic terminal transition.
        $standalone = $this->store->enqueue('example/repo', 'coder/issue-9', 9, source: Store::SOURCE_STANDALONE, now: 100);
        self::assertNull($this->store->terminateEpic('example/repo', 9, Store::CANCELLED, 110));
        self::assertSame(Store::QUEUED, $this->job($standalone)['state']);

        // A queued epic job has no worktree yet: the transition succeeds but schedules no cleanup.
        $queued = $this->store->enqueue('example/repo', 'coder/issue-10', 10, source: Store::SOURCE_EPIC, now: 120);
        self::assertSame($queued, $this->store->terminateEpic('example/repo', 10, Store::CANCELLED, 130));
        $job = $this->job($queued);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertNull($job['cleanup_scheduled_at'], 'A job that never prepared a worktree schedules no cleanup.');
    }

    public function testTerminateEpicRejectsAnUnknownState(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store->terminateEpic('example/repo', 7, Store::FAILED);
    }

    public function testUnprojectedEpicFailureAndProjectionAreOneShot(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/issue-11', 11, diagnostics: ['epic' => 'epic', 'task' => 'r#11', 'failure' => ['reason' => 'engine exploded']], source: Store::SOURCE_EPIC, now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine exploded', null, 110));

        $failed = $this->store->unprojectedEpicFailure('example/repo', 11);
        self::assertNotNull($failed);
        self::assertSame($id, $failed['id']);
        self::assertSame('engine exploded', $failed['diagnostics']['failure']['reason']);
        self::assertSame('engine exploded', $failed['last_error']);

        // Once projected, the failure is no longer returned and is never projected twice.
        self::assertTrue($this->store->projectEpicFailure($id, 120));
        self::assertNull($this->store->unprojectedEpicFailure('example/repo', 11));
        self::assertFalse($this->store->projectEpicFailure($id, 121), 'Projection is exactly once.');
    }

    public function testUnprojectedEpicFailureSkipsStandaloneAndSupersededJobs(): void
    {
        $this->store->registerWorker(1);
        // A standalone failed job is never matched.
        $standalone = $this->store->enqueue('example/repo', 'coder/issue-12', 12, source: Store::SOURCE_STANDALONE, now: 120);
        $lease = $this->store->assign(1, 300, 120);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($standalone, 1, $lease['lease_token'], 'standalone failed', null, 130));
        self::assertNull($this->store->unprojectedEpicFailure('example/repo', 12));

        // A failed epic job that is no longer the latest (a newer epic job exists) is not projected.
        $failed = $this->store->enqueue('example/repo', 'coder/issue-13', 13, source: Store::SOURCE_EPIC, now: 140);
        $lease2 = $this->store->assign(1, 300, 140);
        self::assertNotNull($lease2);
        self::assertTrue($this->store->fail($failed, 1, $lease2['lease_token'], 'old failure', null, 150));
        $this->store->enqueue('example/repo', 'coder/issue-13', 13, source: Store::SOURCE_EPIC, now: 160);
        self::assertNull($this->store->unprojectedEpicFailure('example/repo', 13));
    }

    public function testProcessedKeysAreIdempotentAndRetriesAndDisputesAreExplicitRows(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/events');
        self::assertTrue($this->store->recordProcessedEvent('example/repo', 'delivery-1', $id, 10));
        self::assertFalse($this->store->recordProcessedEvent('example/repo', 'delivery-1', $id, 11));
        self::assertTrue($this->store->recordProcessedEvent('example/other', 'delivery-1', null, 12));
        self::assertSame(['delivery-1'], $this->store->processedEventKeys($id));

        $retry = $this->store->recordRetry($id, 'transient failure', ['head' => 'abc'], 20);
        $dispute = $this->store->recordDispute($id, 'ownership disputed', ['worker' => 3], 21);
        self::assertSame(1, $retry);
        self::assertSame(2, $dispute);
        self::assertSame(Store::QUEUED, $this->job($id)['state']);
        self::assertSame(1, $this->job($id)['retry_count']);
        self::assertSame(1, $this->job($id)['dispute_count']);
        $events = $this->store->events($id);
        self::assertSame(['retry', 'dispute'], array_column($events, 'kind'));
        self::assertSame(['head' => 'abc'], $events[0]['payload']);
        self::assertSame(['worker' => 3], $events[1]['payload']);
    }

    public function testAtomicIntakeDeduplicatesJobsAndPersistsPollingCursors(): void
    {
        $id = $this->store->enqueueIntake('example/repo', 'issue:7:event:99', 'coder/issue-7', 7, ['prompt' => 'Implement'], 10);

        self::assertSame(1, $id);
        self::assertNull($this->store->enqueueIntake('example/repo', 'issue:7:event:99', 'coder/issue-7', 7, ['prompt' => 'Duplicate'], 11));
        self::assertCount(1, $this->store->jobs());
        self::assertSame(['issue:7:event:99'], $this->store->processedEventKeys($id));
        self::assertSame('Implement', $this->store->job($id)['diagnostics']['prompt'] ?? null);
        self::assertNull($this->store->enqueueIntake('example/repo', 'issue:7:event:100', 'coder/issue-7', 7, ['prompt' => 'Re-label'], 11));
        self::assertCount(1, $this->store->jobs());
        self::assertSame(['issue:7:event:99'], $this->store->processedEventKeys($id));
        self::assertNotNull($this->store->enqueueIntake('example/other', 'issue:7:event:100', 'coder/issue-7', 7, ['prompt' => 'Other repository'], 11));

        $this->store->saveIntakeCursor('example/repo', 17, 12, page: 3);
        $this->store->saveIntakeSchedule('example/repo', 12);
        $this->store->reconnect();

        self::assertSame(['issue_number' => 17, 'page' => 3], $this->store->intakeCursor('example/repo'));
        self::assertSame('example/repo', $this->store->intakeSchedule());
        self::assertSame(['issue_number' => 0, 'page' => 1], $this->store->intakeCursor('example/other'));
    }

    public function testConcurrentRelabelsCannotCreateTwoActiveJobsForOneIssue(): void
    {
        $operations = array_map(fn (int $eventId): \Closure => function () use ($eventId): ?int {
            $store = new Store($this->dir);

            return $store->enqueueIntake('example/repo', 'issue:7:event:'.$eventId, 'coder/issue-7', 7, ['prompt' => 'Implement'], 100);
        }, [91, 92]);

        $results = $this->concurrently($operations);

        self::assertCount(1, array_filter($results, is_int(...)));
        self::assertCount(1, $this->store->jobs());
        self::assertCount(1, $this->store->processedEventKeys($this->store->jobs()[0]['id']));
    }

    public function testConcurrentProcessesCannotLeaseOneJobToTwoWorkers(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $id = $this->store->enqueue('example/repo', 'coder/race');

        $results = $this->concurrentAssignments([1, 2]);
        $won = array_values(array_filter($results, static fn (array $result): bool => $result['lease'] !== null));

        self::assertCount(1, $won, 'Exactly one process must win the queued job.');
        $winningLease = $won[0]['lease'];
        self::assertSame($id, $winningLease['job_id']);
        self::assertSame($winningLease['worker_id'], $this->job($id)['worker_id']);
        self::assertSame(1, $this->job($id)['lease_generation']);
        self::assertCount(1, array_filter($this->store->workers(), static fn (array $worker): bool => $worker['active_job_id'] !== null));
    }

    public function testConcurrentProcessesCannotExceedOneJobWorkerCapacity(): void
    {
        $this->store->registerWorker(1);
        $this->store->enqueue('example/repo', 'coder/first');
        $this->store->enqueue('example/repo', 'coder/second');

        $results = $this->concurrentAssignments([1, 1]);
        $won = array_values(array_filter($results, static fn (array $result): bool => $result['lease'] !== null));

        self::assertCount(1, $won, 'A free worker wins once; the competing process sees no capacity.');
        self::assertCount(1, $this->store->jobs(Store::STARTING));
        self::assertCount(1, $this->store->jobs(Store::QUEUED));
    }

    public function testGlobalConcurrencyLimitRefusesAssignmentBeyondTheCeiling(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $this->store->enqueue('example/repo', 'coder/one');
        $this->store->enqueue('example/repo', 'coder/two');

        $first = $this->store->assign(1, 30, 100, globalLimit: 1);
        self::assertNotNull($first, 'The first job is admitted within the global limit.');

        // A free worker is available, but the global limit already admits one active job.
        self::assertNull($this->store->assign(2, 30, 100, globalLimit: 1), 'The global limit blocks a second active job.');
        self::assertCount(1, $this->store->jobs(Store::STARTING));
        self::assertCount(1, $this->store->jobs(Store::QUEUED));
    }

    public function testPerRepositoryConcurrencyLimitAdmitsIndependentRepositories(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $this->store->enqueue('example/one', 'coder/one');
        $this->store->enqueue('example/one', 'coder/two');
        $this->store->enqueue('example/two', 'coder/three');

        $first = $this->store->assign(1, 30, 100, repositoryLimit: 1);
        self::assertNotNull($first);
        self::assertSame('example/one', $this->job($first['job_id'])['repository']);

        // The second job of the same repository is blocked, but the independent repository is admitted.
        $other = $this->store->assign(2, 30, 100, repositoryLimit: 1);
        self::assertNotNull($other, 'An independent repository is admitted within its own per-repository limit.');
        self::assertSame('example/two', $this->job($other['job_id'])['repository']);
        self::assertCount(1, $this->store->jobs(Store::QUEUED), 'The second job of example/one stays queued.');
    }

    public function testWaitingControllerOwnedJobsDoNotCountAgainstTheRepositoryLimit(): void
    {
        $this->store->registerWorker(1);
        $first = $this->store->enqueue('example/repo', 'coder/a');
        $second = $this->store->enqueue('example/repo', 'coder/b');
        $third = $this->store->enqueue('example/repo', 'coder/c');

        // The first job runs, records a publication request and becomes controller-owned (no worker,
        // no engine): it must stop counting against the per-repository limit.
        $lease = $this->store->assign(1, 20, 100, repositoryLimit: 1);
        self::assertNotNull($lease);
        self::assertSame($first, $lease['job_id']);
        self::assertTrue($this->store->updateContext($first, 1, $lease['lease_token'], currentHead: 'head-a', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($first, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        self::assertSame(Store::AWAITING_ACTION, $this->job($first)['state']);

        $next = $this->store->assign(1, 20, 103, repositoryLimit: 1);
        self::assertNotNull($next, 'An awaiting_action job must not block the next assignment under the per-repository limit.');
        self::assertSame($second, $next['job_id']);

        // The second job then waits for CI/review; the third must still be admitted.
        self::assertTrue($this->store->updateContext($second, 1, $next['lease_token'], currentHead: 'head-b', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 104));
        self::assertTrue($this->store->transition($second, Store::AWAITING_ACTION, 1, $next['lease_token'], 105));
        $controller = $this->store->controllerLease($second, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($second, 1, $controller['token'], 106));
        self::assertSame(Store::WAITING_CI_REVIEW, $this->job($second)['state']);

        $thirdLease = $this->store->assign(1, 20, 107, repositoryLimit: 1);
        self::assertNotNull($thirdLease, 'A waiting_ci_review job must not block the next assignment under the per-repository limit.');
        self::assertSame($third, $thirdLease['job_id']);
    }

    public function testConcurrentDispatchNeverExceedsTheGlobalLimit(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $this->store->registerWorker(3);
        $this->store->enqueue('example/repo', 'coder/one');
        $this->store->enqueue('example/repo', 'coder/two');
        $this->store->enqueue('example/repo', 'coder/three');

        $results = $this->concurrentAssignments([1, 2, 3], globalLimit: 2);
        $won = array_values(array_filter($results, static fn (array $result): bool => $result['lease'] !== null));

        self::assertCount(2, $won, 'The transactional global limit admits exactly two jobs under simultaneous dispatch.');
        self::assertCount(2, $this->store->jobs(Store::STARTING));
        self::assertCount(1, $this->store->jobs(Store::QUEUED));
    }

    public function testConcurrentDispatchNeverExceedsThePerRepositoryLimit(): void
    {
        $this->store->registerWorker(1);
        $this->store->registerWorker(2);
        $this->store->registerWorker(3);
        $this->store->enqueue('example/one', 'coder/one');
        $this->store->enqueue('example/one', 'coder/two');
        $this->store->enqueue('example/two', 'coder/three');

        $results = $this->concurrentAssignments([1, 2, 3], repositoryLimit: 1);
        $won = array_values(array_filter($results, static fn (array $result): bool => $result['lease'] !== null));

        self::assertCount(2, $won, 'Each repository admits at most one job under simultaneous dispatch.');
        $startingRepos = array_map(fn (int $id): string => (string) $this->job($id)['repository'], array_column($this->store->jobs(Store::STARTING), 'id'));
        self::assertSame(['example/one', 'example/two'], $startingRepos, 'No repository is oversubscribed.');
        self::assertCount(1, $this->store->jobs(Store::QUEUED));
    }

    public function testHeartbeatExpiryCancellationAndReloadAcrossProcessTermination(): void
    {
        $this->store->registerWorker(9);
        $id = $this->store->enqueue('example/repo', 'coder/process');
        $results = $this->concurrentAssignments([9]);
        $lease = $results[0]['lease'];
        self::assertNotNull($lease);

        $heartbeat = $this->inProcess(function () use ($id, $lease): array {
            $store = new Store($this->dir);
            $ok = $store->heartbeat($id, 9, $lease['lease_token'], 50, 105);
            $updated = $store->updateContext(
                $id,
                9,
                $lease['lease_token'],
                currentHead: 'head-after-restart',
                sessionId: 'session-after-restart',
                worktree: '/tmp/worktree-after-restart',
                diagnostics: ['step' => 'persisted'],
                progress: 'Checkpoint persisted',
                now: 105,
            );
            $store->recordRetry($id, 'retry after restart', ['source' => 'process'], 106);
            $store->recordDispute($id, 'dispute after restart', ['source' => 'process'], 107);
            $store->recordProcessedEvent('example/repo', 'process-event', $id, 108);
            $store->disconnect();

            return [
                'ok' => $ok,
                'updated' => $updated,
                'job' => $store->job($id) ?? throw new \RuntimeException('The assigned job disappeared.'),
                'events' => $store->events($id),
            ];
        });
        self::assertTrue($heartbeat['ok']);
        self::assertTrue($heartbeat['updated']);
        self::assertSame(155, $heartbeat['job']['lease_expires_at']);
        self::assertSame('head-after-restart', $heartbeat['job']['current_head']);
        self::assertSame('session-after-restart', $heartbeat['job']['session_id']);
        self::assertSame('/tmp/worktree-after-restart', $heartbeat['job']['worktree']);
        self::assertSame(['step' => 'persisted'], $heartbeat['job']['diagnostics']);
        self::assertSame('Checkpoint persisted', $heartbeat['job']['progress']);
        self::assertSame(1, $heartbeat['job']['retry_count']);
        self::assertSame(1, $heartbeat['job']['dispute_count']);
        self::assertCount(2, $heartbeat['events']);
        self::assertSame(['process-event'], $this->store->processedEventKeys($id));

        $expired = $this->inProcess(function () use ($id): array {
            $store = new Store($this->dir);

            return ['ids' => $store->reconcileExpiredLeases(155), 'job' => $store->job($id) ?? throw new \RuntimeException('The reconciled job disappeared.')];
        });
        self::assertSame([$id], $expired['ids']);
        self::assertSame(Store::RECONCILING, $expired['job']['state']);

        self::assertTrue($this->store->requeue($id, 156));
        $cancelled = $this->inProcess(function () use ($id): array {
            $store = new Store($this->dir);
            $store->cancel($id, 157);
            $store->disconnect();

            return $store->job($id) ?? throw new \RuntimeException('The cancelled job disappeared.');
        });
        self::assertSame(Store::CANCELLED, $cancelled['state']);
        self::assertTrue($cancelled['cancellation_requested']);
        self::assertSame(1, $cancelled['retry_count']);
        self::assertSame(1, $cancelled['dispute_count']);
        self::assertSame(['process-event'], $this->store->processedEventKeys($id));
    }

    public function testBusyLocalLockCanReleaseFreshLeaseForAnotherAttempt(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/lock-release', now: 100);
        $lease = $this->store->assign(1, 30, 100);
        self::assertNotNull($lease);

        self::assertTrue($this->store->releaseLease($id, 1, $lease['lease_token'], 101));
        self::assertSame(Store::QUEUED, $this->job($id)['state']);
        self::assertNull($this->job($id)['worker_id']);
        self::assertNull($this->worker(1)['active_job_id']);
        self::assertFalse($this->store->complete($id, 1, $lease['lease_token'], [], 102));

        $next = $this->store->assign(1, 30, 103);
        self::assertNotNull($next);
        self::assertSame(2, $next['lease_generation']);
    }

    public function testFailedReconciliationIsTerminalAndRetainsDiagnostics(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/reconcile-failure', diagnostics: ['run_id' => 'old'], now: 100);
        $lease = $this->store->assign(1, 10, 100);
        self::assertNotNull($lease);
        $this->store->reconcileExpiredLeases(110);

        self::assertTrue($this->store->failReconciliation($id, 'Unexpected commit author.', 111));
        $job = $this->job($id);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('Unexpected commit author.', $job['last_error']);
        self::assertSame(['run_id' => 'old', 'reconciliation_error' => 'Unexpected commit author.'], $job['diagnostics']);
        self::assertSame(111, $job['completed_at']);
        self::assertSame([], $this->store->reconcileExpiredLeases(112));
        self::assertFalse($this->store->requeue($id, 112));
    }

    public function testDoItLabelResolvedMarkerIsTerminalAndExactlyOnce(): void
    {
        $this->store->registerWorker(1, 100);
        $failed = $this->store->enqueue('example/repo', 'coder/failed', now: 100);
        $lease = $this->store->assign(1, 30, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($failed, 1, $lease['lease_token'], 'crash', null, 110));

        self::assertTrue($this->store->markDoItLabelResolved($failed, 120));
        self::assertFalse($this->store->markDoItLabelResolved($failed, 121), 'The marker is set exactly once per job.');
        self::assertSame(120, $this->job($failed)['do_it_label_resolved_at']);

        // The marker is reserved for terminal tasks: an active or queued job can never be marked resolved.
        $queued = $this->store->enqueue('example/repo', 'coder/queued', now: 100);
        self::assertFalse($this->store->markDoItLabelResolved($queued, 130));
        self::assertNull($this->job($queued)['do_it_label_resolved_at']);
    }

    public function testReactionCandidatesAreOnlyActiveJobsWithAPullRequest(): void
    {
        $this->store->registerWorker(11, 10);
        $this->store->registerWorker(22, 10);
        // A job with a PR, and an issue-only job, both moved into an active state.
        $pr = $this->store->enqueue('example/repo', 'coder/pr', issueNumber: 1, pullRequestNumber: 70, now: 20);
        $issueOnly = $this->store->enqueue('example/repo', 'coder/issue', issueNumber: 2, now: 20);

        $prLease = $this->store->assign(11, 60, 30);
        self::assertNotNull($prLease);
        self::assertSame($pr, $prLease['job_id']);
        self::assertTrue($this->store->transition($pr, Store::RUNNING, 11, $prLease['lease_token'], 33));

        $issueLease = $this->store->assign(22, 60, 40);
        self::assertNotNull($issueLease);
        self::assertSame($issueOnly, $issueLease['job_id']);
        self::assertTrue($this->store->transition($issueOnly, Store::RUNNING, 22, $issueLease['lease_token'], 43));

        $ids = array_column($this->store->reactionCandidates(), 'id');

        self::assertSame([$pr], $ids);
        self::assertNotContains($issueOnly, $ids, 'An issue-only job (no PR) is never a candidate.');

        // A worker-owned active state (`running`) is a candidate; controllerJobs() never sees it.
        self::assertSame(Store::RUNNING, $this->job($pr)['state']);

        // A terminal job with a PR is not active, so never a candidate.
        self::assertTrue($this->store->cancel($pr, 50));
        self::assertSame([], array_column($this->store->reactionCandidates(), 'id'));
    }

    public function testCommentReactedMarkerIsDurableAndIdempotent(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/pr', issueNumber: 1, pullRequestNumber: 70, now: 100);

        self::assertFalse($this->store->commentReacted('example/repo', 42));
        self::assertTrue($this->store->markCommentReacted('example/repo', 42, $id, 110));
        self::assertTrue($this->store->commentReacted('example/repo', 42));
        self::assertFalse($this->store->markCommentReacted('example/repo', 42, $id, 111), 'The marker is written exactly once.');

        // The marker is keyed by the comment id: a different comment is distinct.
        self::assertFalse($this->store->commentReacted('example/repo', 43));

        $this->expectException(\InvalidArgumentException::class);
        $this->store->markCommentReacted('example/repo', 0);
    }

    public function testEscalateFixRunToAwaitingActionReleasesWorkerAndEstablishesControllerOwnership(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run');
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha', ['kind' => 'merge_conflict', 'base' => 'base-sha', 'base_ref' => 'master'],
            ['ci' => ['classification' => 'merge_conflict']], null, 104,
        ));
        $fixLease = $this->store->assignFixRun(1, 300, 110);
        self::assertNotNull($fixLease);

        self::assertTrue($this->store->escalateFixRunToAwaitingAction(
            $id, 1, $fixLease['lease_token'], $fixLease['lease_generation'], ['ci' => ['classification' => 'merge_conflict_unresolvable']],
            'Coder CI: merge_conflict_unresolvable', 111,
        ));

        $job = $this->job($id);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertNull($job['worker_id'], 'The worker slot is released on escalation.');
        self::assertFalse($job['fix_run_requested']);
        self::assertSame('merge_conflict_unresolvable', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertSame('escalated', $job['diagnostics']['local_result']['kind'] ?? null);
        self::assertSame($fixLease['lease_generation'], $job['diagnostics']['local_result']['lease_generation'] ?? null);
        self::assertSame('Coder CI: merge_conflict_unresolvable', $job['last_error']);
        $newController = $this->store->controllerLease($id, 1);
        self::assertNotNull($newController, 'A fresh controller lease is established on escalation.');
        self::assertNotSame($controller['token'], $newController['token']);
        self::assertNull($this->worker(1)['active_job_id'], 'The worker capacity is released.');
        // Worker recovery must never requeue the escalated (controller-owned) job.
        self::assertSame([], $this->store->reconcileExpiredLeases(120));
        self::assertSame(Store::AWAITING_ACTION, $this->job($id)['state']);
    }

    public function testNotificationRecordingIsIdempotentAndMarkedSentOnlyOnce(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/notify', now: 100);

        $first = $this->store->recordNotification($id, 'quota', 'Top up the balance.', 101);
        self::assertGreaterThan(0, $first);

        // Recording the same (job, kind) again is a no-op: the same row id, no duplicate send.
        $again = $this->store->recordNotification($id, 'quota', 'Top up the balance.', 102);
        self::assertSame($first, $again);
        self::assertCount(1, $this->store->unsentNotifications());

        $notification = $this->store->unsentNotifications()[0];
        self::assertSame($id, $notification['job_id']);
        self::assertSame('quota', $notification['kind']);
        self::assertSame('Top up the balance.', $notification['text']);
        self::assertNull($notification['sent_at']);

        self::assertTrue($this->store->markNotificationSent($notification['id'], 103));
        self::assertFalse($this->store->markNotificationSent($notification['id'], 104), 'A sent request is never marked sent twice.');
        self::assertSame([], $this->store->unsentNotifications(), 'A sent request is no longer unsent.');
    }

    public function testCoderJobEventKindsStayRetryAndDispute(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/events', now: 100);
        $this->store->recordNotification($id, 'rate', 'Repeatedly rate limited.', 101);

        // The notification lives in its own table, never in coder_job_events.
        self::assertSame([], $this->store->events($id));
        self::assertCount(1, $this->store->unsentNotifications());

        // The coder_job_events.kind CHECK still rejects a notification kind.
        $this->store->disconnect();
        $pdo = new \PDO('sqlite:'.$this->dir.'/coder.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->expectException(\PDOException::class);
        $pdo->exec("INSERT INTO coder_job_events (job_id, kind, reason, created_at) VALUES ({$id}, 'notification', 'x', 1)");
    }

    public function testRecordNotificationAcceptsTheCodeKind(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/code-notify', now: 100);

        $this->store->recordNotification($id, 'code', 'The coder task stopped.', 101);

        $notification = $this->store->unsentNotifications()[0];
        self::assertSame('code', $notification['kind']);
    }

    public function testAttemptProvenanceSurvivesAProcessRestart(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/attempt', now: 100);
        $this->store->recordAttempt($id, 1, 'composer stan exit 1', 'code', 'a missing import', 101);

        // A fresh store instance (a new process) reads the same durable provenance.
        $reopened = new Store($this->dir);
        try {
            self::assertSame(1, $reopened->attemptCount($id));
            $last = $reopened->lastAttempt($id);
            self::assertNotNull($last);
            self::assertSame(1, $last['attempt']);
            self::assertSame('composer stan exit 1', $last['signature']);
            self::assertSame('code', $last['class']);
            self::assertSame('a missing import', $last['reason']);
        } finally {
            $reopened->disconnect();
        }
    }

    public function testRetryFailureRequeuesAndRecordsTheAttemptInOneTransaction(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/retry-failure', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));

        self::assertTrue($this->store->retryFailure(
            $id, 1, $lease['lease_token'], 1, 'composer stan exit 1', 'code', 'a missing import',
            ['failure' => ['diagnosis' => ['reason' => 'a missing import']]], 102,
        ));

        $job = $this->job($id);
        self::assertSame(Store::QUEUED, $job['state'], 'The retry continues the same job on the queue.');
        self::assertNull($job['worker_id'], 'The retry releases the worker slot.');
        self::assertNull($job['retry_after'], 'A retry is not a rate-limit cooldown.');
        self::assertNull($this->worker(1)['active_job_id']);
        self::assertSame('a missing import', $job['diagnostics']['failure']['diagnosis']['reason'] ?? null);

        $attempts = $this->store->attempts($id);
        self::assertCount(1, $attempts);
        self::assertSame(1, $attempts[0]['attempt']);
        self::assertSame('composer stan exit 1', $attempts[0]['signature']);
        self::assertSame('code', $attempts[0]['class']);

        // A second retry appends a second attempt, so the plateau/ceiling comparison reads both.
        $lease2 = $this->store->assign(1, 300, 102);
        self::assertNotNull($lease2);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease2['lease_token'], 103));
        self::assertTrue($this->store->retryFailure(
            $id, 1, $lease2['lease_token'], 2, 'composer stan exit 1', 'code', 'a missing import',
            ['failure' => ['diagnosis' => ['reason' => 'a missing import']]], 104,
        ));
        self::assertSame(2, $this->store->attemptCount($id));
        $last = $this->store->lastAttempt($id);
        self::assertNotNull($last);
        self::assertSame(2, $last['attempt']);
    }

    public function testResetSessionClearsTheSessionAndRequeuesWithoutRecordingAnAttempt(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/reset-session', sessionId: 'codex:stale-thread', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));

        self::assertTrue($this->store->resetSession($id, 1, $lease['lease_token'], 102));

        $job = $this->job($id);
        self::assertSame(Store::QUEUED, $job['state'], 'The reset requeues the job.');
        self::assertNull($job['session_id'], 'The stale session is cleared explicitly, never retained.');
        self::assertNull($job['worker_id'], 'The reset releases the worker slot.');
        self::assertNull($this->worker(1)['active_job_id']);
        self::assertSame(0, $this->store->attemptCount($id), 'A session reset never records an attempt.');
    }

    public function testResetSessionRefusesANonRunningJob(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/reset-session-idle', sessionId: 'codex:stale-thread', now: 100);

        self::assertFalse($this->store->resetSession($id, 1, 'no-lease', 101));
        self::assertSame('codex:stale-thread', $this->job($id)['session_id'] ?? null);
    }

    public function testParkedJobIsNotReassignedBeforeItsRetryAfter(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/park', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));

        self::assertTrue($this->store->park($id, 1, $lease['lease_token'], 500, 102));
        $job = $this->job($id);
        self::assertSame(Store::QUEUED, $job['state']);
        self::assertNull($job['worker_id'], 'Parking releases the worker slot.');
        self::assertSame(500, $job['retry_after']);
        self::assertNull($this->worker(1)['active_job_id']);

        // Before the retry_after moment the job is not assignable.
        self::assertNull($this->store->assign(1, 300, 499));

        // At the retry_after moment it is assignable again, and the marker is cleared.
        $next = $this->store->assign(1, 300, 500);
        self::assertNotNull($next);
        self::assertSame($id, $next['job_id']);
        self::assertNull($this->job($id)['retry_after'], 'Assignment clears the retry_after marker.');
    }

    public function testParkingDoesNotCountAgainstTheRetryCeiling(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/park-retry', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));

        self::assertTrue($this->store->park($id, 1, $lease['lease_token'], 500, 102));

        self::assertSame(0, $this->job($id)['retry_count'], 'A limit park is a cooldown, not a fix retry.');
    }

    public function testResumeJobReturnsAFailedFixRunToRunningAndClearsRevivalMarkers(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'coder/fix-run-failed');
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: 'head-sha', diagnostics: [
            'prompt' => 'Implement', 'local_result' => ['kind' => 'publication_request'],
        ], now: 101));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, 1, $lease['lease_token'], 102));
        $controller = $this->store->controllerLease($id, 1);
        self::assertNotNull($controller);
        self::assertTrue($this->store->transitionToWaitingCiReview($id, 1, $controller['token'], 103));
        self::assertTrue($this->store->requestFixRun(
            $id, 1, $controller['token'], 'head-sha', ['kind' => 'ci', 'event_key' => 'ci:regression:1:head-sha:100'],
            ['ci' => ['classification' => 'regression']], null, 104,
        ));
        $fixLease = $this->store->assignFixRun(1, 300, 110);
        self::assertNotNull($fixLease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $fixLease['lease_token'], 111));
        // The fix run crashes mid-run and the engine classifies it as terminal.
        self::assertTrue($this->store->fail($id, 1, $fixLease['lease_token'], 'fix run crashed', null, 112));
        self::assertSame(Store::FAILED, $this->job($id)['state']);
        self::assertTrue($this->job($id)['fix_run_requested']);
        self::assertSame('head-sha', $this->job($id)['fix_run_head']);
        self::assertSame('head-sha', $this->job($id)['fix_run_base_head']);

        // The janitor already completed the cleanup, so the worktree is gone and the resumed fix run
        // is rebuilt by the worker's `prepare()`; the resume must clear those completed markers.
        self::assertTrue($this->store->scheduleCleanup($id, '/tmp/worktree-failed', 113));
        self::assertTrue($this->store->completeCleanup($id, 114));
        $this->store->recordNotification($id, 'code', 'Coder task stopped.', 115);
        // An unrelated job's unsent notification must survive the resume: the delete is scoped.
        $other = $this->store->enqueue('example/repo', 'coder/other-notify', now: 116);
        $this->store->recordNotification($other, 'quota', 'Top up the balance.', 117);

        self::assertTrue($this->store->resumeJob($id, 118));

        $job = $this->job($id);
        self::assertSame(Store::RUNNING, $job['state'], 'A failed fix run resumes as running.');
        self::assertTrue($job['fix_run_requested'], 'The fix-run request survives the resume.');
        self::assertNull($job['worker_id']);
        self::assertNull($job['completed_at']);
        self::assertNull($job['last_error']);
        self::assertNull($job['leased_at']);
        self::assertNull($job['heartbeat_at']);
        self::assertNull($job['lease_expires_at']);
        self::assertNull($job['cleanup_scheduled_at']);
        self::assertNull($job['cleanup_path']);
        self::assertNull($job['cleanup_completed_at']);
        self::assertSame(118, $job['updated_at']);

        $unsent = $this->store->unsentNotifications();
        self::assertCount(1, $unsent, 'Only the resumed job\'s notification is cleared.');
        self::assertSame($other, $unsent[0]['job_id']);

        // A resumed fix run is re-acquired by assignFixRun(), not merely shaped like a leasable row.
        $reacquired = $this->store->assignFixRun(1, 300, 119);
        self::assertNotNull($reacquired, 'A resumed fix run is re-acquired by assignFixRun().');
        self::assertSame($id, $reacquired['job_id']);
        self::assertSame($id, $this->worker(1)['active_job_id']);
    }

    public function testResumeJobReturnsANonFixRunFailedJobToQueued(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/failed', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));
        self::assertSame(Store::FAILED, $this->job($id)['state']);
        self::assertFalse($this->job($id)['fix_run_requested']);

        self::assertTrue($this->store->resumeJob($id, 111));

        $job = $this->job($id);
        self::assertSame(Store::QUEUED, $job['state'], 'A non-fix-run failed job resumes as queued.');
        self::assertNull($job['worker_id']);
        self::assertNull($job['completed_at']);
        self::assertNull($job['last_error']);

        // The resumed job is assignable again: an in-place resume, not a replay.
        $next = $this->store->assign(1, 300, 112);
        self::assertNotNull($next);
        self::assertSame($id, $next['job_id']);
    }

    public function testResumeJobClearsTheJobsUnsentNotifications(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/notify', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));
        $this->store->recordNotification($id, 'code', 'Coder task stopped.', 111);

        // An unrelated job's unsent notification must survive the resume: the delete is scoped to
        // the job, never `WHERE sent_at IS NULL` across the table.
        $other = $this->store->enqueue('example/repo', 'coder/other', now: 112);
        $this->store->recordNotification($other, 'quota', 'Top up the balance.', 113);

        self::assertCount(2, $this->store->unsentNotifications());

        self::assertTrue($this->store->resumeJob($id, 114));

        $unsent = $this->store->unsentNotifications();
        self::assertCount(1, $unsent, 'Only the resumed job\'s notification is cleared.');
        self::assertSame($other, $unsent[0]['job_id']);
    }

    public function testResumeJobReleasesAWorkerSlotThatStillPointsAtTheJob(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/worker-slot', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));

        // finish() leaves worker_id set while it releases the worker slot; simulate the hand-edited
        // store where the worker's active_job_id still points at the failed job.
        $this->store->disconnect();
        $pdo = new \PDO('sqlite:'.$this->dir.'/coder.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("UPDATE coder_workers SET active_job_id = {$id} WHERE id = 1");
        $pdo = null;

        self::assertTrue($this->store->resumeJob($id, 111));
        self::assertNull($this->job($id)['worker_id']);
        self::assertNull($this->worker(1)['active_job_id'], 'The revived job releases the worker slot.');
    }

    public function testResumeJobFailsClosedOnANonFailedJob(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/queued', now: 100);
        self::assertSame(Store::QUEUED, $this->job($id)['state']);

        self::assertFalse($this->store->resumeJob($id, 101));
        self::assertSame(Store::QUEUED, $this->job($id)['state'], 'A queued job is unchanged by a resume.');
    }

    public function testResumeJobFailsClosedOnACancellationRequestedFailedJob(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/cancel', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));

        // A failed job that a controller pass marked cancellation-requested is never revived.
        $this->store->disconnect();
        $pdo = new \PDO('sqlite:'.$this->dir.'/coder.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("UPDATE coder_jobs SET cancellation_requested = 1, cancellation_requested_at = 110 WHERE id = {$id}");
        $pdo = null;

        self::assertFalse($this->store->resumeJob($id, 111));
        $job = $this->job($id);
        self::assertSame(Store::FAILED, $job['state'], 'A cancellation-requested job stays failed.');
        self::assertSame('engine crashed', $job['last_error']);
        self::assertSame(110, $job['completed_at']);
    }

    public function testResumeJobFailsClosedOnAStaleFixRunHead(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/stale', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));

        // Simulate the practically-unreachable stale-head state: a failed fix run whose requested
        // head no longer matches the head the job had when the run was requested.
        $this->store->disconnect();
        $pdo = new \PDO('sqlite:'.$this->dir.'/coder.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("UPDATE coder_jobs SET fix_run_requested = 1, fix_run_head = 'head-a', fix_run_base_head = 'head-b' WHERE id = {$id}");
        $pdo = null;

        self::assertFalse($this->store->resumeJob($id, 111));
        $job = $this->job($id);
        self::assertSame(Store::FAILED, $job['state'], 'A stale-head fix run stays failed.');
        self::assertSame('engine crashed', $job['last_error']);
    }

    public function testResumeJobAllowsASecondFailureToBeNotified(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/renotify', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'first failure', null, 110));
        $first = $this->store->recordNotification($id, 'code', 'Coder task stopped.', 111);
        self::assertTrue($this->store->markNotificationSent($first, 112));
        self::assertSame([], $this->store->unsentNotifications());

        self::assertTrue($this->store->resumeJob($id, 113));

        // The resumed job fails again with the same kind; the (job, kind) row must be gone so the
        // controller delivers the second failure rather than re-seeing the already-sent first one.
        $next = $this->store->assign(1, 300, 114);
        self::assertNotNull($next);
        self::assertTrue($this->store->fail($id, 1, $next['lease_token'], 'second failure', null, 115));
        $this->store->recordNotification($id, 'code', 'Coder task stopped.', 116);

        $unsent = $this->store->unsentNotifications();
        self::assertCount(1, $unsent);
        self::assertSame($id, $unsent[0]['job_id']);
        self::assertSame('code', $unsent[0]['kind']);
        self::assertNull($unsent[0]['sent_at']);
    }

    public function testResumeJobFailsClosedWhenAnotherJobForTheSameIssueIsActive(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/issue-7', issueNumber: 7, now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));

        // A successor job for the same issue is now active (a fresh retryIntake()).
        $this->store->enqueue('example/repo', 'coder/issue-7', issueNumber: 7, now: 111);

        self::assertFalse($this->store->resumeJob($id, 112));
        self::assertSame(Store::FAILED, $this->job($id)['state'], 'A superseded job is never revived next to its active successor.');
    }

    public function testResumeJobFailsClosedWhenANewerJobForTheSameIssueExists(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/issue-7', issueNumber: 7, now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));

        // A newer job for the same issue was created and delivered (terminal done).
        $successor = $this->store->enqueue('example/repo', 'coder/issue-7', issueNumber: 7, now: 111);
        $successorLease = $this->store->assign(1, 300, 111);
        self::assertNotNull($successorLease);
        self::assertTrue($this->store->complete($successor, 1, $successorLease['lease_token'], [], 112));

        self::assertFalse($this->store->resumeJob($id, 113));
        self::assertSame(Store::FAILED, $this->job($id)['state'], 'A superseded job is never revived after its successor was delivered.');
    }

    public function testResumeJobFailsClosedWhenCleanupIsScheduledButIncomplete(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/cleanup-pending', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));
        self::assertTrue($this->store->scheduleCleanup($id, '/tmp/worktree-cleanup-pending', 111));

        self::assertFalse($this->store->resumeJob($id, 112));

        $job = $this->job($id);
        self::assertSame(Store::FAILED, $job['state'], 'A job with a pending cleanup is never revived.');
        self::assertSame(111, $job['cleanup_scheduled_at'], 'The scheduled cleanup is unchanged.');
    }

    public function testClaimCleanupSucceedsOnlyForAStillTerminalScheduledCleanup(): void
    {
        $this->store->registerWorker(1, 100);
        $id = $this->store->enqueue('example/repo', 'coder/claim', now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));

        // Not scheduled yet: nothing to claim.
        self::assertFalse($this->store->claimCleanup($id, 111));

        self::assertTrue($this->store->scheduleCleanup($id, '/tmp/worktree-claim', 112));
        self::assertTrue($this->store->claimCleanup($id, 113));
        self::assertFalse($this->store->claimCleanup($id, 114), 'An already-claimed cleanup is not claimed twice.');

        self::assertTrue($this->store->releaseCleanupClaim($id, 115));
        self::assertTrue($this->store->claimCleanup($id, 116), 'A released claim is claimable again.');
    }

    /** @return array<string, mixed> */
    private function job(int $id): array
    {
        $job = $this->store->job($id);
        self::assertNotNull($job);

        return $job;
    }

    /** @return array{id:int, active_job_id:?int, created_at:int, updated_at:int} */
    private function worker(int $id): array
    {
        $worker = $this->store->worker($id);
        self::assertNotNull($worker);

        return $worker;
    }

    /**
     * @param list<int> $workerIds
     *
     * @return list<array{lease:array<string, mixed>|null}>
     */
    private function concurrentAssignments(array $workerIds, ?int $globalLimit = null, ?int $repositoryLimit = null): array
    {
        $operations = array_map(fn (int $workerId): \Closure => function () use ($workerId, $globalLimit, $repositoryLimit): array {
            $store = new Store($this->dir);

            return ['lease' => $store->assign($workerId, 30, 100, $globalLimit, $repositoryLimit)];
        }, $workerIds);

        return $this->concurrently($operations);
    }

    /**
     * Start real PHP processes, hold them at a barrier, then release all operations together.
     *
     * @param list<\Closure():mixed> $operations
     *
     * @return list<mixed>
     */
    private function concurrently(array $operations): array
    {
        $children = [];
        foreach ($operations as $index => $operation) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertNotFalse($pair);
            [$parent, $child] = $pair;
            $resultFile = $this->dir.'/concurrent-'.$index.'-'.uniqid('', true).'.json';
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                fclose($parent);
                fread($child, 1);
                try {
                    $result = $operation();
                    file_put_contents($resultFile, json_encode(['result' => $result], JSON_THROW_ON_ERROR));
                    $code = 0;
                } catch (\Throwable $e) {
                    file_put_contents($resultFile, json_encode(['error' => $e->getMessage()], JSON_THROW_ON_ERROR));
                    $code = 1;
                }
                fclose($child);
                // exec avoids running the parent's PHPUnit shutdown handlers in the fork.
                pcntl_exec(PHP_BINARY, ['-r', 'exit('.$code.');']);
                exit(1);
            }
            fclose($child);
            $children[] = ['pid' => $pid, 'socket' => $parent, 'file' => $resultFile];
        }
        foreach ($children as $child) {
            fwrite($child['socket'], 'x');
            fclose($child['socket']);
        }
        $results = [];
        foreach ($children as $child) {
            pcntl_waitpid($child['pid'], $status);
            $raw = file_get_contents($child['file']);
            self::assertNotFalse($raw);
            self::assertSame(0, pcntl_wexitstatus($status), $raw);
            $result = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('error', $result);
            $results[] = $result['result'];
            unlink($child['file']);
        }

        return $results;
    }

    /** Run one operation in a process that exits before the parent reloads the store. */
    private function inProcess(\Closure $operation): mixed
    {
        $resultFile = $this->dir.'/process-'.uniqid('', true).'.json';
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            try {
                $result = $operation();
                file_put_contents($resultFile, json_encode(['result' => $result], JSON_THROW_ON_ERROR));
                $code = 0;
            } catch (\Throwable $e) {
                file_put_contents($resultFile, json_encode(['error' => $e->getMessage()], JSON_THROW_ON_ERROR));
                $code = 1;
            }
            pcntl_exec(PHP_BINARY, ['-r', 'exit('.$code.');']);
            exit(1);
        }
        pcntl_waitpid($pid, $status);
        $raw = file_get_contents($resultFile);
        self::assertNotFalse($raw);
        self::assertSame(0, pcntl_wexitstatus($status), $raw);
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        unlink($resultFile);
        self::assertArrayNotHasKey('error', $data);

        return $data['result'];
    }
}
