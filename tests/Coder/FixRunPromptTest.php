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
        $this->expectExceptionMessage('requires stored CI or finding evidence');
        FixRunPrompt::build($this->store, ['id' => 1, 'fix_run_evidence' => []], []);
    }
}
