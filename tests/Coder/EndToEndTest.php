<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Ci\CheckClassifier;
use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Ci\Config as CiConfig;
use GpsLab\WorkspaceAssistant\Coder\Config;
use GpsLab\WorkspaceAssistant\Coder\ControllerConfig;
use GpsLab\WorkspaceAssistant\Coder\ControllerDriver;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Github\NamedGithubClient;
use GpsLab\WorkspaceAssistant\Coder\Github\StaticCredentialProvider;
use GpsLab\WorkspaceAssistant\Coder\LocalResult;
use GpsLab\WorkspaceAssistant\Coder\Process;
use GpsLab\WorkspaceAssistant\Coder\Publication\CleanupScheduler;
use GpsLab\WorkspaceAssistant\Coder\Publication\Config as PublicationConfig;
use GpsLab\WorkspaceAssistant\Coder\Publication\DiffGuard;
use GpsLab\WorkspaceAssistant\Coder\Publication\LabelReconciler;
use GpsLab\WorkspaceAssistant\Coder\Publication\LifecycleController;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\Review\Config as ReviewConfig;
use GpsLab\WorkspaceAssistant\Coder\Review\MentionReactor;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewController;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewTrust;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Coder\Worker;
use GpsLab\WorkspaceAssistant\Tests\Coder\Publication\FakeGithubTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The mandatory end-to-end proof of the worker/controller seam: the real Store and Worker::runNext with
 * a fake engine, the real controllers with a fake GitHub transport and a controllable clock, through
 * intake -> local commit -> draft PR -> red CI -> fix run -> green CI -> ready -> merge -> terminal
 * cleanup, with worker-lease expiry and a controller-driver restart mid-cycle and no duplicate GitHub
 * side effects.
 */
#[CoversClass(ControllerDriver::class)]
final class EndToEndTest extends TestCase
{
    private const string AUTHOR_NAME = 'Coder Fixture';
    private const string AUTHOR_EMAIL = 'coder@example.test';
    private const string REPOSITORY = 'example/repo';

    private string $root;
    private string $repository;
    private string $repoPath;
    private string $checkoutsDir;
    private string $stateDir;
    private string $worktreeDir;
    private string $logDir;
    private Store $store;
    private FakeGithubTransport $transport;
    private IdentityRouter $clients;
    private int $now = 1000;
    /** @var array<string, string> */
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->originalEnvironment = getenv();
        $this->root = sys_get_temp_dir().'/coder-e2e-'.uniqid('', true);
        $this->checkoutsDir = $this->root.'/checkouts';
        $this->repository = $this->checkoutsDir.'/example/repo';
        $this->repoPath = $this->root.'/repository';
        $this->stateDir = $this->root.'/state';
        $this->worktreeDir = $this->root.'/worktrees';
        $this->logDir = $this->root.'/logs';
        mkdir($this->repository, 0700, true);
        mkdir($this->repoPath, 0700, true);
        mkdir($this->logDir, 0700, true);
        $this->writeComposerScripts();
        $this->git($this->repository, ['init', '-q']);
        $this->git($this->repository, ['config', 'user.name', 'Repository Owner']);
        $this->git($this->repository, ['config', 'user.email', 'owner@example.test']);
        $this->composer($this->repository, ['update', '--no-interaction', '--no-plugins', '--no-scripts', '--no-install']);
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Initial fixture']);

        $this->store = new Store($this->stateDir);
        $this->transport = new FakeGithubTransport();
        $this->transport->actors = ['reviewer-token' => 'reviewer', 'coder-token' => 'coder'];
        $reviewer = new StaticCredentialProvider('reviewer', 'reviewer-token', $this->stateDir.'/reviewer-config');
        $coder = new StaticCredentialProvider('coder', 'coder-token', $this->stateDir.'/coder-config');
        $this->clients = new IdentityRouter(
            new NamedGithubClient($this->transport, $reviewer),
            new NamedGithubClient($this->transport, $coder),
        );
    }

    protected function tearDown(): void
    {
        $this->store->disconnect();
        foreach (array_diff_key(getenv(), $this->originalEnvironment) as $name => $value) {
            putenv($name);
        }
        foreach ($this->originalEnvironment as $name => $value) {
            putenv($name.'='.$value);
        }
        $this->remove($this->root);
    }

    public function testFullCycleFromIntakeToTerminalCleanupWithoutDuplicateSideEffects(): void
    {
        $clock = fn (): int => $this->now;
        $worker = $this->worker($clock);

        // Intake: an admitted issue seeds the queued job.
        $id = $this->enqueueIssue();

        // Local commit: the worker runs the fake engine and records a publication request.
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertSame(Store::AWAITING_ACTION, $job['state'] ?? null);
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        self::assertNotNull($this->store->controllerLease($id, $first->workerId));

        // Draft PR: the controller driver publishes the first head (and the mention pass visits the new PR).
        self::assertSame(2, $this->driver($clock)->poll());
        $job = $this->store->job($id);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'] ?? null);
        self::assertIsInt($job['pull_request_number'] ?? null);
        $prNumber = $job['pull_request_number'];
        self::assertTrue($this->transport->pullRequests[self::REPOSITORY.'#'.$prNumber]['draft'] ?? false);
        self::assertCount(1, $this->transport->writes('push'));
        self::assertCount(1, $this->transport->writes('create_pr'));

        // Red CI: a restarted driver classifies a regression and requests a coder fix run.
        $this->now += 10;
        $this->setChecks(self::REPOSITORY, $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        $this->driver($clock)->poll();
        $job = $this->store->job($id);
        self::assertSame(Store::RUNNING, $job['state'] ?? null);
        self::assertTrue($job['fix_run_requested'] ?? false);

        // Worker-lease expiry + fix run: past the lease, the same worker re-leases and commits a new head.
        $this->now += 400;
        $second = $worker->runNext();
        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        $secondHead = $second->head;
        self::assertIsString($secondHead);
        self::assertNotSame($request->head, $secondHead, 'The fix run must produce a new head.');
        $job = $this->store->job($id);
        self::assertSame(Store::AWAITING_ACTION, $job['state'] ?? null);

        // Re-publish the new head through a restarted driver: it updates the existing PR, not create a new one.
        $this->driver($clock)->poll();
        $job = $this->store->job($id);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'] ?? null);
        self::assertSame($secondHead, $job['current_head'] ?? null);
        self::assertCount(2, $this->transport->writes('push'), 'The fix-run head is pushed exactly once.');
        self::assertCount(1, $this->transport->writes('create_pr'), 'No second draft PR is created.');

        // Green CI: the driver polls and marks the PR ready.
        $this->now += 10;
        $this->setChecks(self::REPOSITORY, $secondHead, [self::checkRun(101, 'success')], [self::workflowRun(11, 501, 'success')]);
        $this->driver($clock)->poll();
        $job = $this->store->job($id);
        self::assertIsInt($job['pull_request_number'] ?? null);
        self::assertFalse($this->transport->pullRequests[self::REPOSITORY.'#'.$job['pull_request_number']]['draft'] ?? true, 'Green CI marks the PR ready.');
        self::assertCount(1, $this->transport->writes('ready'));

        // Merge: the driver observes the merged PR and reaches done with terminal cleanup.
        $this->now += 10;
        $this->transport->pullRequests[self::REPOSITORY.'#'.$job['pull_request_number']]['merged'] = true;
        $this->driver($clock)->poll();
        $job = $this->store->job($id);
        self::assertSame(Store::DONE, $job['state'] ?? null);
        self::assertNotNull($job['cleanup_scheduled_at'] ?? null, 'Terminal cleanup is scheduled.');
        self::assertCount(1, $this->transport->writes('delete_branch'));

        // Idempotency: a further pass after the terminal state performs no additional GitHub write.
        $writes = count($this->transport->writes());
        $this->now += 10;
        self::assertSame(0, $this->driver($clock)->poll());
        self::assertCount($writes, $this->transport->writes(), 'A terminal job performs no further GitHub write.');
    }

    /** @param \Closure():int $clock */
    private function driver(\Closure $clock): ControllerDriver
    {
        $publication = new PublicationController($this->store, $this->clients, new DiffGuard(), new PublicationConfig('master'), $clock);
        $lifecycle = new LifecycleController(
            $this->store, $this->clients, $publication,
            new CleanupScheduler($this->store, $this->repoPath, $this->worktreeDir), $clock,
        );
        $ci = new CiController($this->store, $this->clients, $publication, new CheckClassifier(), new CiConfig(), $clock);
        $review = new ReviewController($this->store, $this->clients, $publication, new ReviewTrust('human', $this->clients), new ReviewConfig(), $clock);
        $mentions = new MentionReactor($this->store, $this->clients, new ReviewTrust('human', $this->clients), $clock);
        $labels = new LabelReconciler($this->store, $this->clients, new Routing([self::REPOSITORY => 'coder']), $clock);

        return new ControllerDriver(
            $this->store,
            new ControllerConfig(new Routing([self::REPOSITORY => 'coder']), 5, 100, 10, 3, 300),
            $this->clients,
            $publication,
            $lifecycle,
            $ci,
            $review,
            $mentions,
            $labels,
            notifications: null,
            clock: $clock,
        );
    }

    /** @param \Closure():int $clock */
    private function worker(\Closure $clock): Worker
    {
        return new Worker(
            $this->config(),
            $this->store,
            fn (string $worktree): FakeCoderRunner => new FakeCoderRunner($worktree, $this->stateDir, $this->logDir),
            clock: $clock,
        );
    }

    private function config(): Config
    {
        return new Config(
            repository: $this->repoPath,
            stateDir: $this->stateDir,
            worktreeDir: $this->worktreeDir,
            authorName: self::AUTHOR_NAME,
            authorEmail: self::AUTHOR_EMAIL,
            runTimeout: 30,
            leaseSeconds: 300,
            checkTimeout: 30,
            checkoutsDir: $this->checkoutsDir,
        );
    }

    private function enqueueIssue(): int
    {
        $this->transport->issues[self::REPOSITORY.'#7'] = [
            'number' => 7, 'state' => 'open', 'labels' => [['name' => PublicationController::DO_IT]],
        ];

        return $this->store->enqueue(self::REPOSITORY, 'fixture', issueNumber: 7, diagnostics: ['prompt' => 'Implement the fixture']);
    }

    /** @param list<array<string, mixed>> $checkRuns
     * @param list<array<string, mixed>> $workflowRuns */
    private function setChecks(string $repository, string $head, array $checkRuns, array $workflowRuns): void
    {
        $this->transport->checkRuns[$repository.':'.$head] = $checkRuns;
        $this->transport->workflowRuns[$repository.':'.$head] = $workflowRuns;
        foreach ($workflowRuns as $run) {
            $this->transport->workflowRunById[$repository.'#'.$run['id']] = $run;
        }
    }

    /** @return array<string, mixed> */
    private static function checkRun(int $id, ?string $conclusion): array
    {
        return [
            'id' => $id, 'name' => 'ci', 'app' => ['slug' => 'github-actions'],
            'conclusion' => $conclusion, 'status' => 'completed', 'check_suite' => ['id' => 500],
            'completed_at' => '1970-01-01T00:00:00Z',
        ];
    }

    /** @return array<string, mixed> */
    private static function workflowRun(int $id, int $suite, string $conclusion): array
    {
        return ['id' => $id, 'name' => 'CI', 'status' => 'completed', 'conclusion' => $conclusion, 'check_suite_id' => $suite, 'run_attempt' => 1];
    }

    private function writeComposerScripts(): void
    {
        file_put_contents($this->repository.'/composer.json', json_encode([
            'scripts' => [
                'cs:check' => '@php -r "exit(0);"',
                'stan' => '@php -r "exit(0);"',
                'test' => '@php -r "exit(0);"',
            ],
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
