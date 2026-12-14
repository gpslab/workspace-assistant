<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Github\GhCliTransport;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubHttpException;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubPermanentException;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubTransientException;
use GpsLab\WorkspaceAssistant\Coder\Github\StaticCredentialProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(GhCliTransport::class)]
final class GhCliTransportTest extends TestCase
{
    private const string BRANCH = 'coder/job-1';

    private string $root;
    private string $worktree;
    private string $head;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-gh-transport-'.uniqid('', true);
        $this->worktree = $this->root.'/worktree';
        mkdir($this->worktree, 0700, true);
        $this->git($this->worktree, ['init', '-q', '-b', 'master']);
        $this->git($this->worktree, ['config', 'user.name', 'Fixture']);
        $this->git($this->worktree, ['config', 'user.email', 'fixture@example.test']);
        file_put_contents($this->worktree.'/change.txt', "change\n");
        $this->git($this->worktree, ['add', '-A']);
        $this->git($this->worktree, ['commit', '-q', '-m', 'Coder change']);
        $this->head = $this->git($this->worktree, ['rev-parse', 'HEAD']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    /** @return iterable<string, array{string}> */
    public static function origins(): iterable
    {
        yield 'wrong local origin' => ['local'];
        yield 'SSH origin' => ['ssh'];
    }

    #[DataProvider('origins')]
    public function testPushUsesValidatedRepositoryInsteadOfOrigin(string $origin): void
    {
        $right = $this->bareRepository('right');
        $wrong = $this->bareRepository('wrong');
        $this->git($this->worktree, ['remote', 'add', 'origin', $origin === 'local' ? $wrong : 'git@github.com:acme/wrong.git']);

        $this->transport()->call('push', 'acme/right', [
            'branch' => self::BRANCH, 'worktree' => $this->worktree, 'head' => $this->head,
        ], $this->pushEnvironment($right), 30);

        self::assertSame($this->head, $this->remoteHead($right));
        self::assertSame('', $this->remoteHead($wrong), 'The configured origin must receive no ref.');
    }

    public function testDeleteUsesAtomicExpectedHeadLease(): void
    {
        $right = $this->bareRepository('right');
        $this->git($this->worktree, ['push', '-q', $right, $this->head.':refs/heads/'.self::BRANCH]);
        file_put_contents($this->worktree.'/change.txt', "concurrent change\n");
        $this->git($this->worktree, ['add', '-A']);
        $this->git($this->worktree, ['commit', '-q', '-m', 'Concurrent change']);
        $concurrentHead = $this->git($this->worktree, ['rev-parse', 'HEAD']);
        $this->git($this->worktree, ['push', '-q', $right, $concurrentHead.':refs/heads/'.self::BRANCH]);
        $transport = $this->transport();

        try {
            $transport->call('delete_branch', 'acme/right', [
                'branch' => self::BRANCH, 'head' => $this->head,
            ], $this->pushEnvironment($right), 30);
            self::fail('The stale expected head must reject remote deletion.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('delete_branch failed', $e->getMessage());
        }
        self::assertSame($concurrentHead, $this->remoteHead($right));

        $transport->call('delete_branch', 'acme/right', [
            'branch' => self::BRANCH, 'head' => $concurrentHead,
        ], $this->pushEnvironment($right), 30);

        self::assertSame('', $this->remoteHead($right));
    }

    public function testPushNeutralizesRepositoryLocalHooks(): void
    {
        $right = $this->bareRepository('right');
        $marker = $this->root.'/pre-push-marker';
        file_put_contents($this->worktree.'/.git/hooks/pre-push', "#!/bin/sh\necho x >> {$marker}\nexit 0\n");
        chmod($this->worktree.'/.git/hooks/pre-push', 0755);

        $this->transport()->call('push', 'acme/right', [
            'branch' => self::BRANCH, 'worktree' => $this->worktree, 'head' => $this->head,
        ], $this->pushEnvironment($right), 30);

        self::assertSame($this->head, $this->remoteHead($right));
        self::assertFileDoesNotExist($marker);
    }

    public function testDeleteBranchNeutralizesRepositoryLocalHooks(): void
    {
        $right = $this->bareRepository('right');
        $this->git($this->worktree, ['push', '-q', $right, $this->head.':refs/heads/'.self::BRANCH]);
        $marker = $this->root.'/pre-push-marker';
        file_put_contents($this->worktree.'/.git/hooks/pre-push', "#!/bin/sh\necho x >> {$marker}\nexit 0\n");
        chmod($this->worktree.'/.git/hooks/pre-push', 0755);

        $this->transport()->call('delete_branch', 'acme/right', [
            'branch' => self::BRANCH, 'head' => $this->head,
        ], $this->pushEnvironment($right), 30);

        self::assertSame('', $this->remoteHead($right));
        self::assertFileDoesNotExist($marker);
    }

    public function testCommentsFlattenEveryPaginatedPage(): void
    {
        mkdir($this->root.'/bin', 0700, true);
        $script = <<<'PHP'
            #!/usr/bin/env php
            <?php
            file_put_contents((string) getenv('GH_TEST_ARGUMENTS'), implode("\n", array_slice($argv, 1)));
            $older = [];
            for ($id = 1; $id <= 100; ++$id) {
                $older[] = ['id' => $id, 'body' => 'Older comment '.$id];
            }
            $pages = [$older, [['id' => 101, 'body' => '<!-- openronin:response:marker -->']]];
            $paginated = in_array('--paginate', $argv, true) && in_array('--slurp', $argv, true);
            echo json_encode($paginated ? $pages : $older, JSON_THROW_ON_ERROR);
            PHP;
        file_put_contents($this->root.'/bin/gh', $script);
        chmod($this->root.'/bin/gh', 0700);
        $environment = [
            'PATH' => $this->root.'/bin:'.(string) getenv('PATH'),
            'GH_TOKEN' => 'coder-token',
            'GH_CONFIG_DIR' => $this->root.'/gh-config',
            'GH_TEST_ARGUMENTS' => $this->root.'/gh-arguments',
        ];

        $comments = $this->transport()->call('comments', 'acme/right', ['number' => 7], $environment, 30);

        self::assertCount(101, $comments);
        self::assertSame('<!-- openronin:response:marker -->', $comments[100]['body']);
        $arguments = (string) file_get_contents($this->root.'/gh-arguments');
        self::assertStringContainsString("--paginate\n--slurp\n", $arguments);
        self::assertStringContainsString('comments?per_page=100', $arguments);
    }

    /** @return iterable<string, array{string, string}> */
    public static function paginatedListActions(): iterable
    {
        yield 'reviews' => ['reviews', 'pulls/7/reviews'];
        yield 'review_comments' => ['review_comments', 'pulls/7/comments'];
    }

    #[DataProvider('paginatedListActions')]
    public function testReviewsFlattenEveryPaginatedPage(string $action, string $endpoint): void
    {
        mkdir($this->root.'/bin', 0700, true);
        $script = <<<'PHP'
            #!/usr/bin/env php
            <?php
            file_put_contents((string) getenv('GH_TEST_ARGUMENTS'), implode("\n", array_slice($argv, 1)));
            $pages = [
                [['id' => 1, 'body' => 'First']],
                [['id' => 2, 'body' => 'Second']],
            ];
            $paginated = in_array('--paginate', $argv, true) && in_array('--slurp', $argv, true);
            echo json_encode($paginated ? $pages : $pages[0], JSON_THROW_ON_ERROR);
            PHP;
        file_put_contents($this->root.'/bin/gh', $script);
        chmod($this->root.'/bin/gh', 0700);
        $environment = [
            'PATH' => $this->root.'/bin:'.(string) getenv('PATH'),
            'GH_TOKEN' => 'coder-token',
            'GH_CONFIG_DIR' => $this->root.'/gh-config',
            'GH_TEST_ARGUMENTS' => $this->root.'/gh-arguments',
        ];

        $result = $this->transport()->call($action, 'acme/right', ['number' => 7], $environment, 30);

        self::assertSame([
            ['id' => 1, 'body' => 'First'],
            ['id' => 2, 'body' => 'Second'],
        ], $result);
        $arguments = (string) file_get_contents($this->root.'/gh-arguments');
        self::assertStringContainsString("--paginate\n--slurp\n", $arguments);
        self::assertStringContainsString($endpoint.'?per_page=100', $arguments);
    }

    /** @return iterable<string, array{string, string}> */
    public static function paginatedObjectActions(): iterable
    {
        yield 'check_runs' => ['check_runs', 'check_runs'];
        yield 'workflow_runs' => ['workflow_runs', 'workflow_runs'];
    }

    #[DataProvider('paginatedObjectActions')]
    public function testPaginatedObjectPagesAreUnwrapped(string $action, string $recordsKey): void
    {
        mkdir($this->root.'/bin', 0700, true);
        $script = sprintf(<<<'PHP'
            #!/usr/bin/env php
            <?php
            $pages = [
                ['total_count' => 2, '%s' => [['id' => 1, 'name' => 'first'], ['id' => 2, 'name' => 'second']]],
                ['total_count' => 1, '%s' => [['id' => 3, 'name' => 'third']]],
            ];
            echo json_encode($pages, JSON_THROW_ON_ERROR);
            PHP, $recordsKey, $recordsKey);
        file_put_contents($this->root.'/bin/gh', $script);
        chmod($this->root.'/bin/gh', 0700);
        $environment = [
            'PATH' => $this->root.'/bin:'.(string) getenv('PATH'),
            'GH_TOKEN' => 'coder-token',
            'GH_CONFIG_DIR' => $this->root.'/gh-config',
        ];

        $result = $this->transport()->call($action, 'acme/right', ['head' => str_repeat('a', 40)], $environment, 30);

        self::assertSame([
            ['id' => 1, 'name' => 'first'],
            ['id' => 2, 'name' => 'second'],
            ['id' => 3, 'name' => 'third'],
        ], $result);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function reactionActions(): iterable
    {
        yield 'issue reaction' => ['react_issue', ['number' => 7], 'repos/acme/right/issues/7/reactions'];
        yield 'review comment reaction' => ['react_review_comment', ['id' => 9], 'repos/acme/right/pulls/comments/9/reactions'];
        yield 'issue comment reaction' => ['react_issue_comment', ['id' => 9], 'repos/acme/right/issues/comments/9/reactions'];
    }

    /** @param array<string, mixed> $parameters */
    #[DataProvider('reactionActions')]
    public function testReactionPostsEyesAndDecodesTheResponse(string $action, array $parameters, string $endpoint): void
    {
        mkdir($this->root.'/bin', 0700, true);
        $script = <<<'PHP'
            #!/usr/bin/env php
            <?php
            file_put_contents((string) getenv('GH_TEST_ARGUMENTS'), implode("\n", array_slice($argv, 1)));
            echo json_encode(['id' => 123, 'content' => 'eyes', 'user' => ['login' => 'coder']], JSON_THROW_ON_ERROR);
            PHP;
        file_put_contents($this->root.'/bin/gh', $script);
        chmod($this->root.'/bin/gh', 0700);
        $environment = [
            'PATH' => $this->root.'/bin:'.(string) getenv('PATH'),
            'GH_TOKEN' => 'coder-token',
            'GH_CONFIG_DIR' => $this->root.'/gh-config',
            'GH_TEST_ARGUMENTS' => $this->root.'/gh-arguments',
        ];

        $result = $this->transport()->call($action, 'acme/right', $parameters, $environment, 30);

        self::assertSame(['id' => 123, 'content' => 'eyes', 'user' => ['login' => 'coder']], $result);
        $arguments = (string) file_get_contents($this->root.'/gh-arguments');
        self::assertStringContainsString("-X\nPOST\n", $arguments);
        self::assertStringContainsString($endpoint, $arguments);
        self::assertStringContainsString("-f\ncontent=eyes", $arguments);
    }

    public function testCiActionHttpErrorThrowsTypedException(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDERR, "gh: HTTP 403: rate limit exceeded (HTTP 403)\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call('rerun_failed_jobs', 'acme/right', ['run_id' => 10], $environment, 30);
            self::fail('A refused CI rerun must surface as a typed HTTP exception.');
        } catch (GithubHttpException $e) {
            self::assertSame(403, $e->status);
            self::assertSame(10, $e->runId);
            self::assertStringContainsString('actions/runs/10', $e->endpoint);
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function labelReconciliationActions(): iterable
    {
        yield 'issue' => ['issue', ['number' => 7], 'issues/7'];
        yield 'issue events' => ['issue_events', ['number' => 7], 'issues/7/events'];
        yield 'remove label' => ['remove_label', ['number' => 7, 'label' => 'openronin:do-it'], 'issues/7/labels/openronin%3Ado-it'];
    }

    /** @param array<string, mixed> $parameters */
    #[DataProvider('labelReconciliationActions')]
    public function testLabelReconciliationHttpErrorThrowsTypedException(string $action, array $parameters, string $endpoint): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDERR, "gh: HTTP 404: Not Found (HTTP 404)\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call($action, 'acme/right', $parameters, $environment, 30);
            self::fail('A refused label-reconciliation request must surface as a typed HTTP exception.');
        } catch (GithubHttpException $e) {
            self::assertSame(404, $e->status);
            self::assertNull($e->runId);
            self::assertStringContainsString($endpoint, $e->endpoint);
        }
    }

    public function testNonCiActionHttpErrorKeepsFailedMessage(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDERR, "HTTP 403: Resource not accessible by integration (HTTP 403)\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call('comment', 'acme/right', ['number' => 7, 'body' => 'hi'], $environment, 30);
            self::fail('A refused non-CI write must surface as a plain failure.');
        } catch (\RuntimeException $e) {
            self::assertNotInstanceOf(GithubHttpException::class, $e);
            self::assertStringContainsString('GitHub comment failed:', $e->getMessage());
            self::assertStringContainsString('Resource not accessible', $e->getMessage());
        }
    }

    public function testHttpStatusIsMatchedOnStderrOnly(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDOUT, "unrelated token HTTP 403 in stdout\n");
            fwrite(STDERR, "gh: connection reset by peer\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call('check_runs', 'acme/right', ['head' => str_repeat('a', 40)], $environment, 30);
            self::fail('A CI read without an HTTP refusal on stderr must surface as a plain failure.');
        } catch (\RuntimeException $e) {
            self::assertNotInstanceOf(GithubHttpException::class, $e);
            self::assertStringContainsString('GitHub check_runs failed:', $e->getMessage());
            self::assertStringContainsString('connection reset', $e->getMessage());
        }
    }

    public function testSelfScopesParsesTheOauthScopesHeader(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            file_put_contents((string) getenv('GH_TEST_ARGUMENTS'), implode("\n", array_slice($argv, 1)));
            fwrite(STDOUT, "HTTP/2.0 200 OK\nx-oauth-scopes: repo, workflow\n\n{\"login\":\"coder\"}\n");
            PHP);
        $environment['GH_TEST_ARGUMENTS'] = $this->root.'/gh-arguments';

        // The empty repository exercises the same validation exemption `self` already has.
        $result = $this->transport()->call('self_scopes', '', [], $environment, 30);

        self::assertSame(['present' => true, 'scopes' => ['repo', 'workflow']], $result);
        $arguments = (string) file_get_contents($this->root.'/gh-arguments');
        self::assertStringContainsString('-i', $arguments);
        self::assertStringContainsString('user', $arguments);
    }

    public function testSelfScopesReportsAnAbsentHeader(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDOUT, "HTTP/2.0 200 OK\nx-accepted-github-permissions: contents=read\n\n{\"login\":\"coder\"}\n");
            PHP);

        $result = $this->transport()->call('self_scopes', '', [], $environment, 30);

        self::assertSame(['present' => false, 'scopes' => []], $result);
    }

    public function testSelfScopesDoesNotReadAnEmptyHeaderIntoTheNextLine(): void
    {
        // An empty `x-oauth-scopes` value must not swallow the `\r\n` and capture the next header line
        // as a scope: the match is bounded to horizontal whitespace and one non-CRLF line.
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDOUT, "HTTP/2.0 200 OK\r\nx-oauth-scopes: \r\nx-ratelimit-limit: 5000\r\n\r\n{\"login\":\"coder\"}\r\n");
            PHP);

        $result = $this->transport()->call('self_scopes', '', [], $environment, 30);

        self::assertSame(['present' => true, 'scopes' => []], $result);
    }

    public function testSelfProbeConnectionResetIsTransient(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDERR, "gh: connection reset by peer\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call('self', '', [], $environment, 30);
            self::fail('A dropped self connection must surface as a transient failure.');
        } catch (GithubTransientException $e) {
            self::assertStringContainsString('self', $e->getMessage());
        }
    }

    public function testSelfProbeHttp401IsPermanent(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDERR, "gh: HTTP 401: Bad credentials (HTTP 401)\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call('probe', 'acme/right', [], $environment, 30);
            self::fail('A bad token must surface as a permanent failure.');
        } catch (GithubPermanentException $e) {
            self::assertStringContainsString('HTTP 401', $e->getMessage());
        }
    }

    public function testSelfProbeHttp404IsPermanent(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDERR, "gh: HTTP 404: Not Found (HTTP 404)\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call('probe', 'acme/right', [], $environment, 30);
            self::fail('A lost repository must surface as a permanent failure.');
        } catch (GithubPermanentException $e) {
            self::assertStringContainsString('HTTP 404', $e->getMessage());
        }
    }

    public function testSelfProbeHttp429RateLimitIsTransient(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDERR, "gh: HTTP 429: API rate limit exceeded (HTTP 429)\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call('self', '', [], $environment, 30);
            self::fail('A rate-limited self call must surface as a transient failure.');
        } catch (GithubTransientException $e) {
            self::assertStringContainsString('self', $e->getMessage());
        }
    }

    public function testSelfProbeHttp403RateLimitIsTransient(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDERR, "gh: HTTP 403: API rate limit exceeded (HTTP 403)\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call('probe', 'acme/right', [], $environment, 30);
            self::fail('A rate-limited 403 probe must surface as a transient failure.');
        } catch (GithubTransientException $e) {
            self::assertStringContainsString('probe', $e->getMessage());
        }
    }

    public function testSelfProbeHttp403WithoutRateLimitIsPermanent(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            fwrite(STDERR, "gh: HTTP 403: Resource not accessible by integration (HTTP 403)\n");
            exit(1);
            PHP);

        try {
            $this->transport()->call('self', '', [], $environment, 30);
            self::fail('A non-rate-limit 403 must surface as a permanent failure.');
        } catch (GithubPermanentException $e) {
            self::assertStringContainsString('HTTP 403', $e->getMessage());
        }
    }

    public function testSelfProbeTimeoutIsTransient(): void
    {
        $environment = $this->ghEnvironment(<<<'PHP'
            #!/usr/bin/env php
            <?php
            sleep(5);
            echo json_encode(['login' => 'coder'], JSON_THROW_ON_ERROR);
            PHP);

        try {
            $this->transport()->call('self', '', [], $environment, 1);
            self::fail('A timed-out self call must surface as a transient failure.');
        } catch (GithubTransientException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
        }
    }

    private function transport(): GhCliTransport
    {
        return new GhCliTransport($this->worktree);
    }

    /** @return array<string, string> */
    private function ghEnvironment(string $script): array
    {
        mkdir($this->root.'/bin', 0700, true);
        file_put_contents($this->root.'/bin/gh', $script);
        chmod($this->root.'/bin/gh', 0700);

        return [
            'PATH' => $this->root.'/bin:'.(string) getenv('PATH'),
            'GH_TOKEN' => 'coder-token',
            'GH_CONFIG_DIR' => $this->root.'/gh-config',
        ];
    }

    private function bareRepository(string $name): string
    {
        $path = $this->root.'/'.$name.'.git';
        $this->git($this->root, ['init', '--bare', '-q', $path]);

        return $path;
    }

    /** @return array<string, string> */
    private function pushEnvironment(string $right): array
    {
        $provider = new StaticCredentialProvider('coder', 'coder-token', $this->root.'/gh-config');
        $environment = $provider->pushEnvironment('acme/right');
        $environment['GIT_CONFIG_COUNT'] = '4';
        $environment['GIT_CONFIG_KEY_3'] = 'url.'.$right.'.insteadOf';
        $environment['GIT_CONFIG_VALUE_3'] = 'https://github.com/acme/right.git';

        return $environment;
    }

    private function remoteHead(string $repository): string
    {
        return $this->git($this->root, [
            '--git-dir', $repository, 'for-each-ref', '--format=%(objectname)', 'refs/heads/'.self::BRANCH,
        ]);
    }

    /** @param list<string> $args */
    private function git(string $cwd, array $args): string
    {
        $process = proc_open(['git', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame(0, $exit, trim((string) $stderr));

        return trim((string) $stdout);
    }
}
