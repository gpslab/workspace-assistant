<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\FixRunPrompt;
use GpsLab\WorkspaceAssistant\Coder\Review\Finding;
use GpsLab\WorkspaceAssistant\Coder\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FixRunPrompt::class)]
final class FixRunPromptTest extends TestCase
{
    private const string SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $dir;
    private Store $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/coder-fix-run-prompt-'.uniqid('', true);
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

    public function testCiPromptIsBuiltFromStoredClassificationEvidence(): void
    {
        $job = ['id' => 1, 'issue_number' => 7, 'fix_run_evidence' => ['kind' => FixRunPrompt::KIND_CI]];
        $diagnostics = [
            'ci' => [
                'classification' => 'regression',
                'head' => self::SHA,
                'check' => ['name' => 'ci', 'conclusion' => 'failure'],
            ],
        ];

        $prompt = FixRunPrompt::build($this->store, $job, $diagnostics);

        self::assertStringContainsString('regression', $prompt);
        self::assertStringContainsString(self::SHA, $prompt);
        self::assertStringContainsString('ci', $prompt);
        self::assertStringContainsString('#7: <short description of what this commit does>', $prompt);
    }

    public function testFindingPromptReferencesImmutableIdsNotArbitraryText(): void
    {
        $id = $this->store->enqueue('example/repo', 'coder/one');
        $finding = Finding::fromGitHub(
            Finding::SOURCE_REVIEW, '42', 'reviewer', 'The loop condition is inverted.', 'src/loop.php', 3,
            self::SHA, self::SHA, self::SHA,
        );
        $this->store->recordFindings($id, [$finding]);

        $prompt = FixRunPrompt::build($this->store, [
            'id' => $id,
            'issue_number' => 7,
            'fix_run_evidence' => ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
        ], []);

        self::assertStringContainsString('review:42', $prompt);
        self::assertStringContainsString('The loop condition is inverted.', $prompt);
        self::assertStringContainsString('src/loop.php:3', $prompt);
        self::assertStringContainsString('#7: <short description of what this commit does>', $prompt);
    }

    public function testMergeConflictPromptResolvesMarkersNotReMergeWithWorkerSubject(): void
    {
        $prompt = FixRunPrompt::build($this->store, [
            'id' => 1,
            'issue_number' => 7,
            'fix_run_evidence' => [
                'kind' => FixRunPrompt::KIND_MERGE_CONFLICT,
                'base_ref' => 'master',
                'head' => self::SHA,
            ],
        ], []);

        self::assertStringContainsString('merge conflict', $prompt);
        self::assertStringContainsString('git merge --no-commit', $prompt);
        self::assertStringContainsString('never rebase', strtolower($prompt));
        self::assertStringContainsString('#7: resolve merge conflict with master', $prompt);
        self::assertStringContainsString('already holds the merge state', $prompt);
        self::assertStringContainsString('git rebase', $prompt);
        self::assertStringContainsString('git squash', $prompt);
        self::assertStringContainsString('git reset', $prompt);
        self::assertStringContainsString('git add', $prompt);
        self::assertStringContainsString(self::SHA, $prompt);
        self::assertStringNotContainsString('git fetch origin', $prompt, 'The controller pre-fetches the base; the engine must not fetch it.');
        self::assertStringContainsString('over HTTPS', $prompt);
        // The worker owns the merge commit, so the engine is never told to commit it.
        self::assertStringNotContainsString('Commit each change', $prompt);
    }

    public function testCiAndFindingPromptsForbidUpdatingTheBranch(): void
    {
        $ci = FixRunPrompt::build($this->store, [
            'id' => 1,
            'issue_number' => 7,
            'fix_run_evidence' => ['kind' => FixRunPrompt::KIND_CI],
        ], ['ci' => ['classification' => 'regression', 'head' => self::SHA, 'check' => ['name' => 'ci', 'conclusion' => 'failure']]]);
        self::assertStringContainsString('Do not merge, rebase, squash, reset or otherwise update the branch', $ci);

        $id = $this->store->enqueue('example/repo', 'coder/one');
        $finding = Finding::fromGitHub(
            Finding::SOURCE_REVIEW, '42', 'reviewer', 'The loop condition is inverted.', 'src/loop.php', 3,
            self::SHA, self::SHA, self::SHA,
        );
        $this->store->recordFindings($id, [$finding]);
        $findingPrompt = FixRunPrompt::build($this->store, [
            'id' => $id,
            'issue_number' => 7,
            'fix_run_evidence' => ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
        ], []);
        self::assertStringContainsString('Do not merge, rebase, squash, reset or otherwise update the branch', $findingPrompt);
    }

    public function testFindingPromptRejectsAnUnrecordedFindingId(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not recorded');
        FixRunPrompt::build($this->store, [
            'id' => 999,
            'fix_run_evidence' => ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => ['review:42']],
        ], []);
    }

    public function testMissingEvidenceKindIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('requires stored CI, finding, merge-conflict or epic evidence');
        FixRunPrompt::build($this->store, ['id' => 1, 'fix_run_evidence' => []], []);
    }

    public function testEpicPromptIsBuiltFromTheStoredEpicEvidence(): void
    {
        $prompt = FixRunPrompt::build($this->store, [
            'id' => 1,
            'issue_number' => 7,
            'fix_run_evidence' => ['kind' => 'epic', 'head' => self::SHA, 'epic' => 'ship-it'],
        ], []);

        self::assertStringContainsString('epic hot review requested changes', $prompt);
        self::assertStringContainsString(self::SHA, $prompt);
        self::assertStringContainsString('ship-it', $prompt);
        self::assertStringContainsString('#7: <short description of what this commit does>', $prompt);
        self::assertStringContainsString('targeted checks', $prompt);
    }
}
