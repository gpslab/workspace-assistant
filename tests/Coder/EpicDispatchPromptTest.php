<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Config;
use GpsLab\WorkspaceAssistant\Coder\LocalResult;
use GpsLab\WorkspaceAssistant\Coder\Process;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Coder\Worker;
use GpsLab\WorkspaceAssistant\Database;
use GpsLab\WorkspaceAssistant\Epic\Orchestrator;
use GpsLab\WorkspaceAssistant\Epic\TaskState;
use GpsLab\WorkspaceAssistant\ForgeOwners;
use GpsLab\WorkspaceAssistant\Tests\Epic\FakeGitHub;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The mandatory proof of the initial-epic-dispatch prompt seam: the real Orchestrator poll enqueues a
 * `source=epic` job whose prompt is built from the issue's title and body (never injected by the test),
 * and the real Worker::runNext runs a fake engine against local Git with that prompt.
 */
#[CoversClass(Orchestrator::class)]
#[CoversClass(Worker::class)]
final class EpicDispatchPromptTest extends TestCase
{
    private const string AUTHOR_NAME = 'Coder Fixture';
    private const string AUTHOR_EMAIL = 'coder@example.test';
    private const string REPOSITORY = 'example/repo';
    private const string TITLE_MARKER = 'TITLE-MARKER';
    private const string BODY_MARKER = 'BODY-MARKER';

    private string $root;
    private string $repository;
    private string $checkoutsDir;
    private string $stateDir;
    private string $worktreeDir;
    private string $logDir;
    private Database $db;
    private Store $store;
    private FakeGitHub $gh;
    /** @var array<string, string> */
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        $this->originalEnvironment = $environment;
        $this->root = sys_get_temp_dir().'/epic-'.uniqid('', true);
        $this->checkoutsDir = $this->root.'/checkouts';
        $this->repository = $this->root.'/repository';
        $this->stateDir = $this->root.'/state';
        $this->worktreeDir = $this->root.'/worktrees';
        $this->logDir = $this->root.'/logs';
        mkdir($this->repository, 0700, true);
        mkdir($this->logDir, 0700, true);
        $this->writeComposerScripts();
        $this->git($this->repository, ['init', '-q']);
        $this->git($this->repository, ['config', 'user.name', 'Repository Owner']);
        $this->git($this->repository, ['config', 'user.email', 'owner@example.test']);
        $this->composer($this->repository, ['update', '--no-interaction', '--no-plugins', '--no-scripts', '--no-install']);
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Initial fixture']);

        $this->store = new Store($this->stateDir);
        $this->db = new Database($this->stateDir);
        $this->gh = new FakeGitHub();
    }

    protected function tearDown(): void
    {
        $this->store->disconnect();
        /** @var array<string, string> $currentEnvironment */
        $currentEnvironment = getenv();
        foreach (array_diff_key($currentEnvironment, $this->originalEnvironment) as $name => $value) {
            putenv($name);
        }
        foreach ($this->originalEnvironment as $name => $value) {
            putenv($name.'='.$value);
        }
        $this->remove($this->root);
    }

    public function testPollSuppliesTheIssuePromptTheWorkerRunsWithoutInjection(): void
    {
        $this->gh->contents[self::REPOSITORY.'#1'] = [
            'title' => self::TITLE_MARKER,
            'body' => self::BODY_MARKER,
            'lastEditedAt' => null,
        ];
        $a = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $remote = $this->root.'/remote';
        $this->git($this->root, ['clone', '-q', $this->repository, $remote]);
        $this->git($remote, ['checkout', '-B', 'master']);
        $this->git($remote, ['-c', 'user.name=Owner', '-c', 'user.email=owner@example.test', 'commit', '--allow-empty', '-m', 'Post-merge base']);
        $b = $this->git($remote, ['rev-parse', 'HEAD']);
        $this->gh->masterOid = ['other/repo' => $a, 'repo' => $a];
        $this->gh->states['other/repo#2'] = new TaskState('other/repo#2', prState: TaskState::OPEN);
        $this->db->epicCreate('epic', 1, 2, [
            ['task' => 'other/repo#2', 'after' => []],
            ['task' => 'repo#1', 'after' => ['other/repo#2']],
        ], []);
        $orchestrator = new Orchestrator(
            $this->db,
            $this->gh,
            static fn (string $slug, string $run, ?string $pr): bool => true,
            static fn (string $slug, string $reason): null => null,
            owners: new ForgeOwners(['example', 'other']),
            coderRouting: new Routing([self::REPOSITORY => 'coder']),
            coderStore: $this->store,
            multiRepoReady: true,
        );

        $orchestrator->poll();

        self::assertSame([], $this->store->jobs());
        $this->gh->states['other/repo#2'] = new TaskState('other/repo#2', prState: TaskState::MERGED);
        $this->gh->masterOid['repo'] = 'bad';
        $orchestrator->poll();
        self::assertSame([], $this->store->jobs());
        self::assertSame([], $this->gh->labelled);

        $this->gh->masterOid['repo'] = $b;
        $orchestrator->poll();
        $jobs = $this->store->jobs();
        self::assertCount(1, $jobs, 'the poll enqueues exactly one epic job');
        self::assertSame(Store::SOURCE_EPIC, $jobs[0]['source']);
        self::assertSame('epic', $jobs[0]['diagnostics']['epic'], 'the epic slug stays part of the task identity');
        self::assertSame('repo#1', $jobs[0]['diagnostics']['task'], 'the task reference stays part of the task identity');

        self::assertSame($b, $jobs[0]['diagnostics']['initial_base_head']);
        $imported = false;
        $start = microtime(true);
        $worker = new Worker(
            $this->config(),
            $this->store,
            function (string $worktree) use ($b): FakeCoderRunner {
                self::assertSame($b, $this->git($worktree, ['rev-parse', 'HEAD']));

                return new FakeCoderRunner($worktree, $this->stateDir, $this->logDir);
            },
            stopFlag: function () use (&$imported, $start, $remote): bool {
                if (!$imported && microtime(true) - $start > 0.5) {
                    $imported = true;
                    $this->git($this->repository, ['fetch', $remote, 'master']);
                }

                return false;
            },
        );
        $result = $worker->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame($a, $this->git($this->repository, ['rev-parse', 'HEAD']));
        self::assertSame($b, $this->git($result->worktree, ['rev-parse', 'HEAD^']));
        $prompt = (string) file_get_contents($result->worktree.'/coder.txt');
        self::assertStringContainsString(self::TITLE_MARKER, $prompt, 'the title marker reaches the engine prompt');
        self::assertStringContainsString(self::BODY_MARKER, $prompt, 'the body marker reaches the engine prompt');
        self::assertStringContainsString(self::REPOSITORY.'#1', $prompt, 'the issue reference reaches the engine prompt');
    }

    public function testMissingBaseTimesOutWithoutAnEngine(): void
    {
        $pin = sha1('missing');
        $id = $this->store->enqueue(self::REPOSITORY, 'fixture', 1, source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture', 'initial_base_head' => $pin]);
        $result = $this->guardedWorker($this->config(1))->runNext();
        self::assertNotNull($result);
        self::assertSame(LocalResult::PARKED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::QUEUED, $job['state']);
        self::assertGreaterThan(time(), $job['retry_after']);
        self::assertSame($pin, $job['diagnostics']['initial_base_head']);
        $this->store->registerWorker(2);
        self::assertNull($this->store->assign(2));
        self::assertSame($id, $this->store->assign(2, now: $job['retry_after'])['job_id'] ?? null);
        self::assertStringContainsString('Timed out waiting for pinned epic base commit '.$pin, $result->details['error']);
        self::assertDirectoryDoesNotExist($result->worktree);
        self::assertFileDoesNotExist($this->root.'/engine-started');
    }

    public function testMissingBaseRenewsLeaseAndHonoursCancellation(): void
    {
        $id = $this->store->enqueue(self::REPOSITORY, 'fixture', 1, source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture', 'initial_base_head' => sha1('missing')]);
        $first = null;
        $worker = $this->guardedWorker($this->config(5, 3), stopFlag: function () use ($id, &$first): bool {
            $heartbeat = $this->store->job($id)['heartbeat_at'] ?? null;
            $first ??= $heartbeat;
            if ($heartbeat > $first) {
                $this->store->cancel($id);
            }

            return false;
        });
        $result = $worker->runNext();
        self::assertNotNull($result);
        self::assertSame(LocalResult::CANCELLED, $result->status);
        self::assertDirectoryDoesNotExist($result->worktree);
        self::assertFileDoesNotExist($this->root.'/engine-started');
    }

    public function testWrongBranchBlocksOnlyAfterIndependentAction(): void
    {
        $this->db->epicCreate('epic', 1, 2, [
            ['task' => 'repo#1', 'after' => []],
            ['task' => 'other#2', 'after' => []],
        ], []);
        $this->gh->masterBranch['repo'] = 'main';
        $reason = '';
        $orchestrator = new Orchestrator(
            $this->db, $this->gh, static fn (): bool => true,
            static function (string $slug, string $message) use (&$reason): void {
                $reason = $message;
            },
            owners: new ForgeOwners(['example']),
            coderRouting: new Routing([self::REPOSITORY => 'coder']),
            coderStore: $this->store,
            multiRepoReady: true,
        );
        $orchestrator->poll();
        self::assertSame('blocked', $this->db->epicTasks('epic')[0]['status']);
        self::assertStringContainsString('example/repo expected base branch master, actual main', $reason);
        self::assertSame(['other#2 coder:do-it'], $this->gh->labelled);
        self::assertSame([], $this->store->jobs());
    }

    /** @param \Closure():bool|null $stopFlag */
    private function guardedWorker(?Config $config = null, ?\Closure $stopFlag = null): Worker
    {
        $never = function (): never {
            // ProcessSupervisor invokes the factories in a forked child.
            file_put_contents($this->root.'/engine-started', 'started');
            throw new \RuntimeException('Unexpected engine');
        };

        return new Worker($config ?? $this->config(), $this->store, $never, workerId: 1, stopFlag: $stopFlag, diagnosisRunnerFactory: $never);
    }

    private function assertRejected(string $message): void
    {
        $result = $this->guardedWorker()->runNext();
        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertSame($message, $result->details['error']);
        self::assertFileDoesNotExist($this->root.'/engine-started');
    }

    public function testMissingPinFailsClosed(): void
    {
        $this->store->enqueue(self::REPOSITORY, 'fixture', 1, source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture']);
        $this->assertRejected('Missing valid epic base commit; refusing to prepare from HEAD.');
    }

    public function testInvalidPinFailsClosed(): void
    {
        $this->store->enqueue(self::REPOSITORY, 'fixture', 1, source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture', 'initial_base_head' => 'HEAD']);
        $this->assertRejected('Missing valid epic base commit; refusing to prepare from HEAD.');
    }

    public function testFixCannotReuseInitialPinWithoutSavedBase(): void
    {
        $pin = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $id = $this->store->enqueue(self::REPOSITORY, 'fixture', 1, source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture']);
        $this->store->registerWorker(1);
        $lease = $this->store->assign(1, 20, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 1, $lease['lease_token'], currentHead: $pin, now: 101));
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 102));
        self::assertTrue($this->store->requestEpicFixRun($id, $pin, ['kind' => 'epic'], ['prompt' => 'Implement the fixture', 'initial_base_head' => $pin]));
        $this->assertRejected('Missing valid epic base commit; refusing to prepare from HEAD.');
    }

    public function testStaleDeterministicBranchFailsClosed(): void
    {
        $this->git($this->repository, ['commit', '--allow-empty', '-m', 'New base']);
        $pin = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $id = $this->store->enqueue(self::REPOSITORY, 'fixture', 1, source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture', 'initial_base_head' => $pin]);
        $this->git($this->repository, ['branch', 'coder/job-'.$id, 'HEAD^']);
        $this->assertRejected('Initial epic worktree does not match the pinned commit.');
        self::assertTrue($this->store->resumeJob($id));
        $this->assertRejected('Initial epic worktree does not match the pinned commit.');
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertArrayNotHasKey('base_head', $job['diagnostics']);
        self::assertSame($pin, $job['diagnostics']['initial_base_head']);
    }

    public function testRestoreWithoutSavedBaseFailsClosed(): void
    {
        $id = $this->store->enqueue(self::REPOSITORY, 'fixture', 1, source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture']);
        $this->store->registerWorker(1);
        $lease = $this->store->assign(1);
        self::assertNotNull($lease);
        // Normal execution rejects this malformed job before the environmental recovery path.
        $result = (new \ReflectionMethod(Worker::class, 'selfHealFailure'))->invoke(
            $this->guardedWorker(), $this->store->job($id), $lease, ['prompt' => 'Implement the fixture'], 'run', 'fixture',
            $this->worktreeDir.'/job-'.$id, null, null, 1, static fn (): null => null,
        );
        self::assertInstanceOf(LocalResult::class, $result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertSame('Cannot restore an epic worktree without a saved base.', $result->details['failure']['self_heal_error']);
        self::assertFileDoesNotExist($this->root.'/engine-started');
    }

    private function config(int $timeout = 30, int $lease = 300): Config
    {
        return new Config(
            repository: $this->repository,
            stateDir: $this->stateDir,
            worktreeDir: $this->worktreeDir,
            authorName: self::AUTHOR_NAME,
            authorEmail: self::AUTHOR_EMAIL,
            runTimeout: $timeout,
            leaseSeconds: $lease,
            checkTimeout: 30,
            checkoutsDir: $this->checkoutsDir,
            forgeRepo: self::REPOSITORY,
        );
    }

    private function writeComposerScripts(): void
    {
        $scripts = [];
        foreach (['cs:check', 'stan', 'test'] as $name) {
            $scripts[$name] = '@php -r "exit(0);"';
        }
        file_put_contents($this->repository.'/composer.json', json_encode([
            'scripts' => $scripts,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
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
