<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Config;
use GpsLab\WorkspaceAssistant\Coder\ExecutionEnvironment;
use GpsLab\WorkspaceAssistant\Coder\InstanceLock;
use GpsLab\WorkspaceAssistant\Coder\Process;
use GpsLab\WorkspaceAssistant\Coder\ResourceAdmission;
use GpsLab\WorkspaceAssistant\Coder\ResourceBudget;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Coder\SystemResources;
use GpsLab\WorkspaceAssistant\Coder\Worker;
use GpsLab\WorkspaceAssistant\Coder\WorkerGuard;
use GpsLab\WorkspaceAssistant\Coder\WorkerIdentity;
use GpsLab\WorkspaceAssistant\Coder\WorkerRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Process-level tests of the standalone worker command (bin/coder-worker.php). They start the real
 * command with an explicit environment and a fake engine, so they prove the lock, the persisted
 * identity, the credential refusal and the signal handling end to end, not just at the class level.
 */
#[CoversClass(WorkerRunner::class)]
#[CoversClass(InstanceLock::class)]
#[CoversClass(WorkerIdentity::class)]
#[CoversClass(WorkerGuard::class)]
#[CoversClass(Worker::class)]
#[CoversClass(Config::class)]
#[CoversClass(Store::class)]
final class WorkerRunnerTest extends TestCase
{
    private string $root;
    private string $repository;
    private string $checkoutsDir;
    private string $stateDir;
    private string $worktreeDir;
    private string $logDir;
    private string $claude;
    private string $envFile;
    private Store $store;
    /** @var list<array{process:resource, pid:int}> */
    private array $workers = [];
    /** @var array<string, string> */
    private array $originalEnvironment = [];
    /** @var array<string, mixed> */
    private array $originalEnviron = [];
    /** @var array<string, mixed> */
    private array $originalServer = [];

    /**
     * Admitted-flow tests must not depend on the host's free RAM/disk, so they pin budgets that
     * admit on any runner (zero minimums, zero headroom, an effectively unbounded CPU load).
     *
     * @var array<string, string>
     */
    private const array PERMISSIVE_BUDGET = [
        'CODER_RESOURCE_MIN_FREE_MEMORY_MB' => '0',
        'CODER_RESOURCE_MEMORY_HEADROOM_PERCENT' => '0',
        'CODER_RESOURCE_MAX_CPU_LOAD' => '1000000',
        'CODER_RESOURCE_MIN_FREE_DISK_MB' => '0',
        'CODER_RESOURCE_DISK_HEADROOM_PERCENT' => '0',
        'CODER_RESOURCE_DISK_HIGH_WATERMARK_PERCENT' => '99',
    ];

    protected function setUp(): void
    {
        $this->originalEnvironment = getenv();
        $this->originalEnviron = $_ENV;
        $this->originalServer = $_SERVER;
        $this->root = sys_get_temp_dir().'/coder-worker-cmd-'.uniqid('', true);
        $this->checkoutsDir = $this->root.'/checkouts';
        $this->repository = $this->root.'/repository';
        $this->stateDir = $this->root.'/state';
        $this->worktreeDir = $this->root.'/worktrees';
        $this->logDir = $this->root.'/logs';
        mkdir($this->repository, 0700, true);
        mkdir($this->worktreeDir, 0700, true);
        mkdir($this->logDir, 0700, true);
        file_put_contents($this->repository.'/composer.json', json_encode([
            'scripts' => [
                'cs:check' => '@php -r "exit(0);"',
                'stan' => '@php -r "exit(0);"',
                'test' => '@php -r "exit(0);"',
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        $this->git($this->repository, ['init', '-q']);
        $this->git($this->repository, ['config', 'user.name', 'Repository Owner']);
        $this->git($this->repository, ['config', 'user.email', 'owner@example.test']);
        $this->composer($this->repository, ['update', '--no-interaction', '--no-plugins', '--no-scripts', '--no-install']);
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Initial fixture']);

        mkdir($this->root.'/bin', 0700, true);
        $this->claude = $this->root.'/bin/claude';
        file_put_contents($this->claude, self::FAKE_CLAUDE);
        chmod($this->claude, 0755);

        $this->store = new Store($this->stateDir);
        $this->envFile = $this->root.'/coder.env';
        $this->writeEnv();
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if (is_resource($worker['process'])) {
                $this->terminate($worker);
            }
        }
        $this->store->disconnect();
        $this->restoreEnvironment();
        $this->remove($this->root);
    }

    /**
     * testAnIterationThrowDoesNotStopTheLoop constructs a Worker in-process, which runs
     * ExecutionEnvironment::apply() and mutates the process-wide environment (the sanitized git
     * configuration and $_ENV/$_SERVER). Restore every mutation so no later test in the same PHPUnit
     * process inherits a leaked GIT_CONFIG_VALUE_0='' that makes git fail.
     */
    private function restoreEnvironment(): void
    {
        /** @var array<string, string> $current */
        $current = getenv();
        foreach (array_diff_key($current, $this->originalEnvironment) as $name => $value) {
            putenv($name);
        }
        foreach ($this->originalEnvironment as $name => $value) {
            putenv($name.'='.$value);
        }
        $_ENV = $this->originalEnviron;
        $_SERVER = $this->originalServer;
    }

    public function testCommandProducesALocalResultAndPassesOnlyTheCredentialFreeEnvFile(): void
    {
        $id = $this->enqueue();
        $log = $this->logDir.'/engine-env.jsonl';
        $this->writeEnv(self::PERMISSIVE_BUDGET);
        $worker = $this->startWorker(['CODER_TEST_LOG' => $log]);

        $this->waitForJobState($id, Store::AWAITING_ACTION);
        $this->assertWorkerExited($worker, 0);

        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertFileExists($this->worktreeDir.'/job-'.$id.'/coder.txt', 'The fake engine must produce a local result.');

        $lines = file($log, FILE_IGNORE_NEW_LINES) ?: [];
        self::assertNotEmpty($lines);
        $seen = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($this->envFile, $seen['env_file'], 'The engine must receive only the named credential-free env file.');
        self::assertFalse($seen['gh_token']);
        self::assertFalse($seen['github_token']);
        self::assertFalse($seen['ssh_auth_sock']);
    }

    public function testAdmissionRefusalLeavesTheJobQueued(): void
    {
        $id = $this->enqueue();
        $this->writeEnv(['CODER_RESOURCE_MIN_FREE_MEMORY_MB' => '99999999']);
        $worker = $this->startWorker();

        // Poll the log for the refusal so the assertion only passes once ResourceAdmission actually
        // ran and refused; a fixed sleep would pass even if the admission preflight were unwired.
        $this->waitForLog('coder job admission refused');
        $this->assertSame(Store::QUEUED, $this->store->job($id)['state'] ?? null, 'A refused job must stay queued.');
        $this->assertWorkerExited($worker, 0);
    }

    public function testPositiveControlJobIsAdmittedWithoutTheMemoryBudget(): void
    {
        // With no memory budget the same job is admitted, so the refusal above is caused by the
        // budget, not by the admission preflight being disconnected or always refusing.
        $id = $this->enqueue();
        $this->writeEnv(self::PERMISSIVE_BUDGET);
        $worker = $this->startWorker();

        $this->waitForJobState($id, Store::AWAITING_ACTION);
        $this->assertWorkerExited($worker, 0);
    }

    public function testJanitorRunsAtStartup(): void
    {
        $id = $this->scheduleCleanup('failed');
        self::assertDirectoryExists($this->worktreeDir.'/job-'.$id);

        $this->writeEnv(self::PERMISSIVE_BUDGET);
        $worker = $this->startWorker();
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && is_dir($this->worktreeDir.'/job-'.$id)) {
            usleep(50_000);
        }

        $status = proc_get_status($worker['process']);
        self::assertDirectoryDoesNotExist($this->worktreeDir.'/job-'.$id, 'The janitor must remove the terminal worktree. '.json_encode([
            'running' => $status['running'],
            'err' => @file_get_contents($this->logDir.'/worker-err.log'),
            'job' => $this->store->job($id),
        ]));
        self::assertNotNull($this->store->job($id)['cleanup_completed_at'] ?? null, 'The janitor must record the cleanup.');
        $this->assertWorkerExited($worker, 0);
    }

    public function testSecondInstanceIsRefused(): void
    {
        $first = $this->startWorker();
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline && !is_file(InstanceLock::path($this->stateDir))) {
            usleep(50_000);
        }
        self::assertFileExists(InstanceLock::path($this->stateDir), 'The first instance must hold the lock.');

        $second = $this->startWorker();
        $exit = $this->waitForExit($second, 10);
        self::assertSame(2, $exit, 'A second instance must exit non-zero.');
        self::assertStringContainsString('another coder worker is already running', (string) file_get_contents($this->logDir.'/worker-err.log'));

        $this->assertWorkerExited($first, 0);
    }

    public function testRestartReusesTheWorkerIdentity(): void
    {
        $first = $this->startWorker();
        $this->waitForWorkerRegistered();
        $firstId = (int) ($this->store->workers()[0]['id'] ?? 0);
        self::assertGreaterThan(0, $firstId);
        $this->assertWorkerExited($first, 0);

        $second = $this->startWorker();
        // The persisted identity already exists, so waitForWorkerRegistered() would return before the
        // second instance has installed its signal handlers; give it a moment to start up first.
        usleep(1_000_000);
        $secondId = (int) ($this->store->workers()[0]['id'] ?? 0);
        $this->assertWorkerExited($second, 0);

        self::assertCount(1, $this->store->workers(), 'Restarts must reuse the persisted worker identity, not register a new row.');
        self::assertSame($firstId, $secondId, 'Restarts must reuse the same persisted worker id.');
        self::assertFileExists(WorkerIdentity::path($this->stateDir));
    }

    public function testRefusesToStartOnAGithubTokenInTheEnvFile(): void
    {
        $this->writeEnv(['GH_TOKEN' => 'fixture-token']);
        $worker = $this->startWorker();

        $exit = $this->waitForExit($worker, 10);
        self::assertSame(1, $exit);
        self::assertStringContainsString('refuses to start', (string) file_get_contents($this->logDir.'/worker-err.log'));
    }

    public function testRefusesToStartOnAnSshAgentSocketInTheEnvironment(): void
    {
        $worker = $this->startWorker([], ['SSH_AUTH_SOCK' => '/tmp/fixture-agent.sock']);

        $exit = $this->waitForExit($worker, 10);
        self::assertSame(1, $exit);
        self::assertStringContainsString('SSH_AUTH_SOCK', (string) file_get_contents($this->logDir.'/worker-err.log'));
    }

    public function testWorkerStartsDespiteInheritedSanitizedCredentialKeys(): void
    {
        // ExecutionEnvironment::sanitize() injects GIT_ASKPASS / SSH_ASKPASS / GIT_SSH_COMMAND. When
        // these process-level tests run under the sanitized check runner, cleanEnvironment() must strip
        // them so the spawned worker does not refuse on its own startup guard.
        $original = ['GIT_ASKPASS' => getenv('GIT_ASKPASS'), 'SSH_ASKPASS' => getenv('SSH_ASKPASS'), 'GIT_SSH_COMMAND' => getenv('GIT_SSH_COMMAND')];
        putenv('GIT_ASKPASS=/bin/false');
        putenv('SSH_ASKPASS=/bin/false');
        putenv('GIT_SSH_COMMAND=ssh -o BatchMode=yes');
        try {
            $id = $this->enqueue();
            $this->writeEnv(self::PERMISSIVE_BUDGET);
            $worker = $this->startWorker();

            $this->waitForJobState($id, Store::AWAITING_ACTION);
            $this->assertWorkerExited($worker, 0);
        } finally {
            foreach ($original as $name => $value) {
                if ($value === false) {
                    putenv($name);
                } else {
                    putenv($name.'='.$value);
                }
            }
        }
    }

    public function testSignalTerminatesTheEngineGroupWithoutFailureOrCancellationAndRestartReconciles(): void
    {
        $this->writeEnv(self::PERMISSIVE_BUDGET + ['CODER_LEASE_SECONDS' => '3']);
        $id = $this->enqueue();
        $pidsFile = $this->root.'/engine-pids.json';
        $worker = $this->startWorker(['CODER_TEST_MODE' => 'block', 'CODER_TEST_PIDS_FILE' => $pidsFile]);

        $pids = $this->waitForEnginePids($pidsFile);
        $pgid = (int) $pids['pgid'];
        self::assertTrue($this->groupAlive($pgid), 'The blocked engine group is the positive control.');

        posix_kill($worker['pid'], SIGTERM);
        $this->assertWorkerExited($worker, 0);

        foreach (['engine', 'child'] as $name) {
            self::assertFalse($this->processAlive((int) $pids[$name]), 'The '.$name.' must not survive the signal.');
        }
        self::assertFalse($this->groupAlive($pgid), 'The complete engine process group must be terminated.');

        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertNotSame(Store::FAILED, $job['state'], 'A stop must never be recorded as a job failure.');
        self::assertNotSame(Store::CANCELLED, $job['state'], 'A stop must never be recorded as a cancellation.');

        // A restart reconciles the interrupted job through the existing lease recovery and re-executes it.
        usleep(3_200_000);
        $restart = $this->startWorker();
        $this->waitForJobState($id, Store::AWAITING_ACTION);
        $this->assertWorkerExited($restart, 0);
    }

    public function testThreeWorkersRunThreeJobsUnderAnAdequateBudget(): void
    {
        // The budget is explicitly permissive (zero minimums, unbounded CPU), so three independent
        // jobs are admitted and executed concurrently by three pool workers.
        $this->writeEnv(self::PERMISSIVE_BUDGET + ['CODER_WORKERS' => '3']);
        $ids = [$this->enqueue(), $this->enqueue(), $this->enqueue()];
        $worker = $this->startWorker();

        foreach ($ids as $id) {
            $this->waitForJobState($id, Store::AWAITING_ACTION);
        }

        self::assertCount(3, $this->store->workers(), 'Three pool slots register three distinct worker identities.');
        foreach ($ids as $id) {
            self::assertFileExists($this->worktreeDir.'/job-'.$id.'/coder.txt', 'Each job must produce its own isolated local result.');
            self::assertFileDoesNotExist($this->worktreeDir.'/job-'.$id.'/coder.txt.foreign', 'A job must never touch another job\'s worktree.');
        }
        $this->assertWorkerExited($worker, 0);
    }

    public function testMultiworkerGlobalLimitEnforcesALowerCeiling(): void
    {
        // A global concurrency limit of one bounds the three-worker pool: the first job is admitted
        // and the other two stay queued even though free workers are polling.
        $this->writeEnv(self::PERMISSIVE_BUDGET + ['CODER_WORKERS' => '3', 'CODER_MAX_CONCURRENT_JOBS' => '1']);
        $ids = [$this->enqueue(), $this->enqueue(), $this->enqueue()];
        $worker = $this->startWorker();

        $this->waitForJobState($ids[0], Store::AWAITING_ACTION);
        // Give the free workers time to (incorrectly) oversubscribe the limit.
        usleep(1_500_000);

        $active = 0;
        $queued = 0;
        foreach ($this->store->jobs() as $job) {
            if (in_array($job['state'], [Store::STARTING, Store::RUNNING, Store::AWAITING_ACTION], true)) {
                ++$active;
            }
            if ($job['state'] === Store::QUEUED) {
                ++$queued;
            }
        }
        self::assertSame(1, $active, 'The global limit admits exactly one active job across the pool.');
        self::assertSame(2, $queued, 'The other two jobs stay queued under the lower ceiling.');
        $this->assertWorkerExited($worker, 0);
    }

    public function testAKilledWorkerFailsThePoolFast(): void
    {
        $this->writeEnv(self::PERMISSIVE_BUDGET + ['CODER_WORKERS' => '2']);
        $worker = $this->startWorker();

        $children = $this->waitForChildPids($worker['pid'], 2);
        self::assertCount(2, $children, 'The two-worker pool must fork two children.');

        // SIGKILL one child: it cannot report a clean exit, so the parent must fail fast (non-zero)
        // instead of silently degrading to the one surviving worker.
        posix_kill($children[0], SIGKILL);

        $exit = $this->waitForExit($worker, 20);
        self::assertNotSame(0, $exit, 'The pool must exit non-zero when a child is killed.');
    }

    // Positive controls: the process-level guards fail when the protection is removed.

    public function testPositiveControlLockRefusalIsARealExitCode(): void
    {
        $first = $this->startWorker();
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline && !is_file(InstanceLock::path($this->stateDir))) {
            usleep(50_000);
        }

        $second = $this->startWorker();
        self::assertSame(2, $this->waitForExit($second, 10));
        $this->assertWorkerExited($first, 0);
    }

    public function testAnIterationThrowDoesNotStopTheLoop(): void
    {
        $config = new Config(
            repository: $this->repository,
            stateDir: $this->stateDir,
            worktreeDir: $this->worktreeDir,
            authorName: 'Coder Fixture',
            authorEmail: 'coder@example.test',
            claudeBin: $this->claude,
            checkoutsDir: $this->checkoutsDir,
        );
        $resources = new class implements SystemResources {
            public int $admitCalls = 0;

            public function freeMemoryBytes(): int
            {
                ++$this->admitCalls;
                if ($this->admitCalls === 1) {
                    throw new \RuntimeException('boom');
                }

                return PHP_INT_MAX;
            }

            public function totalMemoryBytes(): int
            {
                return PHP_INT_MAX;
            }

            public function loadAverage1(): float
            {
                return 0.0;
            }

            public function freeDiskBytes(string $path): int
            {
                return PHP_INT_MAX;
            }

            public function totalDiskBytes(string $path): int
            {
                return PHP_INT_MAX;
            }
        };
        $admission = new ResourceAdmission(
            $resources,
            new ResourceBudget(0, 0.0, 100.0, 0, 0.0, 0.5),
            $config->tmpDir,
        );
        // The stop flag is consulted by the loop and by Worker::runNext()'s two pre-execution checks,
        // so allow exactly two full iterations before signalling a stop.
        $calls = 0;
        $runner = new WorkerRunner(
            $config,
            $this->store,
            $admission,
            stopFlag: static function () use (&$calls): bool {
                return ++$calls > 6;
            },
            sleepSeconds: 0,
            janitorIntervalSeconds: PHP_INT_MAX,
        );

        self::assertSame(0, $runner->run(), 'A transient iteration error must not stop the worker.');
        self::assertSame(2, $resources->admitCalls, 'The loop must retry the iteration that threw.');
    }

    public function testJanitorBoundsTheCoderTmpDir(): void
    {
        $tmpDir = $this->root.'/coder-tmp';
        mkdir($tmpDir, 0700, true);
        $stale = $tmpDir.'/claude-run-stale';
        file_put_contents($stale, 'x');
        touch($stale, time() - 7200);
        $phpstan = $tmpDir.'/phpstan';
        mkdir($phpstan.'/cache/ab/cd', 0700, true);
        file_put_contents($phpstan.'/resultCache.php', str_repeat('x', 1000));
        file_put_contents($phpstan.'/cache/ab/cd/blob', str_repeat('x', 1000));

        $config = new Config(
            repository: $this->repository,
            stateDir: $this->stateDir,
            worktreeDir: $this->worktreeDir,
            authorName: 'Coder Fixture',
            authorEmail: 'coder@example.test',
            claudeBin: $this->claude,
            tmpDir: $tmpDir,
            tmpRetentionSeconds: 3600,
            phpstanCacheMaxBytes: 1500,
            checkoutsDir: $this->checkoutsDir,
        );
        $calls = 0;
        $runner = new WorkerRunner(
            $config,
            $this->store,
            null,
            stopFlag: static function () use (&$calls): bool {
                return ++$calls > 1;
            },
            sleepSeconds: 0,
        );

        self::assertSame(0, $runner->run(), 'The janitor must bound the coder tmpDir without stopping the worker.');
        self::assertFileDoesNotExist($stale, 'The janitor must remove stale tmpDir scratch.');
        self::assertDirectoryDoesNotExist($phpstan, 'The janitor must remove an oversized PHPStan cache.');
    }

    public function testJanitorReclaimsOrphanedCodexRunHomesAndKeepsLiveSiblingsAndCredentials(): void
    {
        // A login home whose credential and retained sessions the symlinked orphan home points at.
        $loginHome = $this->root.'/codex-login';
        mkdir($loginHome, 0700, true);
        file_put_contents($loginHome.'/auth.json', '{"OPENAI_API_KEY":"x"}');
        mkdir($loginHome.'/sessions', 0700, true);
        file_put_contents($loginHome.'/sessions/rollout.jsonl', '{"type":"thread.started"}');

        $dead = $this->stateDir.'/codex-20260101-120000-999999-abcd';
        mkdir($dead, 0700, true);
        file_put_contents($dead.'/config.toml', 'model_instructions_file = "x"');
        symlink($loginHome.'/auth.json', $dead.'/auth.json');
        symlink($loginHome.'/sessions', $dead.'/sessions');

        $live = $this->stateDir.'/codex-20260101-120000-'.getmypid().'-abcd';
        mkdir($live, 0700, true);
        file_put_contents($live.'/config.toml', 'model_instructions_file = "x"');

        $config = new Config(
            repository: $this->repository,
            stateDir: $this->stateDir,
            worktreeDir: $this->worktreeDir,
            authorName: 'Coder Fixture',
            authorEmail: 'coder@example.test',
            claudeBin: $this->claude,
            checkoutsDir: $this->checkoutsDir,
        );
        $calls = 0;
        $runner = new WorkerRunner(
            $config,
            $this->store,
            null,
            stopFlag: static function () use (&$calls): bool {
                return ++$calls > 1;
            },
            sleepSeconds: 0,
        );

        self::assertSame(0, $runner->run(), 'The janitor must reclaim the orphaned home without stopping the worker.');
        self::assertDirectoryDoesNotExist($dead, 'The orphaned home must be reclaimed by the worker janitor, not only by the purge helper.');
        self::assertDirectoryExists($live, 'The live sibling must survive.');
        self::assertFileExists($loginHome.'/auth.json', 'The login credential must survive.');
        self::assertFileExists($loginHome.'/sessions/rollout.jsonl', 'The retained sessions must survive.');
    }

    private const string FAKE_CLAUDE = <<<'PHP'
        #!/usr/bin/env php
        <?php
        $mode = getenv('CODER_TEST_MODE') ?: 'write';
        $prompt = '';
        for ($i = 1; $i < $argc; $i++) {
            if ($argv[$i] === '-p' && isset($argv[$i + 1])) { $prompt = $argv[$i + 1]; break; }
        }
        $log = getenv('CODER_TEST_LOG');
        if (is_string($log) && $log !== '') {
            file_put_contents($log, json_encode([
                'env_file' => getenv('WORKSPACE_ASSISTANT_ENV_FILE'),
                'gh_token' => getenv('GH_TOKEN'),
                'github_token' => getenv('GITHUB_TOKEN'),
                'ssh_auth_sock' => getenv('SSH_AUTH_SOCK'),
            ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
        }
        if ($mode === 'block') {
            $pidsFile = getenv('CODER_TEST_PIDS_FILE');
            $child = pcntl_fork();
            if ($child === 0) { while (true) { usleep(200000); } exit(0); }
            if (is_string($pidsFile) && $pidsFile !== '') {
                file_put_contents($pidsFile, json_encode([
                    'engine' => getmypid(), 'child' => $child, 'pgid' => posix_getpgid(getmypid()),
                ], JSON_THROW_ON_ERROR));
            }
            while (true) { usleep(200000); }
            exit(0);
        }
        file_put_contents(getcwd().'/coder.txt', "fixture\n");
        $marker = 'CODER_TARGETED_CHECK_ARGV: ';
        $start = strpos($prompt, $marker);
        if ($start === false) { fwrite(STDERR, "no targeted check contract\n"); exit(1); }
        $json = substr($prompt, $start + strlen($marker));
        $json = strtok($json, "\n");
        $checkArgv = json_decode((string) $json, true);
        if (!is_array($checkArgv) || !array_is_list($checkArgv)) { fwrite(STDERR, "bad check argv\n"); exit(1); }
        $pipes = [];
        $process = proc_open($checkArgv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, getcwd());
        if (!is_resource($process)) { fwrite(STDERR, "check start failed\n"); exit(1); }
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) { fwrite(STDERR, "checks failed: {$err}\n"); exit(1); }
        echo json_encode(['type' => 'system', 'subtype' => 'init', 'session_id' => 'coder-session-1']), "\n";
        echo json_encode(['type' => 'result', 'is_error' => false, 'result' => 'Fake engine finished.', 'session_id' => 'coder-session-1']), "\n";
        PHP;

    private function enqueue(): int
    {
        return $this->store->enqueue('example/repo', 'fixture', issueNumber: 1, diagnostics: ['prompt' => 'Implement the fixture']);
    }

    /** @param array<string, string> $extra */
    private function writeEnv(array $extra = []): void
    {
        $lines = [
            'REPO_PATH='.$this->repository,
            'CODER_STATE_DIR='.$this->stateDir,
            'CODER_CHECKOUTS_DIR='.$this->checkoutsDir,
            'CODER_WORKTREE_DIR='.$this->worktreeDir,
            'FORGE_REPO=example/repo',
            'CODER_GIT_USER_NAME=Coder Fixture',
            'CODER_GIT_USER_EMAIL=coder@example.test',
            'CODER_CLAUDE_BIN='.$this->claude,
        ];
        foreach ($extra as $key => $value) {
            $lines[] = $key.'='.$value;
        }
        file_put_contents($this->envFile, implode("\n", $lines)."\n");
    }

    /** @param list<string> $arguments */
    private function git(string $cwd, array $arguments): string
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        $result = Process::run(['git', ...$arguments], $cwd, 30, $environment);
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);

        return trim($result['stdout']);
    }

    /** @param list<string> $arguments */
    private function composer(string $cwd, array $arguments): void
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        $result = Process::run(['composer', ...$arguments], $cwd, 60, $environment);
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
    }

    private function scheduleCleanup(string $state): int
    {
        $workerId = $this->store->registerWorker(null, 100);
        $id = $this->store->enqueue('acme/repo', 'fixture', diagnostics: ['prompt' => 'x'], now: 100);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        match ($state) {
            'failed' => $this->store->fail($id, $workerId, $lease['lease_token'], 'boom', [], 101),
            'done' => $this->store->complete($id, $workerId, $lease['lease_token'], null, 101),
            'cancelled' => $this->store->cancel($id, 101),
            default => self::fail('Unknown terminal state '.$state),
        };
        $path = $this->worktreeDir.'/job-'.$id;
        mkdir($path, 0700, true);
        mkdir($path.'/vendor', 0700, true);
        file_put_contents($path.'/vendor/cache.bin', 'cache');
        self::assertTrue($this->store->scheduleCleanup($id, $path, 102));

        return $id;
    }

    /**
     * @param array<string, string> $extraEnv
     * @param array<string, string> $polluted
     *
     * @return array{process:resource, pid:int}
     */
    private function startWorker(array $extraEnv = [], array $polluted = []): array
    {
        $environment = $this->cleanEnvironment();
        foreach ($polluted as $name => $value) {
            $environment[$name] = $value;
        }
        foreach ($extraEnv as $name => $value) {
            $environment[$name] = $value;
        }
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2).'/bin/coder-worker.php', $this->envFile],
            [1 => ['file', $this->logDir.'/worker-out.log', 'a'], 2 => ['file', $this->logDir.'/worker-err.log', 'a']],
            $pipes,
            $this->root,
            $environment,
        );
        self::assertIsResource($process);
        $status = proc_get_status($process);
        $worker = ['process' => $process, 'pid' => (int) $status['pid']];
        $this->workers[] = $worker;

        return $worker;
    }

    /** @return array<string, string> */
    private function cleanEnvironment(): array
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        foreach (array_keys($environment) as $name) {
            // Do not pass any GitHub Actions context or credential variable through to the worker:
            // CI injects GITHUB_* / GH_* into the runner environment, and the worker's startup guard
            // must not be tripped (or a real GITHUB_TOKEN leaked) by whatever the host injects. The
            // same holds for every key ExecutionEnvironment::sanitize() itself injects (GIT_ASKPASS,
            // SSH_ASKPASS, GIT_SSH_COMMAND, GIT_CONFIG_*): when these tests run under the sanitized
            // check runner, the spawned worker must start clean instead of refusing on its own guard.
            if (str_starts_with($name, 'GITHUB_') || str_starts_with($name, 'GH_')
                || ExecutionEnvironment::isForgeCredential($name)) {
                unset($environment[$name]);
            }
        }

        return $environment;
    }

    /** @param array{process:resource, pid:int} $worker */
    private function assertWorkerExited(array $worker, int $expectedExit): void
    {
        posix_kill($worker['pid'], SIGTERM);
        $exit = $this->waitForExit($worker, 20);
        self::assertSame($expectedExit, $exit);
    }

    /** @param array{process:resource, pid:int} $worker */
    private function waitForExit(array $worker, int $timeout): int
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($worker['process']);
            if (!$status['running']) {
                return proc_close($worker['process']);
            }
            usleep(50_000);
        }
        $this->terminate($worker);
        self::fail('The worker process did not exit within '.$timeout.' seconds.');
    }

    /** @param array{process:resource, pid:int} $worker */
    private function terminate(array $worker): void
    {
        if (is_resource($worker['process'])) {
            proc_terminate($worker['process'], 9);
            proc_close($worker['process']);
        }
    }

    private function waitForWorkerRegistered(): void
    {
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline && $this->store->workers() === []) {
            usleep(50_000);
        }
        self::assertNotSame([], $this->store->workers(), 'The worker must register its persisted identity.');
    }

    private function waitForLog(string $needle): void
    {
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $log = @file_get_contents($this->logDir.'/worker-err.log');
            if (is_string($log) && str_contains($log, $needle)) {
                return;
            }
            usleep(50_000);
        }
        self::fail('The worker log did not contain '.var_export($needle, true).': '.@file_get_contents($this->logDir.'/worker-err.log'));
    }

    private function waitForJobState(int $jobId, string $state): void
    {
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $job = $this->store->job($jobId);
            if ($job !== null && $job['state'] === $state) {
                return;
            }
            usleep(50_000);
        }
        self::fail('The job did not reach '.$state.': '.json_encode($this->store->job($jobId)));
    }

    /** @return array{engine:int, child:int, pgid:int} */
    private function waitForEnginePids(string $path): array
    {
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $json = @file_get_contents($path);
            $data = is_string($json) ? json_decode($json, true) : null;
            if (is_array($data) && is_int($data['engine'] ?? null) && is_int($data['child'] ?? null) && is_int($data['pgid'] ?? null)) {
                return ['engine' => $data['engine'], 'child' => $data['child'], 'pgid' => $data['pgid']];
            }
            usleep(50_000);
        }
        self::fail('The blocked engine did not publish its process identity: '.json_encode([
            'jobs' => array_map(static fn (array $j): array => ['id' => $j['id'], 'state' => $j['state'], 'error' => $j['last_error']], $this->store->jobs()),
            'err' => @file_get_contents($this->logDir.'/worker-err.log'),
        ]));
    }

    private function processAlive(int $pid): bool
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');
        if (!is_string($stat)) {
            return false;
        }
        $end = strrpos($stat, ')');
        $fields = $end === false ? [] : (preg_split('/\s+/', trim(substr($stat, $end + 1))) ?: []);

        return ($fields[0] ?? '') !== 'Z';
    }

    /** @return list<int> the children of $parentPid once at least $count have been forked */
    private function waitForChildPids(int $parentPid, int $count): array
    {
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $children = $this->childPids($parentPid);
            if (count($children) >= $count) {
                return $children;
            }
            usleep(50_000);
        }

        return $this->childPids($parentPid);
    }

    /** @return list<int> */
    private function childPids(int $parentPid): array
    {
        $children = [];
        foreach (glob('/proc/[0-9]*') ?: [] as $path) {
            $pid = (int) basename($path);
            $stat = @file_get_contents($path.'/stat');
            if (!is_string($stat)) {
                continue;
            }
            $end = strrpos($stat, ')');
            $fields = $end === false ? [] : (preg_split('/\s+/', trim(substr($stat, $end + 1))) ?: []);
            if (($fields[1] ?? '') === (string) $parentPid) {
                $children[] = $pid;
            }
        }

        return $children;
    }

    private function groupAlive(int $pgid): bool
    {
        foreach (glob('/proc/[0-9]*') ?: [] as $path) {
            $pid = (int) basename($path);
            $stat = @file_get_contents($path.'/stat');
            if (!is_string($stat) || posix_getpgid($pid) !== $pgid) {
                continue;
            }
            $end = strrpos($stat, ')');
            $fields = $end === false ? [] : (preg_split('/\s+/', trim(substr($stat, $end + 1))) ?: []);
            if (($fields[0] ?? '') !== 'Z') {
                return true;
            }
        }

        return false;
    }

    private function remove(string $path): void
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
}
