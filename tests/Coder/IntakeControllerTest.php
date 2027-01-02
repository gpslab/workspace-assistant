<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubClient;
use GpsLab\WorkspaceAssistant\Coder\IntakeApi;
use GpsLab\WorkspaceAssistant\Coder\IntakeConfig;
use GpsLab\WorkspaceAssistant\Coder\IntakeController;
use GpsLab\WorkspaceAssistant\Coder\IssuePrompt;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\GitManager;
use GpsLab\WorkspaceAssistant\Tests\StderrCaptureFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

final class FakeIntakeApi implements IntakeApi
{
    public bool $failNextLookup = false;
    public string $sha = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    /** @var list<array{string,string,int}> */
    public array $lookups = [];

    public function publicationHead(string $repository, string $branch, int $timeoutSeconds): string
    {
        $this->lookups[] = [$repository, $branch, $timeoutSeconds];

        if ($this->failNextLookup) {
            $this->failNextLookup = false;

            throw new \RuntimeException('private API details');
        }

        return $this->sha;
    }

    /** @var array<string, list<array<string, mixed>>> */
    public array $issues = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $events = [];
    /** @var array<string, array{title:string, body:string}> */
    public array $contents = [];
    /** @var array<string, string> */
    public array $contentEdits = [];
    /** @var array<string, true> */
    public array $fail = [];
    /** @var list<array{kind:string, repository:string, page:int, timeout:int}> */
    public array $calls = [];
    /** @var \Closure(string):void|null */
    public ?\Closure $onCall = null;

    public function openIssues(string $repository, int $page, int $perPage, int $timeoutSeconds): array
    {
        $this->calls[] = ['kind' => 'issues', 'repository' => $repository, 'page' => $page, 'timeout' => $timeoutSeconds];
        if ($this->onCall !== null) {
            ($this->onCall)($repository);
        }
        if (isset($this->fail[$repository])) {
            throw new \RuntimeException($repository === 'slow/repo' ? 'request timeout' : 'read failed');
        }

        return array_slice($this->issues[$repository] ?? [], ($page - 1) * $perPage, $perPage);
    }

    public function issueEvents(string $repository, int $issueNumber, int $timeoutSeconds): array
    {
        $this->calls[] = ['kind' => 'events', 'repository' => $repository, 'page' => $issueNumber, 'timeout' => $timeoutSeconds];
        if ($this->onCall !== null) {
            ($this->onCall)($repository);
        }

        return $this->events[$repository.'#'.$issueNumber] ?? [];
    }

    public function issueContent(string $repository, int $issueNumber, int $timeoutSeconds): array
    {
        $this->calls[] = ['kind' => 'content', 'repository' => $repository, 'page' => $issueNumber, 'timeout' => $timeoutSeconds];
        if ($this->onCall !== null) {
            ($this->onCall)($repository);
        }
        $key = $repository.'#'.$issueNumber;
        $content = $this->contents[$key] ?? null;
        if ($content === null) {
            $issue = null;
            foreach ($this->issues[$repository] ?? [] as $candidate) {
                if (($candidate['number'] ?? null) === $issueNumber) {
                    $issue = $candidate;
                    break;
                }
            }
            $content = [
                'title' => is_string($issue['title'] ?? null) ? $issue['title'] : "Issue #{$issueNumber}",
                'body' => is_string($issue['body'] ?? null) ? $issue['body'] : '',
            ];
        }
        $content['lastEditedAt'] = $this->contentEdits[$key] ?? null;

        return $content;
    }
}

/** Records issue reactions; every other operation is unexpected in standalone intake. */
final class FakeReactor implements GithubClient
{
    /** @var list<array{repository:string, number:int}> */
    public array $reactions = [];
    /** @var array<string, true> repository#issue => fail the reaction */
    public array $fail = [];

    public function reactToIssue(string $repository, int $number): array
    {
        if (isset($this->fail[$repository.'#'.$number])) {
            throw new \RuntimeException('reaction failed');
        }
        $this->reactions[] = ['repository' => $repository, 'number' => $number];

        return ['id' => count($this->reactions), 'content' => 'eyes'];
    }

    public function reactToReviewComment(string $repository, int $commentId): array
    {
        throw new \LogicException('Intake never reacts to review comments.');
    }

    public function reactToIssueComment(string $repository, int $commentId): array
    {
        throw new \LogicException('Intake never reacts to issue comments.');
    }

    public function selfLogin(): string
    {
        throw new \LogicException('Intake never reads the reactor login.');
    }

    public function selfScopes(): ?array
    {
        throw new \LogicException('Intake never reads the reactor scopes.');
    }

    public function probeRepository(string $repository): void
    {
        throw new \LogicException('Intake never probes the reactor repository.');
    }

    public function issue(string $repository, int $number): array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function issueEvents(string $repository, int $issueNumber): array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function branchHead(string $repository, string $branch): ?string
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function findPullRequest(string $repository, string $branch): ?array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function pullRequest(string $repository, int $number): ?array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function comments(string $repository, int $issueNumber): array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function reviews(string $repository, int $pullRequestNumber): array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function reviewComments(string $repository, int $pullRequestNumber): array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function push(string $repository, string $branch, string $worktree, string $expectedHead): void
    {
        throw new \LogicException('Intake never pushes through the reactor.');
    }

    public function fetch(string $repository, string $baseRef, string $worktree): void
    {
        throw new \LogicException('Intake never fetches through the reactor.');
    }

    public function deleteBranch(string $repository, string $branch, string $expectedHead): void
    {
        throw new \LogicException('Intake never deletes branches through the reactor.');
    }

    public function createDraftPullRequest(string $repository, string $branch, string $base, string $title, string $body): array
    {
        throw new \LogicException('Intake never creates pull requests through the reactor.');
    }

    public function updateDraftPullRequest(string $repository, int $number, string $title, string $body): array
    {
        throw new \LogicException('Intake never updates pull requests through the reactor.');
    }

    public function markReady(string $repository, int $number): void
    {
        throw new \LogicException('Intake never marks ready through the reactor.');
    }

    public function checkRuns(string $repository, string $headSha): array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function workflowRuns(string $repository, string $headSha): array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function workflowRun(string $repository, int $runId): array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function checkAnnotations(string $repository, int $checkRunId): array
    {
        throw new \LogicException('Intake never reads through the reactor.');
    }

    public function rerunFailedJobs(string $repository, int $runId): void
    {
        throw new \LogicException('Intake never reruns jobs through the reactor.');
    }

    public function addLabel(string $repository, int $issueNumber, string $label): void
    {
        throw new \LogicException('Intake never labels through the reactor.');
    }

    public function removeLabel(string $repository, int $issueNumber, string $label): void
    {
        throw new \LogicException('Intake never labels through the reactor.');
    }

    public function comment(string $repository, int $issueNumber, string $body): array
    {
        throw new \LogicException('Intake never comments through the reactor.');
    }
}

#[CoversClass(IntakeController::class)]
#[CoversClass(IntakeConfig::class)]
#[CoversClass(Routing::class)]
#[CoversClass(Store::class)]
final class IntakeControllerTest extends TestCase
{
    private string $dir;
    private Store $store;
    private FakeIntakeApi $api;
    private float $now = 100.0;
    /** @var list<string> temp git directories to remove in tearDown */
    private array $tmpDirs = [];
    /** @var array<string, string|null> git-config env values saved by neutralizeGitConfigEnvironment() */
    private array $savedGitConfigEnvironment = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/coder-intake-'.uniqid('', true);
        $this->store = new Store($this->dir);
        $this->api = new FakeIntakeApi();
    }

    protected function tearDown(): void
    {
        $this->restoreGitConfigEnvironment();
        $this->store->disconnect();
        exec('rm -rf '.escapeshellarg($this->dir));
        foreach ($this->tmpDirs as $tmpDir) {
            exec('rm -rf '.escapeshellarg($tmpDir));
        }
    }

    /** @param array<string, string> $routing @param \Closure():bool|null $refreshAllowed */
    private function controller(array $routing, int $work = 4, int $budget = 2, int $timeout = 1, ?GithubClient $reactor = null, ?GitManager $git = null, ?\Closure $refreshAllowed = null): IntakeController
    {
        return new IntakeController(
            new IntakeConfig(new Routing($routing), 'peter', 5, $budget, $work, $timeout),
            $this->store,
            $this->api,
            fn (): float => $this->now,
            $reactor,
            $git,
            $refreshAllowed,
            'acme/one',
        );
    }

    /**
     * Creates a bare remote with one commit on `master` and a clone tracking `origin/master`. The clone
     * is the shared checkout that intake must refresh before admitting a job. Returns [clone, remote].
     *
     * @return array{0: string, 1: string}
     */
    private function seedStaleClone(): array
    {
        $remote = sys_get_temp_dir().'/coder-intake-remote-'.uniqid('', true);
        $seed = sys_get_temp_dir().'/coder-intake-seed-'.uniqid('', true);
        $work = sys_get_temp_dir().'/coder-intake-work-'.uniqid('', true);
        $this->tmpDirs[] = $remote;
        $this->tmpDirs[] = $seed;
        $this->tmpDirs[] = $work;

        exec('git init -q --bare '.escapeshellarg($remote));
        exec('git clone -q '.escapeshellarg($remote).' '.escapeshellarg($seed).' 2>/dev/null');
        exec('git -C '.escapeshellarg($seed).' config user.email s@s.s');
        exec('git -C '.escapeshellarg($seed).' config user.name seed');
        file_put_contents($seed.'/init.md', '1');
        exec('git -C '.escapeshellarg($seed).' add -A');
        exec('git -C '.escapeshellarg($seed).' commit -qm init');
        exec('git -C '.escapeshellarg($seed).' branch -M master');
        exec('git -C '.escapeshellarg($seed).' push -q origin master');

        exec('git clone -q '.escapeshellarg($remote).' '.escapeshellarg($work));

        return [$work, $remote];
    }

    /**
     * Adds a merge commit to the remote's `master` (simulating a base PR that was merged after the
     * shared checkout last synced) and returns its hash.
     */
    private function pushMergeToRemote(string $remote): string
    {
        $pusher = sys_get_temp_dir().'/coder-intake-pusher-'.uniqid('', true);
        $this->tmpDirs[] = $pusher;
        exec('git clone -q '.escapeshellarg($remote).' '.escapeshellarg($pusher).' 2>/dev/null');
        exec('git -C '.escapeshellarg($pusher).' config user.email p@p.p');
        exec('git -C '.escapeshellarg($pusher).' config user.name pusher');
        exec('git -C '.escapeshellarg($pusher).' checkout -q -b side');
        // Unique content: each call produces a distinct side commit, so the remote really advances.
        file_put_contents($pusher.'/side.md', uniqid('side-', true));
        exec('git -C '.escapeshellarg($pusher).' add -A');
        exec('git -C '.escapeshellarg($pusher).' commit -qm side-work');
        exec('git -C '.escapeshellarg($pusher).' checkout -q master');
        exec('git -C '.escapeshellarg($pusher).' merge -q --no-ff side -m merge-side');
        exec('git -C '.escapeshellarg($pusher).' push -q origin master');

        return trim((string) exec('git -C '.escapeshellarg($pusher).' rev-parse master'));
    }

    /**
     * The coder worker runs under `ExecutionEnvironment::sanitize()`, which sets `GIT_CONFIG_COUNT`
     * with an empty `GIT_CONFIG_VALUE_0` (an empty `credential.helper`). PHP's `proc_open` drops
     * empty-valued entries when it forwards `getenv()` to the child, so a real `GitManager` git call
     * fails with "missing config value GIT_CONFIG_VALUE_0". Unsetting the override lets the real git
     * operations in this test run; the saved values are restored in tearDown() so no other test in the
     * same process runs under a changed git environment. It is a no-op in a clean CI environment.
     */
    private function neutralizeGitConfigEnvironment(): void
    {
        $names = ['GIT_CONFIG_COUNT'];
        for ($i = 0; $i < 8; ++$i) {
            $names[] = 'GIT_CONFIG_KEY_'.$i;
            $names[] = 'GIT_CONFIG_VALUE_'.$i;
        }
        foreach ($names as $name) {
            $value = getenv($name);
            $this->savedGitConfigEnvironment[$name] = $value === false ? null : $value;
            putenv($name);
        }
    }

    private function restoreGitConfigEnvironment(): void
    {
        foreach ($this->savedGitConfigEnvironment as $name => $value) {
            putenv($value === null ? $name : $name.'='.$value);
        }
        $this->savedGitConfigEnvironment = [];
    }

    /** @return array<string, mixed> */
    private static function issue(int $number, bool $doIt = true, string $state = 'open', bool $pr = false): array
    {
        return [
            'number' => $number,
            'state' => $state,
            'title' => 'Task '.$number,
            'body' => 'Implement task '.$number,
            'updated_at' => '2025-12-31T23:59:59Z',
            'html_url' => 'https://example.test/issue/'.$number,
            'labels' => $doIt ? [['name' => 'coder:do-it']] : [],
        ] + ($pr ? ['pull_request' => ['url' => 'https://example.test/pr/'.$number]] : []);
    }

    /** @return array<string, mixed> */
    private static function approval(int $id, string $actor = 'peter'): array
    {
        return ['id' => $id, 'event' => 'labeled', 'created_at' => '2026-01-01T00:00:00Z', 'actor' => ['login' => $actor], 'label' => ['name' => 'coder:do-it']];
    }

    public function testEmptyDefaultAllowlistCreatesNoJobsAndStartsNoWorker(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(91)];

        self::assertSame(0, $this->controller([])->poll());
        self::assertSame([], $this->api->calls);
        self::assertSame([], $this->store->jobs());
        self::assertSame([], $this->store->workers());
        self::assertNull($this->controller([])->pollDueAt());
    }

    public function testOnlyTrustedAuthorLabelEventsInExplicitlyRoutedRepositoriesAreAdmitted(): void
    {
        $this->api->issues['acme/allowed'] = [
            self::issue(1),
            self::issue(2),
            self::issue(3),
            self::issue(4, false),
            self::issue(5, state: 'closed'),
            self::issue(6, pr: true),
            self::issue(7, false),
            self::issue(8),
        ];
        $this->api->events = [
            'acme/allowed#1' => [self::approval(9001)],
            'acme/allowed#2' => [self::approval(9002, 'stranger')],
            'acme/allowed#3' => [],
            'acme/allowed#4' => [self::approval(9004)],
            'acme/allowed#5' => [self::approval(9005)],
            'acme/allowed#6' => [self::approval(9006)],
            'acme/allowed#7' => [self::approval(9007)],
            'acme/allowed#8' => [self::approval(9008), self::approval(9009, 'stranger')],
            'acme/open#10' => [self::approval(9010)],
            'acme/unlisted#11' => [self::approval(9011)],
        ];
        $this->api->issues['acme/open'] = [self::issue(10)];
        $this->api->issues['acme/unlisted'] = [self::issue(11)];

        $examined = $this->controller(['acme/allowed' => 'coder'], work: 20)->poll();

        self::assertSame(8, $examined);
        self::assertSame([['acme/allowed', 'master', 1]], $this->api->lookups);
        self::assertCount(1, $this->store->jobs());
        $job = $this->store->jobs()[0];
        self::assertSame('acme/allowed', $job['repository']);
        self::assertSame(1, $job['issue_number']);
        self::assertSame('9001', $job['diagnostics']['label_event_id']);
        self::assertSame('peter', $job['diagnostics']['approved_by']);
        self::assertStringContainsString('Implement task 1', $job['diagnostics']['prompt']);
        self::assertStringContainsString('#1: <short description of what this commit does>', $job['diagnostics']['prompt']);
        self::assertSame(['standalone-issue:1:label-event:9001'], $this->store->processedEventKeys($job['id']));
        self::assertSame(['issues', 'events', 'content', 'events', 'events', 'events'], array_column($this->api->calls, 'kind'));
        self::assertNotContains('acme/open', array_column($this->api->calls, 'repository'));
        self::assertNotContains('acme/unlisted', array_column($this->api->calls, 'repository'));
    }

    public function testPromptKeepsTheSuppliedHtmlUrl(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];

        self::assertSame(1, $this->controller(['acme/one' => 'coder'])->poll());

        $job = $this->store->jobs()[0];
        self::assertSame(
            IssuePrompt::format('acme/one', 1, 'Task 1', 'Implement task 1', 'https://example.test/issue/1'),
            $job['diagnostics']['prompt'],
        );
        self::assertSame('https://example.test/issue/1', $job['diagnostics']['issue_url']);
    }

    public function testPromptUsesTheCanonicalUrlWithoutHtmlUrl(): void
    {
        $issue = self::issue(1);
        unset($issue['html_url']);
        $this->api->issues['acme/one'] = [$issue];
        $this->api->events['acme/one#1'] = [self::approval(9001)];

        self::assertSame(1, $this->controller(['acme/one' => 'coder'])->poll());

        $job = $this->store->jobs()[0];
        self::assertSame(
            IssuePrompt::format('acme/one', 1, 'Task 1', 'Implement task 1'),
            $job['diagnostics']['prompt'],
        );
        self::assertSame('https://github.com/acme/one/issues/1', $job['diagnostics']['issue_url']);
    }

    public function testTrustedLabelingAdmitsContentWhenLabelTouchesTheIssueTimestamp(): void
    {
        $issue = self::issue(1);
        $issue['updated_at'] = '2026-01-01T00:00:00Z';
        $this->api->issues['acme/one'] = [$issue];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $this->api->contentEdits['acme/one#1'] = '2025-12-31T23:59:59Z';

        self::assertSame(1, $this->controller(['acme/one' => 'coder'])->poll());

        self::assertCount(1, $this->store->jobs());
        self::assertSame($issue['updated_at'], $this->api->events['acme/one#1'][0]['created_at']);
        self::assertSame('9001', $this->store->jobs()[0]['diagnostics']['label_event_id']);
    }

    public function testIssueEditedAfterApprovalFailsClosedUntilItIsLabeledAgain(): void
    {
        $issue = self::issue(1);
        $issue['body'] = 'Edited after the trusted approval';
        $issue['updated_at'] = '2026-01-01T00:00:01Z';
        $this->api->issues['acme/one'] = [$issue];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $this->api->contentEdits['acme/one#1'] = '2026-01-01T00:00:01Z';
        $controller = $this->controller(['acme/one' => 'coder']);

        self::assertSame(1, $controller->poll());
        self::assertSame([], $this->store->jobs());

        $reapproval = self::approval(9002);
        $reapproval['created_at'] = '2026-01-01T00:00:02Z';
        $this->api->events['acme/one#1'] = [$reapproval];
        $this->now += 5;
        self::assertSame(1, $controller->poll());

        self::assertCount(1, $this->store->jobs());
        self::assertSame('9002', $this->store->jobs()[0]['diagnostics']['label_event_id']);
    }

    public function testAdmissionUsesFreshContentAfterRemoveEditAndTrustedRelabel(): void
    {
        $stale = self::issue(1);
        $stale['title'] = 'UNAPPROVED STALE TITLE A';
        $stale['body'] = 'UNAPPROVED STALE BODY A';
        $this->api->issues['acme/one'] = [$stale];
        $this->api->contents['acme/one#1'] = [
            'title' => 'Approved current title B',
            'body' => 'APPROVED CURRENT BODY B',
        ];
        $this->api->contentEdits['acme/one#1'] = '2026-01-01T00:00:02Z';
        $removed = self::approval(9002);
        $removed['event'] = 'unlabeled';
        $removed['created_at'] = '2026-01-01T00:00:01Z';
        $reapproval = self::approval(9003);
        $reapproval['created_at'] = '2026-01-01T00:00:03Z';
        $this->api->events['acme/one#1'] = [self::approval(9001), $removed, $reapproval];

        self::assertSame(1, $this->controller(['acme/one' => 'coder'])->poll());

        self::assertCount(1, $this->store->jobs());
        $job = $this->store->jobs()[0];
        self::assertSame('9003', $job['diagnostics']['label_event_id']);
        self::assertStringContainsString('Approved current title B', $job['diagnostics']['prompt']);
        self::assertStringContainsString('APPROVED CURRENT BODY B', $job['diagnostics']['prompt']);
        self::assertStringNotContainsString('UNAPPROVED STALE', $job['diagnostics']['prompt']);
    }

    public function testSameSecondEditAfterApprovalFailsClosedUntilUnambiguousReapproval(): void
    {
        $issue = self::issue(1);
        $issue['body'] = 'UNAPPROVED EDIT';
        $issue['updated_at'] = '2026-01-01T00:00:00Z';
        $this->api->issues['acme/one'] = [$issue];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $this->api->contentEdits['acme/one#1'] = '2026-01-01T00:00:00Z';
        $controller = $this->controller(['acme/one' => 'coder']);

        self::assertSame(1, $controller->poll());
        self::assertSame([], $this->store->jobs(), 'Equal content-edit and approval timestamps cannot prove that approval followed the edit.');

        $reapproval = self::approval(9002);
        $reapproval['created_at'] = '2026-01-01T00:00:01Z';
        $this->api->events['acme/one#1'] = [$reapproval];
        $this->now += 5;
        self::assertSame(1, $controller->poll());

        self::assertCount(1, $this->store->jobs());
        self::assertSame('9002', $this->store->jobs()[0]['diagnostics']['label_event_id']);
    }

    public function testMissingOrMalformedContentApprovalTimestampsFailClosed(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1), self::issue(2)];
        $missingEventTimestamp = self::approval(9001);
        unset($missingEventTimestamp['created_at']);
        $this->api->events = [
            'acme/one#1' => [$missingEventTimestamp],
            'acme/one#2' => [self::approval(9002)],
        ];
        $this->api->contentEdits['acme/one#2'] = 'not-a-date';

        self::assertSame(2, $this->controller(['acme/one' => 'coder'])->poll());
        self::assertSame([], $this->store->jobs());
    }

    public function testAFullEventPageCannotProveTheCurrentLabelAndFailsClosed(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [
            self::approval(1),
            ...array_fill(0, 99, ['id' => 2, 'event' => 'mentioned', 'actor' => ['login' => 'stranger']]),
        ];

        self::assertSame(1, $this->controller(['acme/one' => 'coder'])->poll());
        self::assertSame([], $this->store->jobs());
    }

    public function testWorkBudgetAlsoBoundsEmptyRepositoryScans(): void
    {
        $controller = $this->controller(['acme/a' => 'coder', 'acme/b' => 'coder', 'acme/c' => 'coder'], work: 2);

        self::assertSame(0, $controller->poll());
        self::assertSame(['acme/a', 'acme/b'], array_column($this->api->calls, 'repository'));
        $this->now += 5;
        self::assertSame(0, $controller->poll());
        self::assertSame(['acme/a', 'acme/b', 'acme/c', 'acme/a'], array_column($this->api->calls, 'repository'));
    }

    public function testRepeatedPollsCannotDuplicateAnIntakeJob(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(42)];
        $controller = $this->controller(['acme/one' => 'coder']);

        self::assertSame(1, $controller->poll());
        $this->now += 5;
        self::assertSame(1, $controller->poll());

        self::assertCount(1, $this->store->jobs());
        self::assertCount(1, $this->store->processedEventKeys($this->store->jobs()[0]['id']));
    }

    public function testClosingAnEarlierIssueDoesNotSkipTheNextIssue(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1), self::issue(2), self::issue(3)];
        foreach ([1, 2, 3] as $number) {
            $this->api->events['acme/one#'.$number] = [self::approval(100 + $number)];
        }
        $controller = $this->controller(['acme/one' => 'coder'], work: 1);

        self::assertSame(1, $controller->poll());
        self::assertSame([1], array_column($this->store->jobs(), 'issue_number'));
        $this->api->issues['acme/one'] = [self::issue(2), self::issue(3)];
        $this->now += 5;

        self::assertSame(1, $controller->poll());
        self::assertSame([1, 2], array_column($this->store->jobs(), 'issue_number'));
    }

    public function testPageCapResumesAtLaterCandidatesWithoutStarvation(): void
    {
        $this->api->issues['acme/one'] = array_map(static fn (int $number): array => self::issue($number), range(1, 1001));
        $this->api->events['acme/one#1001'] = [self::approval(91001)];
        $this->store->saveIntakeCursor('acme/one', 1000);
        $controller = $this->controller(['acme/one' => 'coder']);

        self::assertSame(0, $controller->poll());
        self::assertSame(range(1, 20), array_column($this->api->calls, 'page'));
        self::assertSame(['issue_number' => 1000, 'page' => 21], $this->store->intakeCursor('acme/one'));

        $this->now += 5;
        self::assertSame(1, $controller->poll());
        self::assertSame([1001], array_column($this->store->jobs(), 'issue_number'));
        self::assertSame(21, $this->api->calls[20]['page']);
    }

    public function testRelabelDoesNotCreateASecondActiveJobForOneIssue(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(42)];
        $controller = $this->controller(['acme/one' => 'coder']);
        self::assertSame(1, $controller->poll());

        $this->api->events['acme/one#1'] = [self::approval(43)];
        $this->now += 5;
        self::assertSame(1, $controller->poll());

        self::assertCount(1, $this->store->jobs());
        $this->assertTrue($this->store->cancel($this->store->jobs()[0]['id']));
        $this->now += 5;
        self::assertSame(1, $controller->poll());
        self::assertCount(2, $this->store->jobs());
        self::assertSame([Store::CANCELLED, Store::QUEUED], array_column($this->store->jobs(), 'state'));
    }

    public function testIntakeSkipsAnIssueThatAlreadyHasAnActiveEpicJob(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $this->store->enqueue('acme/one', 'coder/issue-1', 1, source: Store::SOURCE_EPIC);

        self::assertSame(1, $this->controller(['acme/one' => 'coder'])->poll());

        // The epic job is the only job: no standalone job, no processed intake key, and no event/content
        // reads (the source check short-circuits admission before the approval provenance is examined).
        self::assertCount(1, $this->store->jobs());
        self::assertSame(Store::SOURCE_EPIC, $this->store->jobs()[0]['source']);
        self::assertSame([], $this->store->processedEventKeys($this->store->jobs()[0]['id']));
        self::assertSame(['issues'], array_column($this->api->calls, 'kind'));
    }

    public function testIntakeSkipsAnIssueWhoseEpicJobEnded(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $id = $this->store->enqueue('acme/one', 'coder/issue-1', 1, source: Store::SOURCE_EPIC);
        $workerId = $this->store->registerWorker();
        $lease = $this->store->assign($workerId);
        self::assertNotNull($lease);
        $this->store->fail($id, $workerId, $lease['lease_token'], 'engine error');

        self::assertSame(1, $this->controller(['acme/one' => 'coder'])->poll());

        // A terminal epic job still owns the issue: intake must not turn it into a standalone retry.
        self::assertCount(1, $this->store->jobs());
        self::assertSame(Store::SOURCE_EPIC, $this->store->jobs()[0]['source']);
        self::assertSame(Store::FAILED, $this->store->jobs()[0]['state']);
        self::assertSame([], $this->store->processedEventKeys($id));
        self::assertSame(['issues'], array_column($this->api->calls, 'kind'));
    }

    public function testWorkBudgetAndDurableRoundRobinCursorPreserveProgressAcrossRepositories(): void
    {
        foreach (['acme/a', 'acme/b', 'acme/c'] as $repository) {
            $this->api->issues[$repository] = [self::issue(1), self::issue(2)];
            $this->api->events[$repository.'#1'] = [self::approval(1001)];
            $this->api->events[$repository.'#2'] = [self::approval(1002)];
        }
        $routing = ['acme/a' => 'coder', 'acme/b' => 'coder', 'acme/c' => 'coder'];

        $first = $this->controller($routing, work: 1);
        self::assertSame(1, $first->poll());
        self::assertSame(['acme/a'], array_column($this->store->jobs(), 'repository'));
        self::assertSame(['issue_number' => 1, 'page' => 1], $this->store->intakeCursor('acme/a'));
        self::assertSame('acme/a', $this->store->intakeSchedule());

        // A new controller resumes the durable schedule: the worker owns no second cursor.
        $this->now += 5;
        $second = $this->controller($routing, work: 1);
        self::assertSame(1, $second->poll());
        $this->now += 5;
        self::assertSame(1, $second->poll());
        self::assertSame(['acme/a', 'acme/b', 'acme/c'], array_column($this->store->jobs(), 'repository'));

        $this->now += 5;
        self::assertSame(1, $second->poll());
        self::assertSame(['acme/a', 'acme/b', 'acme/c', 'acme/a'], array_column($this->store->jobs(), 'repository'));
        self::assertSame([1, 1, 1, 2], array_column($this->store->jobs(), 'issue_number'));
        $this->now += 5;
        self::assertSame(1, $second->poll());
        self::assertSame(['acme/a', 'acme/b', 'acme/c', 'acme/a', 'acme/b'], array_column($this->store->jobs(), 'repository'));
        self::assertSame([1, 1, 1, 2, 2], array_column($this->store->jobs(), 'issue_number'));
    }

    public function testTimeBudgetStopsBeforeAnotherRequestAndPassesTheConfiguredTimeout(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1), self::issue(2), self::issue(3)];
        foreach ([1, 2, 3] as $number) {
            $this->api->events['acme/one#'.$number] = [self::approval(500 + $number)];
        }
        $this->api->onCall = function (): void {
            $this->now += 0.2;
        };

        $this->controller(['acme/one' => 'coder'], budget: 2, timeout: 1)->poll();

        self::assertSame(['issues', 'events', 'content'], array_column($this->api->calls, 'kind'));
        self::assertSame([1, 1, 1], array_column($this->api->calls, 'timeout'));
        self::assertSame([1], array_column($this->store->jobs(), 'issue_number'));
        self::assertSame(['issue_number' => 1, 'page' => 1], $this->store->intakeCursor('acme/one'));
    }

    public function testRequestTimeoutNeverCollapsesBelowTheFloorNearTheTickDeadline(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];

        $calls = 0;
        $this->api->onCall = function () use (&$calls): void {
            ++$calls;
            // The first jump lands the clock 1.8 s before the deadline, so the follow-up requests run with
            // a 1 s remaining budget. Without the floor they would collapse to a 1 s timeout; the floor
            // lifts them to 2 s, so a fast `gh` call no longer times out on variance.
            $this->now += $calls === 1 ? 4.2 : 0.2;
        };

        self::assertSame(1, $this->controller(['acme/one' => 'coder'], work: 1, budget: 6, timeout: 5)->poll());

        self::assertSame([['acme/one', 'master', 1]], $this->api->lookups);
        self::assertSame([5, 2, 2], array_column($this->api->calls, 'timeout'));
        self::assertCount(1, $this->store->jobs());
    }

    public function testLookupExceptionSkipsOnlyOneIssueAndRetriesNextScan(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1), self::issue(2)];
        $this->api->events['acme/one#1'] = [self::approval(7)];
        $this->api->events['acme/one#2'] = [self::approval(8)];
        $this->api->failNextLookup = true;
        $controller = $this->controller(['acme/one' => 'coder']);
        $log = $this->capturedLog(fn (): int => $controller->poll());
        self::assertStringContainsString('publication base lookup failed', $log);
        self::assertStringNotContainsString('private API details', $log);
        self::assertSame([2], array_column($this->store->jobs(), 'issue_number'));
        $this->now += 5;
        $controller->poll();
        self::assertSame([2, 1], array_column($this->store->jobs(), 'issue_number'));
    }

    public function testSlowTrustReadsLeaveInsufficientLookupBudget(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(7)];
        $this->api->onCall = function (): void {
            $this->now += 0.4;
        };
        $controller = $this->controller(['acme/one' => 'coder']);
        $log = $this->capturedLog(fn (): int => $controller->poll());
        self::assertStringContainsString('no budget for publication base lookup', $log);
        self::assertSame([], $this->api->lookups);
        self::assertSame([], $this->store->jobs());
        $this->api->onCall = null;
        $this->now += 5;
        $controller->poll();
        self::assertNotNull($this->store->latestIssueJob('acme/one', 1));
    }

    public function testInvalidBaseDefersTheSameEventAndActiveJobsSkipLookup(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(7)];
        $controller = $this->controller(['acme/one' => 'coder']);
        $this->api->sha = 'abc';
        $controller->poll();
        self::assertSame([], $this->store->jobs());
        $this->api->sha = str_repeat('b', 40);
        $this->now += 5;
        $controller->poll();
        $this->now += 5;
        $controller->poll();
        self::assertSame([['acme/one', 'master', 1], ['acme/one', 'master', 1]], $this->api->lookups);
        self::assertSame($this->api->sha, $this->store->jobs()[0]['diagnostics']['base_head']);
    }

    public function testExplicitAuthorRetryCreatesFreshEventAndJobWithoutRevivingProcessedKeys(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $controller = $this->controller(['acme/one' => 'coder']);
        $controller->poll();
        $first = $this->store->jobs()[0];
        $this->store->cancel($first['id'], 110, 'author');

        $this->api->sha = str_repeat('c', 40);
        // Closed terminal issues are not retried by polling.
        $this->api->issues['acme/one'] = [self::issue(1, state: 'closed')];
        $this->now += 5;
        $controller->poll();
        self::assertSame($first['id'], $this->store->jobs()[0]['id']);

        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9002)];
        $this->now += 5;
        $controller->poll();
        self::assertCount(2, $this->store->jobs());
        $second = $this->store->jobs()[1];
        self::assertSame(str_repeat('b', 40), $first['diagnostics']['base_head']);
        self::assertSame(str_repeat('c', 40), $second['diagnostics']['base_head']);
        self::assertNotSame($first['id'], $second['id']);
        self::assertSame($first['id'], $second['diagnostics']['retry_of']);
        self::assertSame(['standalone-issue:1:label-event:9002'], $this->store->processedEventKeys($second['id']));
        $previous = $this->store->job($first['id']);
        self::assertNotNull($previous);
        self::assertSame(1, $previous['retry_count']);

        $this->store->cancel($second['id'], 120, 'author');
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $this->now += 5;
        $controller->poll();
        self::assertCount(2, $this->store->jobs(), 'An old processed key cannot create another retry.');
    }

    public function testFailureIsIsolatedAndASlowRepositoryDoesNotStarveTheNextRepository(): void
    {
        $this->api->issues['acme/a'] = [self::issue(1)];
        $this->api->issues['acme/b'] = [self::issue(2)];
        $this->api->events['acme/b#2'] = [self::approval(82)];
        $this->api->fail['acme/a'] = true;
        $controller = $this->controller(['acme/a' => 'coder', 'acme/b' => 'coder']);

        self::assertSame(1, $controller->poll());
        self::assertSame([2], array_column($this->store->jobs(), 'issue_number'));

        // A request that consumes its own timeout ends this pass; round-robin gives the next pass to B.
        $this->api->fail = ['slow/repo' => true];
        $this->api->issues['slow/repo'] = [self::issue(3)];
        $this->api->issues['acme/b'][] = self::issue(3);
        $this->api->events['acme/b#3'] = [self::approval(83)];
        $this->api->onCall = function (string $repository): void {
            if ($repository === 'slow/repo') {
                $this->now += 3;
            }
        };
        $this->now += 5;
        $slow = $this->controller(['slow/repo' => 'coder', 'acme/b' => 'coder']);
        self::assertSame(0, $slow->poll());
        $this->api->onCall = null;
        $this->now += 5;
        self::assertSame(2, $slow->poll());
        self::assertSame([2, 3], array_column($this->store->jobs(), 'issue_number'));
        self::assertCount(2, $this->store->jobs(), 'Repeated intake of B is deduplicated after the slow repository.');
    }

    public function testAdmissionReactsOnTheIssueExactlyWhenAJobIsCreated(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $reactor = new FakeReactor();

        self::assertSame(1, $this->controller(['acme/one' => 'coder'], reactor: $reactor)->poll());

        self::assertSame([['repository' => 'acme/one', 'number' => 1]], $reactor->reactions);
        self::assertCount(1, $this->store->jobs());
    }

    public function testRepeatedPollsReactOnlyWhenAJobIsCreated(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(42)];
        $reactor = new FakeReactor();
        $controller = $this->controller(['acme/one' => 'coder'], reactor: $reactor);

        self::assertSame(1, $controller->poll());
        $this->now += 5;
        self::assertSame(1, $controller->poll());

        self::assertCount(1, $this->store->jobs());
        self::assertCount(1, $reactor->reactions, 'A poll that creates no second job must not react again.');
    }

    public function testExplicitRetryReactsOnTheFreshJob(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $reactor = new FakeReactor();
        $controller = $this->controller(['acme/one' => 'coder'], reactor: $reactor);
        $controller->poll();
        $this->store->cancel($this->store->jobs()[0]['id'], 110, 'author');

        $this->api->events['acme/one#1'] = [self::approval(9002)];
        $this->now += 5;
        $controller->poll();

        self::assertCount(2, $this->store->jobs());
        self::assertCount(2, $reactor->reactions);
    }

    public function testReactionFailureIsLoggedAndIntakeStillProceeds(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $reactor = new FakeReactor();
        $reactor->fail['acme/one#1'] = true;

        $log = $this->capturedLog(fn (): int => $this->controller(['acme/one' => 'coder'], reactor: $reactor)->poll());

        self::assertCount(1, $this->store->jobs());
        self::assertStringContainsString('coder intake reaction failed for acme/one#1', $log);
    }

    public function testReactionIsSkippedWhenTheRemainingBudgetCannotCoverItsTimeout(): void
    {
        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $reactor = new FakeReactor();
        $this->api->onCall = function (): void {
            $this->now += 0.5;
        };

        $log = $this->capturedLog(fn (): int => $this->controller(['acme/one' => 'coder'], budget: 6, timeout: 5, reactor: $reactor)->poll());

        self::assertCount(1, $this->store->jobs(), 'The job is still created.');
        self::assertSame([], $reactor->reactions, 'No reaction runs past the intake tick budget.');
        self::assertStringContainsString('coder intake reaction skipped for acme/one#1', $log);
    }

    public function testOtherRepositoryNeverRefreshesTheManagedCheckout(): void
    {
        $this->neutralizeGitConfigEnvironment();
        [$work] = $this->seedStaleClone();
        $this->api->issues['acme/two'] = [self::issue(1)];
        $this->api->events['acme/two#1'] = [self::approval(7)];
        $git = new GitManager($work, 30);
        $this->controller(['acme/two' => 'coder'], git: $git, refreshAllowed: static fn (): bool => throw new \LogicException())->poll();
        self::assertCount(1, $this->store->jobs());
    }

    public function testAdmitRefreshesTheSharedCheckoutBeforeEnqueueing(): void
    {
        $this->neutralizeGitConfigEnvironment();
        [$work, $remote] = $this->seedStaleClone();
        $git = new GitManager($work, 30);
        $staleHead = $git->headHash();

        // A base merge lands on origin/master after the shared checkout last synced.
        $mergedHead = $this->pushMergeToRemote($remote);

        // The shared checkout is still behind: HEAD does not advance on its own.
        self::assertSame($staleHead, $git->headHash());

        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];

        self::assertSame(1, $this->controller(['acme/one' => 'coder'], git: $git, refreshAllowed: fn (): bool => true)->poll());

        // pullRebase refreshed the checkout before the job was enqueued: HEAD is the later merge.
        self::assertSame($mergedHead, $git->headHash());
        self::assertCount(1, $this->store->jobs());
    }

    public function testAdmitSkipsRefreshWhenTheCheckoutMayNotBeRewritten(): void
    {
        $this->neutralizeGitConfigEnvironment();
        [$work, $remote] = $this->seedStaleClone();
        $git = new GitManager($work, 30);
        $staleHead = $git->headHash();
        $this->pushMergeToRemote($remote);

        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];

        self::assertSame(1, $this->controller(['acme/one' => 'coder'], git: $git, refreshAllowed: fn (): bool => false)->poll());

        // The refresh gate is closed (for example a chat run is active): HEAD stays put, but the job is still admitted.
        self::assertSame($staleHead, $git->headHash());
        self::assertCount(1, $this->store->jobs());
    }

    public function testFailedRefreshStillAdmitsTheJobAndLogsTheWarning(): void
    {
        $this->neutralizeGitConfigEnvironment();
        [$work] = $this->seedStaleClone();
        $git = new GitManager($work, 30);
        // An unreachable remote makes pullRebase fail, exercising the best-effort path.
        exec('git -C '.escapeshellarg($work).' remote set-url origin /nonexistent-'.uniqid('', true));

        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];

        $log = $this->capturedLog(fn (): int => $this->controller(['acme/one' => 'coder'], git: $git, refreshAllowed: fn (): bool => true)->poll());

        self::assertCount(1, $this->store->jobs(), 'A failed refresh must not block admission.');
        self::assertStringContainsString('coder intake refresh failed for acme/one#1', $log);
    }

    public function testRepeatedPollOfAnAdmittedIssueDoesNotRefreshTheCheckout(): void
    {
        $this->neutralizeGitConfigEnvironment();
        [$work, $remote] = $this->seedStaleClone();
        $git = new GitManager($work, 30);
        $mergedHead = $this->pushMergeToRemote($remote);

        $this->api->issues['acme/one'] = [self::issue(1)];
        $this->api->events['acme/one#1'] = [self::approval(9001)];
        $controller = $this->controller(['acme/one' => 'coder'], git: $git, refreshAllowed: fn (): bool => true);

        self::assertSame(1, $controller->poll());
        self::assertSame($mergedHead, $git->headHash());

        // A second merge lands; a re-scan of the already-admitted issue must not pull again.
        $this->pushMergeToRemote($remote);
        $this->now += 5;
        self::assertSame(1, $controller->poll());

        self::assertSame($mergedHead, $git->headHash(), 'The refresh must not run for an already-admitted issue.');
        self::assertCount(1, $this->store->jobs());
    }

    /**
     * Log::line writes to the STDERR constant, so a write filter is put on the stream around the call.
     *
     * @param \Closure(): mixed $run
     */
    private function capturedLog(\Closure $run): string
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
}
