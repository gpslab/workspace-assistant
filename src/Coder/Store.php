<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Coder\Review\Finding;
use GpsLab\WorkspaceAssistant\Locale;

/**
 * Durable storage and transactional leasing for standalone coder jobs.
 *
 * This store is deliberately independent of the Bot Database. Every instance owns its PDO connection;
 * there is no static connection or process-global state. Active states are starting, running,
 * reconciling, waiting_ci_review and awaiting_action. Assignment alone moves queued to starting.
 * The other valid non-terminal transitions are:
 *
 * - starting -> running, reconciling, waiting_ci_review, awaiting_action
 * - running -> reconciling, waiting_ci_review, awaiting_action
 * - reconciling -> running, waiting_ci_review, awaiting_action (or queued via requeue())
 * - waiting_ci_review -> running, reconciling, awaiting_action
 * - awaiting_action -> starting, running, reconciling, waiting_ci_review
 *
 * Any non-terminal job can be cancelled. A current lease holder can finish a job as done or failed.
 * Terminal jobs never return to the assignment queue. Expiry only moves a job to reconciling; an
 * explicit requeue() after reconciliation makes it assignable with a new lease generation. Recording a
 * local publication request establishes durable controller ownership — a distinct controller token and
 * expiry the worker never sees — and controller-owned jobs (awaiting_action holding a publication
 * request, and waiting_ci_review) are exempt from worker recovery, keeping their token stable. That
 * same boundary releases the worker slot (worker_id and the worker lease are cleared), so the worker
 * is free to lease the next queued job while the controller drives the review/merge wait to its
 * terminal state.
 */
final class Store
{
    public const string QUEUED = 'queued';
    public const string STARTING = 'starting';
    public const string RUNNING = 'running';
    public const string RECONCILING = 'reconciling';
    public const string WAITING_CI_REVIEW = 'waiting_ci_review';
    public const string AWAITING_ACTION = 'awaiting_action';
    public const string CANCELLED = 'cancelled';
    public const string FAILED = 'failed';
    public const string DONE = 'done';

    public const string SOURCE_STANDALONE = 'standalone';
    public const string SOURCE_EPIC = 'epic';

    public const array STATES = [
        self::QUEUED,
        self::STARTING,
        self::RUNNING,
        self::RECONCILING,
        self::WAITING_CI_REVIEW,
        self::AWAITING_ACTION,
        self::CANCELLED,
        self::FAILED,
        self::DONE,
    ];

    private const array TERMINAL_STATES = [self::CANCELLED, self::FAILED, self::DONE];

    private const array TRANSITIONS = [
        self::STARTING => [self::RUNNING, self::RECONCILING, self::WAITING_CI_REVIEW, self::AWAITING_ACTION],
        self::RUNNING => [self::RECONCILING, self::WAITING_CI_REVIEW, self::AWAITING_ACTION],
        self::RECONCILING => [self::RUNNING, self::WAITING_CI_REVIEW, self::AWAITING_ACTION],
        self::WAITING_CI_REVIEW => [self::RUNNING, self::RECONCILING, self::AWAITING_ACTION],
        self::AWAITING_ACTION => [self::STARTING, self::RUNNING, self::RECONCILING, self::WAITING_CI_REVIEW],
    ];

    private const array MIGRATIONS = [
        1 => <<<'SQL'
            CREATE TABLE IF NOT EXISTS coder_workers (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                active_job_id INTEGER UNIQUE REFERENCES coder_jobs(id) ON DELETE SET NULL,
                created_at    INTEGER NOT NULL,
                updated_at    INTEGER NOT NULL
            );

            CREATE TABLE IF NOT EXISTS coder_jobs (
                id                       INTEGER PRIMARY KEY AUTOINCREMENT,
                repository               TEXT NOT NULL,
                issue_number             INTEGER,
                pull_request_number      INTEGER,
                branch                   TEXT NOT NULL,
                worktree                 TEXT,
                session_id               TEXT,
                worker_id                INTEGER REFERENCES coder_workers(id) ON DELETE SET NULL,
                current_head             TEXT,
                state                    TEXT NOT NULL DEFAULT 'queued' CHECK (state IN (
                    'queued', 'starting', 'running', 'reconciling', 'waiting_ci_review',
                    'awaiting_action', 'cancelled', 'failed', 'done'
                )),
                lease_token              TEXT,
                lease_generation         INTEGER NOT NULL DEFAULT 0,
                leased_at                INTEGER,
                heartbeat_at             INTEGER,
                lease_expires_at         INTEGER,
                cancellation_requested   INTEGER NOT NULL DEFAULT 0,
                cancellation_requested_at INTEGER,
                cancelled_at             INTEGER,
                retry_count              INTEGER NOT NULL DEFAULT 0,
                dispute_count            INTEGER NOT NULL DEFAULT 0,
                last_error               TEXT,
                progress                 TEXT,
                diagnostics              TEXT NOT NULL DEFAULT '{}',
                created_at               INTEGER NOT NULL,
                updated_at               INTEGER NOT NULL,
                completed_at             INTEGER
            );

            CREATE TABLE IF NOT EXISTS coder_processed_events (
                repository  TEXT NOT NULL,
                event_key   TEXT NOT NULL,
                job_id      INTEGER REFERENCES coder_jobs(id) ON DELETE SET NULL,
                processed_at INTEGER NOT NULL,
                PRIMARY KEY (repository, event_key)
            );

            CREATE TABLE IF NOT EXISTS coder_job_events (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id     INTEGER NOT NULL REFERENCES coder_jobs(id) ON DELETE CASCADE,
                kind       TEXT NOT NULL CHECK (kind IN ('retry', 'dispute')),
                reason     TEXT NOT NULL,
                payload    TEXT NOT NULL DEFAULT '{}',
                created_at INTEGER NOT NULL
            );
            SQL,
        2 => <<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS coder_one_active_job_per_worker
                ON coder_jobs(worker_id)
                WHERE worker_id IS NOT NULL AND state IN (
                    'starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action'
                );
            CREATE UNIQUE INDEX IF NOT EXISTS coder_one_active_pr_per_worker
                ON coder_jobs(worker_id, pull_request_number)
                WHERE worker_id IS NOT NULL AND pull_request_number IS NOT NULL AND state IN (
                    'starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action'
                );
            CREATE INDEX IF NOT EXISTS coder_jobs_queue ON coder_jobs(state, id);
            CREATE INDEX IF NOT EXISTS coder_jobs_lease ON coder_jobs(lease_expires_at);
            CREATE INDEX IF NOT EXISTS coder_job_events_job ON coder_job_events(job_id, id);
            SQL,
        3 => <<<'SQL'
            CREATE TABLE IF NOT EXISTS coder_intake_cursors (
                repository TEXT PRIMARY KEY,
                page       INTEGER NOT NULL,
                offset     INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS coder_intake_schedule (
                id         INTEGER PRIMARY KEY CHECK (id = 1),
                repository TEXT NOT NULL,
                updated_at INTEGER NOT NULL
            );
            SQL,
        4 => <<<'SQL'
            ALTER TABLE coder_intake_cursors ADD COLUMN issue_number INTEGER NOT NULL DEFAULT 0;
            SQL,
        5 => <<<'SQL'
            CREATE TABLE IF NOT EXISTS coder_publications (
                repository      TEXT NOT NULL,
                idempotency_key TEXT NOT NULL,
                job_id          INTEGER NOT NULL REFERENCES coder_jobs(id) ON DELETE CASCADE,
                action          TEXT NOT NULL,
                state           TEXT NOT NULL CHECK (state IN ('pending', 'uncertain', 'confirmed')),
                payload         TEXT NOT NULL DEFAULT '{}',
                result          TEXT,
                created_at      INTEGER NOT NULL,
                updated_at      INTEGER NOT NULL,
                PRIMARY KEY (repository, idempotency_key)
            );
            CREATE INDEX IF NOT EXISTS coder_publications_job ON coder_publications(job_id, action);
            ALTER TABLE coder_jobs ADD COLUMN cursor_closed_at INTEGER;
            ALTER TABLE coder_jobs ADD COLUMN cleanup_scheduled_at INTEGER;
            ALTER TABLE coder_jobs ADD COLUMN cleanup_path TEXT;
            SQL,
        6 => <<<'SQL'
            ALTER TABLE coder_jobs ADD COLUMN controller_worker_id INTEGER;
            ALTER TABLE coder_jobs ADD COLUMN controller_lease_token TEXT;
            SQL,
        7 => <<<'SQL'
            ALTER TABLE coder_jobs ADD COLUMN cleanup_completed_at INTEGER;
            SQL,
        8 => <<<'SQL'
            CREATE TABLE IF NOT EXISTS coder_findings (
                id                 TEXT NOT NULL,
                job_id             INTEGER NOT NULL REFERENCES coder_jobs(id) ON DELETE CASCADE,
                source_type        TEXT NOT NULL,
                source_id          TEXT NOT NULL,
                author             TEXT NOT NULL,
                body               TEXT NOT NULL,
                path               TEXT,
                line               INTEGER,
                commit_id          TEXT NOT NULL,
                original_commit_id TEXT NOT NULL,
                outdated           INTEGER NOT NULL DEFAULT 0,
                collected_head     TEXT NOT NULL,
                created_at         INTEGER NOT NULL,
                PRIMARY KEY (job_id, id)
            );
            CREATE INDEX IF NOT EXISTS coder_findings_job ON coder_findings(job_id, id);

            CREATE TABLE IF NOT EXISTS coder_finding_responses (
                repository  TEXT NOT NULL,
                finding_id  TEXT NOT NULL,
                job_id      INTEGER NOT NULL REFERENCES coder_jobs(id) ON DELETE CASCADE,
                kind        TEXT NOT NULL CHECK (kind IN ('fix', 'rebuttal')),
                head        TEXT NOT NULL,
                evidence    TEXT NOT NULL DEFAULT '{}',
                state       TEXT NOT NULL CHECK (state IN ('pending', 'uncertain', 'confirmed')),
                result      TEXT,
                created_at  INTEGER NOT NULL,
                updated_at  INTEGER NOT NULL,
                PRIMARY KEY (repository, finding_id, kind, head)
            );
            CREATE INDEX IF NOT EXISTS coder_finding_responses_job ON coder_finding_responses(job_id, finding_id);
            SQL,
        9 => <<<'SQL'
            ALTER TABLE coder_jobs ADD COLUMN controller_lease_expires_at INTEGER;
            UPDATE coder_jobs
               SET controller_lease_expires_at = lease_expires_at
             WHERE controller_lease_token IS NOT NULL AND controller_lease_expires_at IS NULL;
            SQL,
        10 => <<<'SQL'
            ALTER TABLE coder_jobs ADD COLUMN fix_run_requested INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE coder_jobs ADD COLUMN fix_run_head TEXT;
            ALTER TABLE coder_jobs ADD COLUMN fix_run_base_head TEXT;
            ALTER TABLE coder_jobs ADD COLUMN fix_run_evidence TEXT NOT NULL DEFAULT '{}';
            ALTER TABLE coder_jobs ADD COLUMN fix_run_base_generation INTEGER NOT NULL DEFAULT 0;
            SQL,
        11 => <<<'SQL'
            ALTER TABLE coder_jobs ADD COLUMN do_it_label_resolved_at INTEGER;
            SQL,
        12 => <<<'SQL'
            ALTER TABLE coder_jobs ADD COLUMN retry_after INTEGER;
            CREATE TABLE IF NOT EXISTS coder_notifications (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id     INTEGER NOT NULL REFERENCES coder_jobs(id) ON DELETE CASCADE,
                kind       TEXT NOT NULL CHECK (kind IN ('quota', 'window', 'long_limit', 'rate', 'environmental')),
                text       TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                sent_at    INTEGER
            );
            CREATE INDEX IF NOT EXISTS coder_notifications_unsent ON coder_notifications(sent_at, id);
            CREATE UNIQUE INDEX IF NOT EXISTS coder_notifications_one_per_job_kind ON coder_notifications(job_id, kind);
            SQL,
        13 => <<<'SQL'
            CREATE TABLE IF NOT EXISTS coder_job_attempts (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id     INTEGER NOT NULL REFERENCES coder_jobs(id) ON DELETE CASCADE,
                attempt    INTEGER NOT NULL,
                signature  TEXT NOT NULL,
                class      TEXT NOT NULL,
                reason     TEXT,
                created_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS coder_job_attempts_job ON coder_job_attempts(job_id, attempt);

            CREATE TABLE IF NOT EXISTS coder_notifications_v13 (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id     INTEGER NOT NULL REFERENCES coder_jobs(id) ON DELETE CASCADE,
                kind       TEXT NOT NULL CHECK (kind IN ('quota', 'window', 'long_limit', 'rate', 'environmental', 'code')),
                text       TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                sent_at    INTEGER
            );
            INSERT INTO coder_notifications_v13 (id, job_id, kind, text, created_at, sent_at)
                SELECT id, job_id, kind, text, created_at, sent_at FROM coder_notifications;
            DROP TABLE coder_notifications;
            ALTER TABLE coder_notifications_v13 RENAME TO coder_notifications;
            CREATE INDEX IF NOT EXISTS coder_notifications_unsent ON coder_notifications(sent_at, id);
            CREATE UNIQUE INDEX IF NOT EXISTS coder_notifications_one_per_job_kind ON coder_notifications(job_id, kind);
            SQL,
        14 => <<<'SQL'
            ALTER TABLE coder_jobs ADD COLUMN cleanup_claimed_at INTEGER;
            SQL,
        15 => <<<'SQL'
            ALTER TABLE coder_workers ADD COLUMN refusal_reason TEXT;
            ALTER TABLE coder_workers ADD COLUMN refused_at INTEGER;
            SQL,
        16 => <<<'SQL'
            ALTER TABLE coder_jobs ADD COLUMN source TEXT NOT NULL DEFAULT 'standalone';
            SQL,
        17 => <<<'SQL'
            CREATE TABLE IF NOT EXISTS coder_notifications_v17 (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id     INTEGER NOT NULL REFERENCES coder_jobs(id) ON DELETE CASCADE,
                kind       TEXT NOT NULL CHECK (kind IN ('quota', 'window', 'long_limit', 'rate', 'environmental', 'code', 'review_no_commit')),
                text       TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                review_key TEXT UNIQUE,
                sent_at    INTEGER,
                CHECK ((kind = 'review_no_commit') = (review_key IS NOT NULL))
            );
            INSERT INTO coder_notifications_v17 (id, job_id, kind, text, created_at, sent_at)
                SELECT id, job_id, kind, text, created_at, sent_at FROM coder_notifications;
            DROP TABLE coder_notifications;
            ALTER TABLE coder_notifications_v17 RENAME TO coder_notifications;
            CREATE INDEX IF NOT EXISTS coder_notifications_unsent ON coder_notifications(sent_at, id);
            CREATE UNIQUE INDEX IF NOT EXISTS coder_notifications_one_per_job_kind ON coder_notifications(job_id, kind) WHERE review_key IS NULL;
            SQL,
    ];

    private ?\PDO $pdo = null;

    private bool $readOnly = false;

    public function __construct(
        private readonly string $stateDir = 'state',
        private readonly int $busyTimeoutMs = 5000,
        bool $readOnly = false,
    ) {
        if ($busyTimeoutMs < 0) {
            throw new \InvalidArgumentException('The SQLite busy timeout cannot be negative.');
        }
        $this->readOnly = $readOnly;
        $this->connection();
    }

    /**
     * A read-only open of `coder.sqlite` for status inspection. It never creates a missing state
     * directory or database, never chmods, never enables WAL, never runs migrations and never leaves
     * a `-wal`/`-shm` side file behind, so a status peek cannot apply a pending migration and cannot
     * change what the worker or controller will write next. The read model it serves (`jobs()`,
     * `workers()`, `job()`) is pure reads; a write on a read-only connection fails closed ("attempt
     * to write a readonly database"). Failure states are reported distinctly and never created: an
     * absent store throws "no coder state", an unreadable one (permission denied, locked, not a
     * database) throws "coder state unreadable: <reason>".
     */
    public static function readOnly(string $stateDir): self
    {
        if (!is_file($stateDir.'/coder.sqlite')) {
            throw new \RuntimeException('no coder state');
        }

        return new self($stateDir, 5000, true);
    }

    public function path(): string
    {
        return $this->stateDir.'/coder.sqlite';
    }

    /** Close only this instance's connection. The next operation reconnects and migrates. */
    public function disconnect(): void
    {
        $this->pdo = null;
    }

    public function reconnect(): void
    {
        $this->disconnect();
        $this->connection();
    }

    /** @return array{journal_mode:string, busy_timeout:int, foreign_keys:int} */
    public function connectionSettings(): array
    {
        $pdo = $this->connection();

        return [
            'journal_mode' => (string) $this->query($pdo, 'PRAGMA journal_mode')->fetchColumn(),
            'busy_timeout' => (int) $this->query($pdo, 'PRAGMA busy_timeout')->fetchColumn(),
            'foreign_keys' => (int) $this->query($pdo, 'PRAGMA foreign_keys')->fetchColumn(),
        ];
    }

    public function schemaVersion(): int
    {
        return (int) $this->query($this->connection(), 'SELECT COALESCE(MAX(version), 0) FROM coder_schema_migrations')->fetchColumn();
    }

    /** @return list<int> */
    public function migrationVersions(): array
    {
        $rows = $this->query($this->connection(), 'SELECT version FROM coder_schema_migrations ORDER BY version')->fetchAll();

        return array_values(array_map(static fn (array $row): int => (int) $row['version'], $rows));
    }

    /** Register a stable worker identity, or allocate one when no id is supplied. */
    public function registerWorker(?int $workerId = null, ?int $now = null): int
    {
        $now ??= time();
        $pdo = $this->connection();
        if ($workerId !== null) {
            if ($workerId < 1) {
                throw new \InvalidArgumentException('A worker id must be positive.');
            }
            $pdo->prepare('INSERT OR IGNORE INTO coder_workers (id, created_at, updated_at) VALUES (:id, :now, :now)')
                ->execute(['id' => $workerId, 'now' => $now]);

            return $workerId;
        }
        $pdo->prepare('INSERT INTO coder_workers (created_at, updated_at) VALUES (:now, :now)')->execute(['now' => $now]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * Record the last resource-admission refusal on a worker slot, so the read-only status report can
     * distinguish a worker that is idle because it is healthy from one that is idle because the
     * resource admission preflight refused to start the next job.
     */
    public function recordWorkerRefusal(int $workerId, string $reason, ?int $now = null): bool
    {
        if ($reason === '') {
            throw new \InvalidArgumentException('A coder admission refusal needs a reason.');
        }
        $now ??= time();
        $stmt = $this->connection()->prepare(
            'UPDATE coder_workers SET refusal_reason = :reason, refused_at = :now, updated_at = :now WHERE id = :worker'
        );
        $stmt->execute(['reason' => $reason, 'now' => $now, 'worker' => $workerId]);

        return $stmt->rowCount() === 1;
    }

    /** Clear a worker slot's recorded admission refusal once the preflight admits again. */
    public function clearWorkerRefusal(int $workerId, ?int $now = null): bool
    {
        $now ??= time();
        $stmt = $this->connection()->prepare(
            'UPDATE coder_workers SET refusal_reason = NULL, refused_at = NULL, updated_at = :now
              WHERE id = :worker AND refusal_reason IS NOT NULL'
        );
        $stmt->execute(['now' => $now, 'worker' => $workerId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * @param array<string, mixed> $diagnostics
     */
    public function enqueue(
        string $repository,
        string $branch,
        ?int $issueNumber = null,
        ?int $pullRequestNumber = null,
        ?string $worktree = null,
        ?string $sessionId = null,
        ?string $currentHead = null,
        array $diagnostics = [],
        ?int $now = null,
        string $source = self::SOURCE_STANDALONE,
    ): int {
        if (!in_array($source, [self::SOURCE_STANDALONE, self::SOURCE_EPIC], true)) {
            throw new \InvalidArgumentException("Unknown coder job source '{$source}'.");
        }
        $now ??= time();
        $this->connection()->prepare(
            <<<'SQL'
            INSERT INTO coder_jobs (
                repository, issue_number, pull_request_number, branch, worktree, session_id,
                current_head, state, source, diagnostics, created_at, updated_at
            ) VALUES (
                :repository, :issue, :pr, :branch, :worktree, :session,
                :head, 'queued', :source, :diagnostics, :now, :now
            )
            SQL
        )->execute([
            'repository' => $repository,
            'issue' => $issueNumber,
            'pr' => $pullRequestNumber,
            'branch' => $branch,
            'worktree' => $worktree,
            'session' => $sessionId,
            'head' => $currentHead,
            'source' => $source,
            'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
            'now' => $now,
        ]);

        return (int) $this->connection()->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function job(int $jobId): ?array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM coder_jobs WHERE id = :id');
        $stmt->execute(['id' => $jobId]);
        $row = $stmt->fetch();

        return $row === false ? null : self::jobRow($row);
    }

    /** @return list<array<string, mixed>> */
    public function jobs(?string $state = null): array
    {
        if ($state !== null && !in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException("Unknown coder job state '{$state}'.");
        }
        if ($state === null) {
            $stmt = $this->query($this->connection(), 'SELECT * FROM coder_jobs ORDER BY id');
        } else {
            $stmt = $this->connection()->prepare('SELECT * FROM coder_jobs WHERE state = :state ORDER BY id');
            $stmt->execute(['state' => $state]);
        }

        return array_values(array_map(self::jobRow(...), $stmt->fetchAll()));
    }

    /**
     * True while any job holds the resource-holding `starting`/`running` states — a worker slot with
     * an executing engine. The cleanup janitor uses this to avoid evicting the shared PHPStan cache
     * while a sibling worker's engine may be running phpstan inside it.
     */
    public function hasRunningJobs(): bool
    {
        $stmt = $this->connection()->prepare(
            "SELECT 1 FROM coder_jobs WHERE state IN ('starting', 'running') LIMIT 1"
        );
        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    /** @return array{id:int, active_job_id:?int, created_at:int, updated_at:int, refusal_reason:?string, refused_at:?int}|null */
    public function worker(int $workerId): ?array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM coder_workers WHERE id = :id');
        $stmt->execute(['id' => $workerId]);
        $row = $stmt->fetch();

        return $row === false ? null : self::workerRow($row);
    }

    /** @return list<array{id:int, active_job_id:?int, created_at:int, updated_at:int, refusal_reason:?string, refused_at:?int}> */
    public function workers(): array
    {
        $rows = $this->query($this->connection(), 'SELECT * FROM coder_workers ORDER BY id')->fetchAll();

        return array_values(array_map(self::workerRow(...), $rows));
    }

    /**
     * Atomically select one queued job and one free worker. A worker has capacity for exactly one
     * active job. A supplied worker id restricts assignment to that worker; otherwise the lowest
     * free worker id is selected. No rows are changed when either side is unavailable.
     *
     * The optional global and per-repository limits bound the number of concurrently running engine
     * jobs. Only the resource-holding states count — `starting` and `running`, where a worker holds
     * the slot and an engine is executing. `reconciling` (no worker), `waiting_ci_review` and
     * `awaiting_action` (controller-owned, no worker and no engine) are deliberately excluded, so a
     * PR waiting for review or a human decision never blocks dispatch. The limits are enforced inside
     * the same immediate transaction, so simultaneous dispatches from independent workers can never
     * oversubscribe either limit. A null limit means unlimited.
     *
     * @return array{job_id:int, worker_id:int, lease_token:string, lease_generation:int, lease_expires_at:int}|null
     */
    public function assign(?int $workerId = null, int $leaseSeconds = 300, ?int $now = null, ?int $globalLimit = null, ?int $repositoryLimit = null): ?array
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('A lease must have a positive duration.');
        }
        if ($globalLimit !== null && $globalLimit < 1) {
            throw new \InvalidArgumentException('The global concurrency limit must be positive.');
        }
        if ($repositoryLimit !== null && $repositoryLimit < 1) {
            throw new \InvalidArgumentException('The per-repository concurrency limit must be positive.');
        }
        $now ??= time();
        $lease = $this->transaction(function (\PDO $pdo) use ($workerId, $leaseSeconds, $now, $globalLimit, $repositoryLimit): ?array {
            $worker = $this->freeWorker($pdo, $workerId);
            if ($worker === null) {
                return null;
            }
            $select = $pdo->prepare(
                <<<'SQL'
                SELECT j.id FROM coder_jobs j
                 WHERE j.state = 'queued' AND j.cancellation_requested = 0
                   AND (j.retry_after IS NULL OR j.retry_after <= :now)
                   AND (:global_limit IS NULL OR (
                       SELECT COUNT(*) FROM coder_jobs a
                        WHERE a.state IN ('starting', 'running')
                   ) < CAST(:global_limit AS INTEGER))
                   AND (:repository_limit IS NULL OR (
                       SELECT COUNT(*) FROM coder_jobs a
                        WHERE a.repository = j.repository
                          AND a.state IN ('starting', 'running')
                   ) < CAST(:repository_limit AS INTEGER))
                 ORDER BY j.id LIMIT 1
                SQL
            );
            $select->execute(['now' => $now, 'global_limit' => $globalLimit, 'repository_limit' => $repositoryLimit]);
            $jobId = $select->fetchColumn();
            if ($jobId === false) {
                return null;
            }
            $jobId = (int) $jobId;
            $token = bin2hex(random_bytes(16));
            $expiresAt = $now + $leaseSeconds;
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'starting', worker_id = :worker, lease_token = :token,
                       lease_generation = lease_generation + 1, leased_at = :now,
                       heartbeat_at = :now, lease_expires_at = :expires, updated_at = :now,
                       completed_at = NULL, retry_after = NULL
                 WHERE id = :job AND state = 'queued' AND worker_id IS NULL AND cancellation_requested = 0
                SQL
            );
            $stmt->execute(['worker' => $worker, 'token' => $token, 'now' => $now, 'expires' => $expiresAt, 'job' => $jobId]);
            if ($stmt->rowCount() !== 1) {
                return null;
            }
            $stmt = $pdo->prepare(
                'UPDATE coder_workers SET active_job_id = :job, updated_at = :now WHERE id = :worker AND active_job_id IS NULL'
            );
            $stmt->execute(['job' => $jobId, 'now' => $now, 'worker' => $worker]);
            if ($stmt->rowCount() !== 1) {
                throw new \RuntimeException('The selected coder worker became busy during assignment.');
            }

            $generation = $pdo->prepare('SELECT lease_generation FROM coder_jobs WHERE id = :job');
            $generation->execute(['job' => $jobId]);

            return [
                'job_id' => $jobId,
                'worker_id' => $worker,
                'lease_token' => $token,
                'lease_generation' => (int) $generation->fetchColumn(),
                'lease_expires_at' => $expiresAt,
            ];
        });

        return $lease;
    }

    /**
     * Lease a controller-requested fix run to a free worker. A fix run has no new job state: it is the
     * durable `fix_run_requested` flag that makes a `running` job leasable. The worktree and session are
     * reused, so the worker whose slot the job already holds re-leases it first, and after a worker
     * crash the lease expires and any free worker takes the run over: the job's `worker_id` and the
     * `coder_workers.active_job_id` slot move to the new worker. A fix run whose slot was released when
     * the job became controller-owned (`worker_id IS NULL`) is likewise re-acquired by a free worker,
     * which captures the slot itself.
     *
     * A live fix-run lease is never re-leased, so a second activation cannot kill a running engine. The
     * first activation right after `requestFixRun()` is told apart from a live lease by the lease
     * generation recorded at request time (`fix_run_base_generation`): while `lease_generation` still
     * equals that value no fix-run lease has been issued, so the owning worker may re-lease it; once the
     * generation has advanced, only `lease_token IS NULL` or an expired lease (`lease_expires_at <= now`)
     * permits re-lease.
     *
     * A fix run whose stored target head (`fix_run_head`) no longer matches the head the job had when
     * the run was requested (`fix_run_base_head`, captured by `requestFixRun()`) is stale: the request
     * is consumed without a lease (the recorded evidence remains), and the job returns to
     * `waiting_ci_review` so the controller can reclassify the newer head. The fix run's own commit
     * advances `current_head` but never `fix_run_base_head`, so a crash after the fix commit resumes the
     * run instead of discarding its own progress as stale.
     *
     * @return array{job_id:int, worker_id:int, lease_token:string, lease_generation:int, lease_expires_at:int}|null
     */
    public function assignFixRun(int $workerId, int $leaseSeconds = 300, ?int $now = null): ?array
    {
        if ($workerId < 1) {
            throw new \InvalidArgumentException('A worker id must be positive.');
        }
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('A lease must have a positive duration.');
        }
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($workerId, $leaseSeconds, $now): ?array {
            // Prefer this worker's own slot, then any expired fix-run lease left behind by a crashed
            // worker, then a fix run whose slot was released when the job became controller-owned
            // (`worker_id IS NULL`). Lease expiry is the fence that makes a take-over safe. A live
            // fix-run lease is never matched: the owning worker re-leases only while the request is
            // still un-activated (its lease generation is unchanged) or once its lease has expired.
            $stmt = $pdo->prepare(
                <<<'SQL'
                SELECT id, fix_run_head, fix_run_base_head, worker_id FROM coder_jobs
                 WHERE fix_run_requested = 1 AND state IN ('running', 'starting')
                   AND cancellation_requested = 0
                   AND (
                       (worker_id = :worker AND (lease_token IS NULL OR lease_expires_at <= :now OR lease_generation = fix_run_base_generation))
                       OR (worker_id IS NULL)
                       OR (worker_id <> :worker AND lease_expires_at IS NOT NULL AND lease_expires_at <= :now)
                   )
                 ORDER BY (worker_id = :worker) DESC, id LIMIT 1
                SQL
            );
            $stmt->execute(['worker' => $workerId, 'now' => $now]);
            $row = $stmt->fetch();
            if ($row === false) {
                return null;
            }
            $jobId = (int) $row['id'];
            $previousWorker = $row['worker_id'] === null ? null : (int) $row['worker_id'];
            $fixHead = $row['fix_run_head'] === null ? null : strtolower((string) $row['fix_run_head']);
            $baseHead = $row['fix_run_base_head'] === null ? null : strtolower((string) $row['fix_run_base_head']);
            if ($fixHead !== null && $baseHead !== null && !hash_equals($fixHead, $baseHead)) {
                // Stale-head guard: the evidence stays recorded, but no run starts for an older head.
                $pdo->prepare(
                    <<<'SQL'
                    UPDATE coder_jobs
                       SET state = 'waiting_ci_review', fix_run_requested = 0, fix_run_head = NULL,
                           fix_run_base_head = NULL, fix_run_base_generation = 0, updated_at = :now
                     WHERE id = :job AND state IN ('running', 'starting') AND fix_run_requested = 1
                    SQL
                )->execute(['now' => $now, 'job' => $jobId]);

                return null;
            }
            // A take-over from a crashed worker needs a free slot on this worker; a released fix-run
            // (worker_id IS NULL) likewise must win a free slot for itself, since the take-over branch
            // below skips rows whose previous worker is null.
            if ($previousWorker !== $workerId && $this->freeWorker($pdo, $workerId) === null) {
                return null;
            }
            $token = bin2hex(random_bytes(16));
            $expiresAt = $now + $leaseSeconds;
            $update = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'starting', worker_id = :worker, lease_token = :token,
                       lease_generation = lease_generation + 1, leased_at = :now,
                       heartbeat_at = :now, lease_expires_at = :expires, updated_at = :now,
                       completed_at = NULL
                 WHERE id = :job AND state IN ('running', 'starting')
                   AND fix_run_requested = 1 AND cancellation_requested = 0
                SQL
            );
            $update->execute(['worker' => $workerId, 'token' => $token, 'now' => $now, 'expires' => $expiresAt, 'job' => $jobId]);
            if ($update->rowCount() !== 1) {
                return null;
            }
            if ($previousWorker !== null && $previousWorker !== $workerId) {
                $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE id = :worker AND active_job_id = :job')
                    ->execute(['now' => $now, 'worker' => $previousWorker, 'job' => $jobId]);
            }
            if ($previousWorker !== $workerId) {
                $pdo->prepare('UPDATE coder_workers SET active_job_id = :job, updated_at = :now WHERE id = :worker AND active_job_id IS NULL')
                    ->execute(['now' => $now, 'job' => $jobId, 'worker' => $workerId]);
            }
            $generation = $pdo->prepare('SELECT lease_generation FROM coder_jobs WHERE id = :job');
            $generation->execute(['job' => $jobId]);

            return [
                'job_id' => $jobId,
                'worker_id' => $workerId,
                'lease_token' => $token,
                'lease_generation' => (int) $generation->fetchColumn(),
                'lease_expires_at' => $expiresAt,
            ];
        });
    }

    /** Extend a live lease only when both worker id and unguessable lease token match. */
    public function heartbeat(int $jobId, int $workerId, string $leaseToken, int $leaseSeconds = 300, ?int $now = null): bool
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('A lease must have a positive duration.');
        }
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs
               SET heartbeat_at = :now, lease_expires_at = :expires, updated_at = :now
             WHERE id = :job AND worker_id = :worker AND lease_token = :token
               AND lease_expires_at > :now
               AND state IN ('starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
            SQL
        );

        return $stmt->execute(['now' => $now, 'expires' => $now + $leaseSeconds, 'job' => $jobId, 'worker' => $workerId, 'token' => $leaseToken])
            && $stmt->rowCount() === 1;
    }

    /**
     * Park a running (or starting) job back on the queue until `$parkUntil`, releasing the worker
     * slot. Unlike `releaseLease()` it works from the engine-run `running` state and records the
     * moment the job may next be assigned (`retry_after`), which `assign()` honours. A parked job
     * never counts against the retry ceiling: the wait is a limit cooldown, not a fix attempt.
     */
    public function park(int $jobId, int $workerId, string $leaseToken, int $parkUntil, ?int $now = null): bool
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $workerId, $leaseToken, $parkUntil, $now): bool {
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'queued', worker_id = NULL, lease_token = NULL,
                       leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL,
                       retry_after = :park, updated_at = :now
                 WHERE id = :job AND worker_id = :worker AND lease_token = :token
                   AND state IN ('starting', 'running') AND lease_expires_at > :now AND cancellation_requested = 0
                SQL
            );
            $stmt->execute(['park' => $parkUntil, 'now' => $now, 'job' => $jobId, 'worker' => $workerId, 'token' => $leaseToken]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE id = :worker AND active_job_id = :job')
                ->execute(['now' => $now, 'worker' => $workerId, 'job' => $jobId]);

            return true;
        });
    }

    /** Return a freshly assigned job to the queue when its local run lock is temporarily busy. */
    public function releaseLease(int $jobId, int $workerId, string $leaseToken, ?int $now = null): bool
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $workerId, $leaseToken, $now): bool {
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'queued', worker_id = NULL, lease_token = NULL,
                       leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL, updated_at = :now
                 WHERE id = :job AND worker_id = :worker AND lease_token = :token
                   AND state = 'starting' AND lease_expires_at > :now AND cancellation_requested = 0
                SQL
            );
            $stmt->execute(['now' => $now, 'job' => $jobId, 'worker' => $workerId, 'token' => $leaseToken]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE id = :worker AND active_job_id = :job')
                ->execute(['now' => $now, 'worker' => $workerId, 'job' => $jobId]);

            return true;
        });
    }

    /**
     * Update execution identity and diagnostics without weakening the lease guard.
     * Null values leave the corresponding stored value unchanged.
     *
     * @param array<string, mixed>|null $diagnostics
     */
    public function updateContext(
        int $jobId,
        int $workerId,
        string $leaseToken,
        ?string $currentHead = null,
        ?string $sessionId = null,
        ?string $worktree = null,
        ?array $diagnostics = null,
        ?string $progress = null,
        ?string $lastError = null,
        ?int $now = null,
        ?string $branch = null,
    ): bool {
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs
               SET current_head = COALESCE(:head, current_head),
                   session_id = COALESCE(:session, session_id),
                   worktree = COALESCE(:worktree, worktree), branch = COALESCE(:branch, branch),
                   diagnostics = COALESCE(:diagnostics, diagnostics),
                   progress = COALESCE(:progress, progress),
                   last_error = COALESCE(:error, last_error), updated_at = :now
             WHERE id = :job AND worker_id = :worker AND lease_token = :token
               AND lease_expires_at > :now
               AND state IN ('starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
            SQL
        );

        return $stmt->execute([
            'head' => $currentHead,
            'session' => $sessionId,
            'worktree' => $worktree,
            'diagnostics' => $diagnostics === null ? null : json_encode($diagnostics, JSON_THROW_ON_ERROR),
            'progress' => $progress,
            'error' => $lastError,
            'now' => $now,
            'job' => $jobId,
            'worker' => $workerId,
            'token' => $leaseToken,
            'branch' => $branch,
        ]) && $stmt->rowCount() === 1;
    }

    /**
     * A worker-lease state transition. queued and terminal states have their own explicit APIs.
     * Entering `awaiting_action` with a recorded local publication request also establishes durable
     * controller ownership: a fresh controller token and expiry, distinct from the worker lease. The
     * worker never receives that token.
     *
     * The same establish boundary releases the worker slot: `worker_id`, the worker lease and its
     * timestamps are cleared and the worker's `active_job_id` is dropped, so the worker becomes free to
     * lease the next queued job while the controller keeps driving publication, CI, review and the
     * terminal transition through the preserved controller identity.
     */
    public function transition(int $jobId, string $state, int $workerId, string $leaseToken, ?int $now = null, int $controllerLeaseSeconds = 300): bool
    {
        if (!array_key_exists($state, self::TRANSITIONS)) {
            throw new \InvalidArgumentException("State '{$state}' is not a lease-holder transition target.");
        }
        if ($controllerLeaseSeconds < 1) {
            throw new \InvalidArgumentException('A controller lease must have a positive duration.');
        }
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $state, $workerId, $leaseToken, $now, $controllerLeaseSeconds): bool {
            $current = $this->job($jobId);
            if ($current === null || !in_array($state, self::TRANSITIONS[$current['state']] ?? [], true)) {
                return false;
            }
            $establish = $state === self::AWAITING_ACTION
                && ($current['diagnostics']['local_result']['kind'] ?? null) === 'publication_request';
            // Publication clears fix_run_evidence. Bind only this run's findings to the
            // consumable marker, never to review diagnostics retained across CI runs.
            $diagnostics = $current['diagnostics'];
            unset($diagnostics['local_commit']['review_fix']);
            if ($establish && $current['fix_run_requested']
                && $current['source'] === self::SOURCE_STANDALONE
                && ($diagnostics['local_commit']['committed'] ?? null) === false
                && ($current['fix_run_evidence']['kind'] ?? null) === FixRunPrompt::KIND_FINDING) {
                $diagnostics['local_commit']['review_fix'] = [
                    'head' => $current['fix_run_head'],
                    'ids' => $current['fix_run_evidence']['finding_ids'] ?? [],
                ];
            }
            $controllerToken = $establish ? bin2hex(random_bytes(16)) : null;
            $controllerExpires = $establish ? $now + $controllerLeaseSeconds : null;
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = :state, updated_at = :now,
                       diagnostics = :diagnostics,
                       controller_worker_id = CASE WHEN :establish THEN :worker ELSE controller_worker_id END,
                       controller_lease_token = CASE WHEN :establish THEN :controller_token ELSE controller_lease_token END,
                       controller_lease_expires_at = CASE WHEN :establish THEN :controller_expires ELSE controller_lease_expires_at END,
                       worker_id = CASE WHEN :establish THEN NULL ELSE worker_id END,
                       lease_token = CASE WHEN :establish THEN NULL ELSE lease_token END,
                       leased_at = CASE WHEN :establish THEN NULL ELSE leased_at END,
                       heartbeat_at = CASE WHEN :establish THEN NULL ELSE heartbeat_at END,
                       lease_expires_at = CASE WHEN :establish THEN NULL ELSE lease_expires_at END,
                       fix_run_requested = CASE WHEN :establish THEN 0 ELSE fix_run_requested END,
                       fix_run_head = CASE WHEN :establish THEN NULL ELSE fix_run_head END,
                       fix_run_base_head = CASE WHEN :establish THEN NULL ELSE fix_run_base_head END,
                       fix_run_base_generation = CASE WHEN :establish THEN 0 ELSE fix_run_base_generation END,
                       fix_run_evidence = CASE WHEN :establish THEN '{}' ELSE fix_run_evidence END
                 WHERE id = :job AND worker_id = :worker AND lease_token = :token
                   AND lease_expires_at > :now
                   AND state IN ('starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
                SQL
            );
            $stmt->execute([
                'state' => $state, 'now' => $now, 'job' => $jobId, 'worker' => $workerId, 'token' => $leaseToken,
                'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
                'establish' => $establish ? 1 : 0,
                'controller_token' => $controllerToken,
                'controller_expires' => $controllerExpires,
            ]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            if ($establish) {
                // The worker slot is released by the job id, never by re-reading `worker_id` (already
                // NULL after the UPDATE above), so a released job and its freed slot stay consistent.
                $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE active_job_id = :job')
                    ->execute(['now' => $now, 'job' => $jobId]);
            }

            return true;
        });
    }

    /**
     * Controller-owned transition of a `waiting_ci_review` job to `running` (a coder fix run) or
     * `awaiting_action`, using the durable controller identity recorded when the job recorded its
     * local publication request. It works after worker-lease expiry, unlike the worker-lease transitions.
     *
     * @param array<string, mixed> $diagnostics
     */
    public function transitionWaitingCi(int $jobId, string $state, int $workerId, string $leaseToken, array $diagnostics, ?string $lastError = null, ?int $now = null): bool
    {
        if (!in_array($state, [self::RUNNING, self::AWAITING_ACTION], true)) {
            throw new \InvalidArgumentException("A coder CI transition targets running or awaiting_action, not '{$state}'.");
        }
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs
               SET state = :state, diagnostics = :diagnostics, last_error = :error, updated_at = :now
             WHERE id = :job AND state = 'waiting_ci_review'
               AND controller_worker_id = :worker AND controller_lease_token = :token
               AND cancellation_requested = 0
            SQL
        );
        $stmt->execute([
            'state' => $state,
            'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
            'error' => $lastError,
            'now' => $now,
            'job' => $jobId,
            'worker' => $workerId,
            'token' => $leaseToken,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Controller-owned request of a follow-up fix run (a red CI classification or an accepted finding).
     * It records the leasable flag, the target head and the immutable evidence ids in one transaction
     * and moves the job to `running`, from where the worker whose slot it already holds re-leases it.
     * The request and its evidence stay durable until the next publication request is recorded.
     *
     * @param array<string, mixed> $evidence    immutable evidence ids (CI event key or finding ids)
     * @param array<string, mixed> $diagnostics
     */
    public function requestFixRun(
        int $jobId,
        int $workerId,
        string $controllerToken,
        string $head,
        array $evidence,
        array $diagnostics,
        ?string $lastError = null,
        ?int $now = null,
    ): bool {
        if ($head === '') {
            throw new \InvalidArgumentException('A fix run needs the head it fixes.');
        }
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs
               SET state = 'running', fix_run_requested = 1, fix_run_head = :head,
                   fix_run_base_head = current_head,
                   fix_run_base_generation = lease_generation,
                   fix_run_evidence = :evidence, diagnostics = :diagnostics, last_error = :error, updated_at = :now
             WHERE id = :job AND state = 'waiting_ci_review'
               AND controller_worker_id = :worker AND controller_lease_token = :token
               AND cancellation_requested = 0
            SQL
        );
        $stmt->execute([
            'head' => strtolower($head),
            'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
            'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
            'error' => $lastError,
            'now' => $now,
            'job' => $jobId,
            'worker' => $workerId,
            'token' => $controllerToken,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Orchestrator-owned request of an epic fix run. Unlike {@see self::requestFixRun()} it has no
     * `waiting_ci_review` or controller-identity preconditions: an epic job stays in `awaiting_action`
     * after its draft pull request is published and the orchestrator owns its labels and terminal
     * lifecycle, so the orchestrator — which never sees the controller token — requests the fix run
     * directly on the `(repository, issue)` job. The durable fix-run machinery (`fix_run_requested`,
     * the leasable flag and the re-lease) is the same as the standalone path; only the prompt source
     * differs. The head is the reviewed head the hot review requested changes on.
     *
     * @param array<string, mixed> $evidence    immutable epic hot-review evidence ids (verdict + head)
     * @param array<string, mixed> $diagnostics
     */
    public function requestEpicFixRun(
        int $jobId,
        string $head,
        array $evidence,
        array $diagnostics,
        ?string $lastError = null,
        ?int $now = null,
    ): bool {
        if ($head === '') {
            throw new \InvalidArgumentException('An epic fix run needs the head it fixes.');
        }
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs
               SET state = 'running', fix_run_requested = 1, fix_run_head = :head,
                   fix_run_base_head = current_head,
                   fix_run_base_generation = lease_generation,
                   fix_run_evidence = :evidence, diagnostics = :diagnostics, last_error = :error, updated_at = :now
             WHERE id = :job AND source = 'epic'
               AND state IN ('running', 'awaiting_action')
               AND cancellation_requested = 0
            SQL
        );
        $stmt->execute([
            'head' => strtolower($head),
            'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
            'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
            'error' => $lastError,
            'now' => $now,
            'job' => $jobId,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Controller-owned request of a merge-conflict fix run. It records the leasable fix-run flag and the
     * per-head attempt counter in ONE transaction, so the per-job ceiling can never be bypassed by a crash
     * between the two writes: either the fix run is requested and the attempt is counted, or neither happens.
     * The attempt row is inserted directly as `confirmed` — there is no external side effect to reconcile,
     * the row is only a durable counter.
     *
     * @param array<string, mixed> $evidence       immutable evidence ids (`kind`, `base_ref`, `head`, `base`)
     * @param array<string, mixed> $diagnostics
     * @param array<string, mixed> $attemptPayload
     */
    public function requestConflictResolveFixRun(
        string $repository,
        string $idempotencyKey,
        int $jobId,
        int $workerId,
        string $controllerToken,
        string $head,
        array $evidence,
        array $diagnostics,
        array $attemptPayload,
        ?string $lastError = null,
        ?int $now = null,
    ): bool {
        if ($head === '') {
            throw new \InvalidArgumentException('A conflict-resolve fix run needs the head it fixes.');
        }
        if ($idempotencyKey === '') {
            throw new \InvalidArgumentException('A conflict-resolve fix run needs its idempotency key.');
        }
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($repository, $idempotencyKey, $jobId, $workerId, $controllerToken, $head, $evidence, $diagnostics, $attemptPayload, $lastError, $now): bool {
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'running', fix_run_requested = 1, fix_run_head = :head,
                       fix_run_base_head = current_head,
                       fix_run_base_generation = lease_generation,
                       fix_run_evidence = :evidence, diagnostics = :diagnostics, last_error = :error, updated_at = :now
                 WHERE id = :job AND state = 'waiting_ci_review'
                   AND controller_worker_id = :worker AND controller_lease_token = :token
                   AND cancellation_requested = 0
                SQL
            );
            $stmt->execute([
                'head' => strtolower($head),
                'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
                'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
                'error' => $lastError,
                'now' => $now,
                'job' => $jobId,
                'worker' => $workerId,
                'token' => $controllerToken,
            ]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare(
                "INSERT OR IGNORE INTO coder_publications (repository, idempotency_key, job_id, action, state, payload, created_at, updated_at)
                 VALUES (:repository, :key, :job, 'conflict_resolve', 'confirmed', :payload, :now, :now)"
            )->execute([
                'repository' => $repository,
                'key' => $idempotencyKey,
                'job' => $jobId,
                'payload' => json_encode($attemptPayload, JSON_THROW_ON_ERROR),
                'now' => $now,
            ]);

            return true;
        });
    }

    /**
     * Escalate a running conflict-resolution fix run back to `awaiting_action` for a human decision —
     * a conflict the engine cannot resolve without dropping a side, or a rebase. It releases the worker
     * slot and establishes durable controller ownership exactly like a publication request does, so the
     * controller can poll the already-open pull request toward `merged`/`closed` and worker recovery
     * can never requeue the escalated job. The fresh controller token is never handed to the worker.
     *
     * @param array<string, mixed> $diagnostics
     */
    public function escalateFixRunToAwaitingAction(int $jobId, int $workerId, string $leaseToken, int $leaseGeneration, array $diagnostics, string $lastError, ?int $now = null): bool
    {
        $now ??= time();
        // The fix run removed the original `local_result`; record a minimal one so the controller can
        // rebuild a consistent publication request (the gate compares its lease_generation) and drive the
        // already-open pull request to its terminal state, exactly like a publication request does.
        $diagnostics['local_result'] = ['kind' => 'escalated', 'lease_generation' => $leaseGeneration];

        return $this->transaction(function (\PDO $pdo) use ($jobId, $workerId, $leaseToken, $diagnostics, $lastError, $now): bool {
            $controllerToken = bin2hex(random_bytes(16));
            $controllerExpires = $now + 300;
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'awaiting_action', diagnostics = :diagnostics, last_error = :error, updated_at = :now,
                       controller_worker_id = :worker, controller_lease_token = :token, controller_lease_expires_at = :expires,
                       worker_id = NULL, lease_token = NULL, leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL,
                       fix_run_requested = 0, fix_run_head = NULL, fix_run_base_head = NULL, fix_run_base_generation = 0,
                       fix_run_evidence = '{}'
                 WHERE id = :job AND worker_id = :worker AND lease_token = :lease
                   AND lease_expires_at > :now AND state IN ('starting', 'running')
                   AND cancellation_requested = 0
                SQL
            );
            $stmt->execute([
                'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
                'error' => $lastError,
                'now' => $now,
                'worker' => $workerId,
                'token' => $controllerToken,
                'expires' => $controllerExpires,
                'job' => $jobId,
                'lease' => $leaseToken,
            ]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE active_job_id = :job')
                ->execute(['now' => $now, 'job' => $jobId]);

            return true;
        });
    }

    /**
     * The controller's own unguessable token and expiry, read directly from storage. The general
     * `job()`/`jobs()` read model never exposes this token, so the worker cannot see it.
     *
     * @return array{worker_id:int, token:string, expires_at:?int}|null
     */
    public function controllerLease(int $jobId, int $workerId): ?array
    {
        $stmt = $this->connection()->prepare(
            'SELECT controller_worker_id, controller_lease_token, controller_lease_expires_at
             FROM coder_jobs WHERE id = :job AND controller_worker_id = :worker'
        );
        $stmt->execute(['job' => $jobId, 'worker' => $workerId]);
        $row = $stmt->fetch();
        if ($row === false || $row['controller_lease_token'] === null) {
            return null;
        }

        return [
            'worker_id' => (int) $row['controller_worker_id'],
            'token' => (string) $row['controller_lease_token'],
            'expires_at' => $row['controller_lease_expires_at'] === null ? null : (int) $row['controller_lease_expires_at'],
        ];
    }

    /**
     * Extend the controller lease, or reclaim an expired one. Only the controller knows the
     * unguessable token, so worker recovery can never renew or reclaim this lease.
     */
    public function renewControllerLease(int $jobId, int $workerId, string $controllerToken, int $leaseSeconds = 300, ?int $now = null): bool
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('A controller lease must have a positive duration.');
        }
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs
               SET controller_lease_expires_at = :expires, updated_at = :now
             WHERE id = :job AND controller_worker_id = :worker AND controller_lease_token = :token
               AND state IN ('awaiting_action', 'waiting_ci_review')
            SQL
        );
        $stmt->execute(['expires' => $now + $leaseSeconds, 'now' => $now, 'job' => $jobId, 'worker' => $workerId, 'token' => $controllerToken]);

        return $stmt->rowCount() === 1;
    }

    /** Controller-owned transition of an `awaiting_action` job into `waiting_ci_review` after publication. */
    public function transitionToWaitingCiReview(int $jobId, int $workerId, string $controllerToken, ?int $now = null): bool
    {
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs SET state = 'waiting_ci_review', updated_at = :now
             WHERE id = :job AND state = 'awaiting_action'
               AND controller_worker_id = :worker AND controller_lease_token = :token
               AND controller_lease_expires_at > :now AND cancellation_requested = 0
            SQL
        );
        $stmt->execute(['now' => $now, 'job' => $jobId, 'worker' => $workerId, 'token' => $controllerToken]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Controller-owned transition of a no-commit fix run into `waiting_ci_review`, clearing the stored
     * `local_commit` marker in the same write. The `committed === false` marker is what identifies the
     * no-commit fix run; once it is consumed, a later `awaiting_action` (a CI escalation that reuses the
     * job's diagnostics) no longer matches the controller's short-circuit, so the escalation is not
     * undone on the next poll.
     */
    public function transitionNoCommitFixRunToWaitingCiReview(int $jobId, int $workerId, string $controllerToken, ?int $now = null, ?Locale $locale = null): bool
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $workerId, $controllerToken, $now, $locale): bool {
            $job = $this->job($jobId);
            if ($job === null) {
                return false;
            }
            $diagnostics = $job['diagnostics'];
            unset($diagnostics['local_commit']);
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs SET state = 'waiting_ci_review', diagnostics = :diagnostics, updated_at = :now
                 WHERE id = :job AND state = 'awaiting_action'
                   AND controller_worker_id = :worker AND controller_lease_token = :token
                   AND controller_lease_expires_at > :now AND cancellation_requested = 0
                SQL
            );
            $stmt->execute([
                'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
                'now' => $now,
                'job' => $jobId,
                'worker' => $workerId,
                'token' => $controllerToken,
            ]);

            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $commit = $job['diagnostics']['local_commit'] ?? [];
            $head = $job['current_head'];
            $ids = $commit['review_fix']['ids'] ?? [];
            if ($job['source'] === self::SOURCE_STANDALONE && $job['pull_request_number'] !== null
                && ($commit['committed'] ?? null) === false
                && is_string($head) && $head !== ''
                && ($commit['head'] ?? null) === $head
                && ($commit['review_fix']['head'] ?? null) === $head
                && ($diagnostics['local_result']['head'] ?? null) === $head
                && is_array($ids) && $ids !== []
                && array_all($ids, static fn (mixed $id): bool => is_string($id) && trim($id) !== '')) {
                $ids = array_unique($ids);
                sort($ids, SORT_STRING);
                $repo = $job['repository'];
                $pr = $job['pull_request_number'];
                $pdo->prepare(
                    <<<'SQL'
                    INSERT INTO coder_notifications (job_id, kind, review_key, text, created_at)
                    VALUES (:job, 'review_no_commit', :key, :text, :now)
                    ON CONFLICT(review_key) DO NOTHING
                    SQL
                )->execute([
                    'job' => $jobId,
                    'key' => json_encode([strtolower($repo), $pr, $head, $ids], JSON_THROW_ON_ERROR),
                    'text' => "{$repo}#{$pr} ({$head}): ".($locale ?? new Locale())->t('coder.review_no_commit'),
                    'now' => $now,
                ]);
            }

            return true;
        });
    }

    /**
     * Controller-owned recovery of a merge-conflict `awaiting_action` job whose pull request head has
     * advanced past the stored `current_head` (a human resolved the conflict and pushed) and is no
     * longer conflicted. The state and the new head are written atomically with a reset of the job's
     * merge-conflict attempt counters, so the next CI and review poll read the same head a later fix run
     * requests: `requestFixRun(head=H_new)` then captures `fix_run_base_head = current_head = H_new`, and
     * `assignFixRun()`'s stale-head guard sees `fix_run_head === fix_run_base_head` instead of silently
     * dropping the run and looping. The transition is cancellation-safe and the head is stored
     * lowercased, matching every other write.
     *
     * The attempt and fetch-failure counters are cleared in the same transaction because a human
     * resolution starts a fresh conflict history: without it, a job that conflicts again on the new head
     * (the base moved again) would be pre-ceiling'd by the pre-recovery attempts and never get a single
     * attempt for the new conflict.
     */
    public function recoverConflictResolution(int $jobId, int $workerId, string $controllerToken, string $head, ?int $now = null): bool
    {
        if ($head === '') {
            throw new \InvalidArgumentException('A conflict-resolution recovery needs the new head.');
        }
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $workerId, $controllerToken, $head, $now): bool {
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs SET state = 'waiting_ci_review', current_head = :head, updated_at = :now
                 WHERE id = :job AND state = 'awaiting_action'
                   AND controller_worker_id = :worker AND controller_lease_token = :token
                   AND cancellation_requested = 0
                SQL
            );
            $stmt->execute([
                'head' => strtolower($head),
                'now' => $now,
                'job' => $jobId,
                'worker' => $workerId,
                'token' => $controllerToken,
            ]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare(
                "DELETE FROM coder_publications WHERE job_id = :job AND action IN ('conflict_resolve', 'conflict_resolve_fetch')"
            )->execute(['job' => $jobId]);

            return true;
        });
    }

    /**
     * Reconcile every expired lease and return already reconciling jobs again until they reach a
     * final state. A worker that could not take the local lock therefore cannot strand a job forever.
     * Jobs stop being executable and workers become free, but expired jobs remain reconciling until
     * requeue() explicitly authorizes another assignment. Controller-owned jobs — `waiting_ci_review`,
     * and `awaiting_action` holding a local publication request — are exempt: their controller token
     * and expiry are stable and only the controller may release them. A requested fix run
     * (`fix_run_requested = 1`) is also exempt: it is re-leased by a free worker (its own slot, or a
     * take-over once its lease expires), never reconciled back to the original prompt.
     *
     * @return list<int> job ids requiring reconciliation
     */
    public function reconcileExpiredLeases(?int $now = null): array
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($now): array {
            $stmt = $pdo->prepare(
                <<<'SQL'
                SELECT id FROM coder_jobs
                 WHERE (state = 'reconciling' AND worker_id IS NULL AND lease_token IS NULL)
                    OR (fix_run_requested = 0 AND lease_expires_at IS NOT NULL AND lease_expires_at <= :now
                        AND (state IN ('starting', 'running', 'reconciling')
                             OR (state = 'awaiting_action' AND controller_worker_id IS NULL)))
                 ORDER BY id
                SQL
            );
            $stmt->execute(['now' => $now]);
            $ids = array_values(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
            $release = $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE active_job_id = :job');
            $expire = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'reconciling', worker_id = NULL, lease_token = NULL,
                       leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL,
                       last_error = 'Lease expired; reconciliation required.', updated_at = :now
                 WHERE id = :job AND lease_expires_at <= :now
                SQL
            );
            foreach ($ids as $id) {
                $release->execute(['now' => $now, 'job' => $id]);
                $expire->execute(['now' => $now, 'job' => $id]);
            }

            return $ids;
        });
    }

    /** Explicitly finish reconciliation and make the job eligible for a fresh lease generation. */
    public function requeue(int $jobId, ?int $now = null): bool
    {
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs
               SET state = 'queued', controller_worker_id = NULL, controller_lease_token = NULL,
                   controller_lease_expires_at = NULL, updated_at = :now
             WHERE id = :job AND state = 'reconciling' AND worker_id IS NULL AND lease_token IS NULL
               AND cancellation_requested = 0
            SQL
        );
        $stmt->execute(['now' => $now, 'job' => $jobId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Explicit maintainer override that returns a failed job to its resumable state in one
     * transaction. A failed fix run (`fix_run_requested = 1`) resumes as `running` so
     * `assignFixRun()` re-acquires it and continues the fix run on the same session and pull
     * request; any other failed job resumes as `queued` so `assign()` re-acquires it as an in-place
     * resume by `session_id`/`engine_complete` rather than a replay of the original prompt.
     *
     * The override clears every marker that would let a background pass act on the revived job: the
     * worker lease and its timestamps, the worker's `active_job_id` when it still points at the job,
     * and the cleanup markers. Only delivered review reminders retain their keys. Pending reminders are stale
     * after an override. Delete all failure notifications (sent and unsent), not
     * just the unsent ones: `coder_notifications` has a unique `(job_id, kind)` index and
     * `recordNotification()` inserts with `INSERT OR IGNORE`, so a leftover already-sent row would
     * make the next failure of the same kind silently invisible to the controller.
     *
     * It is fail-closed: nothing changes unless the job is currently `failed`, is not
     * `cancellation_requested`, has no scheduled-but-incomplete cleanup (the janitor may still delete
     * that worktree; once cleanup is complete the worker's `prepare()` rebuilds it), is the latest job
     * for its issue with no other active job for the same issue (a `retryIntake()` successor must win),
     * and — for a fix run — `fix_run_head` still equals `fix_run_base_head` (a stale head is defense
     * in depth only; `assignFixRun()` already consumes a stale request before the job can fail).
     */
    public function resumeJob(int $jobId, ?int $now = null): bool
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $now): bool {
            $job = $this->job($jobId);
            if ($job === null || $job['state'] !== self::FAILED || $job['cancellation_requested']) {
                return false;
            }
            // Fail-closed: never revive a job whose worktree the janitor may still delete. The
            // janitor removes a scheduled-but-incomplete cleanup; refusing here means the resume runs
            // only once the cleanup is done (the worker then rebuilds the worktree) or was never
            // scheduled.
            if ($job['cleanup_scheduled_at'] !== null && $job['cleanup_completed_at'] === null) {
                return false;
            }
            // Fail-closed: never revive a superseded job. A newer job for the same issue — an active
            // `retryIntake()` successor, or one already delivered — must win; a stale resume would
            // otherwise open a second job publishing a competing pull request for the same issue.
            if ($job['issue_number'] !== null) {
                $active = $pdo->prepare(
                    "SELECT id FROM coder_jobs WHERE repository = :repository AND issue_number = :issue
                       AND state IN ('queued', 'starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
                      LIMIT 1"
                );
                $active->execute(['repository' => $job['repository'], 'issue' => $job['issue_number']]);
                if ($active->fetchColumn() !== false) {
                    return false;
                }
                $latest = $pdo->prepare('SELECT id FROM coder_jobs WHERE repository = :repository AND issue_number = :issue ORDER BY id DESC LIMIT 1');
                $latest->execute(['repository' => $job['repository'], 'issue' => $job['issue_number']]);
                $latestId = $latest->fetchColumn();
                if ($latestId === false || (int) $latestId !== $jobId) {
                    return false;
                }
            }
            $target = self::QUEUED;
            if ($job['fix_run_requested']) {
                $fixHead = $job['fix_run_head'];
                $baseHead = $job['fix_run_base_head'];
                if ($fixHead !== null && $baseHead !== null && !hash_equals(strtolower($fixHead), strtolower($baseHead))) {
                    return false;
                }
                $target = self::RUNNING;
            }
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = :state, worker_id = NULL, completed_at = NULL, last_error = NULL,
                       lease_token = NULL, leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL,
                       cleanup_scheduled_at = NULL, cleanup_path = NULL, cleanup_completed_at = NULL,
                       cleanup_claimed_at = NULL,
                       updated_at = :now
                 WHERE id = :job AND state = 'failed' AND cancellation_requested = 0
                SQL
            );
            $stmt->execute(['state' => $target, 'now' => $now, 'job' => $jobId]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE active_job_id = :job')
                ->execute(['now' => $now, 'job' => $jobId]);
            $pdo->prepare('DELETE FROM coder_notifications WHERE job_id = :job AND (review_key IS NULL OR sent_at IS NULL)')
                ->execute(['job' => $jobId]);

            return true;
        });
    }

    /** A failed reconciliation is terminal and retains the diagnostics needed for manual recovery. */
    public function failReconciliation(int $jobId, string $error, ?int $now = null): bool
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $error, $now): bool {
            $job = $this->job($jobId);
            if ($job === null || $job['state'] !== self::RECONCILING || $job['worker_id'] !== null) {
                return false;
            }
            $diagnostics = $job['diagnostics'];
            $diagnostics['reconciliation_error'] = $error;
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'failed', last_error = :error, diagnostics = :diagnostics,
                       completed_at = :now, updated_at = :now
                 WHERE id = :job AND state = 'reconciling' AND worker_id IS NULL AND lease_token IS NULL
                SQL
            );
            $stmt->execute([
                'error' => $error,
                'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
                'now' => $now,
                'job' => $jobId,
            ]);

            return $stmt->rowCount() === 1;
        });
    }

    /** Cancellation is durable and terminal; it also releases worker capacity transactionally. */
    public function cancel(int $jobId, ?int $now = null, ?string $reason = null): bool
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $now, $reason): bool {
            $job = $this->job($jobId);
            if ($job === null || in_array($job['state'], self::TERMINAL_STATES, true)) {
                return false;
            }
            $diagnostics = $job['diagnostics'];
            if ($reason !== null) {
                $diagnostics['cancellation'] = ['reason' => $reason, 'requested_at' => $now];
            }
            if ($job['worker_id'] !== null) {
                $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE id = :worker AND active_job_id = :job')
                    ->execute(['now' => $now, 'worker' => $job['worker_id'], 'job' => $jobId]);
            }
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'cancelled', cancellation_requested = 1, cancellation_requested_at = :now,
                       cancelled_at = :now, completed_at = :now, lease_token = NULL,
                       controller_worker_id = NULL, controller_lease_token = NULL, controller_lease_expires_at = NULL,
                       leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL, updated_at = :now,
                       diagnostics = :diagnostics
                 WHERE id = :job AND state NOT IN ('cancelled', 'failed', 'done')
                SQL
            );
            $stmt->execute(['now' => $now, 'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR), 'job' => $jobId]);

            return $stmt->rowCount() === 1;
        });
    }

    /** Preserve a process cleanup error without changing the already durable cancelled outcome. */
    public function recordCancellationError(int $jobId, string $error, ?int $now = null): bool
    {
        $now ??= time();
        $job = $this->job($jobId);
        if ($job === null || $job['state'] !== self::CANCELLED) {
            return false;
        }
        $diagnostics = $job['diagnostics'];
        $diagnostics['cancellation']['reconciliation_error'] = $error;
        $stmt = $this->connection()->prepare(
            "UPDATE coder_jobs SET diagnostics = :diagnostics, last_error = :error, updated_at = :now
             WHERE id = :job AND state = 'cancelled'"
        );
        $stmt->execute([
            'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
            'error' => $error,
            'now' => $now,
            'job' => $jobId,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Mark a terminal job's `coder:do-it` label reconciliation as complete, exactly once. The
     * marker is the durable once-per-job idempotency boundary: a repeated controller pass, or a crash
     * after the label was removed, never removes the label again.
     */
    public function markDoItLabelResolved(int $jobId, ?int $now = null): bool
    {
        $now ??= time();
        $stmt = $this->connection()->prepare(
            "UPDATE coder_jobs SET do_it_label_resolved_at = :now, updated_at = :now
             WHERE id = :job AND do_it_label_resolved_at IS NULL AND state IN ('failed', 'cancelled')"
        );
        $stmt->execute(['now' => $now, 'job' => $jobId]);

        return $stmt->rowCount() === 1;
    }

    /** @param array<string, mixed>|null $diagnostics */
    public function complete(int $jobId, int $workerId, string $leaseToken, ?array $diagnostics = null, ?int $now = null): bool
    {
        return $this->finish($jobId, $workerId, $leaseToken, self::DONE, null, $diagnostics, $now);
    }

    /** @param array<string, mixed>|null $diagnostics */
    public function fail(int $jobId, int $workerId, string $leaseToken, string $error, ?array $diagnostics = null, ?int $now = null): bool
    {
        return $this->finish($jobId, $workerId, $leaseToken, self::FAILED, $error, $diagnostics, $now);
    }

    /**
     * Atomically record a trusted intake event and enqueue its job. The event key is the idempotency
     * boundary: a concurrent or repeated delivery returns null and creates no second job.
     *
     * @param array<string, mixed> $diagnostics
     */
    public function enqueueIntake(
        string $repository,
        string $eventKey,
        string $branch,
        int $issueNumber,
        array $diagnostics,
        ?int $now = null,
    ): ?int {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($repository, $eventKey, $branch, $issueNumber, $diagnostics, $now): ?int {
            $active = $pdo->prepare(
                <<<'SQL'
                SELECT id FROM coder_jobs
                 WHERE repository = :repository AND issue_number = :issue
                   AND state IN ('queued', 'starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
                 LIMIT 1
                SQL
            );
            $active->execute(['repository' => $repository, 'issue' => $issueNumber]);
            if ($active->fetchColumn() !== false) {
                return null;
            }
            $stmt = $pdo->prepare(
                'INSERT OR IGNORE INTO coder_processed_events (repository, event_key, job_id, processed_at) VALUES (:repository, :key, NULL, :now)'
            );
            $stmt->execute(['repository' => $repository, 'key' => $eventKey, 'now' => $now]);
            if ($stmt->rowCount() !== 1) {
                return null;
            }
            $jobId = $this->enqueue($repository, $branch, $issueNumber, diagnostics: $diagnostics, now: $now);
            $pdo->prepare('UPDATE coder_processed_events SET job_id = :job WHERE repository = :repository AND event_key = :key')
                ->execute(['job' => $jobId, 'repository' => $repository, 'key' => $eventKey]);

            return $jobId;
        });
    }

    /** @return array{issue_number:int, page:int} the last examined issue and the next page of a capped scan */
    public function intakeCursor(string $repository): array
    {
        $stmt = $this->connection()->prepare('SELECT issue_number, page FROM coder_intake_cursors WHERE repository = :repository');
        $stmt->execute(['repository' => $repository]);
        $row = $stmt->fetch();

        return $row === false ? ['issue_number' => 0, 'page' => 1] : ['issue_number' => (int) $row['issue_number'], 'page' => (int) $row['page']];
    }

    public function saveIntakeCursor(string $repository, int $issueNumber, ?int $now = null, int $page = 1): void
    {
        if ($issueNumber < 0 || $page < 1) {
            throw new \InvalidArgumentException('A coder intake cursor needs a non-negative issue number and a positive page.');
        }
        $this->connection()->prepare(
            <<<'SQL'
            INSERT INTO coder_intake_cursors (repository, page, offset, issue_number, updated_at)
            VALUES (:repository, :page, 0, :issue, :now)
            ON CONFLICT(repository) DO UPDATE SET page = excluded.page, offset = 0, issue_number = excluded.issue_number, updated_at = excluded.updated_at
            SQL
        )->execute(['repository' => $repository, 'issue' => $issueNumber, 'page' => $page, 'now' => $now ?? time()]);
    }

    /** Repository after which the next round-robin pass starts. */
    public function intakeSchedule(): ?string
    {
        $repository = $this->query($this->connection(), 'SELECT repository FROM coder_intake_schedule WHERE id = 1')->fetchColumn();

        return $repository === false ? null : (string) $repository;
    }

    public function saveIntakeSchedule(string $repository, ?int $now = null): void
    {
        $this->connection()->prepare(
            <<<'SQL'
            INSERT INTO coder_intake_schedule (id, repository, updated_at) VALUES (1, :repository, :now)
            ON CONFLICT(id) DO UPDATE SET repository = excluded.repository, updated_at = excluded.updated_at
            SQL
        )->execute(['repository' => $repository, 'now' => $now ?? time()]);
    }

    /** Record an intake event exactly once within a repository. */
    public function recordProcessedEvent(string $repository, string $eventKey, ?int $jobId = null, ?int $now = null): bool
    {
        $stmt = $this->connection()->prepare(
            'INSERT OR IGNORE INTO coder_processed_events (repository, event_key, job_id, processed_at) VALUES (:repository, :key, :job, :now)'
        );
        $stmt->execute(['repository' => $repository, 'key' => $eventKey, 'job' => $jobId, 'now' => $now ?? time()]);

        return $stmt->rowCount() === 1;
    }

    /** @return list<string> */
    public function processedEventKeys(int $jobId): array
    {
        $stmt = $this->connection()->prepare('SELECT event_key FROM coder_processed_events WHERE job_id = :job ORDER BY event_key');
        $stmt->execute(['job' => $jobId]);

        return array_values(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * Active jobs with an associated pull request, oldest first. Unlike {@see self::jobs()} filtered by
     * the controller states, this includes the worker-owned `starting`, `running` and `reconciling`
     * states (which `ControllerDriver::controllerJobs()` never sees), so a trusted @mention on a coder
     * PR is acknowledged even while the fix-run is in flight.
     *
     * @return list<array<string, mixed>>
     */
    public function reactionCandidates(): array
    {
        $stmt = $this->connection()->prepare(
            "SELECT * FROM coder_jobs WHERE pull_request_number IS NOT NULL AND state IN ('starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action') ORDER BY id"
        );
        $stmt->execute();

        return array_values(array_map(self::jobRow(...), $stmt->fetchAll()));
    }

    /** True when the immutable comment id already carries a durable reacted marker. */
    public function commentReacted(string $repository, int $commentId): bool
    {
        $stmt = $this->connection()->prepare(
            'SELECT 1 FROM coder_processed_events WHERE repository = :repository AND event_key = :key'
        );
        $stmt->execute(['repository' => $repository, 'key' => self::commentReactedKey($commentId)]);

        return $stmt->fetchColumn() !== false;
    }

    /** Record the durable comment-reacted marker after a successful reaction POST. */
    public function markCommentReacted(string $repository, int $commentId, ?int $jobId = null, ?int $now = null): bool
    {
        if ($commentId < 1) {
            throw new \InvalidArgumentException('A comment id must be positive.');
        }

        return $this->recordProcessedEvent($repository, self::commentReactedKey($commentId), $jobId, $now);
    }

    private static function commentReactedKey(int $commentId): string
    {
        return 'react:comment:'.$commentId;
    }

    /**
     * Record an explicit retry without changing the job state. A later, deliberate queue operation
     * must decide whether retrying is valid; polling cannot resurrect work by writing this event.
     *
     * @param array<string, mixed> $payload
     */
    public function recordRetry(int $jobId, string $reason, array $payload = [], ?int $now = null): int
    {
        return $this->recordCounterEvent($jobId, 'retry', $reason, $payload, $now);
    }

    /** @param array<string, mixed> $payload */
    public function recordDispute(int $jobId, string $reason, array $payload = [], ?int $now = null): int
    {
        return $this->recordCounterEvent($jobId, 'dispute', $reason, $payload, $now);
    }

    /** @return list<array{id:int, job_id:int, kind:string, reason:string, payload:array<string, mixed>, created_at:int}> */
    public function events(int $jobId): array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM coder_job_events WHERE job_id = :job ORDER BY id');
        $stmt->execute(['job' => $jobId]);
        $events = [];
        foreach ($stmt->fetchAll() as $row) {
            $payload = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
            $events[] = [
                'id' => (int) $row['id'],
                'job_id' => (int) $row['job_id'],
                'kind' => (string) $row['kind'],
                'reason' => (string) $row['reason'],
                'payload' => is_array($payload) ? $payload : [],
                'created_at' => (int) $row['created_at'],
            ];
        }

        return $events;
    }

    /**
     * Record a durable Telegram notification request, idempotently per (job, kind). The worker only
     * records the request; the controller sends it and marks it sent after success.
     */
    public function recordNotification(int $jobId, string $kind, string $text, ?int $now = null): int
    {
        if (!in_array($kind, ['quota', 'window', 'long_limit', 'rate', 'environmental', 'code'], true)) {
            throw new \InvalidArgumentException("Unknown coder notification kind '{$kind}'.");
        }
        $now ??= time();
        $this->connection()->prepare(
            'INSERT OR IGNORE INTO coder_notifications (job_id, kind, text, created_at) VALUES (:job, :kind, :text, :now)'
        )->execute(['job' => $jobId, 'kind' => $kind, 'text' => $text, 'now' => $now]);
        $stmt = $this->connection()->prepare('SELECT id FROM coder_notifications WHERE job_id = :job AND kind = :kind');
        $stmt->execute(['job' => $jobId, 'kind' => $kind]);

        return (int) $stmt->fetchColumn();
    }

    /** @return list<array{id:int, job_id:int, kind:string, text:string, created_at:int, sent_at:?int}> */
    public function unsentNotifications(): array
    {
        $rows = $this->query($this->connection(), 'SELECT * FROM coder_notifications WHERE sent_at IS NULL ORDER BY id')->fetchAll();
        $notifications = [];
        foreach ($rows as $row) {
            $notifications[] = [
                'id' => (int) $row['id'],
                'job_id' => (int) $row['job_id'],
                'kind' => (string) $row['kind'],
                'text' => (string) $row['text'],
                'created_at' => (int) $row['created_at'],
                'sent_at' => $row['sent_at'] === null ? null : (int) $row['sent_at'],
            ];
        }

        return $notifications;
    }

    /** Mark a notification sent only once; a repeated mark is a no-op. */
    public function markNotificationSent(int $id, ?int $now = null): bool
    {
        $stmt = $this->connection()->prepare('UPDATE coder_notifications SET sent_at = :now WHERE id = :id AND sent_at IS NULL');
        $stmt->execute(['now' => $now ?? time(), 'id' => $id]);

        return $stmt->rowCount() === 1;
    }

    /** @return list<array{id:int, job_id:int, attempt:int, signature:string, class:string, reason:?string, created_at:int}> */
    public function attempts(int $jobId): array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM coder_job_attempts WHERE job_id = :job ORDER BY attempt');
        $stmt->execute(['job' => $jobId]);

        return array_values(array_map(self::attemptRow(...), $stmt->fetchAll()));
    }

    public function attemptCount(int $jobId): int
    {
        $stmt = $this->connection()->prepare('SELECT COUNT(*) FROM coder_job_attempts WHERE job_id = :job');
        $stmt->execute(['job' => $jobId]);

        return (int) $stmt->fetchColumn();
    }

    /** @return array{id:int, job_id:int, attempt:int, signature:string, class:string, reason:?string, created_at:int}|null */
    public function lastAttempt(int $jobId): ?array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM coder_job_attempts WHERE job_id = :job ORDER BY attempt DESC LIMIT 1');
        $stmt->execute(['job' => $jobId]);
        $row = $stmt->fetch();

        return $row === false ? null : self::attemptRow($row);
    }

    /** Record one diagnosis attempt without changing the job state (the terminal plateau/ceiling path). */
    public function recordAttempt(int $jobId, int $attempt, string $signature, string $class, ?string $reason, ?int $now = null): int
    {
        if ($attempt < 1) {
            throw new \InvalidArgumentException('A coder attempt number must be positive.');
        }
        $now ??= time();
        $this->connection()->prepare(
            'INSERT INTO coder_job_attempts (job_id, attempt, signature, class, reason, created_at) VALUES (:job, :attempt, :signature, :class, :reason, :now)'
        )->execute([
            'job' => $jobId, 'attempt' => $attempt, 'signature' => $signature, 'class' => $class, 'reason' => $reason, 'now' => $now,
        ]);

        return (int) $this->connection()->lastInsertId();
    }

    /**
     * Record a diagnosis attempt and requeue the job for a bounded retry in one transaction. The retry
     * continues the same `session_id` and worktree (never a new session or a transcript replay), and the
     * attempt provenance is durable so the plateau/ceiling comparison survives a process restart. The
     * worker slot and lease are released exactly like `park()`, but without a `retry_after` cooldown: the
     * next assignment is immediate.
     *
     * @param array<string, mixed> $diagnostics
     */
    public function retryFailure(
        int $jobId,
        int $workerId,
        string $leaseToken,
        int $attempt,
        string $signature,
        string $class,
        ?string $reason,
        array $diagnostics,
        ?int $now = null,
        ?string $sessionId = null,
    ): bool {
        if ($attempt < 1) {
            throw new \InvalidArgumentException('A coder attempt number must be positive.');
        }
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $workerId, $leaseToken, $attempt, $signature, $class, $reason, $diagnostics, $now, $sessionId): bool {
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'queued', worker_id = NULL, lease_token = NULL,
                       leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL,
                       diagnostics = :diagnostics, session_id = COALESCE(:session, session_id), updated_at = :now
                 WHERE id = :job AND worker_id = :worker AND lease_token = :token
                   AND state IN ('starting', 'running') AND lease_expires_at > :now AND cancellation_requested = 0
                SQL
            );
            $stmt->execute([
                'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
                'session' => $sessionId,
                'now' => $now, 'job' => $jobId, 'worker' => $workerId, 'token' => $leaseToken,
            ]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE id = :worker AND active_job_id = :job')
                ->execute(['now' => $now, 'worker' => $workerId, 'job' => $jobId]);
            $pdo->prepare(
                'INSERT INTO coder_job_attempts (job_id, attempt, signature, class, reason, created_at) VALUES (:job, :attempt, :signature, :class, :reason, :now)'
            )->execute([
                'job' => $jobId, 'attempt' => $attempt, 'signature' => $signature, 'class' => $class, 'reason' => $reason, 'now' => $now,
            ]);

            return true;
        });
    }

    /**
     * Reset the engine session of a running job and requeue it in one transaction, so the next lease
     * starts a fresh session instead of resuming the stale id. This is the Codex `session_not_found`
     * reset: the stale id is dropped explicitly (`session_id = NULL`), because the COALESCE of
     * {@see updateContext()} would otherwise retain it, and the worker slot and lease are released
     * exactly like {@see retryFailure()} — but no attempt is recorded, so the reset never counts
     * against the retry ceiling.
     */
    public function resetSession(int $jobId, int $workerId, string $leaseToken, ?int $now = null): bool
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $workerId, $leaseToken, $now): bool {
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = 'queued', worker_id = NULL, lease_token = NULL,
                       leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL,
                       session_id = NULL, updated_at = :now
                 WHERE id = :job AND worker_id = :worker AND lease_token = :token
                   AND state IN ('starting', 'running') AND lease_expires_at > :now AND cancellation_requested = 0
                SQL
            );
            $stmt->execute(['now' => $now, 'job' => $jobId, 'worker' => $workerId, 'token' => $leaseToken]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE id = :worker AND active_job_id = :job')
                ->execute(['now' => $now, 'worker' => $workerId, 'job' => $jobId]);

            return true;
        });
    }

    /**
     * Read a job only while the exact controller lease, head and publication state are still valid.
     * Terminal cleanup may observe a cancellation request; ordinary publication may not.
     *
     * @return array<string, mixed>
     */
    public function assertPublicationLease(
        int $jobId,
        int $workerId,
        string $controllerToken,
        string $expectedHead,
        ?int $now = null,
        bool $terminalCleanup = false,
    ): array {
        $now ??= time();
        $cancellation = $terminalCleanup ? '' : ' AND cancellation_requested = 0';
        $expiry = $terminalCleanup ? '' : ' AND controller_lease_expires_at > :now';
        $stmt = $this->connection()->prepare(
            "SELECT * FROM coder_jobs
             WHERE id = :job AND current_head = :head
               AND controller_worker_id = :worker AND controller_lease_token = :token{$expiry}{$cancellation}
               AND state IN ('starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')"
        );
        $params = ['job' => $jobId, 'worker' => $workerId, 'token' => $controllerToken, 'head' => $expectedHead];
        if (!$terminalCleanup) {
            $params['now'] = $now;
        }
        $stmt->execute($params);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new \RuntimeException('Coder publication rejected: the lease, cancellation state or expected head is stale.');
        }

        return self::jobRow($row);
    }

    /** Restore the durable issue-to-PR association without weakening the controller-lease guard. */
    public function bindPullRequest(int $jobId, int $workerId, string $controllerToken, string $expectedHead, int $pullRequestNumber, ?int $now = null): bool
    {
        $this->assertPublicationLease($jobId, $workerId, $controllerToken, $expectedHead, $now);
        if ($pullRequestNumber < 1) {
            throw new \InvalidArgumentException('A pull request number must be positive.');
        }
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs SET pull_request_number = :pr, updated_at = :now
             WHERE id = :job AND (pull_request_number IS NULL OR pull_request_number = :pr)
               AND controller_worker_id = :worker AND controller_lease_token = :token AND current_head = :head
               AND controller_lease_expires_at > :now AND cancellation_requested = 0
            SQL
        );
        $stmt->execute([
            'pr' => $pullRequestNumber, 'now' => $now, 'job' => $jobId,
            'worker' => $workerId, 'token' => $controllerToken, 'head' => $expectedHead,
        ]);

        return $stmt->rowCount() === 1 || ($this->job($jobId)['pull_request_number'] ?? null) === $pullRequestNumber;
    }

    /** Request author cancellation using the durable controller identity; terminal cleanup is still gated. */
    public function requestCancellation(int $jobId, int $workerId, string $controllerToken, string $reason, ?int $now = null): bool
    {
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            UPDATE coder_jobs
               SET cancellation_requested = 1, cancellation_requested_at = :now, updated_at = :now,
                   diagnostics = json_set(diagnostics, '$.cancellation', json_object('reason', :reason, 'requested_at', :now))
             WHERE id = :job
               AND controller_worker_id = :worker AND controller_lease_token = :token
               AND state IN ('starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
            SQL
        );
        $stmt->execute(['now' => $now, 'reason' => $reason, 'job' => $jobId, 'worker' => $workerId, 'token' => $controllerToken]);

        return $stmt->rowCount() === 1;
    }

    /** Finish terminal handling, close the cursor and release lease and worker capacity atomically. */
    public function terminate(int $jobId, int $workerId, string $controllerToken, string $state, string $reason, ?int $now = null): bool
    {
        if (!in_array($state, [self::DONE, self::CANCELLED], true)) {
            throw new \InvalidArgumentException('A coder terminal transition must be done or cancelled.');
        }
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $workerId, $controllerToken, $state, $reason, $now): bool {
            $job = $this->job($jobId);
            if ($job === null || ($state === self::DONE && $job['cancellation_requested'])) {
                return false;
            }
            $diagnostics = $job['diagnostics'];
            $diagnostics['terminal'] = ['state' => $state, 'reason' => $reason, 'at' => $now];
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = :state, diagnostics = :diagnostics, completed_at = :now, updated_at = :now,
                       cursor_closed_at = :now, worker_id = NULL, lease_token = NULL, leased_at = NULL, heartbeat_at = NULL,
                       controller_worker_id = NULL, controller_lease_token = NULL, controller_lease_expires_at = NULL,
                       lease_expires_at = NULL, cancelled_at = CASE WHEN :state = 'cancelled' THEN :now ELSE cancelled_at END,
                       cancellation_requested = CASE WHEN :state = 'cancelled' THEN 1 ELSE cancellation_requested END,
                       cancellation_requested_at = CASE WHEN :state = 'cancelled' THEN COALESCE(cancellation_requested_at, :now) ELSE cancellation_requested_at END
                 WHERE id = :job
                   AND controller_worker_id = :worker AND controller_lease_token = :token
                   AND state IN ('starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
                SQL
            );
            $stmt->execute([
                'state' => $state, 'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR), 'now' => $now,
                'job' => $jobId, 'worker' => $workerId, 'token' => $controllerToken,
            ]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE id = :worker AND active_job_id = :job')
                ->execute(['now' => $now, 'worker' => $workerId, 'job' => $jobId]);

            return true;
        });
    }

    /**
     * Lease-free terminal transition for an epic-owned job. The orchestrator holds neither a worker
     * lease nor a controller token for an epic job — the epic owns the issue — so the terminal
     * transition is keyed by repository and issue, never by an identity. Only an active
     * `source=epic` job matches. `done` records a merged pull request; `cancelled` records an
     * epic-level stop (cancel, pause or block). A job that already prepared a worktree also gets its
     * cleanup scheduled, exactly like the standalone terminal lifecycle.
     *
     * @return int|null the id of the terminated job, or null when the issue has no active epic job
     */
    public function terminateEpic(string $repository, int $issueNumber, string $state, ?int $now = null): ?int
    {
        if (!in_array($state, [self::DONE, self::CANCELLED], true)) {
            throw new \InvalidArgumentException('An epic terminal transition must be done or cancelled.');
        }
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($repository, $issueNumber, $state, $now): ?int {
            // Read inside the transaction: the write lock keeps a concurrent `assign()` from moving
            // the job to a live state between this read and the write below.
            $job = $this->activeEpicJob($pdo, $repository, $issueNumber);
            if ($job === null) {
                return null;
            }
            $jobId = $job['id'];
            $diagnostics = $job['diagnostics'];
            $diagnostics['terminal'] = [
                'state' => $state,
                'reason' => $state === self::DONE ? 'merged' : 'epic stopped',
                'at' => $now,
            ];

            // A live `starting`/`running` job still has an engine process in its worktree. Record the
            // requested outcome and request cancellation, but keep the worker assignment AND the
            // worker slot reserved and schedule no cleanup here: the worker reconciles (stops) the
            // engine first, then completes the handoff via {@see completeEpicTerminal()}.
            if (in_array($job['state'], [self::STARTING, self::RUNNING], true)) {
                $diagnostics['epic_terminal'] = $diagnostics['terminal'];
                $stmt = $pdo->prepare(
                    <<<'SQL'
                    UPDATE coder_jobs
                       SET state = :state, diagnostics = :diagnostics, completed_at = :now, updated_at = :now,
                           cancellation_requested = 1, cancellation_requested_at = COALESCE(cancellation_requested_at, :now),
                           lease_token = NULL, leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL,
                           cancelled_at = CASE WHEN :state = 'cancelled' THEN :now ELSE cancelled_at END
                     WHERE id = :job AND state IN ('starting', 'running')
                    SQL
                );
                $stmt->execute([
                    'state' => $state,
                    'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
                    'now' => $now,
                    'job' => $jobId,
                ]);
                if ($stmt->rowCount() !== 1) {
                    return null;
                }

                return $jobId;
            }

            // No live lease (queued, reconciling, waiting_ci_review, awaiting_action): terminate
            // directly and schedule cleanup. The write is guarded to the exact state just read, so a
            // concurrent transition can never release a worker this method did not observe.
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = :state, diagnostics = :diagnostics, completed_at = :now, updated_at = :now,
                       worker_id = NULL, lease_token = NULL, leased_at = NULL, heartbeat_at = NULL,
                       lease_expires_at = NULL,
                       controller_worker_id = NULL, controller_lease_token = NULL, controller_lease_expires_at = NULL,
                       cancelled_at = CASE WHEN :state = 'cancelled' THEN :now ELSE cancelled_at END,
                       cancellation_requested = CASE WHEN :state = 'cancelled' THEN 1 ELSE cancellation_requested END,
                       cancellation_requested_at = CASE WHEN :state = 'cancelled' THEN COALESCE(cancellation_requested_at, :now) ELSE cancellation_requested_at END
                 WHERE id = :job AND state = :read_state
                SQL
            );
            $stmt->execute([
                'state' => $state,
                'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
                'now' => $now,
                'job' => $jobId,
                'read_state' => $job['state'],
            ]);
            if ($stmt->rowCount() !== 1) {
                return null;
            }
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE active_job_id = :job')
                ->execute(['now' => $now, 'job' => $jobId]);
            if ($job['worktree'] !== null && $job['worktree'] !== '') {
                $pdo->prepare(
                    'UPDATE coder_jobs SET cleanup_path = :path, cleanup_scheduled_at = :now, updated_at = :now
                      WHERE id = :job AND cleanup_scheduled_at IS NULL'
                )->execute(['path' => $job['worktree'], 'now' => $now, 'job' => $jobId]);
            }

            return $jobId;
        });
    }

    /**
     * The post-stop half of the live epic terminal handoff. Once the worker has reconciled (stopped)
     * the engine of a job whose terminal transition was requested by {@see terminateEpic()}, it calls
     * this to free the reserved worker slot, schedule cleanup for the prepared worktree and clear the
     * pending handoff marker. The requested terminal state was already applied by terminateEpic();
     * this never changes it.
     */
    public function completeEpicTerminal(int $jobId, ?int $now = null): bool
    {
        $now ??= time();
        $job = $this->job($jobId);
        if ($job === null || !array_key_exists('epic_terminal', $job['diagnostics'])) {
            return false;
        }
        $worktree = $job['worktree'];
        $diagnostics = $job['diagnostics'];
        unset($diagnostics['epic_terminal']);

        return $this->transaction(function (\PDO $pdo) use ($jobId, $worktree, $diagnostics, $now): bool {
            $pdo->prepare('UPDATE coder_jobs SET diagnostics = :diagnostics, updated_at = :now WHERE id = :job')
                ->execute(['diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR), 'now' => $now, 'job' => $jobId]);
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE active_job_id = :job')
                ->execute(['now' => $now, 'job' => $jobId]);
            if ($worktree !== null && $worktree !== '') {
                $pdo->prepare(
                    "UPDATE coder_jobs SET cleanup_path = :path, cleanup_scheduled_at = :now, updated_at = :now
                      WHERE id = :job AND state IN ('cancelled', 'done') AND cleanup_scheduled_at IS NULL"
                )->execute(['path' => $worktree, 'now' => $now, 'job' => $jobId]);
            }

            return true;
        });
    }

    /**
     * Job ids whose live epic terminal handoff is still pending: `terminateEpic()` reserved the
     * worker slot, but the worker died before `completeEpicTerminal()` ran. The worker's restart
     * recovery reconciles these under the job lock.
     *
     * @return list<int>
     */
    public function pendingEpicTerminals(): array
    {
        $stmt = $this->query(
            $this->connection(),
            "SELECT id FROM coder_jobs WHERE json_extract(diagnostics, '$.epic_terminal.state') IS NOT NULL ORDER BY id",
        );

        return array_values(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * The latest active `source=epic` job of an issue, with diagnostics decoded, or null.
     *
     * @return array<string, mixed>|null
     */
    private function activeEpicJob(\PDO $pdo, string $repository, int $issueNumber): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT * FROM coder_jobs
              WHERE repository = :repository AND issue_number = :issue AND source = 'epic'
                AND state IN ('queued', 'starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
              ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute(['repository' => $repository, 'issue' => $issueNumber]);
        $row = $stmt->fetch();

        return $row === false ? null : self::jobRow($row);
    }

    /** Schedule, rather than perform, safe worktree cleanup after the terminal state is durable. */
    public function scheduleCleanup(int $jobId, string $path, ?int $now = null): bool
    {
        if ($path === '') {
            throw new \InvalidArgumentException('A coder cleanup path cannot be empty.');
        }
        $stmt = $this->connection()->prepare(
            "UPDATE coder_jobs SET cleanup_path = :path, cleanup_scheduled_at = :now, updated_at = :now
             WHERE id = :job AND state IN ('cancelled', 'done', 'failed') AND cleanup_scheduled_at IS NULL"
        );
        $stmt->execute(['path' => $path, 'now' => $now ?? time(), 'job' => $jobId]);

        return $stmt->rowCount() === 1;
    }

    /** @return list<array<string, mixed>> terminal jobs whose worktree cleanup is scheduled but not done */
    public function pendingCleanups(): array
    {
        $stmt = $this->connection()->prepare(
            'SELECT id, cleanup_path FROM coder_jobs
             WHERE cleanup_scheduled_at IS NOT NULL AND cleanup_completed_at IS NULL'
        );
        $stmt->execute();

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'cleanup_path' => (string) ($row['cleanup_path'] ?? ''),
        ], $stmt->fetchAll()));
    }

    /**
     * Atomically claim a scheduled cleanup for removal. It succeeds only while the job is still
     * terminal and its cleanup is still scheduled-but-incomplete, so a janitor that took its snapshot
     * before a resume cannot claim — and therefore cannot delete — the worktree of a revived job.
     */
    public function claimCleanup(int $jobId, ?int $now = null): bool
    {
        $now ??= time();
        $stmt = $this->connection()->prepare(
            "UPDATE coder_jobs SET cleanup_claimed_at = :now, updated_at = :now
              WHERE id = :job AND cleanup_scheduled_at IS NOT NULL AND cleanup_completed_at IS NULL
                AND cleanup_claimed_at IS NULL
                AND state IN ('cancelled', 'done', 'failed')"
        );
        $stmt->execute(['now' => $now, 'job' => $jobId]);

        return $stmt->rowCount() === 1;
    }

    /** Release a cleanup claim so a rejected cleanup is retried on a later janitor run. */
    public function releaseCleanupClaim(int $jobId, ?int $now = null): bool
    {
        $now ??= time();
        $stmt = $this->connection()->prepare(
            'UPDATE coder_jobs SET cleanup_claimed_at = NULL, updated_at = :now
              WHERE id = :job AND cleanup_completed_at IS NULL'
        );
        $stmt->execute(['now' => $now, 'job' => $jobId]);

        return $stmt->rowCount() === 1;
    }

    /** Record a completed worktree cleanup without touching the terminal job or its diagnostics. */
    public function completeCleanup(int $jobId, ?int $now = null): bool
    {
        $stmt = $this->connection()->prepare(
            'UPDATE coder_jobs SET cleanup_completed_at = :now, cleanup_claimed_at = NULL, updated_at = :now
             WHERE id = :job AND cleanup_scheduled_at IS NOT NULL AND cleanup_completed_at IS NULL'
        );
        $stmt->execute(['now' => $now ?? time(), 'job' => $jobId]);

        return $stmt->rowCount() === 1;
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function beginPublication(string $repository, string $key, int $jobId, string $action, array $payload, ?int $now = null): array
    {
        if ($key === '' || $action === '') {
            throw new \InvalidArgumentException('A publication needs an idempotency key and an action.');
        }
        $now ??= time();
        $stmt = $this->connection()->prepare(
            "INSERT OR IGNORE INTO coder_publications (repository, idempotency_key, job_id, action, state, payload, created_at, updated_at)
             VALUES (:repository, :key, :job, :action, 'pending', :payload, :now, :now)"
        );
        $stmt->execute([
            'repository' => $repository, 'key' => $key, 'job' => $jobId, 'action' => $action,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'now' => $now,
        ]);

        return $this->publication($repository, $key) ?? throw new \RuntimeException('The durable publication record disappeared.');
    }

    /** @return array<string, mixed>|null */
    public function publication(string $repository, string $key): ?array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM coder_publications WHERE repository = :repository AND idempotency_key = :key');
        $stmt->execute(['repository' => $repository, 'key' => $key]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        foreach (['job_id', 'created_at', 'updated_at'] as $field) {
            $row[$field] = (int) $row[$field];
        }
        foreach (['payload', 'result'] as $field) {
            $decoded = $row[$field] === null ? null : json_decode((string) $row[$field], true, 512, JSON_THROW_ON_ERROR);
            $row[$field] = is_array($decoded) ? $decoded : ($field === 'payload' ? [] : null);
        }

        return $row;
    }

    /** Count durable publication rows whose idempotency key starts with the given prefix. */
    public function publicationCount(string $repository, string $idempotencyKeyPrefix): int
    {
        $stmt = $this->connection()->prepare(
            'SELECT COUNT(*) FROM coder_publications WHERE repository = :repository AND idempotency_key LIKE :prefix'
        );
        $stmt->execute(['repository' => $repository, 'prefix' => $idempotencyKeyPrefix.'%']);

        return (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $result */
    public function confirmPublication(string $repository, string $key, array $result, ?int $now = null): void
    {
        $stmt = $this->connection()->prepare(
            "UPDATE coder_publications SET state = 'confirmed', result = :result, updated_at = :now WHERE repository = :repository AND idempotency_key = :key"
        );
        $stmt->execute(['result' => json_encode($result, JSON_THROW_ON_ERROR), 'now' => $now ?? time(), 'repository' => $repository, 'key' => $key]);
    }

    public function markPublicationUncertain(string $repository, string $key, ?int $now = null): void
    {
        $stmt = $this->connection()->prepare(
            "UPDATE coder_publications SET state = 'uncertain', updated_at = :now WHERE repository = :repository AND idempotency_key = :key AND state != 'confirmed'"
        );
        $stmt->execute(['now' => $now ?? time(), 'repository' => $repository, 'key' => $key]);
    }

    /** @return array<string, mixed>|null */
    public function latestIssueJob(string $repository, int $issueNumber): ?array
    {
        $stmt = $this->connection()->prepare('SELECT id FROM coder_jobs WHERE repository = :repository AND issue_number = :issue ORDER BY id DESC LIMIT 1');
        $stmt->execute(['repository' => $repository, 'issue' => $issueNumber]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : $this->job((int) $id);
    }

    /**
     * The active (non-terminal) job of an issue, newest first. The epic orchestrator uses this to find
     * the `source=epic` job that executed a task, so it can request an epic fix run on a REQUEST_CHANGES
     * verdict. At most one active job exists per `(repository, issue)` (intake and the epic enqueue both
     * refuse a second active job), so the newest active row is the owning job.
     *
     * @return array<string, mixed>|null
     */
    public function jobForIssue(string $repository, int $issueNumber): ?array
    {
        $stmt = $this->connection()->prepare(
            "SELECT id FROM coder_jobs WHERE repository = :repository AND issue_number = :issue
              AND state IN ('queued', 'starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
              ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute(['repository' => $repository, 'issue' => $issueNumber]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : $this->job((int) $id);
    }

    /**
     * True while the issue has an active `source=epic` job. The epic orchestrator uses this to keep a
     * failed label write (or a later label removal) from enqueueing a second epic job for the issue.
     */
    public function hasActiveEpicJob(string $repository, int $issueNumber): bool
    {
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            SELECT 1 FROM coder_jobs
             WHERE repository = :repository AND issue_number = :issue AND source = 'epic'
               AND state IN ('queued', 'starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
             LIMIT 1
            SQL
        );
        $stmt->execute(['repository' => $repository, 'issue' => $issueNumber]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The failure the orchestrator has not projected yet: the latest `source=epic` job of an issue,
     * when that job is `failed` and its failure has not been recorded as projected. A newer job (any
     * state) or an already-projected failure returns null, so a resume or a superseded job never
     * re-blocks the epic on the same failure.
     *
     * @return array<string, mixed>|null
     */
    public function unprojectedEpicFailure(string $repository, int $issueNumber): ?array
    {
        $stmt = $this->connection()->prepare(
            "SELECT * FROM coder_jobs
              WHERE repository = :repository AND issue_number = :issue AND source = 'epic'
              ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute(['repository' => $repository, 'issue' => $issueNumber]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $job = self::jobRow($row);
        if ($job['state'] !== self::FAILED || array_key_exists('epic_failure_projected', $job['diagnostics'])) {
            return null;
        }

        return $job;
    }

    /**
     * Record that an epic job's failure has been projected by the orchestrator, so it is never
     * projected again (a resume or a later poll must not re-block the epic on the same failure).
     */
    public function projectEpicFailure(int $jobId, ?int $now = null): bool
    {
        $now ??= time();
        $job = $this->job($jobId);
        if ($job === null || $job['state'] !== self::FAILED || array_key_exists('epic_failure_projected', $job['diagnostics'])) {
            return false;
        }
        $diagnostics = $job['diagnostics'];
        $diagnostics['epic_failure_projected'] = $now;
        $stmt = $this->connection()->prepare(
            "UPDATE coder_jobs SET diagnostics = :diagnostics, updated_at = :now WHERE id = :job AND state = 'failed'"
        );
        $stmt->execute([
            'diagnostics' => json_encode($diagnostics, JSON_THROW_ON_ERROR),
            'now' => $now,
            'job' => $jobId,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Whether a fresh intake admission would create a job for this (repository, issue, event) triple:
     * there is no active job for the issue and the event key has not been processed yet. This mirrors
     * the two admission gates inside {@see enqueueIntake()} / {@see retryIntake()} so the intake
     * controller can refresh the shared checkout only when admission will actually happen.
     */
    public function intakeWouldAdmit(string $repository, int $issueNumber, string $eventKey): bool
    {
        $active = $this->connection()->prepare(
            <<<'SQL'
            SELECT 1 FROM coder_jobs
             WHERE repository = :repository AND issue_number = :issue
               AND state IN ('queued', 'starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
             LIMIT 1
            SQL
        );
        $active->execute(['repository' => $repository, 'issue' => $issueNumber]);
        if ($active->fetchColumn() !== false) {
            return false;
        }
        $processed = $this->connection()->prepare('SELECT 1 FROM coder_processed_events WHERE repository = :repository AND event_key = :key LIMIT 1');
        $processed->execute(['repository' => $repository, 'key' => $eventKey]);

        return $processed->fetchColumn() === false;
    }

    /**
     * An explicit trusted-author retry is a fresh intake identity and job. The old terminal job and all
     * of its processed publication keys remain immutable.
     *
     * @param array<string, mixed> $diagnostics
     */
    public function retryIntake(int $previousJobId, string $eventKey, string $branch, array $diagnostics, ?int $now = null): ?int
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($previousJobId, $eventKey, $branch, $diagnostics, $now): ?int {
            $previous = $this->job($previousJobId);
            if ($previous === null || !in_array($previous['state'], self::TERMINAL_STATES, true) || $previous['issue_number'] === null) {
                return null;
            }
            $active = $pdo->prepare(
                "SELECT id FROM coder_jobs WHERE repository = :repository AND issue_number = :issue
                 AND state IN ('queued', 'starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action') LIMIT 1"
            );
            $active->execute(['repository' => $previous['repository'], 'issue' => $previous['issue_number']]);
            if ($active->fetchColumn() !== false) {
                return null;
            }
            $stmt = $pdo->prepare(
                'INSERT OR IGNORE INTO coder_processed_events (repository, event_key, job_id, processed_at) VALUES (:repository, :key, NULL, :now)'
            );
            $stmt->execute(['repository' => $previous['repository'], 'key' => $eventKey, 'now' => $now]);
            if ($stmt->rowCount() !== 1) {
                return null;
            }
            $diagnostics['retry_of'] = $previousJobId;
            $jobId = $this->enqueue($previous['repository'], $branch, $previous['issue_number'], diagnostics: $diagnostics, now: $now);
            $pdo->prepare('UPDATE coder_processed_events SET job_id = :job WHERE repository = :repository AND event_key = :key')
                ->execute(['job' => $jobId, 'repository' => $previous['repository'], 'key' => $eventKey]);
            $pdo->prepare('UPDATE coder_jobs SET retry_count = retry_count + 1, updated_at = :now WHERE id = :job')
                ->execute(['now' => $now, 'job' => $previousJobId]);
            $pdo->prepare("INSERT INTO coder_job_events (job_id, kind, reason, payload, created_at) VALUES (:job, 'retry', 'explicit author retry', :payload, :now)")
                ->execute(['job' => $previousJobId, 'payload' => json_encode(['event_key' => $eventKey, 'new_job_id' => $jobId], JSON_THROW_ON_ERROR), 'now' => $now]);

            return $jobId;
        });
    }

    /**
     * Persist standalone findings keyed by their immutable id. Re-recording an id replaces the row with
     * the newer provenance; the id itself is immutable and never renumbered, so deduplication and
     * responses stay stable. Positional `C1…CN` aliases never reach this table.
     *
     * @param list<Finding> $findings
     */
    public function recordFindings(int $jobId, array $findings, ?int $now = null): void
    {
        $now ??= time();
        $stmt = $this->connection()->prepare(
            <<<'SQL'
            INSERT INTO coder_findings (
                id, job_id, source_type, source_id, author, body, path, line,
                commit_id, original_commit_id, outdated, collected_head, created_at
            ) VALUES (
                :id, :job, :source_type, :source_id, :author, :body, :path, :line,
                :commit_id, :original_commit_id, :outdated, :collected_head, :now
            )
            ON CONFLICT(job_id, id) DO UPDATE SET
                source_type = excluded.source_type, source_id = excluded.source_id,
                author = excluded.author, body = excluded.body, path = excluded.path, line = excluded.line,
                commit_id = excluded.commit_id, original_commit_id = excluded.original_commit_id,
                outdated = excluded.outdated, collected_head = excluded.collected_head
            SQL
        );
        foreach ($findings as $finding) {
            $stmt->execute([
                'id' => $finding->id,
                'job' => $jobId,
                'source_type' => $finding->sourceType,
                'source_id' => $finding->sourceId,
                'author' => $finding->author,
                'body' => $finding->body,
                'path' => $finding->path,
                'line' => $finding->line,
                'commit_id' => $finding->commitId,
                'original_commit_id' => $finding->originalCommitId,
                'outdated' => $finding->outdated ? 1 : 0,
                'collected_head' => $finding->collectedHead,
                'now' => $now,
            ]);
        }
    }

    /** @return list<Finding> every finding of a job, in immutable-id order */
    public function findings(int $jobId): array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM coder_findings WHERE job_id = :job ORDER BY id');
        $stmt->execute(['job' => $jobId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = Finding::fromArray($row);
        }

        return $out;
    }

    /**
     * Findings that may drive a change to `$head`: not outdated and collected against exactly that head.
     * An old or outdated finding is filtered out, so it cannot alter a new head without re-evaluation.
     *
     * @return list<Finding>
     */
    public function activeFindings(int $jobId, string $head): array
    {
        return array_values(array_filter(
            $this->findings($jobId),
            static fn (Finding $finding): bool => !$finding->outdated && hash_equals(strtolower($head), $finding->collectedHead),
        ));
    }

    /** Mark every finding not collected against `$newHead` as outdated, without changing any id. */
    public function markFindingsOutdated(int $jobId, string $newHead, ?int $now = null): int
    {
        $stmt = $this->connection()->prepare(
            'UPDATE coder_findings SET outdated = 1 WHERE job_id = :job AND collected_head != :head'
        );
        $stmt->execute(['job' => $jobId, 'head' => strtolower($newHead)]);

        return $stmt->rowCount();
    }

    /**
     * Durable idempotent boundary of one coder finding response (a fix or a rebuttal), keyed by the
     * finding, the response kind and the head it answers. A rebuttal and a later fix for the same
     * finding, or a response after a new head, are distinct responses and never collide.
     *
     * @param array<string, mixed> $evidence
     *
     * @return array<string, mixed>
     */
    public function beginFindingResponse(string $repository, string $findingId, int $jobId, string $kind, string $head, array $evidence, ?int $now = null): array
    {
        if (!in_array($kind, ['fix', 'rebuttal'], true)) {
            throw new \InvalidArgumentException("A finding response kind must be fix or rebuttal, not '{$kind}'.");
        }
        if ($findingId === '') {
            throw new \InvalidArgumentException('A finding response needs an immutable finding id.');
        }
        if ($head === '') {
            throw new \InvalidArgumentException('A finding response needs the head it answers.');
        }
        $now ??= time();
        $stmt = $this->connection()->prepare(
            "INSERT OR IGNORE INTO coder_finding_responses (repository, finding_id, job_id, kind, head, evidence, state, created_at, updated_at)
             VALUES (:repository, :finding, :job, :kind, :head, :evidence, 'pending', :now, :now)"
        );
        $stmt->execute([
            'repository' => $repository,
            'finding' => $findingId,
            'job' => $jobId,
            'kind' => $kind,
            'head' => $head,
            'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
            'now' => $now,
        ]);

        return $this->findingResponse($repository, $findingId, $kind, $head) ?? throw new \RuntimeException('The durable finding response disappeared.');
    }

    /** @return array<string, mixed>|null */
    public function findingResponse(string $repository, string $findingId, string $kind, string $head): ?array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM coder_finding_responses WHERE repository = :repository AND finding_id = :finding AND kind = :kind AND head = :head');
        $stmt->execute(['repository' => $repository, 'finding' => $findingId, 'kind' => $kind, 'head' => $head]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        foreach (['job_id', 'created_at', 'updated_at'] as $field) {
            $row[$field] = (int) $row[$field];
        }
        $evidence = json_decode((string) $row['evidence'], true, 512, JSON_THROW_ON_ERROR);
        $row['evidence'] = is_array($evidence) ? $evidence : [];
        $row['result'] = $row['result'] === null ? null : (json_decode((string) $row['result'], true, 512, JSON_THROW_ON_ERROR) ?? null);

        return $row;
    }

    /** @param array<string, mixed> $result */
    public function confirmFindingResponse(string $repository, string $findingId, string $kind, string $head, array $result, ?int $now = null): void
    {
        $stmt = $this->connection()->prepare(
            "UPDATE coder_finding_responses SET state = 'confirmed', result = :result, updated_at = :now WHERE repository = :repository AND finding_id = :finding AND kind = :kind AND head = :head"
        );
        $stmt->execute([
            'result' => json_encode($result, JSON_THROW_ON_ERROR),
            'now' => $now ?? time(),
            'repository' => $repository,
            'finding' => $findingId,
            'kind' => $kind,
            'head' => $head,
        ]);
    }

    public function markFindingResponseUncertain(string $repository, string $findingId, string $kind, string $head, ?int $now = null): void
    {
        $stmt = $this->connection()->prepare(
            "UPDATE coder_finding_responses SET state = 'uncertain', updated_at = :now WHERE repository = :repository AND finding_id = :finding AND kind = :kind AND head = :head AND state != 'confirmed'"
        );
        $stmt->execute(['now' => $now ?? time(), 'repository' => $repository, 'finding' => $findingId, 'kind' => $kind, 'head' => $head]);
    }

    private function connection(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if ($this->readOnly) {
            return $this->openReadOnly();
        }
        if (!is_dir($this->stateDir) && !mkdir($this->stateDir, 02770, true) && !is_dir($this->stateDir)) {
            throw new \RuntimeException("Unable to create coder state directory '{$this->stateDir}'.");
        }
        @chmod($this->stateDir, 02770);
        $pdo = new \PDO('sqlite:'.$this->path());
        @chmod($this->path(), 0660);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA busy_timeout = '.$this->busyTimeoutMs);
        $journal = $this->enableWal($pdo);
        if (strtolower($journal) !== 'wal') {
            throw new \RuntimeException('The coder store could not enable SQLite WAL journaling.');
        }
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $this->pdo = $pdo;
        $this->migrate();

        return $pdo;
    }

    private function openReadOnly(): \PDO
    {
        $path = $this->path();
        // A read-only peek must leave no side files behind and never change ownership/permissions:
        // opening a WAL store with SQLITE_OPEN_READONLY would otherwise (re)create the -wal/-shm
        // side files under the caller's umask, leaving files the service user cannot write. When no
        // -wal exists the main database is fully checkpointed, so the immutable flag reads it without
        // touching any side file; when a -wal does exist its committed transactions are read through
        // the read-only URI, which needs no -shm.
        $query = is_file($path.'-wal') ? 'mode=ro' : 'immutable=1';
        try {
            $pdo = new \PDO('sqlite:file:'.$path.'?'.$query);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
            $pdo->exec('PRAGMA busy_timeout = '.$this->busyTimeoutMs);
            // Force SQLite's header validation up front, so a non-database file fails closed here
            // (as an unreadable store) instead of on the first report read.
            $pdo->query('SELECT count(*) FROM sqlite_master');
        } catch (\PDOException $e) {
            throw new \RuntimeException('coder state unreadable: '.$e->getMessage(), 0, $e);
        }
        $this->pdo = $pdo;

        return $pdo;
    }

    private function migrate(): void
    {
        $this->transaction(function (\PDO $pdo): void {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS coder_schema_migrations (version INTEGER PRIMARY KEY, applied_at INTEGER NOT NULL)'
            );
            $applied = array_map('intval', $this->query($pdo, 'SELECT version FROM coder_schema_migrations ORDER BY version')->fetchAll(\PDO::FETCH_COLUMN));
            $current = $applied === [] ? 0 : max($applied);
            foreach (self::MIGRATIONS as $version => $sql) {
                if (in_array($version, $applied, true)) {
                    continue;
                }
                if ($version !== $current + 1) {
                    throw new \RuntimeException("Coder schema migration {$version} is out of order.");
                }
                $pdo->exec($sql);
                $pdo->prepare('INSERT INTO coder_schema_migrations (version, applied_at) VALUES (:version, :now)')
                    ->execute(['version' => $version, 'now' => time()]);
                $current = $version;
            }
        });
    }

    /**
     * Changing journal mode can report SQLITE_BUSY immediately instead of invoking SQLite's busy
     * handler. Retry that specific error for the configured timeout while another process migrates.
     */
    private function enableWal(\PDO $pdo): string
    {
        $deadline = hrtime(true) + $this->busyTimeoutMs * 1_000_000;
        while (true) {
            try {
                return (string) $this->query($pdo, 'PRAGMA journal_mode = WAL')->fetchColumn();
            } catch (\PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 5 || hrtime(true) >= $deadline) {
                    throw $e;
                }
                usleep(10_000);
            }
        }
    }

    private function query(\PDO $pdo, string $sql): \PDOStatement
    {
        $stmt = $pdo->query($sql);
        if ($stmt === false) {
            throw new \RuntimeException('SQLite could not execute a coder store query.');
        }

        return $stmt;
    }

    private function freeWorker(\PDO $pdo, ?int $workerId): ?int
    {
        $sql = <<<'SQL'
            SELECT w.id FROM coder_workers w
             WHERE w.active_job_id IS NULL
               AND NOT EXISTS (
                   SELECT 1 FROM coder_jobs j
                    WHERE j.worker_id = w.id
                      AND j.state IN ('starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
               )
            SQL;
        if ($workerId === null) {
            $stmt = $this->query($pdo, $sql.' ORDER BY w.id LIMIT 1');
        } else {
            $stmt = $pdo->prepare($sql.' AND w.id = :worker');
            $stmt->execute(['worker' => $workerId]);
        }
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @param array<string, mixed>|null $diagnostics */
    private function finish(int $jobId, int $workerId, string $leaseToken, string $state, ?string $error, ?array $diagnostics, ?int $now): bool
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $workerId, $leaseToken, $state, $error, $diagnostics, $now): bool {
            $stmt = $pdo->prepare(
                <<<'SQL'
                UPDATE coder_jobs
                   SET state = :state, last_error = :error, diagnostics = COALESCE(:diagnostics, diagnostics),
                       completed_at = :now, updated_at = :now, lease_token = NULL,
                       controller_worker_id = NULL, controller_lease_token = NULL, controller_lease_expires_at = NULL,
                       leased_at = NULL, heartbeat_at = NULL, lease_expires_at = NULL
                 WHERE id = :job AND worker_id = :worker AND lease_token = :token
                   AND lease_expires_at > :now
                   AND state IN ('starting', 'running', 'reconciling', 'waiting_ci_review', 'awaiting_action')
                SQL
            );
            $stmt->execute([
                'state' => $state,
                'error' => $error,
                'diagnostics' => $diagnostics === null ? null : json_encode($diagnostics, JSON_THROW_ON_ERROR),
                'now' => $now,
                'job' => $jobId,
                'worker' => $workerId,
                'token' => $leaseToken,
            ]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare('UPDATE coder_workers SET active_job_id = NULL, updated_at = :now WHERE id = :worker AND active_job_id = :job')
                ->execute(['now' => $now, 'worker' => $workerId, 'job' => $jobId]);

            return true;
        });
    }

    /** @param array<string, mixed> $payload */
    private function recordCounterEvent(int $jobId, string $kind, string $reason, array $payload, ?int $now): int
    {
        $now ??= time();

        return $this->transaction(function (\PDO $pdo) use ($jobId, $kind, $reason, $payload, $now): int {
            $column = $kind === 'retry' ? 'retry_count' : 'dispute_count';
            $stmt = $pdo->prepare("UPDATE coder_jobs SET {$column} = {$column} + 1, updated_at = :now WHERE id = :job");
            $stmt->execute(['now' => $now, 'job' => $jobId]);
            if ($stmt->rowCount() !== 1) {
                throw new \InvalidArgumentException("Coder job {$jobId} does not exist.");
            }
            $pdo->prepare('INSERT INTO coder_job_events (job_id, kind, reason, payload, created_at) VALUES (:job, :kind, :reason, :payload, :now)')
                ->execute([
                    'job' => $jobId,
                    'kind' => $kind,
                    'reason' => $reason,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'now' => $now,
                ]);

            return (int) $pdo->lastInsertId();
        });
    }

    /**
     * SQLite's immediate transaction takes the write lock before reading either side of assignment.
     * Together with conditional updates and unique active-job indexes this closes the read-then-write
     * race between independent processes.
     *
     * @template T
     *
     * @param \Closure(\PDO):T $operation
     *
     * @return T
     */
    private function transaction(\Closure $operation): mixed
    {
        $pdo = $this->connection();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $operation($pdo);
            $pdo->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
                // Preserve the original failure; a lost connection is re-established on next use.
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function jobRow(array $row): array
    {
        foreach (['id', 'issue_number', 'pull_request_number', 'worker_id', 'controller_worker_id', 'leased_at', 'heartbeat_at', 'lease_expires_at', 'controller_lease_expires_at', 'cancellation_requested_at', 'cancelled_at', 'completed_at', 'cursor_closed_at', 'cleanup_scheduled_at', 'cleanup_completed_at', 'cleanup_claimed_at', 'do_it_label_resolved_at', 'retry_after'] as $key) {
            $row[$key] = $row[$key] === null ? null : (int) $row[$key];
        }
        foreach (['lease_generation', 'retry_count', 'dispute_count', 'created_at', 'updated_at', 'fix_run_base_generation'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        $row['cancellation_requested'] = (int) $row['cancellation_requested'] === 1;
        $row['fix_run_requested'] = (int) ($row['fix_run_requested'] ?? 0) === 1;
        $row['fix_run_head'] = $row['fix_run_head'] === null ? null : (string) $row['fix_run_head'];
        $row['fix_run_base_head'] = $row['fix_run_base_head'] === null ? null : (string) $row['fix_run_base_head'];
        $diagnostics = json_decode((string) $row['diagnostics'], true, 512, JSON_THROW_ON_ERROR);
        $row['diagnostics'] = is_array($diagnostics) ? $diagnostics : [];
        $evidence = json_decode((string) ($row['fix_run_evidence'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $row['fix_run_evidence'] = is_array($evidence) ? $evidence : [];
        unset($row['lease_token'], $row['controller_lease_token']);

        return $row;
    }

    /** @param array<string, mixed> $row
     * @return array{id:int, active_job_id:?int, created_at:int, updated_at:int, refusal_reason:?string, refused_at:?int}
     */
    private static function workerRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'active_job_id' => $row['active_job_id'] === null ? null : (int) $row['active_job_id'],
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
            'refusal_reason' => $row['refusal_reason'] === null ? null : (string) $row['refusal_reason'],
            'refused_at' => $row['refused_at'] === null ? null : (int) $row['refused_at'],
        ];
    }

    /** @param array<string, mixed> $row
     * @return array{id:int, job_id:int, attempt:int, signature:string, class:string, reason:?string, created_at:int}
     */
    private static function attemptRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'job_id' => (int) $row['job_id'],
            'attempt' => (int) $row['attempt'],
            'signature' => (string) $row['signature'],
            'class' => (string) $row['class'],
            'reason' => $row['reason'] === null ? null : (string) $row['reason'],
            'created_at' => (int) $row['created_at'],
        ];
    }
}
