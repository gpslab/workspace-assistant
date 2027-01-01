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
        $this->db->epicCreate('epic', 1, 2, [['task' => 'repo#1', 'after' => []]], []);
        $orchestrator = new Orchestrator(
            $this->db,
            $this->gh,
            static fn (string $slug, string $run, ?string $pr): bool => true,
            static fn (string $slug, string $reason): null => null,
            owners: new ForgeOwners(['example']),
            coderRouting: new Routing([self::REPOSITORY => 'coder']),
            coderStore: $this->store,
            multiRepoReady: true,
        );

        $orchestrator->poll();

        $jobs = $this->store->jobs();
        self::assertCount(1, $jobs, 'the poll enqueues exactly one epic job');
        self::assertSame(Store::SOURCE_EPIC, $jobs[0]['source']);
        self::assertSame('epic', $jobs[0]['diagnostics']['epic'], 'the epic slug stays part of the task identity');
        self::assertSame('repo#1', $jobs[0]['diagnostics']['task'], 'the task reference stays part of the task identity');

        $worker = new Worker(
            $this->config(),
            $this->store,
            fn (string $worktree): FakeCoderRunner => new FakeCoderRunner($worktree, $this->stateDir, $this->logDir),
        );
        $result = $worker->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        $prompt = (string) file_get_contents($result->worktree.'/coder.txt');
        self::assertStringContainsString(self::TITLE_MARKER, $prompt, 'the title marker reaches the engine prompt');
        self::assertStringContainsString(self::BODY_MARKER, $prompt, 'the body marker reaches the engine prompt');
        self::assertStringContainsString(self::REPOSITORY.'#1', $prompt, 'the issue reference reaches the engine prompt');
    }

    private function config(): Config
    {
        return new Config(
            repository: $this->repository,
            stateDir: $this->stateDir,
            worktreeDir: $this->worktreeDir,
            authorName: self::AUTHOR_NAME,
            authorEmail: self::AUTHOR_EMAIL,
            runTimeout: 30,
            leaseSeconds: 300,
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
