<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\ClaudeRunner;
use GpsLab\WorkspaceAssistant\Coder\CheckContract;
use GpsLab\WorkspaceAssistant\Coder\CheckRunner;
use GpsLab\WorkspaceAssistant\Coder\Ci\CheckClassifier;
use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Ci\Config as CiConfig;
use GpsLab\WorkspaceAssistant\Coder\Config;
use GpsLab\WorkspaceAssistant\Coder\ExecutionEnvironment;
use GpsLab\WorkspaceAssistant\Coder\FixRunPrompt;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Github\NamedGithubClient;
use GpsLab\WorkspaceAssistant\Coder\Github\StaticCredentialProvider;
use GpsLab\WorkspaceAssistant\Coder\ImplementationChecks;
use GpsLab\WorkspaceAssistant\Coder\LocalResult;
use GpsLab\WorkspaceAssistant\Coder\Process;
use GpsLab\WorkspaceAssistant\Coder\ProcessSupervisor;
use GpsLab\WorkspaceAssistant\Coder\Publication\CleanupScheduler;
use GpsLab\WorkspaceAssistant\Coder\Publication\Config as PublicationConfig;
use GpsLab\WorkspaceAssistant\Coder\Publication\DiffGuard;
use GpsLab\WorkspaceAssistant\Coder\Publication\LifecycleController;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\PublicationRequest;
use GpsLab\WorkspaceAssistant\Coder\Review\Config as ReviewConfig;
use GpsLab\WorkspaceAssistant\Coder\Review\Finding;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewController;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewTrust;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Coder\Worker;
use GpsLab\WorkspaceAssistant\Coder\Worktree;
use GpsLab\WorkspaceAssistant\Codex\CodexRunner;
use GpsLab\WorkspaceAssistant\GitHooks;
use GpsLab\WorkspaceAssistant\KimiRunner;
use GpsLab\WorkspaceAssistant\OpencodeRunner;
use GpsLab\WorkspaceAssistant\RunAnswer;
use GpsLab\WorkspaceAssistant\RunnerState;
use GpsLab\WorkspaceAssistant\Tests\Coder\Publication\FakeGithubTransport;
use GpsLab\WorkspaceAssistant\Tests\StderrCaptureFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Worker::class)]
#[CoversClass(Worktree::class)]
#[CoversClass(CheckContract::class)]
#[CoversClass(CheckRunner::class)]
#[CoversClass(ExecutionEnvironment::class)]
#[CoversClass(ImplementationChecks::class)]
#[CoversClass(LocalResult::class)]
#[CoversClass(PublicationRequest::class)]
#[CoversClass(Process::class)]
final class WorkerTest extends TestCase
{
    private const string AUTHOR_NAME = 'Coder Fixture';
    private const string AUTHOR_EMAIL = 'coder@example.test';

    private string $root;
    private string $repository;
    private string $checkoutsDir;
    private string $stateDir;
    private string $worktreeDir;
    private string $logDir;
    private string $baseHead;
    private Store $store;
    private FakeGithubTransport $transport;
    private IdentityRouter $clients;
    /** @var array<string, string> */
    private array $originalEnvironment = [];
    /** @var list<int> */
    private array $processGroups = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-worker-'.uniqid('', true);
        $this->checkoutsDir = $this->root.'/checkouts';
        $this->repository = $this->root.'/repository';
        $this->stateDir = $this->root.'/state';
        $this->worktreeDir = $this->root.'/worktrees';
        $this->logDir = $this->root.'/logs';
        mkdir($this->repository, 0700, true);
        mkdir($this->logDir);
        $this->writeComposerScripts();
        file_put_contents($this->repository.'/.gitignore', "/vendor/\n");
        file_put_contents($this->repository.'/README.md', "fixture\n");
        file_put_contents($this->repository.'/check.php', <<<'PHP'
            <?php
            $log = getenv('CODER_TEST_CHECK_LOG');
            if (is_string($log) && $log !== '') {
                file_put_contents($log, $argv[1]."\n", FILE_APPEND);
            }
            PHP);
        $this->git($this->repository, ['init', '-q']);
        $this->git($this->repository, ['config', 'user.name', 'Repository Owner']);
        $this->git($this->repository, ['config', 'user.email', 'owner@example.test']);
        $this->composer($this->repository, ['update', '--no-interaction', '--no-plugins', '--no-scripts', '--no-install']);
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Initial fixture']);
        $this->baseHead = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->store = new Store($this->stateDir);
        $this->transport = new FakeGithubTransport();
        $this->transport->actors = ['reviewer-token' => 'reviewer', 'coder-token' => 'coder'];
        $reviewer = new StaticCredentialProvider('reviewer', 'reviewer-token', $this->stateDir.'/reviewer-config');
        $coder = new StaticCredentialProvider('coder', 'coder-token', $this->stateDir.'/coder-config');
        $this->clients = new IdentityRouter(
            new NamedGithubClient($this->transport, $reviewer),
            new NamedGithubClient($this->transport, $coder),
        );
        /** @var array<string, string> $environment */
        $environment = getenv();
        $this->originalEnvironment = $environment;
    }

    protected function tearDown(): void
    {
        foreach ($this->processGroups as $pgid) {
            ProcessSupervisor::terminateGroup($pgid);
        }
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

    public function testFixtureJobProducesIsolatedCommitResultAndSanitizedEngine(): void
    {
        foreach (['GH_TOKEN', 'GITHUB_TOKEN', 'GITLAB_TOKEN', 'GL_TOKEN'] as $name) {
            putenv($name.'=inherited-'.$name);
        }
        putenv('SSH_AUTH_SOCK=/tmp/inherited-agent.sock');
        putenv('GIT_ASKPASS=/tmp/inherited-askpass');
        $id = $this->enqueue();
        $managedHead = $this->git($this->repository, ['rev-parse', 'HEAD']);

        $worker = $this->worker();
        self::assertFalse(getenv('GH_TOKEN'), 'The explicitly invoked worker must not retain forge credentials.');
        $result = $worker->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame($id, $result->jobId);
        self::assertSame('coder/job-'.$id, $result->branch);
        self::assertSame('coder-session-1', $result->sessionId);
        self::assertNotNull($result->publicationRequest());
        self::assertSame($this->worktreeDir.'/job-'.$id, $result->worktree);
        self::assertFileExists($result->worktree.'/coder.txt');
        self::assertSame($managedHead, $this->git($this->repository, ['rev-parse', 'HEAD']));
        self::assertSame('', $this->git($this->repository, ['status', '--porcelain']));
        self::assertSame('coder/job-'.$id, $this->git($result->worktree, ['branch', '--show-current']));
        self::assertSame(self::AUTHOR_NAME, $this->git($result->worktree, ['log', '-1', '--format=%an']));
        self::assertSame(self::AUTHOR_EMAIL, $this->git($result->worktree, ['log', '-1', '--format=%ae']));
        self::assertSame('#1: implement', $this->git($result->worktree, ['log', '-1', '--format=%s']));
        self::assertSame($this->baseHead, $this->git($result->worktree, ['rev-parse', 'HEAD^']));

        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertSame($result->head, $job['current_head']);
        self::assertCount(1, $job['diagnostics']['checks']['targeted']);
        self::assertSame([], array_column($job['diagnostics']['checks']['full'] ?? [], 'argv'), 'A docs-only fixture diff runs no final check.');
        self::assertSame(30, $job['diagnostics']['timeouts']['overall_run_seconds']);
        self::assertSame(600000, $job['diagnostics']['timeouts']['bash_default_ms']);
        self::assertSame(1200000, $job['diagnostics']['timeouts']['bash_max_ms']);

        $environment = json_decode((string) file_get_contents($this->logDir.'/environment.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['GH_TOKEN', 'GITHUB_TOKEN', 'GITLAB_TOKEN', 'GL_TOKEN', 'SSH_AUTH_SOCK', 'SSH_AGENT_PID'] as $name) {
            self::assertFalse($environment[$name], $name.' must not cross into the engine.');
        }
        self::assertSame('/bin/false', $environment['GIT_ASKPASS']);
        self::assertSame('/bin/false', $environment['SSH_ASKPASS']);
        self::assertSame('0', $environment['GIT_TERMINAL_PROMPT']);
        self::assertStringContainsString('BatchMode=yes', $environment['GIT_SSH_COMMAND']);
        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $sessions);
        $session = json_decode($sessions[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('Implement the fixture', $session['prompt']);
        self::assertStringContainsString('Targeted implementation checks', $session['prompt']);
        self::assertNull($session['session_id']);
    }

    public function testJobForAnotherRepositoryExecutesAndPublishesToThatRepository(): void
    {
        // A second repository, distinct from the managed REPO_PATH (`example/repo`). It is
        // pre-provisioned under CODER_CHECKOUTS_DIR, so the worker resolves its checkout there and
        // prepares the job's worktree from it, never from REPO_PATH.
        $secondCheckout = $this->checkoutsDir.'/second-owner/second-repo';
        mkdir($secondCheckout, 0700, true);
        file_put_contents($secondCheckout.'/composer.json', json_encode([
            'scripts' => [
                'cs:check' => '@php -r "exit(0);"',
                'stan' => '@php -r "exit(0);"',
                'test' => '@php -r "exit(0);"',
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        file_put_contents($secondCheckout.'/second-repo.txt', "second\n");
        $this->composer($secondCheckout, ['update', '--no-interaction', '--no-plugins', '--no-scripts', '--no-install']);
        $this->git($secondCheckout, ['init', '-q']);
        $this->git($secondCheckout, ['config', 'user.name', 'Repository Owner']);
        $this->git($secondCheckout, ['config', 'user.email', 'owner@example.test']);
        $this->git($secondCheckout, ['add', '-A']);
        $this->git($secondCheckout, ['commit', '-q', '-m', 'Second repository fixture']);

        $id = $this->store->enqueue('second-owner/second-repo', 'fixture', issueNumber: 1, diagnostics: ['prompt' => 'Implement the fixture']);
        $this->transport->issues['second-owner/second-repo#1'] = [
            'number' => 1, 'state' => 'open', 'labels' => [['name' => PublicationController::DO_IT]],
        ];

        $result = $this->worker()->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame($id, $result->jobId);
        // The worktree is prepared under the worker's worktree root, but its content comes from the
        // second checkout — the positive control that hardcoding REPO_PATH into the Worktree would red.
        self::assertSame($this->worktreeDir.'/job-'.$id, $result->worktree);
        self::assertFileExists($result->worktree.'/second-repo.txt');
        self::assertFileDoesNotExist($result->worktree.'/check.php');
        self::assertSame('#1: implement', $this->git($result->worktree, ['log', '-1', '--format=%s']));

        // The controller publishes the draft PR to the second repository, never to the primary one.
        $request = $result->publicationRequest();
        self::assertNotNull($request);
        $published = $this->publicationController()->publish($request, 'Title', 'Body');
        self::assertSame(70, $published['pull_request']['number']);
        self::assertArrayHasKey('second-owner/second-repo#70', $this->transport->pullRequests);
        self::assertArrayNotHasKey('example/repo#70', $this->transport->pullRequests);
    }

    public function testManagedRepositoryJobResumesFromRepoPathUnderTheOldLayout(): void
    {
        // The managed repository (`example/repo`, from FORGE_REPO) runs from REPO_PATH, not from a
        // per-repository checkout. A job whose worktree and `coder/job-N` branch were already
        // registered in REPO_PATH's `.git` — the pre-#419 single-repository layout — must therefore
        // resume there, never against a fresh checkout that has none of its refs or worktrees.
        $id = $this->store->enqueue('example/repo', 'fixture', issueNumber: 1, diagnostics: [
            'prompt' => 'Implement the fixture', 'base_head' => $this->baseHead,
        ]);
        (new Worktree($this->repository, $this->worktreeDir, self::AUTHOR_NAME, self::AUTHOR_EMAIL))->prepare($id, 1, $this->baseHead);

        $result = $this->worker()->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame($this->worktreeDir.'/job-'.$id, $result->worktree);
        self::assertSame($this->baseHead, $this->git($result->worktree, ['rev-parse', 'HEAD^']));
        // The managed repository is never cloned under CODER_CHECKOUTS_DIR.
        self::assertDirectoryDoesNotExist($this->checkoutsDir.'/example/repo');
    }

    public function testInitialStandaloneJobTimesOutWaitingForThePinnedBaseWithoutStartingTheEngine(): void
    {
        // A full SHA that is not in the checkout: the worker must wait for it, time out, and fail with
        // an explicit diagnostic instead of falling back to HEAD or starting the engine.
        // A promisor could supply the missing commit, but only an operator may fetch it.
        $this->seedOrigin();
        $missing = $this->pushRemoteBase();
        $this->git($this->repository, ['config', 'remote.origin.promisor', 'true']);
        $this->git($this->repository, ['config', 'remote.origin.partialclonefilter', 'blob:none']);
        $upload = $this->root.'/upload-pack';
        file_put_contents($upload, '#!/bin/sh'."\n".'touch "$0.called"'."\n".'exec git-upload-pack "$@"'."\n");
        chmod($upload, 0700);
        $this->git($this->repository, ['config', 'remote.origin.uploadpack', $upload]);
        $id = $this->enqueueStandalonePinned($missing);

        $result = $this->worker(pinnedBaseTimeoutSeconds: 1)->runNext();

        self::assertFileDoesNotExist($upload.'.called');

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertStringContainsString('pinned base commit', (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('pinned_base_timeout', $job['diagnostics']['failure']['reason'] ?? null);
        self::assertFileDoesNotExist($this->worktreeDir.'/job-'.$id.'/coder.txt', 'the engine must not start for a missing pinned base');
    }

    public function testInitialStandaloneJobWaitHonoursCancellation(): void
    {
        // A missing base keeps the worker waiting; a cancellation must abort the wait, not hang it. The
        // clock is the only seam into the wait loop, so the cancellation is injected from there.
        $id = $this->enqueueStandalonePinned(str_repeat('d', 40));
        $start = microtime(true);
        $cancelled = false;
        $clock = function () use (&$cancelled, $start, $id): int {
            if (!$cancelled && microtime(true) - $start >= 0.2) {
                $cancelled = true;
                $this->store->cancel($id, reason: 'author');
            }

            return time();
        };

        $result = $this->worker(leaseSeconds: 3, clock: $clock)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::CANCELLED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame(Store::CANCELLED, $this->store->job($id)['state'] ?? null);
    }

    public function testInitialStandaloneJobWaitKeepsTheLeaseAliveUntilTheBaseArrives(): void
    {
        // The pinned base is imported later than the lease duration: the wait must heartbeat to keep the
        // lease alive, then prepare from the imported base and succeed. Without heartbeats the lease
        // would expire before the import and the run would abort.
        $this->seedOrigin();
        $base = $this->pushRemoteBase();

        $id = $this->enqueueStandalonePinned($base);

        $start = microtime(true);
        $fetched = false;
        $clock = function () use (&$fetched, $start): int {
            if (!$fetched && microtime(true) - $start >= 3.0) {
                $fetched = true;
                $this->git($this->repository, ['fetch', '-q', 'origin', 'master']);
            }

            return time();
        };

        $result = $this->worker(leaseSeconds: 2, pinnedBaseTimeoutSeconds: 15, clock: $clock)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame($base, $this->git($result->worktree, ['rev-parse', 'HEAD^']), 'the worktree is prepared from the pinned base, not the stale checkout HEAD');
    }

    public function testStandaloneRejectsLeftoverBranchEvenWhenPinIsAvailable(): void
    {
        $this->seedOrigin();
        $base = $this->pushRemoteBase();
        $this->git($this->repository, ['fetch', '-q', 'origin', 'master']);
        $id = $this->enqueueStandalonePinned($base);
        $branch = Worktree::branch($id);
        $this->git($this->repository, ['branch', $branch, $this->baseHead]);
        $result = $this->worker()->runNext();
        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertSame('pinned_base_mismatch', $result->details['failure']['reason'] ?? null);
        self::assertSame(realpath($this->worktreeDir).'/job-'.$id, $this->store->job($id)['cleanup_path'] ?? null);
        self::assertSame($this->baseHead, $this->git($this->repository, ['rev-parse', $branch]));
        self::assertFileDoesNotExist($this->worktreeDir.'/job-'.$id.'/coder.txt');
    }

    public function testLegacyStandaloneJobWithoutAPinnedBaseStillRunsOnHead(): void
    {
        // A pre-pinning standalone job (no base_head) must still run: the legacy SHA-less queue drains on HEAD.
        $id = $this->store->enqueue('example/repo', 'coder/issue-1', 1, diagnostics: [
            'prompt' => 'Implement the fixture',
        ]);

        $result = $this->worker()->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame($this->baseHead, $this->git($result->worktree, ['rev-parse', 'HEAD^']), 'the legacy job prepares from the checkout HEAD');
    }

    public function testEngineCannotUseInheritedForgeCliConfiguration(): void
    {
        $credential = 'dummy-fixture-credential';
        $ghConfig = $this->root.'/inherited-gh';
        $glabConfig = $this->root.'/inherited-glab';
        mkdir($ghConfig, 0700, true);
        mkdir($glabConfig, 0700, true);
        file_put_contents($ghConfig.'/hosts.yml', "github.com:\n  oauth_token: {$credential}\n  user: fixture\n");
        file_put_contents($glabConfig.'/config.yml', "hosts:\n  gitlab.com:\n    token: {$credential}\n");
        $this->installFakeForgeCli();
        putenv('GH_CONFIG_DIR='.$ghConfig);
        putenv('GLAB_CONFIG_DIR='.$glabConfig);
        putenv('XDG_CONFIG_HOME='.$this->root.'/inherited-xdg');
        /** @var array<string, string> $inherited */
        $inherited = getenv();
        foreach (['gh', 'glab'] as $cli) {
            $positiveControl = Process::run([$cli, 'auth', 'token'], $this->repository, 5, $inherited);
            self::assertSame(0, $positiveControl['exit'], $positiveControl['stderr']);
            self::assertSame($credential, trim($positiveControl['stdout']), 'The fixture must expose its dummy credential before sanitization.');
        }
        $this->enqueue();

        $result = $this->worker(mode: 'forge_config')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        $environment = json_decode((string) file_get_contents($this->logDir.'/environment.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotSame($ghConfig, $environment['GH_CONFIG_DIR']);
        self::assertNotSame($glabConfig, $environment['GLAB_CONFIG_DIR']);
        self::assertNotSame($this->root.'/inherited-xdg', $environment['XDG_CONFIG_HOME']);
        self::assertNotSame($environment['GH_CONFIG_DIR'], $environment['GLAB_CONFIG_DIR']);
        $probes = json_decode((string) file_get_contents($this->logDir.'/forge-cli.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['gh', 'glab'] as $cli) {
            self::assertSame(1, $probes[$cli]['exit'], 'The engine must not read the inherited dummy credential.');
            self::assertSame('', $probes[$cli]['stdout']);
        }
    }

    public function testSanitizedEnvironmentResetsTheInheritedCredentialHelper(): void
    {
        // A repo-local helper that eagerly supplies a credential if git consults it.
        $this->git($this->repository, ['config', 'credential.helper', '!echo username=fixture; echo password=leaked']);

        $environment = ExecutionEnvironment::sanitize(getenv());

        // The command-line empty credential.helper must reset the local helper, so git cannot
        // obtain the leaked credential.
        $result = Process::run(
            ['sh', '-c', 'printf "protocol=https\nhost=github.com\n\n" | git credential fill'],
            $this->repository,
            10,
            $environment,
        );

        self::assertStringNotContainsString('password=leaked', $result['stdout'].$result['stderr'], 'A repo-local credential helper must be reset by sanitization.');
    }

    public function testScopedFullSkipsThePhpGatesForADocsOnlyDiff(): void
    {
        self::assertSame([], CheckContract::scopedFull(['README.md', 'INSTALL.md'], $this->repository), 'A docs-only diff must run no PHP gate.');
    }

    public function testScopedFullScopesTheTestToTheChangedSourceWhenItsTestExists(): void
    {
        mkdir($this->repository.'/tests/Coder', 0700, true);
        file_put_contents($this->repository.'/tests/Coder/ProcessTest.php', "<?php\n");
        self::assertSame(
            [['composer', 'cs:check'], ['composer', 'stan'], ['composer', 'test', '--', '--filter=ProcessTest']],
            CheckContract::scopedFull(['src/Coder/Process.php'], $this->repository),
            'A code diff must run cs:check + stan + a diff-scoped composer test.',
        );
    }

    public function testScopedFullSkipsTheTestGateWhenNoChangedFileMapsToAnExistingTest(): void
    {
        self::assertSame(
            [['composer', 'cs:check'], ['composer', 'stan']],
            CheckContract::scopedFull(['src/Coder/NoSuchHelper.php'], $this->repository),
            'A code change with no existing test must skip only the test gate.',
        );
    }

    public function testScopedFullTreatsANonPhpConfigChangeAsCode(): void
    {
        self::assertSame(
            [['composer', 'cs:check'], ['composer', 'stan']],
            CheckContract::scopedFull(['composer.json'], $this->repository),
            'A non-doc change like composer.json must still run cs:check + stan.',
        );
    }

    public function testTargetedCommandsForwardATestFilterThroughTheSeparator(): void
    {
        self::assertSame(
            [['composer', 'test', '--', '--filter=ProcessTest']],
            CheckContract::targetedCommands([['composer', 'test', '--filter=ProcessTest']]),
            'A targeted composer test filter must be forwarded to phpunit through the -- separator.',
        );
    }

    public function testTargetedCommandsFilterForwardingIsIdempotent(): void
    {
        $once = CheckContract::targetedCommands([['composer', 'test', '--filter=ProcessTest']]);
        self::assertSame($once, CheckContract::targetedCommands($once), 'Re-validating an already-transformed command must not change it.');
    }

    public function testTargetedCommandsRejectABareSeparatorOutsideTheLeadingPosition(): void
    {
        $this->expectException(\RuntimeException::class);
        CheckContract::targetedCommands([['composer', 'test', '--filter=ProcessTest', '--']]);
    }

    public function testFullCheckGateKeepsCsCheckAndStanBlockingButAdvisoryForTheDiffScopedTest(): void
    {
        $worker = $this->worker();
        $gate = static function (array $records) use ($worker): void {
            (new \ReflectionMethod(Worker::class, 'assertFullChecksPassed'))->invoke($worker, $records);
        };
        $record = static fn (array $argv, int $exit): array => [
            'argv' => $argv, 'exit' => $exit, 'seconds' => 0.0, 'timed_out' => false,
        ];

        foreach ([['composer', 'cs:check'], ['composer', 'stan']] as $argv) {
            try {
                $gate([$record($argv, 1)]);
                self::fail('The full check '.$argv[1].' must remain blocking.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString(implode(' ', $argv), $e->getMessage());
            }
        }

        // The diff-scoped composer test is advisory: a non-zero exit logs a warning, never throws.
        $log = $this->captureLog(static function () use ($gate, $record): void {
            $gate([$record(['composer', 'test', '--', '--filter=FixtureTest'], 7)]);
        });
        self::assertStringContainsString('composer test', $log);
        self::assertStringContainsString('(exit 7)', $log);
    }

    public function testTargetedCheckGateStillBlocksComposerTest(): void
    {
        $worker = $this->worker();
        $gate = static function (array $records) use ($worker): void {
            (new \ReflectionMethod(Worker::class, 'assertChecksPassed'))->invoke($worker, $records);
        };
        $record = static fn (array $argv, int $exit): array => [
            'argv' => $argv, 'exit' => $exit, 'seconds' => 0.0, 'timed_out' => false,
        ];

        foreach ([['composer', 'cs:check'], ['composer', 'stan'], ['composer', 'test', '--', '--filter=FixtureTest']] as $argv) {
            try {
                $gate([$record($argv, 7)]);
                self::fail('A targeted '.$argv[1].' must remain blocking.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString(implode(' ', $argv), $e->getMessage());
            }
        }
    }

    public function testFullCheckDiffScopedComposerTestIsAdvisoryNotBlocking(): void
    {
        mkdir($this->repository.'/tests', 0700, true);
        file_put_contents($this->repository.'/tests/FixtureTest.php', "<?php\n");
        file_put_contents($this->repository.'/test-check.php', "<?php exit(7);\n");
        $this->writeComposerScriptsMap([
            'cs:check' => '@php -r "exit(0);"',
            'stan' => '@php -r "exit(0);"',
            'test' => '@php test-check.php',
        ]);
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Fixture failing test script']);
        $id = $this->enqueue();

        $result = null;
        $log = $this->captureLog(function () use (&$result): void {
            $result = $this->worker(mode: 'php')->runNext();
        });

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame($id, $result->jobId);

        $full = $result->details['checks']['full'] ?? [];
        self::assertCount(3, $full, 'A code diff must run cs:check + stan + the diff-scoped test.');
        $test = null;
        foreach ($full as $record) {
            if (CheckContract::isFullTestRecord($record)) {
                $test = $record;
            }
        }
        self::assertNotNull($test, 'The full check must record the diff-scoped composer test.');
        self::assertSame(['composer', 'test', '--', '--filter=FixtureTest'], $test['argv']);
        self::assertSame(7, $test['exit'], 'The advisory failure is recorded, not masked.');
        self::assertStringContainsString('composer test', $log);
        self::assertStringContainsString('(exit 7)', $log);
    }

    public function testTargetedComposerTestFailureFailsTheJob(): void
    {
        file_put_contents($this->repository.'/test-check.php', "<?php exit(7);\n");
        $this->writeComposerScriptsMap([
            'cs:check' => '@php -r "exit(0);"',
            'stan' => '@php -r "exit(0);"',
            'test' => '@php test-check.php',
        ]);
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Fixture failing test script']);
        $id = $this->store->enqueue('example/repo', 'fixture', issueNumber: 1, diagnostics: [
            'prompt' => 'Implement the fixture',
            'targeted_checks' => [['composer', 'test', '--filter=FixtureTest']],
        ]);

        $result = $this->worker(mode: 'tolerate_targeted_failure')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertStringContainsString(
            'Local check failed: composer test -- --filter=FixtureTest (exit 7)',
            (string) ($result->details['error'] ?? ''),
            'The job must fail at the worker targeted gate, not the engine phase.',
        );
        self::assertNull($result->publicationRequest());
        self::assertArrayNotHasKey('local_commit', $result->details);
        self::assertSame(Store::FAILED, $this->store->job($id)['state'] ?? null);
    }

    public function testTargetedChecksRunInsideEngineBeforeOneFinalFullSet(): void
    {
        putenv('CODER_TEST_CHECK_LOG='.$this->logDir.'/checks.log');
        $this->writeComposerScripts(named: true);
        $this->git($this->repository, ['add', 'composer.json']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Record fixture check order']);
        $this->enqueue();

        $result = $this->worker()->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame(
            ['cs:check', 'engine_done'],
            file($this->logDir.'/checks.log', FILE_IGNORE_NEW_LINES),
        );
        self::assertCount(1, $result->details['checks']['targeted']);
        self::assertCount(0, $result->details['checks']['full'], 'A docs-only fixture diff runs no final check.');
    }

    public function testTargetedCheckBrokerStopsWithAnInheritedSigtermHandler(): void
    {
        $previousHandler = pcntl_signal_get_handler(SIGTERM);
        $previousAsync = pcntl_async_signals();
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function (): void {
        });
        $this->enqueue();

        try {
            $result = $this->worker()->runNext();
        } finally {
            pcntl_signal(SIGTERM, $previousHandler);
            pcntl_async_signals($previousAsync);
        }

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
    }

    public function testFreshWorktreeInstallsLockedCheckTools(): void
    {
        $package = $this->repository.'/tools/test-runner';
        mkdir($package.'/bin', 0700, true);
        file_put_contents($package.'/composer.json', json_encode([
            'name' => 'fixture/test-runner', 'version' => '1.0.0', 'bin' => ['bin/test-runner'],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        file_put_contents($package.'/bin/test-runner', <<<'PHP'
            #!/usr/bin/env php
            <?php
            $log = getenv('CODER_TEST_TOOL_LOG');
            if (is_string($log) && $log !== '') {
                file_put_contents($log, "test-runner\n", FILE_APPEND);
            }
            PHP);
        chmod($package.'/bin/test-runner', 0700);
        $composer = json_decode((string) file_get_contents($this->repository.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $composer['repositories'] = [['type' => 'path', 'url' => 'tools/test-runner', 'options' => ['symlink' => false]]];
        $composer['require-dev']['fixture/test-runner'] = '1.0.0';
        $composer['scripts']['cs:check'] = 'test-runner';
        $composer['scripts']['stan'] = 'test-runner';
        file_put_contents($this->repository.'/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        $this->composer($this->repository, ['update', '--no-interaction', '--no-plugins', '--no-scripts', '--no-install']);
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Add locked fixture test runner']);
        putenv('CODER_TEST_TOOL_LOG='.$this->logDir.'/tool.log');
        $id = $this->enqueue();
        $worktree = $this->worktreeDir.'/job-'.$id;
        self::assertDirectoryDoesNotExist($worktree.'/vendor');

        $result = $this->worker()->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertFileExists($worktree.'/vendor/bin/test-runner');
        self::assertSame(['test-runner'], file($this->logDir.'/tool.log', FILE_IGNORE_NEW_LINES));
    }

    public function testEngineCannotSkipTargetedImplementationChecks(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'skip_checks')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertStringContainsString('targeted implementation check', (string) ($result->details['error'] ?? ''));
        self::assertSame($this->baseHead, $result->head);
        self::assertArrayNotHasKey('local_commit', $result->details);
        self::assertSame(Store::FAILED, $this->store->job($id)['state'] ?? null);
    }

    public function testEngineCannotForgeTargetedImplementationCheckReport(): void
    {
        putenv('CODER_TEST_CHECK_LOG='.$this->logDir.'/checks.log');
        $this->writeComposerScripts(named: true);
        $this->git($this->repository, ['add', 'composer.json']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Record forged check execution']);
        $id = $this->enqueue();

        $result = $this->worker(mode: 'forge_checks')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertStringContainsString('worker attestation', (string) ($result->details['error'] ?? ''));
        self::assertNull($result->publicationRequest());
        self::assertArrayNotHasKey('local_commit', $result->details);
        self::assertSame(Store::FAILED, $this->store->job($id)['state'] ?? null);
        self::assertFileDoesNotExist($this->logDir.'/checks.log', 'Neither targeted nor final checks may run for the forged report.');
    }

    public function testQuotaEngineFailureIsTerminalWithANotification(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'quota')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('quota', $job['diagnostics']['failure']['class'] ?? null);
        self::assertSame('budget_exhausted', $job['diagnostics']['failure']['reason'] ?? null);
        self::assertSame('Provider quota/budget exhausted — top up the balance to resume.', $job['last_error']);
        self::assertSame(0, $job['retry_count'], 'A quota failure is never retried.');
        self::assertNotNull($job['cleanup_scheduled_at'], 'The terminal quota path schedules cleanup.');
        $notifications = $this->store->unsentNotifications();
        self::assertCount(1, $notifications);
        self::assertSame('quota', $notifications[0]['kind']);
        self::assertStringContainsString('Top up the balance', $notifications[0]['text']);
    }

    public function testEnvironmentalTerminalStoresAHumanReadableReason(): void
    {
        // The `environmental` terminal is the second self-heal attempt: `selfHealFailure` short-circuits
        // to it when the job was already self-healed once. The real loop cannot reach it yet, because
        // both `handleEngineFailure()` (Worker.php) and the worker-side catch rebuild `diagnostics.failure`
        // and drop `failure.self_healed`, so an environmental failure self-heals forever instead of
        // terminating — a separate, pre-existing gap tracked for a follow-up issue. Drive the terminal
        // directly so its `last_error` (human-readable) and its `diagnostics.failure.reason` (the machine
        // token) are still asserted; once the carry is fixed, rewrite this test as two `runNext()` calls
        // with the `env` mode.
        $id = $this->enqueue();
        mkdir($this->worktreeDir, 0700, true);
        $workerId = $this->store->registerWorker(now: time());
        $lease = $this->store->assign($workerId, 300, time());
        self::assertNotNull($lease);
        $worker = new Worker(
            $this->config(),
            $this->store,
            fn (string $worktree): FakeCoderRunner => new FakeCoderRunner($worktree, $this->stateDir, $this->logDir, 'write'),
            workerId: $workerId,
        );
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['failure'] = ['class' => 'environmental', 'self_healed' => true];

        $result = (new \ReflectionMethod(Worker::class, 'selfHealFailure'))->invoke(
            $worker, $job, $lease, $diagnostics,
            'job-'.$id.'-lease-'.$lease['lease_generation'], Worktree::branch($id),
            $this->worktreeDir.'/job-'.$id, null, null, 1, static function (): void {},
        );

        self::assertSame(LocalResult::FAILED, $result->status, (string) ($result->details['error'] ?? ''));
        $after = $this->store->job($id);
        self::assertNotNull($after);
        self::assertSame(Store::FAILED, $after['state']);
        self::assertSame('environmental', $after['diagnostics']['failure']['reason'] ?? null);
        self::assertSame('Could not self-heal the environment after a restore.', $after['last_error']);
    }

    public function testFailedSelfHealIsTerminalWithTheErrorCarriedIntoTheReason(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'env_break')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('self_heal_failed', $job['diagnostics']['failure']['reason'] ?? null);
        $selfHealError = $job['diagnostics']['failure']['self_heal_error'] ?? null;
        self::assertIsString($selfHealError);
        self::assertNotSame('', $selfHealError, 'The self-heal error is recorded.');
        self::assertSame('Could not self-heal the environment: '.$selfHealError, $job['last_error']);
    }

    public function testRateEngineFailureParksWithoutCountingARetry(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'rate')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PARKED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::QUEUED, $job['state'], 'A rate limit parks the job back on the queue.');
        self::assertIsInt($job['retry_after']);
        self::assertSame(0, $job['retry_count'], 'A rate-limit wait never counts against the retry ceiling.');
        self::assertSame('rate', $job['diagnostics']['failure']['class'] ?? null);
        self::assertSame([], $this->store->unsentNotifications(), 'The first rate result never notifies.');
    }

    public function testClaudeSessionLimitFailureParksInsteadOfFailing(): void
    {
        // The default Claude engine never sets errorText/limitClass: its limit arrives only as the
        // answer text. The classifier must fall back to `error` and park the session limit.
        $id = $this->enqueue();

        $result = $this->worker(mode: 'claude')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PARKED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertNotSame(Store::FAILED, $job['state'], 'A Claude session limit must not fail the job.');
        self::assertSame(Store::QUEUED, $job['state']);
        self::assertIsInt($job['retry_after']);
        self::assertSame('window', $job['diagnostics']['failure']['class'] ?? null);
    }

    public function testEnvironmentalFailureSelfHealsThenTerminatesOnTheSecondPass(): void
    {
        $id = $this->enqueue();

        $first = $this->worker(mode: 'env')->runNext();

        self::assertNotNull($first);
        self::assertSame(LocalResult::PARKED, $first->status, (string) ($first->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::QUEUED, $job['state'], 'A first environmental failure self-heals and parks for an immediate re-run.');
        self::assertSame('environmental', $job['diagnostics']['failure']['class'] ?? null);
        self::assertTrue($job['diagnostics']['failure']['self_healed'] ?? false, 'A successful self-heal records its marker.');
        self::assertSame([], $this->store->unsentNotifications(), 'A single self-heal never notifies.');

        // The second environmental failure after the restore must reach the terminal branch: carrying
        // `self_healed` forward is the only thing that stops an otherwise unbounded self-heal loop.
        $second = $this->worker(mode: 'env')->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::FAILED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state'], 'A second environmental failure after a restore is terminal.');
        self::assertSame('environmental', $job['diagnostics']['failure']['class'] ?? null);
        self::assertTrue($job['diagnostics']['failure']['self_healed'] ?? false, 'The carried self-heal marker reaches the terminal branch.');
        self::assertArrayNotHasKey('self_heal_error', $job['diagnostics']['failure'], 'The second pass reaches the environmental terminal, never a failed restore.');
        self::assertSame('environmental', $job['diagnostics']['failure']['reason'] ?? null, 'The environmental terminal stores its machine token.');
        // A human-visible reason is also recorded; assert it is set without pinning its wording.
        self::assertNotSame('', (string) ($job['last_error'] ?? ''), 'The environmental terminal records a reason.');
        $notifications = $this->store->unsentNotifications();
        self::assertCount(1, $notifications);
        self::assertSame('environmental', $notifications[0]['kind']);
        self::assertStringContainsString('could not self-heal', $notifications[0]['text']);
    }

    public function testWorkerSideEnvironmentalFailureCarriesSelfHealedAcrossLeases(): void
    {
        // Unlike `mode: 'env'` (an engine `RunAnswer` routed through `handleEngineFailure()`), a
        // worker-side step must throw "Permission denied" so it flows through the worker's catch. The
        // `worker_env` engine revokes the shared branch namespace, so the worker's own `git commit`
        // fails "Permission denied" on both leases.
        $id = $this->enqueue();

        $first = $this->worker(mode: 'worker_env')->runNext();

        self::assertNotNull($first);
        self::assertSame(LocalResult::PARKED, $first->status, (string) ($first->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::QUEUED, $job['state'], 'A first worker-side environmental failure self-heals and parks.');
        self::assertSame('environmental', $job['diagnostics']['failure']['class'] ?? null);
        self::assertTrue($job['diagnostics']['failure']['self_healed'] ?? false, 'A successful self-heal records its marker.');
        self::assertSame([], $this->store->unsentNotifications(), 'A single self-heal never notifies.');

        // The second worker-side failure must carry `self_healed` through the catch's `$carry` merge.
        $second = $this->worker(mode: 'worker_env')->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::FAILED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state'], 'A second worker-side environmental failure after a restore is terminal.');
        self::assertSame('environmental', $job['diagnostics']['failure']['class'] ?? null);
        self::assertTrue($job['diagnostics']['failure']['self_healed'] ?? false, 'The carried self-heal marker reaches the terminal branch.');
        self::assertArrayNotHasKey('self_heal_error', $job['diagnostics']['failure'], 'The second pass reaches the environmental terminal, never a failed restore.');
        self::assertSame('environmental', $job['diagnostics']['failure']['reason'] ?? null, 'The environmental terminal stores its machine token.');
        // A human-visible reason is also recorded; assert it is set without pinning its wording.
        self::assertNotSame('', (string) ($job['last_error'] ?? ''), 'The environmental terminal records a reason.');
        $notifications = $this->store->unsentNotifications();
        self::assertCount(1, $notifications);
        self::assertSame('environmental', $notifications[0]['kind']);
        self::assertStringContainsString('could not self-heal', $notifications[0]['text']);
    }

    public function testATimeoutAfterARateLimitFailsInsteadOfReparking(): void
    {
        $id = $this->enqueue();
        $first = $this->worker(mode: 'rate')->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PARKED, $first->status);
        self::assertSame('rate', $this->store->job($id)['diagnostics']['failure']['class'] ?? null);

        // Advance past the rate cooldown and run a timeout engine: the stale rate signal must be gone
        // (the supervisor clears it), so the timeout fails as code/unknown instead of re-parking.
        $advanced = time() + 400;
        $second = $this->worker(mode: 'timeout', clock: static fn (): int => $advanced)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::FAILED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state'], 'A timeout after a rate park must fail, not re-park.');
        self::assertNotSame('rate', $job['diagnostics']['failure']['class'] ?? null, 'The stale rate class must be cleared.');
    }

    public function testCodeFailureIsDiagnosedAndRequeued(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'code', diagnosis: $this->retryableDiagnosis())->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::RETRIED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::QUEUED, $job['state'], 'A diagnosed code failure is requeued, not failed.');
        self::assertSame('coder-session-1', $job['session_id'] ?? null, 'The retry keeps the session.');
        self::assertNull($job['retry_after'], 'A retry is not a rate-limit cooldown.');
        self::assertSame(1, $this->store->attemptCount($id));
        self::assertSame('a missing import', $this->store->lastAttempt($id)['reason'] ?? null);
        // Positive control: the diagnosis pass really ran (removing it would leave the job terminal).
        self::assertFileExists($this->logDir.'/diagnosis-prompts.log');
        self::assertSame([], $this->store->unsentNotifications(), 'A retry never notifies.');
    }

    public function testDiagnosisLimitReclassifiesAndNeverFallsThroughToACodeRetry(): void
    {
        $id = $this->enqueue();
        $diagnosis = fn (string $worktree): AgentRunner => new RecordingDiagnosisRunner(
            $this->logDir,
            new RunAnswer(true, 'Engine finished.', null, limitClass: 'quota', errorText: 'You exceeded your current quota.'),
        );

        $result = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state'], 'A diagnosis limit fails closed, never a code retry.');
        self::assertSame('quota', $job['diagnostics']['failure']['class'] ?? null, 'The diagnosis limit is re-classified as quota.');
        self::assertSame(0, $this->store->attemptCount($id), 'No attempt is recorded for a diagnosis limit.');
    }

    public function testDiagnosisNotRetryableStopsAndNotifies(): void
    {
        $id = $this->enqueue();
        $diagnosis = fn (string $worktree): AgentRunner => new RecordingDiagnosisRunner(
            $this->logDir,
            new RunAnswer(false, "Reason: cannot be fixed\nVerdict: not_retryable\nFix: none\n", null),
        );

        $result = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('cannot be fixed', $job['last_error'], 'The reconciler posts the LLM reason, not the machine token.');
        self::assertSame('not_retryable', $job['diagnostics']['failure']['reason'] ?? null, 'The machine token stays in diagnostics.failure.reason.');
        $notifications = $this->store->unsentNotifications();
        self::assertCount(1, $notifications);
        self::assertSame('code', $notifications[0]['kind']);
        self::assertStringContainsString('cannot be fixed', $notifications[0]['text']);
    }

    public function testDiagnosisFailureStoresTheHumanReasonAndTheMachineToken(): void
    {
        $id = $this->enqueue();
        $diagnosis = fn (string $worktree): AgentRunner => new RecordingDiagnosisRunner(
            $this->logDir,
            new RunAnswer(true, 'The diagnosis engine crashed.', null, errorText: 'diagnosis crashed'),
        );

        $result = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('diagnosis crashed', $job['last_error'], 'The diagnosis failure stores the human reason, not the token.');
        self::assertSame('diagnosis_failed', $job['diagnostics']['failure']['reason'] ?? null, 'The machine token is written centrally in terminalFailure.');
    }

    public function testUnparseableDiagnosisStoresTheEngineErrorAsTheHumanReason(): void
    {
        $id = $this->enqueue();
        $diagnosis = fn (string $worktree): AgentRunner => new RecordingDiagnosisRunner(
            $this->logDir,
            new RunAnswer(false, 'not a diagnosis', null),
        );

        $result = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('The coder engine failed.', $job['last_error'], 'An unparseable diagnosis stores the engine error, not the token.');
        self::assertSame('diagnosis_failed', $job['diagnostics']['failure']['reason'] ?? null, 'The machine token is written centrally in terminalFailure.');
    }

    public function testUnknownFailureWithNoErrorTextFallsBackToTheMachineToken(): void
    {
        $id = $this->enqueue();
        $diagnosis = fn (string $worktree): AgentRunner => new RecordingDiagnosisRunner(
            $this->logDir,
            new RunAnswer(false, 'not a diagnosis', null),
        );

        $result = $this->worker(mode: 'unknown', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('diagnosis_failed', $job['last_error'], 'An empty human reason falls back to the machine token, never an empty last_error.');
        self::assertSame('diagnosis_failed', $job['diagnostics']['failure']['reason'] ?? null);
    }

    public function testEnvironmentalDiagnosisFallsBackToTheDiagnosisFailedTokenWithTheEngineError(): void
    {
        $id = $this->enqueue();
        // A diagnosis that fails with an environmental error is re-classified to the rule layer, whose
        // SELF_HEAL action is neither TERMINAL nor PARK, so `applyRuleAction()` fails closed to a
        // `diagnosis_failed` terminal stop carrying the original engine error as the human reason.
        $diagnosis = fn (string $worktree): AgentRunner => new RecordingDiagnosisRunner(
            $this->logDir,
            new RunAnswer(true, 'The diagnosis engine failed.', null, errorText: '.git/config: Permission denied'),
        );

        $result = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('The coder engine failed.', $job['last_error'], 'The fallback stores the original engine error, not the token.');
        self::assertSame('diagnosis_failed', $job['diagnostics']['failure']['reason'] ?? null, 'The machine token is still diagnosis_failed.');
    }

    public function testNotRetryableVerdictWithAConcreteFixIsRetriedAndPreservesTheOriginalVerdict(): void
    {
        $id = $this->enqueue();
        $diagnosis = fn (string $worktree): AgentRunner => new RecordingDiagnosisRunner(
            $this->logDir,
            new RunAnswer(false, "Reason: type mismatch\nVerdict: not_retryable\nFix: correct the parameter and return type declarations\n", null),
        );

        $result = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::RETRIED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::QUEUED, $job['state'], 'A named code change is retried, not a terminal not_retryable stop.');
        $persisted = $job['diagnostics']['failure']['diagnosis'] ?? null;
        self::assertIsArray($persisted);
        self::assertSame('retryable', $persisted['verdict'] ?? null, 'The re-classified verdict is persisted.');
        self::assertSame('not_retryable', $persisted['original_verdict'] ?? null, 'The raw LLM verdict is preserved.');
        self::assertSame([], $this->store->unsentNotifications(), 'A retry never notifies.');
    }

    public function testRetryableVerdictPersistsANullOriginalVerdict(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'code', diagnosis: $this->retryableDiagnosis())->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::RETRIED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $persisted = $job['diagnostics']['failure']['diagnosis'] ?? null;
        self::assertIsArray($persisted);
        self::assertSame('retryable', $persisted['verdict'] ?? null);
        self::assertNull($persisted['original_verdict'] ?? null, 'A plain retryable verdict carries no original verdict.');
    }

    public function testRetryContinuesTheSameSessionAndWorktreeWithoutTranscriptReplay(): void
    {
        $id = $this->enqueue();
        $diagnosis = $this->retryableDiagnosis();

        $first = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::RETRIED, $first->status, (string) ($first->details['error'] ?? ''));
        self::assertSame('coder-session-1', $this->store->job($id)['session_id'] ?? null);

        // The retry resumes the same session and worktree; a second identical failure stops (plateau).
        $second = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();
        self::assertNotNull($second);
        self::assertSame(LocalResult::FAILED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertSame('coder-session-1', $this->store->job($id)['session_id'] ?? null, 'The retry keeps the same session.');

        // The main engine ran exactly twice: first with a null session, then resuming the same session.
        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(2, $sessions, 'No transcript replay and no extra engine start.');
        $resumed = json_decode($sessions[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('coder-session-1', $resumed['session_id'], 'The retry resumes the existing session, never a new one.');

        // The diagnosis itself is a fresh single-shot call, never the job session.
        $diagnoses = file($this->logDir.'/diagnosis-prompts.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(2, $diagnoses);
        foreach ($diagnoses as $line) {
            $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertNull($entry['session_id'], 'The diagnosis uses a fresh one-shot session, never the job session.');
        }
    }

    public function testPlateauStopsAfterTheSameSignatureTwiceWithBothReasons(): void
    {
        $id = $this->enqueue();
        $diagnosis = $this->retryableDiagnosis('a missing import');

        $first = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::RETRIED, $first->status);

        $second = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();
        self::assertNotNull($second);
        self::assertSame(LocalResult::FAILED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state'], 'The same signature twice in a row stops.');
        self::assertSame('plateau', $job['diagnostics']['failure']['reason'] ?? null);
        self::assertSame('a missing import', $job['last_error'] ?? null, 'The plateau stores the attempt reason, not the machine token.');
        self::assertSame(2, $this->store->attemptCount($id));

        $notifications = $this->store->unsentNotifications();
        self::assertCount(1, $notifications);
        self::assertSame('code', $notifications[0]['kind']);
        self::assertStringContainsString('a missing import', $notifications[0]['text'], 'The plateau message carries the reason.');
        self::assertStringContainsString('retry with context', $notifications[0]['text'], 'The plateau message carries the retry-was-attempted sentence.');
    }

    public function testDifferentSignatureKeepsRetryingInsteadOfStoppingByClass(): void
    {
        $id = $this->enqueue();
        $diagnosis = $this->retryableDiagnosis('a missing import');

        file_put_contents($this->logDir.'/code-error.txt', 'Local check failed: composer stan (exit 1).');
        $first = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::RETRIED, $first->status, (string) ($first->details['error'] ?? ''));
        self::assertSame('composer stan exit 1', $this->store->lastAttempt($id)['signature'] ?? null);

        // The same class (code) with a different failing check must keep retrying, never stop by class.
        file_put_contents($this->logDir.'/code-error.txt', 'Local check failed: composer cs:check (exit 1).');
        $second = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();
        self::assertNotNull($second);
        self::assertSame(LocalResult::RETRIED, $second->status, 'A different signature keeps retrying: '.($second->details['error'] ?? ''));
        self::assertSame(2, $this->store->attemptCount($id));
        self::assertSame('composer cs:check exit 1', $this->store->lastAttempt($id)['signature'] ?? null);
    }

    public function testRetryCeilingStopsAfterMaxRetries(): void
    {
        $id = $this->enqueue();
        $diagnosis = $this->retryableDiagnosis('a missing import');

        // Different signatures each time, so no plateau; the ceiling stops after 3 retries.
        $errors = [
            'Local check failed: composer stan (exit 1).',
            'Local check failed: composer cs:check (exit 1).',
            'Local check failed: composer test (exit 1).',
            'Local check failed: composer lint (exit 1).',
        ];
        foreach ($errors as $index => $error) {
            file_put_contents($this->logDir.'/code-error.txt', $error);
            $result = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();
            self::assertNotNull($result);
            if ($index < 3) {
                self::assertSame(LocalResult::RETRIED, $result->status, 'Attempt '.($index + 1).' must retry.');
            } else {
                self::assertSame(LocalResult::FAILED, $result->status, 'The ceiling must stop the retries.');
            }
        }

        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertSame('ceiling', $job['diagnostics']['failure']['reason'] ?? null);
        self::assertSame('a missing import', $job['last_error'] ?? null, 'The ceiling stores the attempt reason, not the machine token.');
        self::assertSame(4, $this->store->attemptCount($id));

        $notifications = $this->store->unsentNotifications();
        self::assertCount(1, $notifications);
        self::assertSame('code', $notifications[0]['kind']);
        self::assertStringContainsString('retry ceiling', $notifications[0]['text']);
    }

    public function testFullCheckFailureIsRetriedAndNeverPublished(): void
    {
        // A PHP change whose full `stan` gate fails (the targeted cs:check still passes, so the engine
        // completes and the failure is the blocking full check).
        $this->writeComposerScriptsMap([
            'cs:check' => '@php -r "exit(0);"',
            'stan' => '@php -r "exit(1);"',
            'test' => '@php -r "exit(0);"',
        ]);
        $this->git($this->repository, ['add', 'composer.json']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Failing stan gate']);
        $id = $this->enqueue();
        $diagnosis = $this->retryableDiagnosis('type error');

        $first = $this->worker(mode: 'php', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($first);
        self::assertSame(LocalResult::RETRIED, $first->status, (string) ($first->details['error'] ?? ''));
        self::assertNull($first->publicationRequest(), 'A full-check failure must not publish.');
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertArrayNotHasKey('engine_complete', $job['diagnostics'], 'The retry must not skip the engine.');
        self::assertArrayNotHasKey('checks', $job['diagnostics'], 'The retry must not skip the checks.');
        self::assertArrayNotHasKey('local_commit', $job['diagnostics'], 'The failed attempt must not leave a commit marker.');

        // The retry re-runs the engine and the full checks, and still fails → plateau, never published.
        $second = $this->worker(mode: 'php', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::FAILED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertNull($second->publicationRequest(), 'The retry must not publish while the full checks still fail.');
        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(2, $sessions, 'The retry re-runs the engine instead of skipping it.');
        self::assertSame('plateau', $this->store->job($id)['diagnostics']['failure']['reason'] ?? null);
    }

    public function testRetryPromptCarriesTheDiagnosisReasonAndFixHint(): void
    {
        $id = $this->enqueue();
        $diagnosis = $this->retryableDiagnosis('a missing import');

        $first = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::RETRIED, $first->status);

        $second = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();
        self::assertNotNull($second);
        self::assertSame(LocalResult::FAILED, $second->status, (string) ($second->details['error'] ?? ''));

        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(2, $sessions, 'The retry re-runs the engine.');
        $resumed = json_decode($sessions[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('a missing import', $resumed['prompt'], 'The resumed prompt carries the failure reason.');
        self::assertStringContainsString('add the import', $resumed['prompt'], 'The resumed prompt carries the fix hint.');
    }

    public function testDiagnosisRunsInAScratchDirectoryNotTheJobWorktree(): void
    {
        $id = $this->enqueue();
        $diagnosis = function (string $worktree): AgentRunner {
            file_put_contents($this->logDir.'/diagnosis-worktree.txt', $worktree);

            return new RecordingDiagnosisRunner(
                $this->logDir,
                new RunAnswer(false, "Reason: a missing import\nVerdict: retryable\nFix: add the import\n", null),
            );
        };

        $result = $this->worker(mode: 'code', diagnosis: $diagnosis)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::RETRIED, $result->status, (string) ($result->details['error'] ?? ''));
        $worktree = (string) file_get_contents($this->logDir.'/diagnosis-worktree.txt');
        self::assertNotSame($this->worktreeDir.'/job-'.$id, $worktree, 'The diagnosis must not run in the job worktree.');
        self::assertStringEndsWith('diagnosis/scratch', $worktree, 'The diagnosis runs in an isolated scratch directory.');
    }

    public function testExistingSessionIsPassedToResumedEngine(): void
    {
        $id = $this->store->enqueue(
            'example/repo',
            'fixture',
            issueNumber: 1,
            sessionId: 'session-before-retry',
            diagnostics: ['prompt' => 'Resume the fixture'],
        );

        $result = $this->worker()->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status);
        self::assertSame('coder-session-1', $result->sessionId);
        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $sessions);
        $session = json_decode($sessions[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('Resume the fixture', $session['prompt']);
        self::assertSame('session-before-retry', $session['session_id']);
        self::assertSame($id, $result->jobId);
    }

    public function testCodexJobPersistsAMarkedSession(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(engine: 'codex')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame('coder-session-1', $result->sessionId, 'The local result carries the native id, not the stored marker.');
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame('codex:coder-session-1', $job['session_id'] ?? null, 'The persisted Codex id is marked at the worker/store boundary.');
    }

    public function testCodexJobResumesOnlyAMarkedSessionAndStripsTheMarker(): void
    {
        $id = $this->store->enqueue('example/repo', 'fixture', issueNumber: 1, sessionId: 'codex:stale-thread', diagnostics: ['prompt' => 'Resume the fixture']);

        $result = $this->worker(engine: 'codex')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $sessions);
        $session = json_decode($sessions[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('stale-thread', $session['session_id'], 'Only the native id (marker stripped) reaches the CLI.');
        self::assertSame($id, $result->jobId);
    }

    public function testCodexJobStartsFreshWhenTheStoredIdIsUnmarkedLegacy(): void
    {
        $this->store->enqueue('example/repo', 'fixture', issueNumber: 1, sessionId: 'legacy-claude-session', diagnostics: ['prompt' => 'Implement the fixture']);

        $result = $this->worker(engine: 'codex')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $sessions);
        $session = json_decode($sessions[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($session['session_id'], 'An unmarked legacy id must never resume on Codex.');
    }

    public function testCodexSessionNotFoundClearsThePersistedIdAndRerunsFresh(): void
    {
        $id = $this->store->enqueue('example/repo', 'fixture', issueNumber: 1, sessionId: 'codex:stale-thread', diagnostics: ['prompt' => 'Implement the fixture']);

        $result = $this->worker(engine: 'codex', mode: 'codex_session_gone')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::RETRIED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::QUEUED, $job['state'], 'A session_not_found reset requeues the job.');
        self::assertNull($job['session_id'], 'The stale persisted id is cleared, never retained by COALESCE.');
        self::assertSame(0, $this->store->attemptCount($id), 'A session reset never counts against the retry ceiling.');

        // The next permitted run starts fresh (null session) and completes.
        $second = $this->worker(engine: 'codex')->runNext();
        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(2, $sessions, 'The reset and the fresh run are two separate engine starts.');
        $fresh = json_decode($sessions[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($fresh['session_id'], 'The fresh run passes no session to the engine.');
    }

    public function testCodexWorkerBuildsTheCliWithIsolatedArgvEnvAndCwd(): void
    {
        putenv('GH_TOKEN=inherited-GH_TOKEN');
        putenv('SSH_AUTH_SOCK=/tmp/inherited-agent.sock');
        $bin = $this->fakeCodexBin();
        mkdir($this->root.'/codex-login', 0700, true);
        $worker = new Worker(
            $this->config(engine: 'codex', codexBin: $bin, codexHome: $this->root.'/codex-login', envFile: '/etc/coder.env'),
            $this->store,
        );
        $runner = (new \ReflectionMethod(Worker::class, 'runner'))->invoke($worker, $this->repository);
        self::assertInstanceOf(CodexRunner::class, $runner);

        $runner->start('Implement the fixture', null);
        while ($runner->poll() === RunnerState::Running) {
            usleep(20_000);
        }

        $argv = json_decode((string) file_get_contents($this->logDir.'/codex-argv.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('exec', $argv[0] ?? null);
        self::assertSame('--json', $argv[1] ?? null);
        self::assertSame('--skip-git-repo-check', $argv[2] ?? null);
        self::assertSame('--dangerously-bypass-approvals-and-sandbox', $argv[3] ?? null);
        self::assertSame('--dangerously-bypass-hook-trust', $argv[4] ?? null);
        self::assertSame('--', $argv[5] ?? null);
        self::assertStringContainsString('Implement the fixture', (string) ($argv[6] ?? ''), 'The prompt is the chat input after the end-of-options marker.');
        self::assertNotContains('-m', $argv, 'No model pin when CODEX_MODEL is empty.');
        self::assertNotContains('resume', $argv, 'A fresh run never resumes.');

        self::assertSame($this->repository, (string) file_get_contents($this->logDir.'/codex-cwd.txt'), 'The codex CLI runs in the job worktree.');

        $env = json_decode((string) file_get_contents($this->logDir.'/codex-env.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($env['GH_TOKEN'] ?? null, 'The codex CLI must not see a forge credential.');
        self::assertFalse($env['SSH_AUTH_SOCK'] ?? null, 'The codex CLI must not see an SSH agent socket.');
        self::assertSame('/etc/coder.env', $env['WORKSPACE_ASSISTANT_ENV_FILE'] ?? null, 'The guard reads the coder env file, never the bot .env.');
        self::assertStringContainsString('/state/codex-', (string) ($env['CODEX_HOME'] ?? ''), 'The codex CLI runs in a per-run home.');
    }

    public function testCodexWorkerClassifiesTheCliLimit(): void
    {
        $worker = new Worker($this->config(engine: 'codex', codexBin: $this->fakeCodexBin('Your plan has reached its usage limit.')), $this->store);
        /** @var CodexRunner $runner */
        $runner = (new \ReflectionMethod(Worker::class, 'runner'))->invoke($worker, $this->repository);

        $runner->start('Implement the fixture', null);
        while ($runner->poll() === RunnerState::Running) {
            usleep(20_000);
        }

        $result = $runner->result();
        self::assertTrue($result->isError);
        self::assertSame('quota', $result->limitClass, 'The codex limit signal reaches the worker classifier.');
    }

    public function testCodexWorkerDiagnosisRunnerAcceptsTheVerifiedVersion(): void
    {
        $worker = new Worker($this->config(engine: 'codex', codexBin: $this->fakeCodexBin()), $this->store);
        /** @var CodexRunner $runner */
        $runner = (new \ReflectionMethod(Worker::class, 'runner'))->invoke($worker, $this->repository, true);

        // The worker builds the read-only diagnosis runner with the verified set (0.180.0), so a fake
        // CLI that reports 0.180.0 passes the gate and runs.
        $runner->start('diagnose this', null);
        while ($runner->poll() === RunnerState::Running) {
            usleep(20_000);
        }
        self::assertFalse($runner->result()->isError, (string) $runner->result()->text);
    }

    public function testCodexWorkerDiagnosisRunnerRefusesAnUnverifiedVersionBeforeExec(): void
    {
        $bin = $this->root.'/codex-unverified';
        file_put_contents($bin, '#!'.PHP_BINARY."\n<?php\n"
            .'if (($argv[1] ?? null) === "--version") { fwrite(STDOUT, "codex-cli 0.999.0\n"); exit(0); }'."\n"
            .'exit(0);'."\n");
        chmod($bin, 0o755);

        $worker = new Worker($this->config(engine: 'codex', codexBin: $bin), $this->store);
        /** @var CodexRunner $runner */
        $runner = (new \ReflectionMethod(Worker::class, 'runner'))->invoke($worker, $this->repository, true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not been verified');

        // An unverified build identity fails before any diagnosis exec — never a privileged retry.
        $runner->start('diagnose this', null);
    }

    public function testCodexWorkerDiagnosisFailsClosedWithoutPrivilegedRetry(): void
    {
        $id = $this->enqueue();
        mkdir($this->root.'/codex-login', 0700, true);
        $worker = new Worker(
            $this->config(engine: 'codex', codexBin: $this->fakeCodexDiagnosisBin(), codexHome: $this->root.'/codex-login'),
            $this->store,
        );

        $result = $worker->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state'], 'The failed read-only diagnosis is terminal.');
        self::assertSame('diagnosis_failed', $job['diagnostics']['failure']['reason'] ?? null, 'The diagnosis failure is never retried through the privileged runner.');
        self::assertSame(0, $this->store->attemptCount($id), 'No retry attempt is recorded.');

        // The recorded invocations prove the diagnosis reached the version probe and then the read-only
        // exec (which also failed), so there was no privileged fallback: exactly two execs (the main run
        // and the read-only diagnosis) and one version probe, with the sandbox flag only on the
        // diagnosis exec.
        $invocations = file($this->logDir.'/codex-invocations.log', FILE_IGNORE_NEW_LINES) ?: [];
        $argvList = array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $invocations);
        $execs = array_values(array_filter($argvList, static fn (array $a): bool => ($a[0] ?? null) === 'exec'));
        $versions = array_values(array_filter($argvList, static fn (array $a): bool => ($a[0] ?? null) === '--version'));
        self::assertCount(2, $execs, 'Exactly the main exec and the read-only diagnosis exec run.');
        self::assertCount(1, $versions, 'Exactly one diagnosis version probe runs.');
        self::assertNotContains('--sandbox', $execs[0], 'The first exec is the privileged main run, not the read-only diagnosis.');
        self::assertContains('--sandbox', $execs[1], 'The second exec is the read-only diagnosis.');
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function engineGitViolations(): iterable
    {
        foreach (['first run' => false, 'resumed run' => true] as $label => $resumed) {
            yield $label.' foreign branch' => ['foreign_branch', $resumed, 'deterministic branch'];
            yield $label.' foreign author' => ['foreign_author', $resumed, 'unexpected author'];
        }
    }

    #[DataProvider('engineGitViolations')]
    public function testEngineBranchAndAuthorsAreReconciledBeforePublication(string $mode, bool $resumed, string $error): void
    {
        $diagnostics = ['prompt' => 'Implement the fixture'];
        if ($resumed) {
            $diagnostics['base_head'] = $this->baseHead;
        }
        $id = $this->store->enqueue('example/repo', 'fixture', issueNumber: 1, diagnostics: $diagnostics);
        if ($resumed) {
            (new Worktree($this->repository, $this->worktreeDir, self::AUTHOR_NAME, self::AUTHOR_EMAIL))->prepare($id, 1, $this->baseHead);
        }

        $result = $this->worker(mode: $mode)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertNull($result->publicationRequest());
        self::assertStringContainsString($error, (string) ($result->details['error'] ?? ''));
        self::assertArrayNotHasKey('local_commit', $result->details);
        self::assertSame(Store::FAILED, $this->store->job($id)['state'] ?? null);
        $engineHead = $this->git($result->worktree, ['rev-parse', 'HEAD']);
        self::assertSame($this->baseHead, $this->git($result->worktree, ['rev-parse', $engineHead.'^']), 'Rejection must not rewrite engine history.');
    }

    public function testChecksAndGitWorkHeartbeatBeyondTheLeaseDuration(): void
    {
        $this->writeComposerScripts('@php -r "usleep(1100000);"');
        $this->git($this->repository, ['add', 'composer.json']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Slow fixture checks']);
        $id = $this->enqueue();
        $started = microtime(true);

        $result = $this->worker(mode: 'php', leaseSeconds: 2)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertGreaterThan(2.0, microtime(true) - $started);
        self::assertSame(Store::AWAITING_ACTION, $this->store->job($id)['state'] ?? null);
    }

    public function testLostLeaseIsNotCancellationOrAPublicationRequest(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'expire')->runNext();

        self::assertNotNull($result);
        $expiry = json_decode((string) file_get_contents($this->logDir.'/expiry.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$id], $expiry['expired'], (string) json_encode($expiry, JSON_THROW_ON_ERROR));
        self::assertSame(LocalResult::LEASE_LOST, $result->status, (string) json_encode($expiry, JSON_THROW_ON_ERROR));
        self::assertNotSame(LocalResult::CANCELLED, $result->status);
        self::assertNull($result->publicationRequest());
        self::assertSame(
            Store::RECONCILING,
            $this->store->job($id)['state'] ?? null,
            (string) json_encode(['result' => $result->details, 'job' => $this->store->job($id)], JSON_THROW_ON_ERROR),
        );
    }

    public function testDefaultEngineAttachesSecretGuardPreToolUseHook(): void
    {
        $worker = new Worker($this->config(), $this->store);
        $runner = (new \ReflectionMethod(Worker::class, 'runner'))->invoke($worker, $this->repository);
        self::assertInstanceOf(ClaudeRunner::class, $runner);
        $json = (new \ReflectionProperty(ClaudeRunner::class, 'settingsJson'))->getValue($runner);
        self::assertIsString($json);
        $settings = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('Bash', $settings['hooks']['PreToolUse'][0]['matcher']);
        self::assertSame([[
            'type' => 'command',
            'command' => PHP_BINARY.' '.escapeshellarg(dirname(__DIR__, 2).'/bin/secret-guard-hook.php'),
        ]], $settings['hooks']['PreToolUse'][0]['hooks']);
    }

    public function testDiagnosisRunnerIsReadOnlyOnClaude(): void
    {
        $worker = new Worker($this->config(), $this->store);
        $runner = (new \ReflectionMethod(Worker::class, 'runner'))->invoke($worker, $this->repository, true);
        self::assertInstanceOf(ClaudeRunner::class, $runner);
        $extraArgs = (new \ReflectionProperty(ClaudeRunner::class, 'extraArgs'))->getValue($runner);
        self::assertSame(
            ['--permission-mode', 'plan'],
            $extraArgs,
            'The diagnosis must run read-only (plan), never with --dangerously-skip-permissions.',
        );
    }

    public function testDiagnosisRunnerDeniesToolsOnEveryEngine(): void
    {
        foreach (['claude', 'opencode', 'kimi'] as $engine) {
            $worker = new Worker($this->config(engine: $engine), $this->store);
            $runner = (new \ReflectionMethod(Worker::class, 'runner'))->invoke($worker, $this->repository, true);
            /** @var array<string, string> $extraEnv */
            $extraEnv = (new \ReflectionProperty($runner::class, 'extraEnv'))->getValue($runner);
            self::assertSame('1', $extraEnv[GitHooks::DIAGNOSIS_ENV] ?? null, $engine.' diagnosis must carry the read-only marker.');
        }
    }

    public function testRunnerBuildsTheConfiguredEngine(): void
    {
        $engines = [
            'claude' => ClaudeRunner::class,
            'opencode' => OpencodeRunner::class,
            'kimi' => KimiRunner::class,
            'codex' => CodexRunner::class,
        ];
        foreach ($engines as $engine => $class) {
            $worker = new Worker($this->config(engine: $engine), $this->store);
            $runner = (new \ReflectionMethod(Worker::class, 'runner'))->invoke($worker, $this->repository);
            self::assertInstanceOf($class, $runner, $engine.' must resolve to its runner');
        }
    }

    public function testRunnerPassesTheCoderEnvFileToEveryEngineGuard(): void
    {
        foreach (['claude', 'opencode', 'kimi', 'codex'] as $engine) {
            $worker = new Worker($this->config(engine: $engine, envFile: '/etc/coder.env'), $this->store);
            $runner = (new \ReflectionMethod(Worker::class, 'runner'))->invoke($worker, $this->repository);
            /** @var array<string, string> $extraEnv */
            $extraEnv = (new \ReflectionProperty($runner::class, 'extraEnv'))->getValue($runner);
            self::assertSame('/etc/coder.env', $extraEnv[GitHooks::ENV_FILE_ENV] ?? null, $engine.' must pass the coder env file to the guard');
        }
    }

    public function testRunnerWiresTheEngineSpecificSettingsIntoTheRunner(): void
    {
        $opencode = (new \ReflectionMethod(Worker::class, 'runner'))->invoke(
            new Worker($this->config(engine: 'opencode', opencodeBin: '/x/opencode', opencodeModel: 'm-oc'), $this->store),
            $this->repository,
        );
        self::assertInstanceOf(OpencodeRunner::class, $opencode);
        self::assertSame('/x/opencode', (new \ReflectionProperty(OpencodeRunner::class, 'opencodeBin'))->getValue($opencode));
        self::assertSame('m-oc', (new \ReflectionProperty(OpencodeRunner::class, 'opencodeModel'))->getValue($opencode));
        self::assertFalse((new \ReflectionProperty(OpencodeRunner::class, 'withAgents'))->getValue($opencode));

        $kimi = (new \ReflectionMethod(Worker::class, 'runner'))->invoke(
            new Worker($this->config(engine: 'kimi', kimiBin: '/x/kimi', kimiHome: '/x/kh', kimiModel: 'm-k'), $this->store),
            $this->repository,
        );
        self::assertInstanceOf(KimiRunner::class, $kimi);
        self::assertSame('/x/kimi', (new \ReflectionProperty(KimiRunner::class, 'kimiBin'))->getValue($kimi));
        self::assertSame('/x/kh', (new \ReflectionProperty(KimiRunner::class, 'kimiHome'))->getValue($kimi));
        self::assertSame('m-k', (new \ReflectionProperty(KimiRunner::class, 'kimiModel'))->getValue($kimi));
        self::assertFalse((new \ReflectionProperty(KimiRunner::class, 'withAgents'))->getValue($kimi));
    }

    /**
     * The coder disables the built-in web tools on the opencode run: the opencode runner gets
     * `disableWebTools: true`. This is the positive control for the coder-side wiring — dropping
     * `disableWebTools: true` from `Worker::runner()` fails it. The flag is opencode-only by
     * construction (ClaudeRunner/KimiRunner have no such parameter), and the bot's RunnerFactory leaves
     * it at its default (see `RunnerFactoryTest::testRunnerFactoryLeavesDisableWebToolsAtItsDefault`).
     */
    public function testRunnerDisablesWebToolsForTheOpencodeCoderRun(): void
    {
        $opencode = (new \ReflectionMethod(Worker::class, 'runner'))->invoke(
            new Worker($this->config(engine: 'opencode'), $this->store),
            $this->repository,
        );
        self::assertInstanceOf(OpencodeRunner::class, $opencode);
        self::assertTrue((new \ReflectionProperty(OpencodeRunner::class, 'disableWebTools'))->getValue($opencode));
    }

    public function testRunnerWiresTheCodexSettingsIntoTheRunner(): void
    {
        $codex = (new \ReflectionMethod(Worker::class, 'runner'))->invoke(
            new Worker($this->config(engine: 'codex', codexBin: '/x/codex', codexHome: '/x/ch', codexModel: 'm-c'), $this->store),
            $this->repository,
        );
        self::assertInstanceOf(CodexRunner::class, $codex);
        self::assertSame('/x/codex', (new \ReflectionProperty(CodexRunner::class, 'codexBin'))->getValue($codex));
        self::assertSame('/x/ch', (new \ReflectionProperty(CodexRunner::class, 'codexHome'))->getValue($codex));
        self::assertSame('m-c', (new \ReflectionProperty(CodexRunner::class, 'codexModel'))->getValue($codex));
        self::assertFalse((new \ReflectionProperty(CodexRunner::class, 'withAgents'))->getValue($codex));
        self::assertTrue((new \ReflectionProperty(CodexRunner::class, 'disableWebTools'))->getValue($codex));
        self::assertFalse((new \ReflectionProperty(CodexRunner::class, 'readOnly'))->getValue($codex));
    }

    public function testCodexDiagnosisRunnerIsReadOnly(): void
    {
        $codex = (new \ReflectionMethod(Worker::class, 'runner'))->invoke(
            new Worker($this->config(engine: 'codex'), $this->store),
            $this->repository,
            true,
        );
        self::assertInstanceOf(CodexRunner::class, $codex);
        self::assertTrue((new \ReflectionProperty(CodexRunner::class, 'readOnly'))->getValue($codex));
        // The diagnosis keeps the #445 web-tools restriction: web search stays off even on the
        // read-only diagnosis pass (whose prompt carries untrusted failure text).
        self::assertTrue((new \ReflectionProperty(CodexRunner::class, 'disableWebTools'))->getValue($codex));
    }

    public function testSecretGuardBlocksTheLocalCommit(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'secret')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertNull($result->publicationRequest());
        self::assertSame($this->baseHead, $result->head);
        self::assertSame(Store::FAILED, $this->store->job($id)['state'] ?? null);
        self::assertSame('', $this->git($result->worktree, ['diff', '--cached', '--name-only']));
    }

    public function testEngineCannotReplaceItsOwnComposerGates(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'tamper')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertStringContainsString('cannot change the Composer check definitions', (string) ($result->details['error'] ?? ''));
        self::assertSame($this->baseHead, $result->head);
        self::assertArrayNotHasKey('checks', $this->store->job($id)['diagnostics'] ?? []);
    }

    public function testEngineCanChangeUnrelatedComposerDependencies(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'dependency')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame(Store::AWAITING_ACTION, $this->store->job($id)['state'] ?? null);
        $composer = json_decode((string) file_get_contents($result->worktree.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('^1.0', $composer['require']['example/package']);
    }

    public function testTargetedChecksCannotInjectAnArbitraryWorkerCommand(): void
    {
        $id = $this->store->enqueue('example/repo', 'fixture', issueNumber: 1, diagnostics: [
            'prompt' => 'Implement the fixture',
            'targeted_checks' => [[PHP_BINARY, '-r', 'file_put_contents("escaped", "yes");']],
        ]);

        $result = $this->worker()->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        self::assertStringContainsString('targeted check', (string) ($result->details['error'] ?? ''));
        self::assertFileDoesNotExist($this->worktreeDir.'/job-'.$id.'/escaped');
    }

    public function testQueuedCancellationIsDurableAndCannotPublish(): void
    {
        $id = $this->enqueue();

        $result = $this->worker()->cancel($id, 'pause');

        self::assertSame(LocalResult::CANCELLED, $result->status);
        self::assertNull($result->publicationRequest());
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertSame('pause', $job['diagnostics']['cancellation']['reason']);
        self::assertSame($job['cancellation_requested_at'], $job['diagnostics']['cancellation']['requested_at']);
        self::assertNull($this->worker()->runNext());
    }

    public function testCancellationCleanupFailureDoesNotHideDurableCancellation(): void
    {
        $pgid = posix_getpgid((int) getmypid());
        self::assertIsInt($pgid);
        $id = $this->store->enqueue('example/repo', 'fixture', diagnostics: [
            'prompt' => 'Implement the fixture', 'run_id' => 'stale-run', 'pgid' => $pgid,
        ]);

        $result = $this->worker()->cancel($id);

        self::assertSame(LocalResult::CANCELLED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertArrayHasKey('reconciliation_error', $job['diagnostics']['cancellation']);
    }

    public function testFailedRunSchedulesWorktreeCleanup(): void
    {
        $id = $this->enqueue();

        $result = $this->worker(mode: 'skip_checks')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertNotNull($job['cleanup_scheduled_at'] ?? null, 'A failed run must schedule worktree cleanup.');
        self::assertSame(realpath($this->worktreeDir).'/job-'.$id, $job['cleanup_path'] ?? null);
    }

    public function testCancelledJobSchedulesWorktreeCleanup(): void
    {
        $id = $this->enqueue();
        mkdir($this->worktreeDir, 0700, true);

        $result = $this->worker()->cancel($id, 'author');

        self::assertSame(LocalResult::CANCELLED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertNotNull($job['cleanup_scheduled_at'] ?? null, 'A cancelled job must schedule worktree cleanup.');
        self::assertSame(realpath($this->worktreeDir).'/job-'.$id, $job['cleanup_path'] ?? null);
    }

    public function testCleanupPathIsCanonicalizedWhenWorktreeDirContainsDotDot(): void
    {
        mkdir($this->worktreeDir, 0700, true);
        $id = $this->enqueue();

        $result = $this->worker(worktreeDir: $this->worktreeDir.'/../worktrees')->cancel($id, 'author');

        self::assertSame(LocalResult::CANCELLED, $result->status);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertNotNull($job['cleanup_scheduled_at'] ?? null, 'A non-canonical worktree dir must still schedule cleanup.');
        self::assertSame(realpath($this->worktreeDir).'/job-'.$id, $job['cleanup_path'] ?? null, 'The cleanup path must be canonicalized.');
    }

    public function testEpicTerminalHandoffIsRecoveredByTheWorkerOnRestart(): void
    {
        $this->store->registerWorker(1);
        $id = $this->store->enqueue('example/repo', 'fixture', 9, worktree: '/tmp/worktree-9', source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture'], now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($id, Store::RUNNING, 1, $lease['lease_token'], 101));
        self::assertSame($id, $this->store->terminateEpic('example/repo', 9, Store::DONE, 110));
        self::assertSame([$id], $this->store->pendingEpicTerminals(), 'the handoff is pending before the worker restarts.');

        // The restarted worker's recovery completes the handoff before it can assign anything.
        self::assertNull($this->worker()->runNext());

        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::DONE, $job['state']);
        self::assertSame([], $this->store->pendingEpicTerminals(), 'the handoff marker is cleared.');
        $worker = $this->store->worker(1);
        self::assertNotNull($worker);
        self::assertNull($worker['active_job_id'], 'the reserved slot is freed by recovery.');
        self::assertNotNull($job['cleanup_scheduled_at'], 'the worker recovery schedules cleanup.');
    }

    public function testLiveEpicTerminalDoneIsCompletedByWorkerInterruption(): void
    {
        $id = $this->store->enqueue('example/repo', 'fixture', 9, source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture', 'initial_base_head' => $this->baseHead]);

        $result = $this->worker(mode: 'epic_terminal')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::LEASE_LOST, $result->status, 'a DONE outcome stops the engine as a lease loss.');
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::DONE, $job['state'], 'the merge outcome is preserved through the interruption.');
        self::assertSame([], $this->store->pendingEpicTerminals(), 'the handoff marker is cleared.');
        $worker = $this->store->worker(1);
        self::assertNotNull($worker);
        self::assertNull($worker['active_job_id'], 'the slot is freed after the engine stops.');
        self::assertNotNull($job['cleanup_scheduled_at'], 'cleanup is scheduled after the engine stops.');
    }

    public function testLiveEpicTerminalCancelledIsCompletedByWorkerInterruption(): void
    {
        $id = $this->store->enqueue('example/repo', 'fixture', 9, source: Store::SOURCE_EPIC, diagnostics: ['prompt' => 'Implement the fixture', 'initial_base_head' => $this->baseHead]);

        $result = $this->worker(mode: 'epic_terminal_cancel')->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::CANCELLED, $result->status, 'a CANCELLED outcome stops the engine as a cancellation.');
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertSame([], $this->store->pendingEpicTerminals(), 'the handoff marker is cleared.');
        $worker = $this->store->worker(1);
        self::assertNotNull($worker);
        self::assertNull($worker['active_job_id'], 'the slot is freed after the engine stops.');
        self::assertNotNull($job['cleanup_scheduled_at'], 'cleanup is scheduled after the engine stops.');
    }

    public function testActiveCancellationTerminatesEngineAndDescendantProcessGroup(): void
    {
        $id = $this->enqueue();
        $resultFile = $this->root.'/active-result.json';
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            $this->store->disconnect();
            try {
                $result = $this->worker(new Store($this->stateDir), 'block')->runNext();
                file_put_contents($resultFile, json_encode(['status' => $result?->status], JSON_THROW_ON_ERROR));
                $code = 0;
            } catch (\Throwable $e) {
                file_put_contents($resultFile, json_encode(['error' => $e->getMessage()], JSON_THROW_ON_ERROR));
                $code = 1;
            }
            pcntl_exec(PHP_BINARY, ['-r', 'exit('.$code.');']);
            exit(1);
        }

        $job = $this->waitForRunningEngine($id);
        $pgid = $job['diagnostics']['pgid'];
        self::assertIsInt($pgid);
        $this->processGroups[] = $pgid;
        self::assertTrue($this->groupAlive($pgid));

        $cancelled = $this->worker()->cancel($id);
        $this->waitForProcess($pid);
        $data = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(LocalResult::CANCELLED, $cancelled->status);
        self::assertNull($cancelled->publicationRequest());
        self::assertSame(['status' => LocalResult::CANCELLED], $data);
        self::assertFalse($this->groupAlive($pgid), 'The complete engine PGID, including its descendant, must be gone.');
        self::assertSame(Store::CANCELLED, $this->store->job($id)['state'] ?? null);
        $this->processGroups = [];
    }

    public function testCancellationTerminatesActiveTargetedCheckProcessGroup(): void
    {
        $stateFile = $this->root.'/check-processes.json';
        file_put_contents($this->repository.'/slow-check.php', <<<'PHP'
            <?php
            $child = pcntl_fork();
            if ($child === -1) {
                exit(1);
            }
            if ($child === 0) {
                usleep(1000000);
                file_put_contents($argv[2], "descendant\n", FILE_APPEND);
                exit(0);
            }
            file_put_contents($argv[1], json_encode([
                'composer' => posix_getppid(),
                'check' => getmypid(),
                'descendant' => $child,
                'pgid' => posix_getpgid(getmypid()),
            ], JSON_THROW_ON_ERROR));
            usleep(1000000);
            file_put_contents($argv[2], "check\n", FILE_APPEND);
            pcntl_waitpid($child, $status);
            PHP);
        $this->writeComposerScripts('@php slow-check.php '.escapeshellarg($stateFile).' cancelled-check-survived');
        $this->git($this->repository, ['add', 'composer.json', 'slow-check.php']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Add cancellable targeted check fixture']);
        $id = $this->enqueue();
        $resultFile = $this->root.'/check-cancel-result.json';
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            $this->store->disconnect();
            try {
                $result = $this->worker(new Store($this->stateDir))->runNext();
                file_put_contents($resultFile, json_encode(['status' => $result?->status], JSON_THROW_ON_ERROR));
                $code = 0;
            } catch (\Throwable $e) {
                file_put_contents($resultFile, json_encode(['error' => $e->getMessage()], JSON_THROW_ON_ERROR));
                $code = 1;
            }
            pcntl_exec(PHP_BINARY, ['-r', 'exit('.$code.');']);
            exit(1);
        }

        $processes = $this->waitForCheckProcesses($stateFile);
        $this->processGroups[] = $processes['pgid'];
        foreach (['composer', 'check', 'descendant'] as $name) {
            self::assertTrue($this->processAlive($processes[$name]), 'The '.$name.' positive control must be active.');
        }

        $cancelled = $this->worker()->cancel($id);
        $this->waitForProcess($pid);
        $data = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(LocalResult::CANCELLED, $cancelled->status);
        self::assertSame(['status' => LocalResult::CANCELLED], $data);
        foreach (['composer', 'check', 'descendant'] as $name) {
            self::assertFalse($this->processAlive($processes[$name]), 'The '.$name.' must not survive cancellation.');
        }
        self::assertFalse($this->groupAlive($processes['pgid']), 'The complete targeted check PGID must be gone.');
        $reports = $this->targetedReportFingerprints($id);
        $delayedWrite = $this->fileFingerprint($this->worktreeDir.'/job-'.$id.'/cancelled-check-survived');
        usleep(1_200_000);
        self::assertSame($delayedWrite, $this->fileFingerprint($this->worktreeDir.'/job-'.$id.'/cancelled-check-survived'));
        self::assertSame($reports, $this->targetedReportFingerprints($id), (string) json_encode($this->store->job($id), JSON_THROW_ON_ERROR));
        $this->processGroups = [];
    }

    public function testCancellationTerminatesActiveFullCheckProcessGroup(): void
    {
        $stateFile = $this->root.'/full-check-processes.json';
        file_put_contents($this->repository.'/slow-check.php', <<<'PHP'
            <?php
            $child = pcntl_fork();
            if ($child === -1) {
                exit(1);
            }
            if ($child === 0) {
                usleep(1000000);
                file_put_contents($argv[2], "descendant\n", FILE_APPEND);
                exit(0);
            }
            file_put_contents($argv[1], json_encode([
                'composer' => posix_getppid(),
                'check' => getmypid(),
                'descendant' => $child,
                'pgid' => posix_getpgid(getmypid()),
            ], JSON_THROW_ON_ERROR));
            usleep(1000000);
            file_put_contents($argv[2], "check\n", FILE_APPEND);
            pcntl_waitpid($child, $status);
            PHP);
        $this->writeComposerScripts();
        $composer = json_decode((string) file_get_contents($this->repository.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $composer['scripts']['stan'] = '@php slow-check.php '.escapeshellarg($stateFile).' cancelled-full-check-survived';
        file_put_contents($this->repository.'/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        $this->git($this->repository, ['add', 'composer.json', 'slow-check.php']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Add cancellable full check fixture']);
        $id = $this->enqueue();
        $resultFile = $this->root.'/full-check-cancel-result.json';
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            $this->store->disconnect();
            try {
                $result = $this->worker(new Store($this->stateDir), 'php')->runNext();
                file_put_contents($resultFile, json_encode(['status' => $result?->status], JSON_THROW_ON_ERROR));
                $code = 0;
            } catch (\Throwable $e) {
                file_put_contents($resultFile, json_encode(['error' => $e->getMessage()], JSON_THROW_ON_ERROR));
                $code = 1;
            }
            pcntl_exec(PHP_BINARY, ['-r', 'exit('.$code.');']);
            exit(1);
        }

        $processes = $this->waitForCheckProcesses($stateFile);
        $this->processGroups[] = $processes['pgid'];
        self::assertSame('full_checks', $this->store->job($id)['diagnostics']['phase'] ?? null);
        foreach (['composer', 'check', 'descendant'] as $name) {
            self::assertTrue($this->processAlive($processes[$name]), 'The '.$name.' positive control must be active.');
        }

        $cancelled = $this->worker()->cancel($id);
        $this->waitForProcess($pid);
        $data = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(LocalResult::CANCELLED, $cancelled->status);
        self::assertSame(['status' => LocalResult::CANCELLED], $data);
        foreach (['composer', 'check', 'descendant'] as $name) {
            self::assertFalse($this->processAlive($processes[$name]), 'The '.$name.' must not survive full-check cancellation.');
        }
        self::assertFalse($this->groupAlive($processes['pgid']), 'The complete full check PGID must be gone.');
        $delayedWrite = $this->fileFingerprint($this->worktreeDir.'/job-'.$id.'/cancelled-full-check-survived');
        usleep(1_200_000);
        self::assertSame($delayedWrite, $this->fileFingerprint($this->worktreeDir.'/job-'.$id.'/cancelled-full-check-survived'));
        $this->processGroups = [];
    }

    public function testCrashRecoveryTerminatesEngineInsteadOfSkippingItsInheritedJobLock(): void
    {
        $id = $this->enqueue();
        $pid = $this->startWorker('block');
        $job = $this->waitForRunningEngine($id);
        $pgid = $job['diagnostics']['pgid'];
        self::assertIsInt($pgid);
        $this->processGroups[] = $pgid;
        self::assertIsInt($job['diagnostics']['process_groups']['targeted']['pgid'] ?? null);
        $this->killWorker($pid);
        self::assertTrue($this->groupAlive($pgid), 'The surviving engine is the positive control for crash recovery.');

        $this->expireAndRecover();

        self::assertSame(Store::QUEUED, $this->store->job($id)['state'] ?? null);
        self::assertFalse($this->groupAlive($pgid), 'Recovery must kill the surviving engine before requeueing.');
        $this->processGroups = [];
    }

    public function testCrashRecoveryTerminatesPersistedTargetedCheckGroup(): void
    {
        $stateFile = $this->root.'/targeted-crash-processes.json';
        $this->installSlowCheck();
        $this->writeComposerScripts('@php slow-check.php '.escapeshellarg($stateFile).' crashed-targeted-survived');
        $this->git($this->repository, ['add', 'composer.json', 'slow-check.php']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Add targeted crash fixture']);
        $id = $this->enqueue();
        $pid = $this->startWorker();
        $processes = $this->waitForCheckProcesses($stateFile);
        $this->processGroups[] = $processes['pgid'];
        $identity = $this->store->job($id)['diagnostics']['process_groups']['targeted'] ?? null;
        self::assertSame($processes['pgid'], $identity['pgid'] ?? null);
        self::assertSame($this->store->job($id)['diagnostics']['run_id'] ?? null, $identity['run_id'] ?? null);
        foreach (['composer', 'check', 'descendant'] as $name) {
            self::assertTrue($this->processAlive($processes[$name]), 'The '.$name.' positive control must be active.');
        }
        $this->killWorker($pid);

        $this->expireAndRecover();

        self::assertSame(Store::QUEUED, $this->store->job($id)['state'] ?? null, (string) json_encode($this->store->job($id), JSON_THROW_ON_ERROR));
        foreach (['composer', 'check', 'descendant'] as $name) {
            self::assertFalse($this->processAlive($processes[$name]), 'The '.$name.' must not survive crash recovery.');
        }
        self::assertFalse($this->groupAlive($processes['pgid']));
        $reports = $this->targetedReportFingerprints($id);
        $delayedWrite = $this->fileFingerprint($this->worktreeDir.'/job-'.$id.'/crashed-targeted-survived');
        usleep(1_200_000);
        self::assertSame($delayedWrite, $this->fileFingerprint($this->worktreeDir.'/job-'.$id.'/crashed-targeted-survived'));
        self::assertSame($reports, $this->targetedReportFingerprints($id), (string) json_encode($this->store->job($id), JSON_THROW_ON_ERROR));
        $this->processGroups = [];
    }

    public function testCrashRecoveryTerminatesPersistedFullCheckGroup(): void
    {
        $stateFile = $this->root.'/full-crash-processes.json';
        $this->installSlowCheck();
        $this->writeComposerScripts();
        $composer = json_decode((string) file_get_contents($this->repository.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $composer['scripts']['stan'] = '@php slow-check.php '.escapeshellarg($stateFile).' crashed-full-survived';
        file_put_contents($this->repository.'/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        $this->git($this->repository, ['add', 'composer.json', 'slow-check.php']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Add full-check crash fixture']);
        $id = $this->enqueue();
        $pid = $this->startWorker('php');
        $processes = $this->waitForCheckProcesses($stateFile);
        $this->processGroups[] = $processes['pgid'];
        $identity = $this->store->job($id)['diagnostics']['process_groups']['full-1'] ?? null;
        self::assertSame($processes['pgid'], $identity['pgid'] ?? null);
        self::assertSame($this->store->job($id)['diagnostics']['run_id'] ?? null, $identity['run_id'] ?? null);
        foreach (['composer', 'check', 'descendant'] as $name) {
            self::assertTrue($this->processAlive($processes[$name]), 'The '.$name.' positive control must be active.');
        }
        $this->killWorker($pid);

        $this->expireAndRecover();

        self::assertSame(Store::QUEUED, $this->store->job($id)['state'] ?? null);
        foreach (['composer', 'check', 'descendant'] as $name) {
            self::assertFalse($this->processAlive($processes[$name]), 'The '.$name.' must not survive crash recovery.');
        }
        self::assertFalse($this->groupAlive($processes['pgid']));
        $delayedWrite = $this->fileFingerprint($this->worktreeDir.'/job-'.$id.'/crashed-full-survived');
        usleep(1_200_000);
        self::assertSame($delayedWrite, $this->fileFingerprint($this->worktreeDir.'/job-'.$id.'/crashed-full-survived'));
        $this->processGroups = [];
    }

    public function testStopFlagPreventsLeasingWithoutRecordingFailure(): void
    {
        $id = $this->enqueue();
        $worker = new Worker(
            $this->config(),
            $this->store,
            fn (string $worktree): FakeCoderRunner => new FakeCoderRunner($worktree, $this->stateDir, $this->logDir),
            stopFlag: static fn (): bool => true,
        );

        self::assertNull($worker->runNext(), 'A stopped worker must not lease a job.');
        self::assertSame(Store::QUEUED, $this->store->job($id)['state'] ?? null);
        self::assertSame([], $this->store->workers(), 'A stopped worker must not register or lease.');
    }

    public function testBusyAssignmentLockReleasesLeaseInsteadOfFailingHealthyWork(): void
    {
        $id = $this->enqueue();
        $lock = $this->holdLock($id);

        self::assertNull($this->worker()->runNext());
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::QUEUED, $job['state']);
        self::assertNull($job['worker_id']);

        flock($lock, LOCK_UN);
        fclose($lock);
        $result = $this->worker()->runNext();
        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status);
    }

    public function testReconcilingJobIsRetriedAfterAnotherWorkerReleasesItsLock(): void
    {
        $id = $this->enqueue();
        $this->store->registerWorker(7, 100);
        $lease = $this->store->assign(7, 1, 100);
        self::assertNotNull($lease);
        self::assertSame([$id], $this->store->reconcileExpiredLeases(101));
        $lock = $this->holdLock($id);
        $worker = $this->worker();

        self::assertNull($worker->runNext());
        self::assertSame(Store::RECONCILING, $this->store->job($id)['state'] ?? null);
        self::assertSame([$id], $this->store->reconcileExpiredLeases(102), 'Reconciling work must remain discoverable.');

        flock($lock, LOCK_UN);
        fclose($lock);
        $result = $this->worker()->runNext();
        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status);
    }

    public function testFailedReconciliationIsRecordedAndDoesNotBlockOtherQueuedWork(): void
    {
        $broken = $this->enqueue();
        $healthy = $this->enqueue();
        $this->store->registerWorker(7, 100);
        $lease = $this->store->assign(7, 10, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($broken, 7, $lease['lease_token'], diagnostics: [
            'prompt' => 'Broken recovery', 'base_head' => 'not-a-commit', 'branch' => 'coder/job-'.$broken,
        ], now: 100));
        $this->store->reconcileExpiredLeases(110);

        $result = $this->worker()->runNext();

        self::assertNotNull($result);
        self::assertSame($healthy, $result->jobId);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status);
        $job = $this->store->job($broken);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertArrayHasKey('reconciliation_error', $job['diagnostics']);
        self::assertSame(Store::AWAITING_ACTION, $this->store->job($healthy)['state'] ?? null);
    }

    public function testRecoverExpiredSchedulesCleanupOnReconciliationFailure(): void
    {
        $id = $this->enqueue();
        $this->store->registerWorker(7, 100);
        $lease = $this->store->assign(7, 10, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext($id, 7, $lease['lease_token'], diagnostics: [
            'prompt' => 'Broken recovery', 'base_head' => 'not-a-commit', 'branch' => 'coder/job-'.$id,
        ], now: 100));
        $this->store->reconcileExpiredLeases(110);

        $worker = $this->worker();
        (new \ReflectionMethod($worker, 'recoverExpired'))->invoke($worker);

        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state']);
        self::assertNotNull($job['cleanup_scheduled_at'] ?? null, 'A reconciliation failure must schedule worktree cleanup.');
        self::assertSame(realpath($this->worktreeDir).'/job-'.$id, $job['cleanup_path'] ?? null);
    }

    public function testPublishedControllerOwnedJobIsNotRequeuedAfterWorkerLeaseExpiry(): void
    {
        $id = $this->enqueueIssue();
        $result = $this->worker()->runNext();
        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        $workerId = $result->workerId;
        $request = $result->publicationRequest();
        self::assertNotNull($request);
        $controller = $this->store->controllerLease($id, $workerId);
        self::assertNotNull($controller);
        self::assertNotSame($result->leaseToken, $controller['token'], 'The worker never receives the controller token.');
        self::assertArrayNotHasKey('controller_lease_token', $this->store->job($id) ?? []);
        $this->publicationController()->publish($request, 'Title', 'Body');

        $advanced = time() + 400;
        $this->worker(clock: static fn (): int => $advanced)->runNext();

        $job = $this->store->job($id);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'] ?? null, 'A published job must not be requeued.');
        self::assertNull($job['worker_id'] ?? null, 'A published job releases its worker slot.');
        self::assertSame($controller['token'], $this->store->controllerLease($id, $workerId)['token'] ?? null, 'The controller token stays stable.');
        self::assertNull($this->store->worker($workerId)['active_job_id'] ?? null, 'The worker slot is released once the job is controller-owned.');

        // After the controller driver renews its lease, CI polling still advances the published PR.
        self::assertTrue($this->store->renewControllerLease($id, $workerId, $controller['token'], 300, $advanced));
        $this->setChecks('example/repo', $request->head, [self::checkRun(100, 'success')], [self::workflowRun(10, 500, 'success')]);
        self::assertSame(CiController::READY, $this->ciController(static fn (): int => $advanced)->poll($request));
        self::assertFalse($this->transport->pullRequests['example/repo#70']['draft'] ?? true, 'CI polling must mark the published PR ready.');
        self::assertCount(1, $this->transport->writes('ready'));
    }

    public function testAwaitingActionPublicationRequestIsNotRequeuedAfterWorkerLeaseExpiry(): void
    {
        $id = $this->enqueueIssue();
        $result = $this->worker()->runNext();
        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status);
        $workerId = $result->workerId;
        $request = $result->publicationRequest();
        self::assertNotNull($request);
        $controller = $this->store->controllerLease($id, $workerId);
        self::assertNotNull($controller);

        $advanced = time() + 400;
        $this->worker(clock: static fn (): int => $advanced)->runNext();

        $job = $this->store->job($id);
        self::assertSame(Store::AWAITING_ACTION, $job['state'] ?? null, 'A local publication request must not be requeued.');
        self::assertSame($controller['token'], $this->store->controllerLease($id, $workerId)['token'] ?? null, 'The controller token stays stable.');

        // After the controller driver renews its lease, publish / markReady / respond / label succeed.
        self::assertTrue($this->store->renewControllerLease($id, $workerId, $controller['token'], 300, $advanced));
        $publication = $this->publicationController(static fn (): int => $advanced);
        $published = $publication->publish($request, 'Title', 'Body');
        $publication->markReady($request);
        $publication->respond($request, 'A controller response');
        $publication->setLifecycleLabel($request, PublicationController::DO_IT, true);

        self::assertSame(70, $published['pull_request']['number']);
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($id)['state'] ?? null);
        self::assertCount(1, $this->transport->writes('push'));
        self::assertCount(1, $this->transport->writes('ready'));
        self::assertCount(2, $this->transport->writes('comment'));

        // The strict gates still reject cancellation, a stale head and a failed diff after expiry.
        $this->assertRejectionsAfterExpiry($advanced);
    }

    public function testJobWithoutPublicationRequestIsStillReconciledAndRequeuedAfterLeaseExpiry(): void
    {
        $id = $this->enqueue();
        $workerId = $this->store->registerWorker(7, 100);
        $lease = $this->store->assign($workerId, 1, 100);
        self::assertNotNull($lease);

        self::assertSame([$id], $this->store->reconcileExpiredLeases(101));
        self::assertSame(Store::RECONCILING, $this->store->job($id)['state'] ?? null);
        self::assertTrue($this->store->requeue($id, 102));
        self::assertSame(Store::QUEUED, $this->store->job($id)['state'] ?? null);
    }

    public function testAwaitingActionWithoutPublicationRequestIsStillReconciledAndRequeuedAfterLeaseExpiry(): void
    {
        $id = $this->enqueue();
        $workerId = $this->store->registerWorker(7, 100);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        // An awaiting_action job that never recorded a publication request has no controller owner.
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, $workerId, $lease['lease_token'], 102));
        self::assertNull($this->store->controllerLease($id, $workerId), 'No publication request, so no controller ownership.');

        // The worker lease expired; runNext must reconcile and requeue the stuck awaiting_action job.
        $result = $this->worker(clock: static fn (): int => time() + 400)->runNext();

        self::assertNotNull($result, 'The stuck awaiting_action job must be recovered and re-run.');
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status);
    }

    public function testControllerRequestedFixRunProducesNewHeadPublicationAndEvidencePromptAfterLeaseExpiry(): void
    {
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');
        $this->setChecks('example/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));
        self::assertTrue($this->store->job($id)['fix_run_requested'] ?? false);

        // Advance well past the original worker lease: the fix run must still be re-leased and executed.
        $now += 400;
        $second = $worker->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertNotSame($first->head, $second->head, 'The fix run must produce a new head.');
        self::assertNotNull($second->publicationRequest());
        self::assertSame('#7: fix lint/phpstan', $this->git($this->worktreeDir.'/job-'.$id, ['log', '-1', '--format=%s']));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'The job returns to controller ownership after the fix run.');
        self::assertFalse($job['fix_run_requested'], 'The fix-run request is consumed by the new publication request.');
        self::assertNotNull($this->store->controllerLease($id, $second->workerId), 'A fresh controller lease is established.');

        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(2, $sessions);
        $fixSession = json_decode($sessions[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('coder-session-1', $fixSession['session_id'], 'The fix run reuses the same session.');
        self::assertStringContainsString('regression', $fixSession['prompt'], 'The fix-run prompt is built from the stored CI evidence.');
        self::assertStringNotContainsString('Implement the fixture', $fixSession['prompt'], 'The fix run must not reuse the original prompt.');
    }

    public function testMergeConflictFixRunMergesBaseAndAdvancesBaseHead(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        // The base branch moves forward on a different file (a clean merge) and the PR becomes
        // definitively conflicted; the controller records the real moved base head.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->transport->pullRequests['example/repo#70']['base']['sha'] = $base;
        $this->transport->pullRequests['example/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['example/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));
        self::assertSame('merge_conflict', $this->store->job($id)['fix_run_evidence']['kind'] ?? null);

        // The engine resolves (a clean merge leaves nothing to resolve and never runs `git merge`); the
        // worker performs the merge and commits it. The 'resolve' mode never merges, so a merge commit
        // here proves the worker did the merge.
        $second = $this->worker(mode: 'resolve', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertNotSame($first->head, $second->head, 'The fix run must produce a new merge head.');
        $path = $this->worktreeDir.'/job-'.$id;
        self::assertSame('#7: resolve merge conflict with master', $this->git($path, ['log', '-1', '--format=%s']));
        self::assertSame($base, $this->git($path, ['rev-parse', 'HEAD^2']), 'A clean merge commits a two-parent merge commit with the base as its second parent.');

        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'The job returns to controller ownership after the fix run.');
        self::assertSame($base, $job['diagnostics']['base_head'] ?? null, 'The stored base head advances to the merged base head.');
        self::assertSame($base, $job['diagnostics']['merge_conflict']['base_head'] ?? null);
        self::assertSame($first->head, $job['diagnostics']['merge_conflict']['pre_merge_head'] ?? null);

        // The controller publishes the merge head: the job returns to waiting_ci_review with CI to run.
        $request = $second->publicationRequest();
        self::assertNotNull($request);
        $published = $this->publicationController($clock)->publish($request, 'Title', 'Body');
        self::assertSame(70, $published['pull_request']['number']);
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($id)['state'] ?? null);
    }

    public function testMergeConflictFixRunEscalatesWhenTheEngineRebases(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        // The base branch moves and the PR becomes definitively conflicted; the controller requests a
        // merge-conflict fix run.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->transport->pullRequests['example/repo#70']['base']['sha'] = $base;
        $this->transport->pullRequests['example/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['example/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));

        // The engine resets the branch to the base instead of leaving the worker's merge: HEAD becomes
        // a linear commit with no second parent, so the worker's topology guard must escalate the
        // resolution as unresolvable (a human decision) and leave the reset head unpublished.
        $second = $this->worker(mode: 'rebase', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::ESCALATED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'The escalated job parks in awaiting_action for a human.');
        self::assertSame('merge_conflict_unresolvable', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertNull($job['worker_id'], 'The worker slot is released by the escalation.');
        self::assertNotNull($job['controller_worker_id'], 'A fresh controller lease is established.');
    }

    public function testMergeConflictFixRunResolvesTheWorkerConflictMarkersAndPublishes(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        // The base changes the same file the coder added, so the worker's no-commit merge leaves real
        // conflict markers for the engine to resolve (an add/add conflict on coder.txt).
        file_put_contents($this->repository.'/coder.txt', "base change\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base changes coder.txt']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->transport->pullRequests['example/repo#70']['base']['sha'] = $base;
        $this->transport->pullRequests['example/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['example/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));

        // The worker merges (leaving markers), the engine resolves them (mode 'resolve' rewrites the
        // conflicted file and stages it), and the worker commits the two-parent merge.
        $second = $this->worker(mode: 'resolve', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        $path = $this->worktreeDir.'/job-'.$id;
        self::assertSame('#7: resolve merge conflict with master', $this->git($path, ['log', '-1', '--format=%s']));
        self::assertSame("resolved\n", file_get_contents($path.'/coder.txt'), 'The engine resolved the worker-produced conflict markers.');
        self::assertSame($base, $this->git($path, ['rev-parse', 'HEAD^2']), 'The resolution is committed as a two-parent merge.');
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'The job returns to controller ownership after the fix run.');
    }

    public function testMergeConflictFixRunEscalatesWhenTheEngineLeavesAConflictUnresolved(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        // The base changes the same file the coder added, so the worker's merge leaves a real conflict.
        file_put_contents($this->repository.'/coder.txt', "base change\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base changes coder.txt']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->transport->pullRequests['example/repo#70']['base']['sha'] = $base;
        $this->transport->pullRequests['example/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['example/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));

        // The engine exits `done` without resolving the conflict: the worker must fail closed (the
        // topology guard checks parents, not content) and escalate instead of committing the markers.
        $second = $this->worker(mode: 'unresolved', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::ESCALATED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'The unresolved conflict parks in awaiting_action for a human.');
        self::assertSame('merge_conflict_unresolvable', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertNull($job['worker_id'], 'The worker slot is released by the escalation.');
    }

    public function testMergeConflictFixRunRecoversFromAnUnfinishedMerge(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->transport->pullRequests['example/repo#70']['base']['sha'] = $base;
        $this->transport->pullRequests['example/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['example/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));

        // Simulate a crash between the worker's merge and the commit: MERGE_HEAD is left set.
        $path = $this->worktreeDir.'/job-'.$id;
        $this->git($path, ['merge', '--no-commit', 'origin/master']);

        // A fresh worker resumes: it must abort the stale merge and re-merge deterministically, then the
        // engine resolves and the worker commits the merge — never a "you have not concluded your merge"
        // retry loop.
        $second = $this->worker(mode: 'resolve', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, 'The resume must recover the unfinished merge: '.($second->details['error'] ?? ''));
        self::assertSame('#7: resolve merge conflict with master', $this->git($path, ['log', '-1', '--format=%s']));
    }

    public function testBehindButMergeableFindingFixRunIsLeftUntouchedAndPublishes(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        // The base moves forward on a different file: the branch is behind but mergeable (no conflict),
        // so no merge-conflict fix run is requested — only a finding fix run.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();

        // A trusted finding requests a fix run; the engine fixes the finding without rebasing/merging.
        $sha = str_repeat('a', 40);
        $this->store->recordFindings($id, [
            Finding::fromGitHub(Finding::SOURCE_REVIEW, '42', 'reviewer', 'The loop condition is inverted.', 'src/loop.php', 3, $sha, $sha, $sha),
        ]);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = ['classification' => 'accepted_findings', 'head' => $request->head, 'finding_ids' => ['review:42']];
        $controller = $this->store->controllerLease($id, $first->workerId);
        self::assertNotNull($controller);
        self::assertTrue($this->store->requestFixRun(
            $id, $first->workerId, $controller['token'], $request->head,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
            $diagnostics, now: $now,
        ));

        // The engine (default 'write' mode) fixes the finding without updating the branch: the behind-
        // but-mergeable branch is left as-is, so the run publishes and GitHub merges it cleanly.
        $now += 400;
        $second = $this->worker(clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame($this->baseHead, $job['diagnostics']['base_head'] ?? null, 'A behind-but-mergeable branch is left as-is: the stored base head does not advance.');
    }

    public function testRecoveredConflictFixRunStartsFromTheHumanHeadAndPublishes(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        // Escalate to awaiting_action with a merge-conflict classification, leaving the worktree branch
        // on the coder's original head.
        $token = $this->store->controllerLease($id, $first->workerId)['token'] ?? null;
        self::assertNotNull($token);
        $diagnostics = $this->store->job($id)['diagnostics'] ?? [];
        $diagnostics['ci'] = ['classification' => 'merge_conflict_ceiling', 'head' => $first->head];
        self::assertTrue($this->store->transitionWaitingCi(
            $id, Store::AWAITING_ACTION, $first->workerId, $token, $diagnostics, 'Coder CI: merge_conflict_ceiling', $now,
        ));

        // The coder branch is pushed to the bare origin, then the base moves and the human merges it into
        // the branch in their own clone (a foreign author), resolving the conflict and pushing a new head.
        $this->git($this->repository, ['push', '-q', 'origin', 'coder/job-'.$id]);
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $human = $this->root.'/human';
        $this->git($this->root, ['clone', '-q', $this->root.'/origin.git', $human]);
        $this->git($human, ['checkout', '-q', 'coder/job-'.$id]);
        $this->git($human, ['-c', 'user.name=Human', '-c', 'user.email=human@example.test', 'merge', '-m', 'Resolve conflict', 'master']);
        $mergeHead = $this->git($human, ['rev-parse', 'HEAD']);
        $this->git($human, ['push', '-q', 'origin', 'coder/job-'.$id]);

        // Mirror the human's push in the fake forge and let the recovery fetch actually reach it.
        $this->transport->branches['example/repo:coder/job-'.$id] = $mergeHead;
        $this->transport->pullRequests['example/repo#70']['head']['sha'] = $mergeHead;
        $this->transport->fetchRemote = $this->root.'/origin.git';

        // The lifecycle controller recovers: it fetches the human head and returns the job to CI review.
        self::assertSame(Store::WAITING_CI_REVIEW, $this->lifecycleController($clock)->poll($request));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        self::assertSame($mergeHead, $job['current_head']);

        // CI is red on the human head, so the controller requests a fix run on it.
        $this->setChecks('example/repo', $mergeHead, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));
        self::assertTrue($this->store->job($id)['fix_run_requested'] ?? false);

        // The worker runs the fix run: it must reset the stale branch to the human head (the recovery
        // fetch made it available), commit on top, and hand back a publishable head.
        $second = $worker->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertIsString($second->head);
        self::assertNotSame($first->head, $second->head, 'The fix run must produce a new head.');
        $path = $this->worktreeDir.'/job-'.$id;
        self::assertSame(
            0,
            Process::run(['git', 'merge-base', '--is-ancestor', $mergeHead, $second->head], $path, 30, getenv())['exit'],
            'The fix run must start from the human head, not the stale branch.',
        );

        // The controller can actually publish the new head: the pushed head is an ancestor, so the
        // push gate passes instead of rejecting the foreign remote head.
        $publishedRequest = $second->publicationRequest();
        self::assertNotNull($publishedRequest);
        $published = $this->publicationController($clock)->publish($publishedRequest, 'Title', 'Body');
        self::assertSame(70, $published['pull_request']['number']);
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($id)['state'] ?? null);
    }

    public function testMergeConflictFixRunFailsOnGitFailureInsteadOfEscalating(): void
    {
        // No origin is seeded and the controller never pre-fetched `origin/master`: the worker's
        // deterministic `git merge origin/master --no-commit` fails with a plain git error, which must
        // fail the run as retryable — never escalate it as an unresolvable conflict.
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->transport->pullRequests['example/repo#70']['base']['sha'] = $base;
        $this->transport->pullRequests['example/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['example/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));

        // The worker's `git merge origin/master --no-commit` fails (the controller never pre-fetched
        // `origin/master`): the run must fail as a retryable git error, not escalate to awaiting_action
        // with a misleading "unresolvable" comment.
        $second = $this->worker(mode: 'resolve', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::FAILED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::FAILED, $job['state'], 'A git failure must fail the run, not escalate it.');
        self::assertNotSame('merge_conflict_unresolvable', $job['diagnostics']['ci']['classification'] ?? null);
    }

    public function testMergeConflictFixRunResumesAfterTheMergeWasCommitted(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->transport->pullRequests['example/repo#70']['base']['sha'] = $base;
        $this->transport->pullRequests['example/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['example/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));

        // Simulate the worker having committed the merge (or a human-pushed resolution) and then a
        // crash: the merge commit is in the worktree but the advanced base head was never persisted.
        $path = $this->worktreeDir.'/job-'.$id;
        $this->git($path, ['merge', '-m', '#7: resolve merge conflict with master', 'master']);

        // A fresh worker resumes the interrupted run. It must detect the already-committed merge and
        // advance the base head, never re-reconcile the foreign base commits as an unexpected author.
        $second = $this->worker(mode: 'resolve', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, 'The resume must not fail with an unexpected author: '.($second->details['error'] ?? ''));
    }

    public function testMergeConflictFixRunResumesAfterTheWorktreeWasCleanedUp(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->transport->pullRequests['example/repo#70']['base']['sha'] = $base;
        $this->transport->pullRequests['example/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['example/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));

        // Simulate the worker having committed the merge and then a crash whose cleanup removed the
        // worktree directory; the branch ref survives in the shared `.git` and the advanced base head
        // was never persisted.
        $path = $this->worktreeDir.'/job-'.$id;
        $this->git($path, ['merge', '-m', '#7: resolve merge conflict with master', 'master']);
        $this->remove($path);

        // A fresh worker resumes the interrupted run over the shared `.git`'s branch ref, not the (now
        // absent) worktree directory. It must detect the already-committed merge and advance the base
        // head, never re-reconcile the foreign base commits as an unexpected author.
        $second = $this->worker(mode: 'resolve', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, 'The resume must not fail with an unexpected author: '.($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame($base, $job['diagnostics']['base_head'] ?? null, 'The stored base head advances to the merged base head even after the worktree was cleaned up.');
    }

    public function testFindingFixRunMergingBaseAdvancesBaseHeadAndPasses(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        // The base branch moves forward on a different file and is pushed, so the finding fix run can
        // merge it (a clean two-parent merge) to reference the moved base.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // Record the finding and request the finding fix run directly (the review controller path).
        $sha = str_repeat('a', 40);
        $this->store->recordFindings($id, [
            Finding::fromGitHub(Finding::SOURCE_REVIEW, '42', 'reviewer', 'The loop condition is inverted.', 'src/loop.php', 3, $sha, $sha, $sha),
        ]);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = ['classification' => 'accepted_findings', 'head' => $request->head, 'finding_ids' => ['review:42']];
        $controller = $this->store->controllerLease($id, $first->workerId);
        self::assertNotNull($controller);
        self::assertTrue($this->store->requestFixRun(
            $id, $first->workerId, $controller['token'], $request->head,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
            $diagnostics, now: $now,
        ));

        // The fix-run engine merges the base with the default "Merge …" subject; the worker must advance
        // the diff-scope base past the merge so the foreign base commit never fails the author gate.
        $now += 400;
        $second = $this->worker(mode: 'merge_default', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertNotSame($first->head, $second->head, 'The fix run must produce a new merge head.');
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'The job returns to controller ownership after the fix run.');
        self::assertSame($base, $job['diagnostics']['base_head'] ?? null, 'The stored base head advances to the merged base head.');
    }

    public function testFindingFixRunResumesAfterTheWorktreeWasCleanedUp(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        // The base branch moves forward and is pushed, so the finding fix run can merge it.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // Record the finding and request the finding fix run directly (the review controller path).
        $sha = str_repeat('a', 40);
        $this->store->recordFindings($id, [
            Finding::fromGitHub(Finding::SOURCE_REVIEW, '42', 'reviewer', 'The loop condition is inverted.', 'src/loop.php', 3, $sha, $sha, $sha),
        ]);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = ['classification' => 'accepted_findings', 'head' => $request->head, 'finding_ids' => ['review:42']];
        $controller = $this->store->controllerLease($id, $first->workerId);
        self::assertNotNull($controller);
        self::assertTrue($this->store->requestFixRun(
            $id, $first->workerId, $controller['token'], $request->head,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
            $diagnostics, now: $now,
        ));

        // Simulate the engine merging the base (default "Merge …" subject) and then a crash whose
        // cleanup removed the worktree directory; the branch ref survives in the shared `.git`.
        $path = $this->worktreeDir.'/job-'.$id;
        $this->git($path, ['merge', '--no-edit', 'master']);
        $this->remove($path);

        // A fresh worker resumes over the shared `.git`'s branch ref, not the (now absent) worktree
        // directory. It must detect the already-committed merge and advance the base head, never
        // re-reconcile the foreign base commits as an unexpected author.
        $now += 400;
        $second = $this->worker(clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, 'The resume must not fail with an unexpected author: '.($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame($base, $job['diagnostics']['base_head'] ?? null, 'The stored base head advances to the merged base head even after cleanup.');
    }

    public function testFindingFixRunMergingAMovedBaseAfterTheControllerPreFetch(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        // The base branch moves upstream (S2) while the shared repo's `origin/master` stays stale (S1):
        // the move is fetched into the bare origin directly, without touching the remote-tracking ref.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $origin = $this->root.'/origin.git';
        $this->git($this->root, ['--git-dir='.$origin, 'fetch', $this->repository, 'master:refs/heads/master']);

        // The controller pre-fetches the base over HTTPS; the fake transport performs the real local fetch.
        $this->transport->fetchRemote = $origin;

        // A trusted review drives the fix run through the review controller, which pre-fetches the base.
        $this->transport->pullRequests['example/repo#70']['draft'] = false;
        $this->transport->reviews['example/repo#70'] = [
            ['id' => 42, 'user' => ['login' => 'reviewer'], 'body' => 'Fix this.', 'commit_id' => $request->head, 'state' => 'changes_requested'],
        ];
        self::assertSame(Store::RUNNING, $this->reviewController($clock)->poll($request));
        self::assertTrue($this->store->job($id)['fix_run_requested'] ?? false);

        // The engine merges the now-fresh base; the worker verifies against `origin/master` and advances
        // instead of escalating a legitimate merge as "dropped the fetched base".
        $now += 400;
        $second = $this->worker(mode: 'merge_default', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame($base, $job['diagnostics']['base_head'] ?? null, 'The stored base head advances to the merged moved base.');
    }

    public function testFindingFixRunUsesTheConfiguredBaseBranch(): void
    {
        // A fixture whose base branch is `main`: the worker must read Config::$baseBranch to resolve and
        // verify the merge against `origin/main`, never hard-code `master`.
        $this->seedOriginMain();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->git($this->repository, ['push', '-q', 'origin', 'main']);
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        $sha = str_repeat('a', 40);
        $this->store->recordFindings($id, [
            Finding::fromGitHub(Finding::SOURCE_REVIEW, '42', 'reviewer', 'The loop condition is inverted.', 'src/loop.php', 3, $sha, $sha, $sha),
        ]);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = ['classification' => 'accepted_findings', 'head' => $request->head, 'finding_ids' => ['review:42']];
        $controller = $this->store->controllerLease($id, $first->workerId);
        self::assertNotNull($controller);
        self::assertTrue($this->store->requestFixRun(
            $id, $first->workerId, $controller['token'], $request->head,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
            $diagnostics, now: $now,
        ));

        $now += 400;
        $second = $this->worker(mode: 'merge_default_main', baseBranch: 'main', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertNotSame($first->head, $second->head, 'The fix run must produce a new merge head.');
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame($base, $job['diagnostics']['base_head'] ?? null, 'The stored base head advances to the merged `main` head.');
    }

    public function testFindingFixRunFailsWhenTheConfiguredBaseBranchMismatches(): void
    {
        // The fixture base branch is `main` but the worker is configured with `master`: `origin/master`
        // is absent (origin only carries `main`), so the run fails instead of advancing.
        $this->seedOriginMain();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->git($this->repository, ['push', '-q', 'origin', 'main']);

        $sha = str_repeat('a', 40);
        $this->store->recordFindings($id, [
            Finding::fromGitHub(Finding::SOURCE_REVIEW, '42', 'reviewer', 'The loop condition is inverted.', 'src/loop.php', 3, $sha, $sha, $sha),
        ]);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = ['classification' => 'accepted_findings', 'head' => $request->head, 'finding_ids' => ['review:42']];
        $controller = $this->store->controllerLease($id, $first->workerId);
        self::assertNotNull($controller);
        self::assertTrue($this->store->requestFixRun(
            $id, $first->workerId, $controller['token'], $request->head,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
            $diagnostics, now: $now,
        ));

        $now += 400;
        $second = $this->worker(mode: 'merge_default_main', baseBranch: 'master', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::FAILED, $second->status, 'A mismatched base branch must fail the fix run, not advance a wrong base: '.($second->details['error'] ?? ''));
    }

    public function testFindingFixRunResumesAfterTheEngineCommittedTheMerge(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        $sha = str_repeat('a', 40);
        $this->store->recordFindings($id, [
            Finding::fromGitHub(Finding::SOURCE_REVIEW, '42', 'reviewer', 'The loop condition is inverted.', 'src/loop.php', 3, $sha, $sha, $sha),
        ]);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = ['classification' => 'accepted_findings', 'head' => $request->head, 'finding_ids' => ['review:42']];
        $controller = $this->store->controllerLease($id, $first->workerId);
        self::assertNotNull($controller);
        self::assertTrue($this->store->requestFixRun(
            $id, $first->workerId, $controller['token'], $request->head,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
            $diagnostics, now: $now,
        ));

        // Simulate the engine merging the base (default subject) and then a crash: the merge is in the
        // worktree but the advanced base head was never persisted.
        $path = $this->worktreeDir.'/job-'.$id;
        $this->git($path, ['merge', '--no-edit', 'master']);

        // A fresh worker resumes the interrupted run: it must detect the already-committed merge and
        // advance the base head, never re-reconcile the foreign base commits as an unexpected author.
        $now += 400;
        $second = $this->worker(clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, 'The resume must not fail with an unexpected author: '.($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame($base, $job['diagnostics']['base_head'] ?? null, 'The resume advances the base head past the merge.');
    }

    public function testFreshJobFastForwardAdvancesTheBaseHeadAndPasses(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(mode: 'fast_forward', clock: $clock);
        $id = $this->enqueueIssue();

        // The base moves upstream on the origin while the shared repo's HEAD is reset back, so a fresh
        // job's prepare() captures the old base head and the engine fast-forwards the branch onto the
        // newer `origin/master` before committing its own coder work.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', 'Foreign base move']);
        $foreignTip = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($this->repository, ['push', '-q', 'origin', 'master']);
        $this->git($this->repository, ['reset', '--hard', $this->baseHead]);

        $result = $worker->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, (string) ($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame($foreignTip, $job['diagnostics']['base_head'] ?? null, 'The stored base head advances past the foreign fast-forward prefix.');
    }

    public function testFastForwardResumeAdvancesTheBaseHeadWithoutReValidating(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };

        // The base moves upstream on the origin while the shared repo's HEAD is reset back, so a fresh
        // job's prepare() captures the old base head and the engine fast-forwards onto the newer base.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', 'Foreign base move']);
        $foreignTip = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($this->repository, ['push', '-q', 'origin', 'master']);
        $this->git($this->repository, ['reset', '--hard', $this->baseHead]);

        $id = $this->store->enqueue('example/repo', 'fixture', issueNumber: 7, diagnostics: [
            'prompt' => 'Implement the fixture', 'base_head' => $this->baseHead,
        ]);
        // Simulate an interrupted run whose engine fast-forwarded the branch but whose advanced base
        // head was never persisted: the stored base head is still the old one.
        $worktrees = new Worktree($this->repository, $this->worktreeDir, self::AUTHOR_NAME, self::AUTHOR_EMAIL);
        $prepared = $worktrees->prepare($id, 7, $this->baseHead);
        $this->git($prepared['path'], ['merge', '--ff-only', 'origin/master']);

        // A fresh worker resumes the interrupted run over the already-fast-forwarded branch: the resume
        // base-head computation must move the base past the foreign prefix, never re-reconcile it.
        $now += 400;
        $result = $this->worker(clock: $clock)->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $result->status, 'The resume must not fail with an unexpected author: '.($result->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame($foreignTip, $job['diagnostics']['base_head'] ?? null, 'The resume advances the base head past the foreign fast-forward prefix.');
    }

    public function testFindingFixRunEscalatesWhenTheEngineSmugglesASecondParent(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();

        $sha = str_repeat('a', 40);
        $this->store->recordFindings($id, [
            Finding::fromGitHub(Finding::SOURCE_REVIEW, '42', 'reviewer', 'The loop condition is inverted.', 'src/loop.php', 3, $sha, $sha, $sha),
        ]);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = ['classification' => 'accepted_findings', 'head' => $request->head, 'finding_ids' => ['review:42']];
        $controller = $this->store->controllerLease($id, $first->workerId);
        self::assertNotNull($controller);
        self::assertTrue($this->store->requestFixRun(
            $id, $first->workerId, $controller['token'], $request->head,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
            $diagnostics, now: $now,
        ));

        // The engine smuggles its own commit in as the merge's second parent: the topology guard must
        // escalate to awaiting_action, never burn the bounded retry on a deterministic violation.
        $now += 400;
        $second = $this->worker(mode: 'merge_smuggled', clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::ESCALATED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'The smuggled merge parks in awaiting_action for a human.');
        self::assertSame('merge_conflict_unresolvable', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertNull($job['worker_id'], 'The worker slot is released by the escalation.');
    }

    public function testSecondFixRunDoesNotReverifyTheFirstRunsMerge(): void
    {
        $this->seedOrigin();
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $worker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // First finding fix run: the engine merges the base (the only run that merges).
        $sha = str_repeat('a', 40);
        $this->store->recordFindings($id, [
            Finding::fromGitHub(Finding::SOURCE_REVIEW, '42', 'reviewer', 'First finding.', 'src/loop.php', 3, $sha, $sha, $sha),
        ]);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = ['classification' => 'accepted_findings', 'head' => $request->head, 'finding_ids' => ['review:42']];
        $controller = $this->store->controllerLease($id, $first->workerId);
        self::assertNotNull($controller);
        self::assertTrue($this->store->requestFixRun(
            $id, $first->workerId, $controller['token'], $request->head,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
            $diagnostics, now: $now,
        ));

        $now += 400;
        $mergeRun = $this->worker(mode: 'merge_default', clock: $clock)->runNext();
        self::assertNotNull($mergeRun);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $mergeRun->status, (string) ($mergeRun->details['error'] ?? ''));
        $mergeHead = $mergeRun->head;
        self::assertIsString($mergeHead, 'The first fix run must publish a merge head.');
        $mergeRequest = $mergeRun->publicationRequest();
        self::assertNotNull($mergeRequest);
        $this->publicationController($clock)->publish($mergeRequest, 'Title', 'Body');

        // A second finding fix run that does NOT merge: the worker must not re-fetch and re-verify the
        // already-incorporated first merge, whose second parent is now the stored base head.
        $sha2 = str_repeat('b', 40);
        $this->store->recordFindings($id, [
            Finding::fromGitHub(Finding::SOURCE_REVIEW, '43', 'reviewer', 'Second finding.', 'src/loop.php', 3, $sha2, $sha2, $sha2),
        ]);
        $job = $this->store->job($id);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = ['classification' => 'accepted_findings', 'head' => $mergeHead, 'finding_ids' => ['review:43']];
        $controller = $this->store->controllerLease($id, $mergeRun->workerId);
        self::assertNotNull($controller);
        self::assertTrue($this->store->requestFixRun(
            $id, $mergeRun->workerId, $controller['token'], $mergeHead,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:43']],
            $diagnostics, now: $now,
        ));

        $now += 400;
        $second = $this->worker(clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame($base, $job['diagnostics']['base_head'] ?? null, 'The second fix run keeps the first run\'s advanced base head.');
    }

    public function testFixRunAcceptsLegacyCoderJobSubjectCommit(): void
    {
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $id = $this->enqueueIssue();

        // Simulate a job published by the pre-PR code: its branch carries the worker's legacy
        // ``Coder job <id>`` subject instead of ``#7: ...``. Build the worktree and controller-owned
        // state by hand so the fix run has to reconcile an already-existing legacy commit.
        $worktree = new Worktree($this->repository, $this->worktreeDir, self::AUTHOR_NAME, self::AUTHOR_EMAIL);
        $prepared = $worktree->prepare($id, 7);
        file_put_contents($prepared['path'].'/coder.txt', "fixture\n");
        $commit = $worktree->commit($prepared['path'], 'Coder job '.$id);
        $head = $commit['head'];

        $workerId = $this->store->registerWorker(now: $now);
        $lease = $this->store->assign($workerId, 300, $now);
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext(
            $id, $workerId, $lease['lease_token'],
            currentHead: $head, sessionId: 'coder-session-1', worktree: $prepared['path'],
            diagnostics: [
                'prompt' => 'Implement the fixture',
                'base_head' => $prepared['base_head'],
                'local_commit' => $commit,
                'local_result' => ['kind' => 'publication_request', 'lease_generation' => $lease['lease_generation']],
            ],
            now: $now + 1, branch: Worktree::branch($id),
        ));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, $workerId, $lease['lease_token'], $now + 2));
        self::assertNotNull($this->store->controllerLease($id, $workerId));
        $request = new PublicationRequest(
            $id, 'run-1', Worktree::branch($id), $prepared['path'], $head, 'coder-session-1',
            $workerId, $lease['lease_token'], $lease['lease_generation'],
        );

        // Publish and trigger a CI fix run on the branch that already carries the legacy commit.
        $this->publicationController($clock)->publish($request, 'Title', 'Body');
        $this->setChecks('example/repo', $head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));
        self::assertTrue($this->store->job($id)['fix_run_requested'] ?? false);

        // The fix run must accept the legacy commit subject instead of failing at prepare/reconcile.
        $now += 400;
        $second = $this->worker(clock: $clock)->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertNotSame($head, $second->head, 'The fix run must produce a new head.');
    }

    public function testNewWorkerTakesOverFixRunAfterTheOwningWorkerLeaseExpires(): void
    {
        $now = time();
        $clock = static function () use (&$now): int { return $now; };
        $firstWorker = $this->worker(clock: $clock);
        $id = $this->enqueueIssue();
        $first = $firstWorker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController($clock)->publish($request, 'Title', 'Body');
        $this->setChecks('example/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        self::assertSame(Store::RUNNING, $this->ciController($clock)->poll($request));
        self::assertTrue($this->store->job($id)['fix_run_requested'] ?? false);

        // The owning worker crashes; a fresh process registers a new worker id and takes the expired
        // fix-run lease over instead of stranding the job.
        $now += 400;
        $second = $this->worker(clock: $clock)->runNext();

        self::assertNotNull($second, 'A fresh worker must take over the expired fix-run lease.');
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertNotSame($first->workerId, $second->workerId, 'The new worker registers a fresh identity.');
        self::assertNotSame($first->head, $second->head, 'The fix run must produce a new head.');
        self::assertNotNull($second->publicationRequest());
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'The job returns to controller ownership after the fix run.');
        self::assertFalse($job['fix_run_requested'], 'The fix-run request is consumed by the new publication request.');
    }

    public function testFixRunRerunsTargetedAndFullChecksOnTheNewHead(): void
    {
        putenv('CODER_TEST_CHECK_LOG='.$this->logDir.'/checks.log');
        $this->writeComposerScripts(named: true);
        $this->git($this->repository, ['add', 'composer.json']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Record fixture check order']);
        $worker = $this->worker();
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController()->publish($request, 'Title', 'Body');
        $this->setChecks('example/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        self::assertSame(Store::RUNNING, $this->ciController()->poll($request));

        $second = $worker->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        self::assertSame(
            ['cs:check', 'engine_done', 'cs:check', 'engine_done'],
            file($this->logDir.'/checks.log', FILE_IGNORE_NEW_LINES),
            'The targeted checks must run again on the new head, not be reused from the previous run.',
        );
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertCount(0, $job['diagnostics']['checks']['full'] ?? [], 'The fix run records a fresh final check report.');
    }

    public function testFixRunDoesNotResetRetryAndDisputeCounters(): void
    {
        $worker = $this->worker();
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status);
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->store->recordRetry($id, 'fixture', now: time());
        $this->store->recordDispute($id, 'fixture', now: time());
        $this->publicationController()->publish($request, 'Title', 'Body');
        $this->setChecks('example/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        self::assertSame(Store::RUNNING, $this->ciController()->poll($request));

        $second = $worker->runNext();

        self::assertNotNull($second);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $second->status, (string) ($second->details['error'] ?? ''));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(1, $job['retry_count'], 'A fix run must not reset the retry ceiling counter.');
        self::assertSame(1, $job['dispute_count'], 'A fix run must not reset the dispute ceiling counter.');
    }

    public function testResetForFixRunHappensOncePerRequest(): void
    {
        $worker = $this->worker();
        $reset = static function (Worker $worker, array $job, array $diagnostics): array {
            return (new \ReflectionMethod(Worker::class, 'resetForFixRun'))->invoke($worker, $job, $diagnostics);
        };

        $job = ['id' => 1, 'issue_number' => 7, 'fix_run_base_generation' => 5, 'fix_run_evidence' => ['kind' => 'ci']];

        // A resumed activation of the same request (its reset marker already recorded) keeps the
        // completion markers of the interrupted attempt, so the engine is not re-run.
        $resumed = [
            'fix_run_reset' => 5,
            'engine_complete' => true,
            'local_commit' => ['head' => 'fix-head'],
            'local_result' => ['kind' => 'publication_request'],
            'process_groups' => ['targeted' => ['pgid' => 1]],
            'checks' => ['targeted' => [['argv' => ['composer', 'test'], 'exit' => 0]]],
            'prompt' => 'kept',
        ];
        self::assertSame($resumed, $reset($worker, $job, $resumed));

        // A new request (a different recorded generation) clears the markers and rebuilds the prompt once.
        $new = [
            'fix_run_reset' => 4,
            'engine_complete' => true,
            'local_commit' => ['head' => 'old-head'],
            'local_result' => ['kind' => 'publication_request'],
            'process_groups' => ['targeted' => ['pgid' => 1]],
            'checks' => ['targeted' => [['argv' => ['composer', 'test'], 'exit' => 0]]],
            'ci' => ['classification' => 'regression', 'head' => 'head-sha', 'check' => ['name' => 'lint/phpstan', 'conclusion' => 'failure']],
        ];
        $resetNew = $reset($worker, $job, $new);
        self::assertArrayNotHasKey('engine_complete', $resetNew);
        self::assertArrayNotHasKey('local_commit', $resetNew);
        self::assertArrayNotHasKey('local_result', $resetNew);
        self::assertArrayNotHasKey('process_groups', $resetNew);
        self::assertArrayNotHasKey('checks', $resetNew);
        self::assertSame(5, $resetNew['fix_run_reset']);
        self::assertStringContainsString('regression', $resetNew['prompt']);
    }

    public function testResetForFixRunPreservesTheFirstRunAnswer(): void
    {
        $worker = $this->worker();
        $reset = static function (Worker $worker, array $job, array $diagnostics): array {
            return (new \ReflectionMethod(Worker::class, 'resetForFixRun'))->invoke($worker, $job, $diagnostics);
        };

        $job = ['id' => 1, 'issue_number' => 7, 'fix_run_base_generation' => 5, 'fix_run_evidence' => ['kind' => 'ci']];

        // A new request captures the current run's answer as the immutable first-run summary.
        $new = [
            'answer' => 'Full original summary.',
            'engine_complete' => true,
            'local_commit' => ['head' => 'old-head'],
            'local_result' => ['kind' => 'publication_request'],
            'checks' => ['targeted' => [['argv' => ['composer', 'test'], 'exit' => 0]]],
        ];
        $resetNew = $reset($worker, $job, $new);
        self::assertSame('Full original summary.', $resetNew['first_run_answer']);
        self::assertSame('Full original summary.', $resetNew['answer'], 'The current answer is left for the fix run to overwrite.');

        // A later fix run carries a stale reset generation, so the reset runs again, but it must not
        // overwrite the already-captured summary with the current, scanty answer.
        $second = [
            'fix_run_reset' => 4,
            'first_run_answer' => 'Full original summary.',
            'answer' => 'Scanty fix.',
            'engine_complete' => true,
        ];
        $resetSecond = $reset($worker, $job, $second);
        self::assertSame('Full original summary.', $resetSecond['first_run_answer']);
        self::assertSame('Scanty fix.', $resetSecond['answer']);

        // An empty first-run answer is preserved too, so a fix run cannot replace the boilerplate body
        // with its own scanty summary.
        $resetEmpty = $reset($worker, $job, ['answer' => '', 'engine_complete' => true]);
        self::assertSame('', $resetEmpty['first_run_answer']);
    }

    public function testJobWithoutIssueNumberFailsInsteadOfLoopingForever(): void
    {
        // ``Store::enqueue`` still accepts a null issue number, so such a job can exist. It must reach a
        // terminal FAILED state through ``store->fail()``, not throw outside the execute() try and loop.
        $id = $this->store->enqueue('example/repo', 'fixture', diagnostics: ['prompt' => 'Implement the fixture']);

        $result = $this->worker()->runNext();

        self::assertNotNull($result);
        self::assertSame(LocalResult::FAILED, $result->status, (string) ($result->details['error'] ?? ''));
        self::assertSame(Store::FAILED, $this->store->job($id)['state'] ?? null);
    }

    public function testFallbackCommitSubjectUsesTheDeterministicRunGoal(): void
    {
        $subject = static function (array $job, array $diagnostics): string {
            return (new \ReflectionMethod(Worker::class, 'fallbackSubject'))->invoke(null, $job, $diagnostics);
        };

        self::assertSame('#7: implement', $subject(['issue_number' => 7, 'fix_run_requested' => false], []));
        self::assertSame(
            '#7: fix lint/phpstan',
            $subject(['issue_number' => 7, 'fix_run_requested' => true, 'fix_run_evidence' => ['kind' => 'ci']], ['ci' => ['check' => ['name' => 'lint/phpstan']]]),
        );
        self::assertSame(
            '#7: fix unknown',
            $subject(['issue_number' => 7, 'fix_run_requested' => true, 'fix_run_evidence' => ['kind' => 'ci']], []),
        );
        self::assertSame(
            '#7: address findings review:42, review:43',
            $subject(['issue_number' => 7, 'fix_run_requested' => true, 'fix_run_evidence' => ['kind' => 'finding', 'finding_ids' => ['review:42', 'review:43']]], []),
        );
    }

    public function testResumedFixRunKeepsTheFirstAttemptHeadAndDoesNotReRunTheEngine(): void
    {
        // Original run publishes a PR and establishes controller ownership.
        $worker = $this->worker();
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController()->publish($request, 'Title', 'Body');
        $this->setChecks('example/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        self::assertSame(Store::RUNNING, $this->ciController()->poll($request));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertTrue($job['fix_run_requested']);
        $generation = $job['fix_run_base_generation'];

        // The first fix-run attempt runs the engine, commits its fix, then crashes before publishing. Its
        // committed head and completion markers are the state a fresh worker must honour on resume.
        $baseHead = $job['diagnostics']['base_head'];
        self::assertIsString($baseHead);
        $worktree = new Worktree($this->repository, $this->worktreeDir, self::AUTHOR_NAME, self::AUTHOR_EMAIL);
        $prepared = $worktree->prepare($id, 7, $baseHead);
        file_put_contents($prepared['path'].'/fix.txt', "fix\n");
        $commit = $worktree->commit($prepared['path'], '#7: fix ci');
        self::assertTrue($commit['committed']);
        $fixHead = $commit['head'];

        $lease = $this->store->assignFixRun($first->workerId, 300, time());
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext(
            $id,
            $first->workerId,
            $lease['lease_token'],
            currentHead: $fixHead,
            sessionId: 'coder-session-1',
            diagnostics: [
                'prompt' => 'Fix', 'base_head' => $baseHead, 'branch' => Worktree::branch($id),
                'engine_complete' => true, 'local_commit' => $commit, 'fix_run_reset' => $generation,
            ],
            now: time() + 1,
            branch: Worktree::branch($id),
        ));

        // A fresh worker resumes after the lease expires: the engine must not re-run, and the head must
        // stay the one committed by the first attempt.
        $resumed = $this->worker(clock: static fn (): int => time() + 400)->runNext();

        self::assertNotNull($resumed);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $resumed->status, (string) ($resumed->details['error'] ?? ''));
        self::assertSame($fixHead, $resumed->head, 'The resume must keep the first attempt head, not re-run the engine.');
        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $sessions, 'The engine ran once (the original run); the resumed fix run must not run it again.');
    }

    public function testResumedFixRunWithoutRecordedFullChecksStillRunsThem(): void
    {
        // Original run publishes a PR and establishes controller ownership.
        $worker = $this->worker();
        $id = $this->enqueueIssue();
        $first = $worker->runNext();
        self::assertNotNull($first);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $first->status, (string) ($first->details['error'] ?? ''));
        $request = $first->publicationRequest();
        self::assertNotNull($request);
        $this->publicationController()->publish($request, 'Title', 'Body');
        $this->setChecks('example/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        self::assertSame(Store::RUNNING, $this->ciController()->poll($request));
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertTrue($job['fix_run_requested']);
        $generation = $job['fix_run_base_generation'];

        // The first fix-run attempt commits a fix, then crashes before recording the full checks. Its
        // committed head and completion markers — but no `checks.full` — are the state a resume must honour.
        $baseHead = $job['diagnostics']['base_head'];
        self::assertIsString($baseHead);
        $worktree = new Worktree($this->repository, $this->worktreeDir, self::AUTHOR_NAME, self::AUTHOR_EMAIL);
        $prepared = $worktree->prepare($id, 7, $baseHead);
        file_put_contents($prepared['path'].'/fix.php', "<?php\n");
        $commit = $worktree->commit($prepared['path'], '#7: fix ci');
        self::assertTrue($commit['committed']);
        $fixHead = $commit['head'];

        $lease = $this->store->assignFixRun($first->workerId, 300, time());
        self::assertNotNull($lease);
        self::assertTrue($this->store->updateContext(
            $id,
            $first->workerId,
            $lease['lease_token'],
            currentHead: $fixHead,
            sessionId: 'coder-session-1',
            diagnostics: [
                'prompt' => 'Fix', 'base_head' => $baseHead, 'branch' => Worktree::branch($id),
                'engine_complete' => true, 'local_commit' => $commit, 'fix_run_reset' => $generation,
            ],
            now: time() + 1,
            branch: Worktree::branch($id),
        ));

        // A fresh worker resumes after the lease expires: the engine must not re-run, but the missing full
        // checks must still run and be recorded on the already-committed head.
        $resumed = $this->worker(clock: static fn (): int => time() + 400)->runNext();

        self::assertNotNull($resumed);
        self::assertSame(LocalResult::PUBLICATION_REQUESTED, $resumed->status, (string) ($resumed->details['error'] ?? ''));
        self::assertSame($fixHead, $resumed->head, 'The resume must keep the first attempt head, not re-run the engine.');
        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertNotEmpty($job['diagnostics']['checks']['full'] ?? [], 'The resumed run must still run and record the full checks.');
        $sessions = file($this->logDir.'/sessions.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $sessions, 'The engine ran once (the original run); the resumed fix run must not run it again.');
    }

    private function startWorker(string $mode = 'write'): int
    {
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            $this->store->disconnect();
            try {
                $this->worker(new Store($this->stateDir), $mode)->runNext();
                $code = 0;
            } catch (\Throwable) {
                $code = 1;
            }
            pcntl_exec(PHP_BINARY, ['-r', 'exit('.$code.');']);
            exit(1);
        }

        return $pid;
    }

    private function killWorker(int $pid): void
    {
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
    }

    private function expireAndRecover(): void
    {
        $this->store->reconcileExpiredLeases(time() + 301);
        $worker = $this->worker(new Store($this->stateDir));
        (new \ReflectionMethod($worker, 'recoverExpired'))->invoke($worker);
    }

    /** @return array<string, string> */
    private function targetedReportFingerprints(int $jobId): array
    {
        $fingerprints = [];
        foreach (glob($this->stateDir.'/coder-runs/job-'.$jobId.'-lease-*/targeted-results.json') ?: [] as $path) {
            $fingerprints[$path] = (string) md5_file($path);
        }

        return $fingerprints;
    }

    private function fileFingerprint(string $path): ?string
    {
        return is_file($path) ? (string) md5_file($path) : null;
    }

    private function installSlowCheck(): void
    {
        file_put_contents($this->repository.'/slow-check.php', <<<'PHP'
            <?php
            $child = pcntl_fork();
            if ($child === -1) {
                exit(1);
            }
            if ($child === 0) {
                usleep(1000000);
                file_put_contents($argv[2], "descendant\n", FILE_APPEND);
                exit(0);
            }
            file_put_contents($argv[1], json_encode([
                'composer' => posix_getppid(),
                'check' => getmypid(),
                'descendant' => $child,
                'pgid' => posix_getpgid(getmypid()),
            ], JSON_THROW_ON_ERROR));
            usleep(1000000);
            file_put_contents($argv[2], "check\n", FILE_APPEND);
            pcntl_waitpid($child, $status);
            PHP);
    }

    private function enqueue(): int
    {
        return $this->store->enqueue('example/repo', 'fixture', issueNumber: 1, diagnostics: ['prompt' => 'Implement the fixture']);
    }

    /**
     * A fake `codex` that records its argv, a few environment keys and its cwd, then emits a scripted
     * JSONL turn. `--version` reports `codex-cli 0.180.0` (so the read-only diagnosis version gate can
     * exercise a non-empty probe); a `$limitError` makes the `exec` emit a `turn.failed` limit instead
     * of a clean final answer.
     */
    private function fakeCodexBin(string $limitError = ''): string
    {
        $bin = $this->root.'/codex';
        $script = '#!'.PHP_BINARY."\n<?php\n"
            .'if (($argv[1] ?? null) === "--version") { fwrite(STDOUT, "codex-cli 0.180.0\n"); exit(0); }'."\n"
            .'file_put_contents('.var_export($this->logDir.'/codex-argv.json', true).', json_encode(array_slice($argv, 1)));'."\n"
            .'file_put_contents('.var_export($this->logDir.'/codex-cwd.txt', true).', (string) getcwd());'."\n"
            .'$env = []; foreach (["CODEX_HOME", "WORKSPACE_ASSISTANT_ENV_FILE", "GH_TOKEN", "GITHUB_TOKEN", "SSH_AUTH_SOCK", "SSH_AGENT_PID"] as $k) { $env[$k] = getenv($k); }'."\n"
            .'file_put_contents('.var_export($this->logDir.'/codex-env.json', true).', json_encode($env));'."\n"
            .'file_put_contents(getcwd()."/coder.txt", "codex fixture\n");'."\n"
            .'echo json_encode(["type" => "thread.started", "thread_id" => "codex-worker-session"])."\n";'."\n";
        if ($limitError !== '') {
            $script .= 'echo json_encode(["type" => "turn.failed", "error" => ["message" => '.var_export($limitError, true).']])."\n";'."\n"
                .'exit(1);'."\n";
        } else {
            $script .= 'echo json_encode(["type" => "item.completed", "item" => ["type" => "agent_message", "phase" => "final_answer", "text" => "Fake codex finished."]])."\n";'."\n"
                .'echo json_encode(["type" => "turn.completed", "usage" => ["input_tokens" => 10, "output_tokens" => 5]])."\n";'."\n"
                .'exit(0);'."\n";
        }
        file_put_contents($bin, $script);
        chmod($bin, 0o755);

        return $bin;
    }

    /**
     * A fake `codex` that appends every invocation argv to `codex-invocations.log`, answers `--version`
     * with `codex-cli 0.180.0`, and makes every `exec` fail with a `turn.failed` code error (so the
     * worker diagnoses it).
     */
    private function fakeCodexDiagnosisBin(): string
    {
        $bin = $this->root.'/codex';
        $log = $this->logDir;
        $script = '#!'.PHP_BINARY."\n<?php\n"
            .'file_put_contents('.var_export($log.'/codex-invocations.log', true).', json_encode(array_slice($argv, 1))."\\n", FILE_APPEND);'."\n"
            .'if (($argv[1] ?? null) === "--version") { fwrite(STDOUT, "codex-cli 0.180.0\\n"); exit(0); }'."\n"
            .'echo json_encode(["type" => "thread.started", "thread_id" => "codex-worker-session"])."\\n";'."\n"
            .'echo json_encode(["type" => "turn.failed", "error" => ["message" => "Engine failed."]])."\\n";'."\n"
            .'exit(1);'."\n";
        file_put_contents($bin, $script);
        chmod($bin, 0o755);

        return $bin;
    }

    private function enqueueStandalonePinned(string $baseHead): int
    {
        return $this->store->enqueue('example/repo', 'coder/issue-1', 1, diagnostics: [
            'prompt' => 'Implement the fixture', 'base_head' => $baseHead, 'publication_base' => 'master',
        ]);
    }

    /** @return \Closure(string):AgentRunner */
    private function retryableDiagnosis(string $reason = 'a missing import'): \Closure
    {
        return fn (string $worktree): AgentRunner => new RecordingDiagnosisRunner(
            $this->logDir,
            new RunAnswer(false, "Reason: {$reason}\nVerdict: retryable\nFix: add the import\n", null),
        );
    }

    private function enqueueIssue(): int
    {
        $this->transport->issues['example/repo#7'] = [
            'number' => 7, 'state' => 'open', 'labels' => [['name' => PublicationController::DO_IT]],
        ];

        return $this->store->enqueue('example/repo', 'fixture', issueNumber: 7, diagnostics: ['prompt' => 'Implement the fixture']);
    }

    private function publicationController(?\Closure $clock = null): PublicationController
    {
        return new PublicationController(
            $this->store, $this->clients, new DiffGuard(),
            new PublicationConfig('master'), $clock ?? time(...),
        );
    }

    private function ciController(?\Closure $clock = null): CiController
    {
        return new CiController(
            $this->store, $this->clients, $this->publicationController($clock), new CheckClassifier(), new CiConfig(),
            $clock ?? time(...),
        );
    }

    private function reviewController(?\Closure $clock = null): ReviewController
    {
        return new ReviewController(
            $this->store, $this->clients, $this->publicationController($clock), new ReviewTrust('human', $this->clients), new ReviewConfig(),
            $clock ?? time(...),
        );
    }

    private function lifecycleController(?\Closure $clock = null): LifecycleController
    {
        return new LifecycleController(
            $this->store, $this->clients, $this->publicationController($clock),
            new CleanupScheduler($this->store, $this->repository, $this->worktreeDir),
            $clock ?? time(...),
        );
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
        // A name distinct from the evidence kind ('ci') proves the fallback subject is derived from the
        // check name, not from ``fix_run_evidence.kind``.
        return [
            'id' => $id, 'name' => 'lint/phpstan', 'app' => ['slug' => 'github-actions'],
            'conclusion' => $conclusion, 'status' => 'completed', 'check_suite' => ['id' => 500],
            'completed_at' => '1970-01-01T00:00:00Z',
        ];
    }

    /** @return array<string, mixed> */
    private static function workflowRun(int $id, int $suite, string $conclusion = 'success'): array
    {
        return ['id' => $id, 'name' => 'CI', 'status' => 'completed', 'conclusion' => $conclusion, 'check_suite_id' => $suite, 'run_attempt' => 1];
    }

    /** @return array{request:PublicationRequest, token:string, workerId:int} */
    private function controllerOwnedJob(string $changePath = 'coder.txt', string $changeContent = "fixture\n"): array
    {
        $workerId = $this->store->registerWorker(now: 100);
        $id = $this->store->enqueue('example/repo', 'coder/owned-'.$workerId, issueNumber: 7, diagnostics: ['prompt' => 'Implement the fixture']);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        $branch = 'coder/owned-'.$id;
        $worktree = $this->worktreeDir.'/owned-'.$id;
        $heads = $this->controllerOwnedWorktree($worktree, $branch, $changePath, $changeContent);
        self::assertTrue($this->store->updateContext($id, $workerId, $lease['lease_token'], currentHead: $heads['head'], sessionId: 'session-1', diagnostics: [
            'prompt' => 'Implement the fixture', 'base_head' => $heads['base'],
            'local_result' => ['kind' => 'publication_request', 'lease_generation' => $lease['lease_generation']],
        ], now: 101, branch: $branch, worktree: $worktree));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, $workerId, $lease['lease_token'], 102));
        $token = $this->store->controllerLease($id, $workerId)['token'] ?? null;
        self::assertNotNull($token);

        return [
            'request' => new PublicationRequest($id, 'run-1', $branch, $worktree, $heads['head'], 'session-1', $workerId, $lease['lease_token'], $lease['lease_generation']),
            'token' => $token,
            'workerId' => $workerId,
        ];
    }

    /** @return array{head:string, base:string} */
    private function controllerOwnedWorktree(string $worktree, string $branch, string $changePath, string $changeContent): array
    {
        mkdir($worktree, 0700, true);
        $this->git($worktree, ['init', '-q', '-b', 'master']);
        $this->git($worktree, ['config', 'user.name', self::AUTHOR_NAME]);
        $this->git($worktree, ['config', 'user.email', self::AUTHOR_EMAIL]);
        file_put_contents($worktree.'/README.md', "base\n");
        $this->git($worktree, ['add', '-A']);
        $this->git($worktree, ['commit', '-q', '-m', 'Base']);
        $base = $this->git($worktree, ['rev-parse', 'HEAD']);
        $file = $worktree.'/'.$changePath;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, $changeContent);
        $this->git($worktree, ['add', '-A']);
        $this->git($worktree, ['commit', '-q', '-m', 'Coder change']);
        $head = $this->git($worktree, ['rev-parse', 'HEAD']);
        $this->git($worktree, ['checkout', '-q', '-b', $branch]);

        return ['head' => $head, 'base' => $base];
    }

    private function assertRejectionsAfterExpiry(int $now): void
    {
        // Cancellation still rejects after expiry, at the lease/cancellation gate itself.
        $cancelled = $this->controllerOwnedJob();
        self::assertTrue($this->store->renewControllerLease($cancelled['request']->jobId, $cancelled['workerId'], $cancelled['token'], 300, $now));
        self::assertTrue($this->store->requestCancellation($cancelled['request']->jobId, $cancelled['workerId'], $cancelled['token'], 'author', $now));
        $this->assertPublishRejected($cancelled['request'], $now, 'lease, cancellation state or expected head is stale');

        // A stale head still rejects after expiry, at the lease/head gate itself.
        $stale = $this->controllerOwnedJob();
        self::assertTrue($this->store->renewControllerLease($stale['request']->jobId, $stale['workerId'], $stale['token'], 300, $now));
        $staleRequest = new PublicationRequest(
            $stale['request']->jobId, $stale['request']->runId, $stale['request']->branch, $stale['request']->worktree,
            str_repeat('a', 40), $stale['request']->sessionId, $stale['workerId'], $stale['request']->leaseToken, $stale['request']->leaseGeneration,
        );
        $this->assertPublishRejected($staleRequest, $now, 'lease, cancellation state or expected head is stale');

        // A failed diff still rejects after expiry, at the real DiffGuard gate (not the hex pre-check).
        $failed = $this->controllerOwnedJob('.github/workflows/ci.yml');
        self::assertTrue($this->store->renewControllerLease($failed['request']->jobId, $failed['workerId'], $failed['token'], 300, $now));
        $this->assertPublishRejected($failed['request'], $now, 'protected path');

        // The same request, not cancelled/stale/failed, is accepted at the same advanced clock after renewal.
        $accepted = $this->controllerOwnedJob();
        self::assertTrue($this->store->renewControllerLease($accepted['request']->jobId, $accepted['workerId'], $accepted['token'], 300, $now));
        $published = $this->publicationController(static fn (): int => $now)->publish($accepted['request'], 'Title', 'Body');
        self::assertGreaterThan(0, (int) ($published['pull_request']['number'] ?? 0));
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($accepted['request']->jobId)['state'] ?? null);
    }

    private function assertPublishRejected(PublicationRequest $request, int $now, string $expectedMessage): void
    {
        $before = count($this->transport->writes());
        try {
            $this->publicationController(static fn (): int => $now)->publish($request, 'Title', 'Body');
            self::fail('A gated publication must be rejected after worker lease expiry.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($expectedMessage, $e->getMessage());
        }
        self::assertCount($before, $this->transport->writes(), 'No GitHub write may happen before rejection.');
    }

    private function worker(?Store $store = null, string $mode = 'write', int $leaseSeconds = 300, ?string $worktreeDir = null, ?\Closure $clock = null, ?\Closure $diagnosis = null, string $baseBranch = 'master', string $engine = 'claude', int $pinnedBaseTimeoutSeconds = 300): Worker
    {
        $diagnosis ??= fn (string $worktree): AgentRunner => new RecordingDiagnosisRunner(
            $this->logDir,
            new RunAnswer(false, "Reason: not fixable by retrying\nVerdict: not_retryable\nFix: none\n", null),
        );

        return new Worker(
            $this->config($leaseSeconds, $worktreeDir, baseBranch: $baseBranch, engine: $engine, pinnedBaseTimeoutSeconds: $pinnedBaseTimeoutSeconds),
            $store ?? $this->store,
            fn (string $worktree): FakeCoderRunner => new FakeCoderRunner($worktree, $this->stateDir, $this->logDir, $mode),
            clock: $clock,
            diagnosisRunnerFactory: $diagnosis,
        );
    }

    private function config(
        int $leaseSeconds = 300,
        ?string $worktreeDir = null,
        string $engine = 'claude',
        string $envFile = '',
        string $opencodeBin = 'opencode',
        string $opencodeModel = '',
        string $kimiBin = 'kimi',
        string $kimiHome = '',
        string $kimiModel = '',
        string $codexBin = 'codex',
        string $codexHome = '',
        string $codexModel = '',
        string $baseBranch = 'master',
        int $pinnedBaseTimeoutSeconds = 300,
    ): Config {
        return new Config(
            repository: $this->repository,
            stateDir: $this->stateDir,
            worktreeDir: $worktreeDir ?? $this->worktreeDir,
            authorName: self::AUTHOR_NAME,
            authorEmail: self::AUTHOR_EMAIL,
            runTimeout: 30,
            leaseSeconds: $leaseSeconds,
            checkTimeout: 30,
            engine: $engine,
            envFile: $envFile,
            opencodeBin: $opencodeBin,
            opencodeModel: $opencodeModel,
            kimiBin: $kimiBin,
            kimiHome: $kimiHome,
            kimiModel: $kimiModel,
            codexBin: $codexBin,
            codexHome: $codexHome,
            codexModel: $codexModel,
            baseBranch: $baseBranch,
            checkoutsDir: $this->checkoutsDir,
            forgeRepo: 'example/repo',
            pinnedBaseTimeoutSeconds: $pinnedBaseTimeoutSeconds,
        );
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

    /** Seed a local bare `origin` for the managed repository, so `origin/master` is present in the shared `.git` for verification. */
    private function seedOrigin(): void
    {
        $origin = $this->root.'/origin.git';
        $this->git($this->root, ['init', '--bare', '-q', $origin]);
        $this->git($this->repository, ['remote', 'add', 'origin', $origin]);
        $this->git($this->repository, ['push', '-q', '-u', 'origin', 'master']);
    }

    /** Seed `origin` for a fixture whose base branch is `main` (not `master`), pushing only `main`. */
    private function seedOriginMain(): void
    {
        $this->git($this->repository, ['branch', '-m', 'main']);
        $origin = $this->root.'/origin.git';
        $this->git($this->root, ['init', '--bare', '-q', $origin]);
        $this->git($this->repository, ['remote', 'add', 'origin', $origin]);
        $this->git($this->repository, ['push', '-q', '-u', 'origin', 'main']);
    }

    private function pushOriginMaster(): void
    {
        $this->git($this->repository, ['push', '-q', 'origin', 'master']);
    }

    /** Push a post-dependency commit onto the seeded origin and return its full SHA, leaving the managed checkout on the stale base. */
    private function pushRemoteBase(): string
    {
        $pusher = $this->root.'/pusher';
        $this->git($this->root, ['clone', '-q', $this->root.'/origin.git', $pusher]);
        $this->git($pusher, ['config', 'user.name', 'Pusher']);
        $this->git($pusher, ['config', 'user.email', 'pusher@example.test']);
        file_put_contents($pusher.'/base.txt', "base\n");
        $this->git($pusher, ['add', '-A']);
        $this->git($pusher, ['commit', '-q', '-m', 'Post-dependency base']);
        $this->git($pusher, ['push', '-q', 'origin', 'master']);

        return $this->git($pusher, ['rev-parse', 'HEAD']);
    }

    /** @param list<string> $arguments */
    private function composer(string $cwd, array $arguments): void
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        $result = Process::run(['composer', ...$arguments], $cwd, 60, $environment);
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
    }

    private function installFakeForgeCli(): void
    {
        $directory = $this->root.'/bin';
        mkdir($directory, 0700, true);
        $script = <<<'PHP'
            #!/usr/bin/env php
            <?php
            $cli = basename($argv[0]);
            $directory = getenv($cli === 'gh' ? 'GH_CONFIG_DIR' : 'GLAB_CONFIG_DIR');
            $file = $cli === 'gh' ? 'hosts.yml' : 'config.yml';
            if (!is_string($directory) || !is_file($directory.'/'.$file)) {
                exit(1);
            }
            $contents = file_get_contents($directory.'/'.$file);
            $pattern = $cli === 'gh' ? '/oauth_token:\s*(\S+)/' : '/token:\s*(\S+)/';
            if (!is_string($contents) || preg_match($pattern, $contents, $match) !== 1) {
                exit(1);
            }
            echo $match[1], "\n";
            PHP;
        foreach (['gh', 'glab'] as $cli) {
            file_put_contents($directory.'/'.$cli, $script."\n");
            chmod($directory.'/'.$cli, 0700);
        }
        putenv('PATH='.$directory.':'.getenv('PATH'));
    }

    private function writeComposerScripts(string $script = '@php -r "exit(0);"', bool $named = false): void
    {
        $scripts = [];
        foreach (['cs:check', 'stan', 'test'] as $name) {
            $scripts[$name] = $named ? '@php check.php '.$name : $script;
        }
        file_put_contents($this->repository.'/composer.json', json_encode([
            'scripts' => $scripts,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    }

    /** @param array<string, string> $scripts */
    private function writeComposerScriptsMap(array $scripts): void
    {
        file_put_contents($this->repository.'/composer.json', json_encode([
            'scripts' => $scripts,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    }

    /** @param \Closure():void $run */
    private function captureLog(\Closure $run): string
    {
        if (!in_array('stderr_capture', stream_get_filters(), true)) {
            stream_filter_register('stderr_capture', StderrCaptureFilter::class);
        }
        StderrCaptureFilter::$buffer = '';
        $filter = stream_filter_append(STDERR, 'stderr_capture', STREAM_FILTER_WRITE);
        self::assertNotFalse($filter);
        try {
            $run();
        } finally {
            stream_filter_remove($filter);
        }

        return StderrCaptureFilter::$buffer;
    }

    /** @return resource */
    private function holdLock(int $jobId)
    {
        if (!is_dir($this->stateDir.'/coder-locks')) {
            mkdir($this->stateDir.'/coder-locks', 0700, true);
        }
        $lock = fopen($this->stateDir.'/coder-locks/job-'.$jobId.'.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));

        return $lock;
    }

    /** @return array<string, mixed> */
    private function waitForRunningEngine(int $jobId): array
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $job = $this->store->job($jobId);
            if ($job !== null && is_int($job['diagnostics']['engine_pid'] ?? null)
                && is_string($job['diagnostics']['supervisor_start_time'] ?? null)) {
                return $job;
            }
            usleep(50_000);
        }
        self::fail('The active fake engine did not publish its process identity.');
    }

    /** @return array{composer:int,check:int,descendant:int,pgid:int} */
    private function waitForCheckProcesses(string $path): array
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $json = @file_get_contents($path);
            $data = is_string($json) ? json_decode($json, true) : null;
            if (is_array($data)) {
                $valid = true;
                foreach (['composer', 'check', 'descendant', 'pgid'] as $name) {
                    $valid = $valid && is_int($data[$name] ?? null) && $data[$name] > 0;
                }
                if ($valid) {
                    return [
                        'composer' => $data['composer'],
                        'check' => $data['check'],
                        'descendant' => $data['descendant'],
                        'pgid' => $data['pgid'],
                    ];
                }
            }
            usleep(50_000);
        }
        self::fail('The active check did not publish its process identities.');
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

    private function waitForProcess(int $pid): void
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            if (pcntl_waitpid($pid, $status, WNOHANG) === $pid) {
                self::assertSame(0, pcntl_wexitstatus($status));

                return;
            }
            usleep(50_000);
        }
        posix_kill($pid, SIGKILL);
        self::fail('The actively running worker did not stop after cancellation.');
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
