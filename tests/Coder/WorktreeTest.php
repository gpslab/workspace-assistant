<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\MergeConflictUnresolvable;
use GpsLab\WorkspaceAssistant\Coder\Process;
use GpsLab\WorkspaceAssistant\Coder\Worktree;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Worktree::class)]
#[CoversClass(Process::class)]
#[CoversClass(MergeConflictUnresolvable::class)]
final class WorktreeTest extends TestCase
{
    private string $root;
    private string $repository;
    private string $baseHead;

    /** @var list<string> */
    private const array TRAILERS = [
        'Jane Doe <jane@example.test>',
        'John Smith <john@example.test>',
    ];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-worktree-'.uniqid('', true);
        $this->repository = $this->root.'/repository';
        mkdir($this->repository, 0700, true);
        file_put_contents($this->repository.'/README.md', "base\n");
        $this->git($this->repository, ['init', '-q']);
        $this->git($this->repository, ['config', 'user.name', 'Repository Owner']);
        $this->git($this->repository, ['config', 'user.email', 'owner@example.test']);
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Initial fixture']);
        $this->baseHead = $this->git($this->repository, ['rev-parse', 'HEAD']);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    public function testWorktreeRootMustBeOutsideManagedRepository(): void
    {
        $worktrees = new Worktree($this->repository, $this->repository.'/.coder-worktrees', 'Coder Author', 'coder@example.test');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('outside the managed repository');
        $worktrees->prepare(6, 60);
    }

    public function testManagedRepositoryMustNotBeInsideWorktreeRoot(): void
    {
        $worktrees = new Worktree($this->repository, $this->root, 'Coder Author', 'coder@example.test');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('outside the managed repository');
        $worktrees->prepare(6, 60);
    }

    public function testFirstAndResumedCommitsKeepTheConfiguredAuthorWithoutHistoryRewrites(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(7, 71);
        $path = $prepared['path'];
        file_put_contents($path.'/first.txt', "first\n");
        $first = $worktrees->commit($path, '#71: implement')['head'];
        self::assertSame($this->baseHead, $this->git($path, ['rev-parse', $first.'^']));

        // A stale local identity must be corrected before the resumed commit, not by rewriting history.
        $this->git($path, ['config', 'user.name', 'Wrong Author']);
        $this->git($path, ['config', 'user.email', 'wrong@example.test']);
        file_put_contents($path.'/second.txt', "second\n");
        $resumed = $worktrees->prepare(7, 71, $prepared['base_head']);
        self::assertFalse($resumed['created']);
        self::assertSame('Coder Author', $this->git($path, ['config', 'user.name']));
        $second = $worktrees->commit($path, '#71: implement')['head'];

        self::assertSame($first, $this->git($path, ['rev-parse', $second.'^']));
        self::assertSame($first, $this->git($path, ['rev-parse', 'HEAD~1']));
        self::assertSame(
            ['Coder Author', 'Coder Author'],
            explode("\n", $this->git($path, ['log', '-2', '--format=%an'])),
        );
        self::assertSame(
            ['coder@example.test', 'coder@example.test'],
            explode("\n", $this->git($path, ['log', '-2', '--format=%ae'])),
        );
        self::assertSame($this->baseHead, $this->git($this->repository, ['rev-parse', 'HEAD']));
        self::assertSame('', $this->git($this->repository, ['status', '--porcelain']));
    }

    public function testCoderIdentityNeverReachesSharedRepositoryConfig(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(9, 91);
        $path = $prepared['path'];

        // The coder identity lives in the worktree-scoped configuration, not the shared .git/config.
        self::assertSame('Repository Owner', $this->git($this->repository, ['config', '--local', 'user.name']));
        self::assertSame('owner@example.test', $this->git($this->repository, ['config', '--local', 'user.email']));
        self::assertSame('Coder Author', $this->git($path, ['config', 'user.name']));
        self::assertSame('coder@example.test', $this->git($path, ['config', 'user.email']));

        // A commit made in the main checkout is authored as the repository owner, never the coder.
        file_put_contents($this->repository.'/bot.txt', "bot\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Bot commit']);
        self::assertSame('Repository Owner', $this->git($this->repository, ['log', '-1', '--format=%an']));
        self::assertSame('owner@example.test', $this->git($this->repository, ['log', '-1', '--format=%ae']));
    }

    public function testPrepareMigratesLegacySharedCoderIdentity(): void
    {
        // Simulate the pre-worktreeConfig behavior: the coder identity was written to the shared
        // .git/config via `git config --local` in a linked worktree.
        $this->git($this->repository, ['config', '--local', 'user.name', 'Coder Author']);
        $this->git($this->repository, ['config', '--local', 'user.email', 'coder@example.test']);

        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $worktrees->prepare(10, 101);

        // The migration must have removed the coder identity from the shared config.
        self::assertSame('', $this->gitConfigOrEmpty($this->repository, ['config', '--local', 'user.name']));
        self::assertSame('', $this->gitConfigOrEmpty($this->repository, ['config', '--local', 'user.email']));
    }

    public function testUnexpectedExistingAuthorFailsCrashReconciliation(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(8, 81);
        $path = $prepared['path'];
        file_put_contents($path.'/foreign.txt', "foreign\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', '#81: foreign commit']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unexpected author');
        $worktrees->reconcile($path, $prepared['branch'], $prepared['base_head'], 81, 8);
    }

    public function testCommitSubjectMissingIssuePrefixFailsCrashReconciliation(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(30, 300);
        $path = $prepared['path'];
        file_put_contents($path.'/unprefixed.txt', "unprefixed\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', 'No issue prefix']);
        $head = $this->git($path, ['rev-parse', 'HEAD']);

        try {
            $worktrees->reconcile($path, $prepared['branch'], $prepared['base_head'], 300, 30);
            self::fail('A commit whose subject lacks the issue-number prefix must be refused.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('unexpected subject', $e->getMessage());
        }
        self::assertSame($head, $this->git($path, ['rev-parse', 'HEAD']), 'Refusal must not rewrite history.');
    }

    public function testCommitSubjectWithWrongIssueNumberFailsCrashReconciliation(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(31, 301);
        $path = $prepared['path'];
        file_put_contents($path.'/wrong.txt', "wrong\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', '#999: wrong issue number']);
        $head = $this->git($path, ['rev-parse', 'HEAD']);

        try {
            $worktrees->reconcile($path, $prepared['branch'], $prepared['base_head'], 301, 31);
            self::fail('A commit written against the wrong issue number must be refused.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('unexpected subject', $e->getMessage());
        }
        self::assertSame($head, $this->git($path, ['rev-parse', 'HEAD']), 'Refusal must not rewrite history.');
    }

    public function testLegacyCoderJobSubjectPassesCrashReconciliation(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(40, 400);
        $path = $prepared['path'];
        // A job created before the descriptive-subject change carries the worker's legacy subject.
        file_put_contents($path.'/legacy.txt', "legacy\n");
        $worktrees->commit($path, 'Coder job 40');

        $reconciled = $worktrees->reconcile($path, $prepared['branch'], $prepared['base_head'], 400, 40);
        self::assertCount(1, $reconciled['commits'], 'The legacy subject must pass the subject gate.');
    }

    public function testLegacySubjectWithWrongJobIdFailsCrashReconciliation(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(41, 410);
        $path = $prepared['path'];
        file_put_contents($path.'/legacy.txt', "legacy\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', 'Coder job 999']);
        $head = $this->git($path, ['rev-parse', 'HEAD']);

        try {
            $worktrees->reconcile($path, $prepared['branch'], $prepared['base_head'], 410, 41);
            self::fail('A legacy subject written against a different job must be refused.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('unexpected subject', $e->getMessage());
        }
        self::assertSame($head, $this->git($path, ['rev-parse', 'HEAD']), 'Refusal must not rewrite history.');
    }

    public function testConfiguredTrailersAreAppendedToFirstAndResumedCommits(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test', self::TRAILERS);
        $prepared = $worktrees->prepare(21, 211);
        $path = $prepared['path'];
        file_put_contents($path.'/first.txt', "first\n");
        $first = $worktrees->commit($path, '#211: implement')['head'];
        self::assertSame(
            "#211: implement\n\nCo-authored-by: Jane Doe <jane@example.test>\nCo-authored-by: John Smith <john@example.test>",
            $this->git($path, ['log', '-1', '--format=%B']),
        );

        // The resumed commit re-installs the hook and carries the trailers too; author is unchanged.
        file_put_contents($path.'/second.txt', "second\n");
        $resumed = $worktrees->prepare(21, 211, $prepared['base_head']);
        self::assertFalse($resumed['created']);
        $second = $worktrees->commit($path, '#211: implement')['head'];

        self::assertSame($first, $this->git($path, ['rev-parse', $second.'^']));
        self::assertSame(
            "#211: implement\n\nCo-authored-by: Jane Doe <jane@example.test>\nCo-authored-by: John Smith <john@example.test>",
            $this->git($path, ['log', '-1', '--format=%B']),
        );
        self::assertSame(['Coder Author', 'Coder Author'], explode("\n", $this->git($path, ['log', '-2', '--format=%an'])));
        self::assertSame(['coder@example.test', 'coder@example.test'], explode("\n", $this->git($path, ['log', '-2', '--format=%ae'])));
        self::assertSame($this->baseHead, $this->git($this->repository, ['rev-parse', 'HEAD']));
    }

    public function testEngineCommitInWorktreeCarriesConfiguredTrailersAndSubject(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test', self::TRAILERS);
        $prepared = $worktrees->prepare(22, 221);
        $path = $prepared['path'];

        // The engine commits directly in the worktree, not through the worker's commit().
        file_put_contents($path.'/engine.txt', "engine\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', '#221: engine change']);

        self::assertSame(
            "#221: engine change\n\nCo-authored-by: Jane Doe <jane@example.test>\nCo-authored-by: John Smith <john@example.test>",
            $this->git($path, ['log', '-1', '--format=%B']),
        );
        self::assertSame(['Coder Author'], explode("\n", $this->git($path, ['log', '-1', '--format=%an'])));
        $reconciled = $worktrees->reconcile($path, $prepared['branch'], $prepared['base_head'], 221, 22);
        self::assertCount(1, $reconciled['commits'], 'The engine commit must pass the trailer and subject verification.');
    }

    public function testNoTrailersInstallsNoHookAndKeepsTheRunGoalSubject(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(23, 231);
        $path = $prepared['path'];
        file_put_contents($path.'/plain.txt', "plain\n");
        $worktrees->commit($path, '#231: implement');

        self::assertSame('#231: implement', $this->git($path, ['log', '-1', '--format=%s']));
        self::assertSame('', $this->gitConfigOrEmpty($path, ['config', '--worktree', 'core.hooksPath']));
        self::assertDirectoryDoesNotExist($this->root.'/isolated/coder-hooks');
    }

    public function testDisablingTrailersRemovesTheHookFromAnExistingWorktree(): void
    {
        $withTrailers = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test', self::TRAILERS);
        $prepared = $withTrailers->prepare(26, 261);
        $path = $prepared['path'];
        self::assertSame($this->root.'/isolated/coder-hooks', $this->gitConfigOrEmpty($path, ['config', '--worktree', 'core.hooksPath']));

        // Turning the feature off on the same worktree must unset the hooks path and drop the hook,
        // so a resumed commit no longer appends trailers.
        $withoutTrailers = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $resumed = $withoutTrailers->prepare(26, 261, $prepared['base_head']);
        self::assertFalse($resumed['created']);
        self::assertSame('', $this->gitConfigOrEmpty($path, ['config', '--worktree', 'core.hooksPath']));
        self::assertDirectoryDoesNotExist($this->root.'/isolated/coder-hooks');

        file_put_contents($path.'/off.txt', "off\n");
        $withoutTrailers->commit($path, '#261: implement');
        self::assertSame('#261: implement', $this->git($path, ['log', '-1', '--format=%s']));
    }

    public function testCommitMissingConfiguredCoAuthorIsRefusedWithoutHistoryRewrite(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test', self::TRAILERS);
        $prepared = $worktrees->prepare(24, 241);
        $path = $prepared['path'];

        // A commit made with the hook neutralized carries no trailers and must be refused.
        file_put_contents($path.'/untrailed.txt', "untrailed\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['-c', 'core.hooksPath=/dev/null', 'commit', '-q', '-m', '#241: no trailers']);
        $head = $this->git($path, ['rev-parse', 'HEAD']);

        try {
            $worktrees->reconcile($path, $prepared['branch'], $prepared['base_head'], 241, 24);
            self::fail('A commit missing a configured co-author must be refused.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('missing the configured Co-authored-by trailer', $e->getMessage());
        }
        self::assertSame($head, $this->git($path, ['rev-parse', 'HEAD']), 'Refusal must not rewrite history.');
    }

    public function testTamperedHookBetweenPrepareAndCommitIsRestoredBeforeCommit(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test', self::TRAILERS);
        $prepared = $worktrees->prepare(27, 271);
        $path = $prepared['path'];

        // Simulate a repository script run during the full-check phase tampering with the hook:
        // unset the worktree-scoped hooks path and truncate the trailer data file.
        $this->git($path, ['config', '--worktree', '--unset-all', 'core.hooksPath']);
        file_put_contents($this->root.'/isolated/coder-hooks/trailers', '');

        file_put_contents($path.'/tampered.txt', "tampered\n");
        $worktrees->commit($path, '#271: implement');

        self::assertSame(
            "#271: implement\n\nCo-authored-by: Jane Doe <jane@example.test>\nCo-authored-by: John Smith <john@example.test>",
            $this->git($path, ['log', '-1', '--format=%B']),
        );
    }

    public function testVerifyMergeConflictResolutionReturnsTheMergedBaseHead(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(50, 501);
        $path = $prepared['path'];

        // The coder commits its own change on the deterministic branch; the base branch then moves
        // forward on a different file, so the merge is a plain two-parent merge commit (no rebase).
        file_put_contents($path.'/coder.txt', "coder\n");
        $preMergeHead = $worktrees->commit($path, '#501: implement')['head'];
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($path, ['merge', '-m', '#501: resolve merge conflict with master', $base]);

        $result = $worktrees->verifyMergeConflictResolution($path, $preMergeHead, $base, 'master');

        self::assertSame($base, $result['base_head'], 'The merged base head becomes the new diff-scope base.');
        self::assertSame($this->git($path, ['rev-parse', 'HEAD']), $result['merge_commit']);

        // reconcile() against the advanced base head sees only the coder's own commit plus the merge
        // commit — never the foreign base commit the merge brought in.
        $reconciled = $worktrees->reconcile($path, $prepared['branch'], $result['base_head'], 501, 50);
        self::assertCount(2, $reconciled['commits'], 'Only the coder commit and the merge commit are within base..HEAD.');
    }

    public function testVerifyMergeConflictResolutionRejectsANonMergeHead(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(51, 511);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $preMergeHead = $worktrees->commit($path, '#511: implement')['head'];

        // The engine rebased instead of merging: HEAD is a linear commit with no second parent.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not resolved by a plain merge commit');
        $worktrees->verifyMergeConflictResolution($path, $preMergeHead, $this->baseHead, 'master');
    }

    public function testVerifyMergeConflictResolutionRejectsADroppedCoderSide(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(52, 521);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $preMergeHead = $worktrees->commit($path, '#521: implement')['head'];
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // The engine merged the base into a head that is not the pre-merge head (the coder's tip was
        // dropped): the merge commit has two parents, but the pre-merge head is not an ancestor.
        $this->git($path, ['checkout', '-q', '-b', 'other-side', $this->baseHead]);
        file_put_contents($path.'/other.txt', "other\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', '#521: other']);
        $this->git($path, ['merge', '-m', '#521: resolve merge conflict with master', $base]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dropped the pre-merge head');
        $worktrees->verifyMergeConflictResolution($path, $preMergeHead, $base, 'master');
    }

    public function testMergeCommitWithDefaultSubjectPassesReconciliation(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(54, 541);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $worktrees->commit($path, '#541: implement');
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // A coder-authored merge committed with the default "Merge …" subject (no `#<N>:` prefix) is
        // exempt from the subject gate: only the coder's own commit and the merge commit are in the range.
        $this->git($path, ['merge', '--no-edit', $base]);

        $reconciled = $worktrees->reconcile($path, $prepared['branch'], $base, 541, 54);
        self::assertCount(2, $reconciled['commits'], 'The coder commit and the coder-authored merge pass the gate.');
    }

    public function testForeignAuthorMergeCommitFailsReconciliation(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(57, 571);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $worktrees->commit($path, '#571: implement');
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // A merge commit authored by a foreign identity still fails the author check: the subject skip
        // applies only to the subject gate, never to the author or trailer gate.
        $this->git($path, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'merge', '--no-edit', $base]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unexpected author');
        $worktrees->reconcile($path, $prepared['branch'], $base, 571, 57);
    }

    public function testMergeCommitMissingConfiguredTrailerFailsReconciliation(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test', self::TRAILERS);
        $prepared = $worktrees->prepare(58, 581);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $worktrees->commit($path, '#581: implement');
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // A merge committed with the trailer hook neutralized carries no trailers and must be refused:
        // the trailer check still applies to merge commits.
        $this->git($path, ['-c', 'core.hooksPath=/dev/null', 'merge', '--no-edit', $base]);

        try {
            $worktrees->reconcile($path, $prepared['branch'], $base, 581, 58);
            self::fail('A merge commit missing a configured co-author must be refused.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('missing the configured Co-authored-by trailer', $e->getMessage());
        }
    }

    public function testVerifyMergeConflictResolutionRejectsADroppedBaseSide(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(53, 531);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $preMergeHead = $worktrees->commit($path, '#531: implement')['head'];
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($path, ['merge', '-m', '#531: resolve merge conflict with master', $base]);

        // The base branch moved again after the engine merged the older base: the recorded base head is
        // no longer an ancestor of the merged base, so the base side was dropped.
        file_put_contents($this->repository.'/base2.txt', "base2\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Another base move']);
        $this->pushOriginMaster();
        $newer = $this->git($this->repository, ['rev-parse', 'HEAD']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dropped the recorded base');
        $worktrees->verifyMergeConflictResolution($path, $preMergeHead, $newer, 'master');
    }

    public function testVerifyMergeConflictResolutionRejectsAnEngineAuthoredSecondParent(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(55, 551);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $preMergeHead = $worktrees->commit($path, '#551: implement')['head'];
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // The engine smuggles its own commit in as the merge's second parent: it branches off the base,
        // commits anything, then merges that commit. It is not on the fetched base lineage, so the guard
        // must reject it instead of treating it as the new diff-scope base head.
        $this->git($path, ['checkout', '-q', '-b', 'evil', $base]);
        file_put_contents($path.'/evil.txt', "evil\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', 'Smuggled commit']);
        $this->git($path, ['checkout', '-q', $prepared['branch']]);
        $this->git($path, ['merge', '-m', '#551: resolve merge conflict with master', 'evil']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dropped the fetched base');
        $worktrees->verifyMergeConflictResolution($path, $preMergeHead, $base, 'master');
    }

    public function testVerifyMergeConflictResolutionAcceptsAFixCommitAfterTheMerge(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(56, 561);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $preMergeHead = $worktrees->commit($path, '#561: implement')['head'];
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($path, ['merge', '-m', '#561: resolve merge conflict with master', $base]);

        // The engine commits a follow-up fix on top of the merge (the prompt invites it): the merge is
        // no longer HEAD, so the guard must find it by a first-parent walk, not assume HEAD.
        file_put_contents($path.'/fix.txt', "fix\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', '#561: fix after the merge']);
        $merge = $this->git($path, ['rev-parse', 'HEAD^']);

        $result = $worktrees->verifyMergeConflictResolution($path, $preMergeHead, $base, 'master');

        self::assertSame($base, $result['base_head']);
        self::assertSame($merge, $result['merge_commit'], 'The merge commit is found even with a fix commit on top.');

        // reconcile() gates the fix commit too: base..HEAD holds the coder commit, the merge and the fix.
        $reconciled = $worktrees->reconcile($path, $prepared['branch'], $result['base_head'], 561, 56);
        self::assertCount(3, $reconciled['commits']);
    }

    public function testAdvancedMergeBaseReturnsNullWithoutAMergeCommit(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(59, 590);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $coderHead = $worktrees->commit($path, '#590: implement')['head'];

        self::assertNull(
            $worktrees->advancedMergeBase($prepared['branch'], $coderHead, $prepared['base_head'], 'master'),
            'A fix run that never merged keeps the stored base head.',
        );
    }

    public function testAdvancedMergeBaseReturnsNullWhenTheBranchRefIsMissing(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');

        self::assertNull(
            $worktrees->advancedMergeBase('coder/job-999999', $this->baseHead, $this->baseHead, 'master'),
            'A missing branch ref must fall back to the stored base head, not throw a git fatal.',
        );
    }

    public function testAdvancedMergeConflictBaseReturnsNullWhenTheBranchRefIsMissing(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');

        self::assertNull(
            $worktrees->advancedMergeConflictBase('coder/job-999999', $this->baseHead, $this->baseHead, 'master'),
            'A missing branch ref must fall back to the stored base head, not throw a git fatal.',
        );
    }

    public function testAdvancedMergeBaseReturnsTheMergedBaseHead(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(60, 600);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $coderHead = $worktrees->commit($path, '#600: implement')['head'];
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($path, ['merge', '--no-edit', $base]);

        $result = $worktrees->advancedMergeBase($prepared['branch'], $coderHead, $prepared['base_head'], 'master');

        self::assertNotNull($result, 'The merge commit must be detected and verified.');
        self::assertSame($base, $result['base_head'], 'The merged base head becomes the new diff-scope base.');
        self::assertSame($this->git($path, ['rev-parse', 'HEAD']), $result['merge_commit']);
    }

    public function testAdvancedMergeBaseRejectsAForeignSecondParent(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(61, 610);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $coderHead = $worktrees->commit($path, '#610: implement')['head'];
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // A smuggled second parent (not on the fetched base lineage) must be rejected, never treated as
        // the new diff-scope base head.
        $this->git($path, ['checkout', '-q', '-b', 'evil', $base]);
        file_put_contents($path.'/evil.txt', "evil\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', 'Smuggled commit']);
        $this->git($path, ['checkout', '-q', $prepared['branch']]);
        $this->git($path, ['merge', '-m', '#610: merge smuggled', 'evil']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dropped the fetched base');
        $worktrees->advancedMergeBase($prepared['branch'], $coderHead, $prepared['base_head'], 'master');
    }

    public function testAdvancedMergeBaseRejectsADroppedCoderSide(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(62, 620);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $coderHead = $worktrees->commit($path, '#620: implement')['head'];
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();
        $base = $this->git($this->repository, ['rev-parse', 'HEAD']);

        // The engine reset the branch to the base (dropping the coder's own commit), committed a
        // replacement, then merged a newer base: the fix-run head is no longer an ancestor of the merge,
        // so the coder's side was dropped and must be rejected.
        $this->git($path, ['reset', '--hard', $base]);
        file_put_contents($path.'/replacement.txt', "replacement\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', 'Replacement commit']);
        file_put_contents($this->repository.'/base2.txt', "base2\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Another base move']);
        $this->pushOriginMaster();
        $this->git($path, ['merge', '--no-edit', 'origin/master']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dropped the pre-merge head');
        $worktrees->advancedMergeBase($prepared['branch'], $coderHead, $prepared['base_head'], 'master');
    }

    public function testAdvancedFastForwardBaseReturnsNullWhenTheBranchRefIsMissing(): void
    {
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');

        self::assertNull(
            $worktrees->advancedFastForwardBase('coder/job-999999', $this->baseHead, 'master'),
            'A missing branch ref must fall back to the stored base head, not throw a git fatal.',
        );
    }

    public function testAdvancedFastForwardBaseReturnsNullForACoderOnlyRange(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(80, 801);
        $path = $prepared['path'];
        $worktrees->commit($path, '#801: implement');

        self::assertNull(
            $worktrees->advancedFastForwardBase($prepared['branch'], $prepared['base_head'], 'master'),
            'A range of only coder commits must not move the base head.',
        );
    }

    public function testAdvancedFastForwardBaseAdvancesPastAContinuousForeignPrefix(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(81, 811);
        $path = $prepared['path'];

        // The base moves on a foreign-authored commit (the operator) and is pushed to origin, then the
        // engine fast-forwards the branch onto it before committing its own coder work on top.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', 'Foreign base move']);
        $this->pushOriginMaster();
        $foreignTip = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($path, ['merge', '--ff-only', 'origin/master']);
        file_put_contents($path.'/coder.txt', "coder\n");
        $coderHead = $worktrees->commit($path, '#811: implement')['head'];

        self::assertSame(
            $foreignTip,
            $worktrees->advancedFastForwardBase($prepared['branch'], $prepared['base_head'], 'master'),
            'The foreign fast-forward prefix is advanced past, leaving only the coder commits.',
        );
        // reconcile() against the advanced base head sees only the coder's own commit, never the foreign
        // base commit the fast-forward brought in.
        $reconciled = $worktrees->reconcile($path, $prepared['branch'], $foreignTip, 811, 81);
        self::assertSame([$coderHead], $reconciled['commits'], 'Only the coder commit is within the advanced base..HEAD.');
    }

    public function testAdvancedFastForwardBaseAdvancesAnAllForeignRangeToHead(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(82, 821);
        $path = $prepared['path'];

        // The engine fast-forwards the branch onto a newer base and produces no coder commit: the whole
        // range is foreign, so the base advances to HEAD.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', 'Foreign base move']);
        $this->pushOriginMaster();
        $foreignTip = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($path, ['merge', '--ff-only', 'origin/master']);

        self::assertSame(
            $foreignTip,
            $worktrees->advancedFastForwardBase($prepared['branch'], $prepared['base_head'], 'master'),
            'An all-foreign range advances the base to HEAD.',
        );
    }

    public function testAdvancedFastForwardBaseIsIdempotent(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(85, 851);
        $path = $prepared['path'];

        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', 'Foreign base move']);
        $this->pushOriginMaster();
        $foreignTip = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($path, ['merge', '--ff-only', 'origin/master']);

        self::assertSame($foreignTip, $worktrees->advancedFastForwardBase($prepared['branch'], $prepared['base_head'], 'master'));
        // A second call from the already-advanced base finds no foreign prefix, so a resume after the
        // advance never re-validates the foreign commits.
        self::assertNull(
            $worktrees->advancedFastForwardBase($prepared['branch'], $foreignTip, 'master'),
            'The advance is deterministic and idempotent.',
        );
    }

    public function testAdvancedFastForwardBaseRejectsAForgedForeignCommit(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(83, 831);
        $path = $prepared['path'];

        // The engine forges a foreign-authored commit directly in the worktree. It is not on the fetched
        // base lineage (never pushed to origin), so the advance must refuse and reconcile() must reject it.
        file_put_contents($path.'/forged.txt', "forged\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', '#831: forged foreign commit']);

        self::assertNull(
            $worktrees->advancedFastForwardBase($prepared['branch'], $prepared['base_head'], 'master'),
            'A foreign commit that is not an ancestor of origin/master must never be skipped.',
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unexpected author');
        $worktrees->reconcile($path, $prepared['branch'], $prepared['base_head'], 831, 83);
    }

    public function testAdvancedFastForwardBaseRejectsASideLineResetThatDropsTheBase(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');

        // Advance master by one commit, then create the worktree from that head, so the stored base head
        // is `B` (the "did not go backwards" anchor) and not the initial fixture commit.
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base B']);
        $baseB = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $prepared = $worktrees->prepare(86, 861);
        $path = $prepared['path'];
        self::assertSame($baseB, $prepared['base_head'], 'The worktree must be created from base B.');

        // `origin/master` gains merge history: a side branch from the initial commit carries a foreign
        // commit `X` that is neither an ancestor nor a descendant of B, and it is merged into master.
        $this->git($this->repository, ['checkout', '-q', '-b', 'side', $this->baseHead]);
        file_put_contents($this->repository.'/side.txt', "side\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', 'Side X']);
        $sideX = $this->git($this->repository, ['rev-parse', 'HEAD']);
        $this->git($this->repository, ['checkout', '-q', 'master']);
        $this->git($this->repository, ['merge', '--no-ff', '-q', '-m', 'Merge side', 'side']);
        $this->pushOriginMaster();

        // The engine resets the branch onto the side-line commit X and commits its coder work on top. X is
        // an ancestor of `origin/master`, but B is not an ancestor of X, so the advance must refuse (the
        // base would otherwise move backwards/sideways and silently drop B).
        $this->git($path, ['reset', '--hard', $sideX]);
        file_put_contents($path.'/coder.txt', "coder\n");
        $worktrees->commit($path, '#861: implement');

        self::assertNull(
            $worktrees->advancedFastForwardBase($prepared['branch'], $prepared['base_head'], 'master'),
            'A reset onto a side-line commit that does not contain the recorded base must not advance.',
        );
    }

    public function testAdvancedFastForwardBaseRejectsAnInterleavedRange(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(84, 841);
        $path = $prepared['path'];
        $worktrees->commit($path, '#841: implement');

        // A foreign commit after a coder commit is an interleaved range, not a continuous foreign prefix
        // at the base: the advance refuses and reconcile() rejects it.
        file_put_contents($path.'/foreign.txt', "foreign\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', '#841: interleaved foreign']);

        self::assertNull(
            $worktrees->advancedFastForwardBase($prepared['branch'], $prepared['base_head'], 'master'),
            'An interleaved foreign/coder range must not be advanced.',
        );
    }

    public function testMergeBaseNoCommitAbortsAStaleMergeAndReMerges(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(64, 640);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $worktrees->commit($path, '#640: implement');
        file_put_contents($this->repository.'/base.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base move']);
        $this->pushOriginMaster();

        // A non-conflicting merge is left staged (not committed) with MERGE_HEAD set.
        self::assertFalse($worktrees->mergeBaseNoCommit($path, 'master'), 'A non-conflicting merge reports no conflict.');

        // A crash before the commit leaves MERGE_HEAD set; a retry must abort the stale merge and re-merge
        // deterministically instead of dying with "you have not concluded your merge".
        self::assertFalse($worktrees->mergeBaseNoCommit($path, 'master'), 'A retry aborts and re-runs the deterministic merge.');

        // The worker then commits the two-parent merge.
        $commit = $worktrees->commit($path, '#640: resolve merge conflict with master', skipSecretScan: true);
        self::assertTrue($commit['committed']);
        self::assertSame(1, substr_count($this->git($path, ['log', '-1', '--format=%P']), ' '), 'The commit is a two-parent merge commit.');
    }

    public function testMergeCommitSkipsTheSecretScanOfTheBaseDelta(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(65, 650);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $worktrees->commit($path, '#650: implement');

        // The base introduces a token-like string. It was already scanned when the base commit was
        // published, and the conflict resolution only recombines existing lines, so the merge commit must
        // not re-scan the whole base delta (which would false-positive and reset away the merge).
        file_put_contents($this->repository.'/secret.txt', 'token = ghp_'.str_repeat('Ab3', 13)."\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base adds a token-like string']);
        // The controller fetches the base over HTTPS, never through the local pre-push hook, so the
        // simulation pushes with `--no-verify` (the token is the very thing under test).
        $this->git($this->repository, ['push', '-q', '--no-verify', 'origin', 'master']);

        $worktrees->mergeBaseNoCommit($path, 'master');
        $commit = $worktrees->commit($path, '#650: resolve merge conflict with master', skipSecretScan: true);

        self::assertTrue($commit['committed'], 'A base-commit token-like string must not false-positive the merge commit.');
        self::assertSame($this->git($path, ['rev-parse', 'origin/master']), $this->git($path, ['rev-parse', 'HEAD^2']));
    }

    public function testAssertMergeResolvedRejectsAnUnmergedPath(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(68, 680);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $worktrees->commit($path, '#680: implement');
        file_put_contents($this->repository.'/coder.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base changes coder.txt']);
        $this->pushOriginMaster();

        // The worker merges (conflict) and the engine leaves the file unmerged, never `git add`ing it.
        self::assertTrue($worktrees->mergeBaseNoCommit($path, 'master'), 'The merge must conflict.');
        $this->expectException(MergeConflictUnresolvable::class);
        $this->expectExceptionMessage('unmerged paths remain');
        $worktrees->assertMergeResolved($path);
    }

    public function testAssertMergeResolvedRejectsAStagedConflictMarker(): void
    {
        $this->seedOrigin();
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
        $prepared = $worktrees->prepare(69, 690);
        $path = $prepared['path'];
        file_put_contents($path.'/coder.txt', "coder\n");
        $worktrees->commit($path, '#690: implement');
        file_put_contents($this->repository.'/coder.txt', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Base changes coder.txt']);
        $this->pushOriginMaster();

        // The engine `git add`s the conflicted file without editing it, staging the markers verbatim.
        self::assertTrue($worktrees->mergeBaseNoCommit($path, 'master'), 'The merge must conflict.');
        $this->git($path, ['add', 'coder.txt']);
        $this->expectException(MergeConflictUnresolvable::class);
        $this->expectExceptionMessage('leftover conflict marker');
        $worktrees->assertMergeResolved($path);
    }

    public function testTrailerWithShellMetacharactersLandsVerbatimAndIsNotExecuted(): void
    {
        $marker = $this->root.'/metachar-executed';
        $entry = 'Evil $(touch '.$marker.') ; rm -rf /tmp/nonexistent <evil@example.test>';
        $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test', [$entry]);
        $prepared = $worktrees->prepare(25, 251);
        $path = $prepared['path'];
        file_put_contents($path.'/meta.txt', "meta\n");
        $worktrees->commit($path, '#251: implement');

        self::assertSame("#251: implement\n\nCo-authored-by: {$entry}", $this->git($path, ['log', '-1', '--format=%B']));
        self::assertFileDoesNotExist($marker, 'The trailer value must land verbatim, never be executed.');
        $reconciled = $worktrees->reconcile($path, $prepared['branch'], $prepared['base_head'], 251, 25);
        self::assertCount(1, $reconciled['commits'], 'The verbatim metacharacter trailer must pass verification.');
    }

    public function testPrepareMakesTheWorktreeGitDirGroupWritableOnCreate(): void
    {
        $previousUmask = umask(022);
        try {
            $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
            $prepared = $worktrees->prepare(70, 701);
            $path = $prepared['path'];
            self::assertTrue($prepared['created']);

            $gitDir = $this->git($path, ['rev-parse', '--absolute-git-dir']);
            self::assertDirectoryExists($gitDir);
            self::assertNotSame(0, fileperms($gitDir) & 0020, 'The worktree gitdir must be group-writable after prepare.');
        } finally {
            umask($previousUmask);
        }
    }

    public function testPrepareHealsTheWorktreeGitDirGroupWriteOnResume(): void
    {
        $previousUmask = umask(022);
        try {
            $worktrees = new Worktree($this->repository, $this->root.'/isolated', 'Coder Author', 'coder@example.test');
            $prepared = $worktrees->prepare(71, 711);
            $path = $prepared['path'];
            $gitDir = $this->git($path, ['rev-parse', '--absolute-git-dir']);

            // Simulate a worktree created before this fix: strip the group-write bit the chmod adds.
            $mode = fileperms($gitDir);
            chmod($gitDir, $mode & ~0020);

            $resumed = $worktrees->prepare(71, 711, $prepared['base_head']);
            self::assertFalse($resumed['created']);
            self::assertNotSame(0, fileperms($gitDir) & 0020, 'Resume must heal a pre-fix worktree gitdir to group-writable.');
        } finally {
            umask($previousUmask);
        }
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

    /**
     * Seed a local bare `origin` and point the managed repository's `origin` at it, pushing the current
     * `master`, so `origin/master` is present in the shared `.git` for `verifyMergeConflictResolution()`
     * to verify against (in production the controller pre-fetches this ref over HTTPS). A base move must
     * be pushed to this origin (see `pushOriginMaster()`) before verification.
     */
    private function seedOrigin(): void
    {
        $origin = $this->root.'/origin.git';
        $this->git($this->root, ['init', '--bare', '-q', $origin]);
        $this->git($this->repository, ['remote', 'add', 'origin', $origin]);
        $this->git($this->repository, ['push', '-q', '-u', 'origin', 'master']);
    }

    private function pushOriginMaster(): void
    {
        $this->git($this->repository, ['push', '-q', 'origin', 'master']);
    }

    /** @param list<string> $arguments */
    private function gitConfigOrEmpty(string $cwd, array $arguments): string
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        $result = Process::run(['git', ...$arguments], $cwd, 30, $environment);

        return $result['exit'] === 0 ? trim($result['stdout']) : '';
    }
}
