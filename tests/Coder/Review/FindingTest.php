<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Review\Finding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Finding::class)]
final class FindingTest extends TestCase
{
    private const string A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testImmutableIdIsDerivedFromSourceTypeAndSourceId(): void
    {
        self::assertSame('review:42', Finding::immutableId(Finding::SOURCE_REVIEW, '42'));
        self::assertSame('review_comment:7', Finding::immutableId(Finding::SOURCE_REVIEW_COMMENT, '7'));
        self::assertSame('comment:99', Finding::immutableId(Finding::SOURCE_COMMENT, '99'));
    }

    public function testPositionalAliasesAreNotStandaloneIdentity(): void
    {
        self::assertTrue(Finding::isPositionalAlias('C1'));
        self::assertTrue(Finding::isPositionalAlias('C12'));
        self::assertFalse(Finding::isPositionalAlias('review:42'));
        self::assertFalse(Finding::isPositionalAlias('C'));
        self::assertFalse(Finding::isPositionalAlias('c1'));
    }

    public function testFindingPersistsEveryImmutableProvenanceField(): void
    {
        $finding = Finding::fromGitHub(
            Finding::SOURCE_REVIEW, '42', 'workspace-assistant-reviewer', "body\nline", 'src/a.php', 12, self::A, self::A, self::A,
        );

        self::assertSame('review:42', $finding->id);
        self::assertSame(Finding::SOURCE_REVIEW, $finding->sourceType);
        self::assertSame('42', $finding->sourceId);
        self::assertSame('workspace-assistant-reviewer', $finding->author);
        self::assertSame("body\nline", $finding->body);
        self::assertSame('src/a.php', $finding->path);
        self::assertSame(12, $finding->line);
        self::assertSame(self::A, $finding->commitId);
        self::assertSame(self::A, $finding->originalCommitId);
        self::assertFalse($finding->outdated);
        self::assertSame(self::A, $finding->collectedHead);
    }

    public function testFindingIsOutdatedWhenCollectedHeadMovedPastOriginalCommit(): void
    {
        $finding = Finding::fromGitHub(
            Finding::SOURCE_COMMENT, '5', 'reviewer', 'body', null, null, self::A, self::A, self::B,
        );

        self::assertTrue($finding->outdated);
        self::assertSame(self::B, $finding->collectedHead);
    }

    public function testRecollectedRebindsOriginalCommitAndOutdatedFlag(): void
    {
        $finding = Finding::fromGitHub(
            Finding::SOURCE_REVIEW_COMMENT, '8', 'reviewer', 'body', null, null, self::A, self::A, self::A,
        );
        $recollected = $finding->recollected(self::B, self::A);

        self::assertSame($finding->id, $recollected->id);
        self::assertTrue($recollected->outdated);
        self::assertSame(self::B, $recollected->collectedHead);
        self::assertSame(self::A, $recollected->originalCommitId);
    }

    public function testRoundTripsThroughArray(): void
    {
        $finding = Finding::fromGitHub(
            Finding::SOURCE_REVIEW, '3', 'reviewer', 'body', 'src/b.php', null, self::A, self::B, self::A,
        );

        self::assertEquals($finding, Finding::fromArray($finding->toArray()));
    }

    public function testRejectsANonImmutableId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('immutable id');
        new Finding('C1', Finding::SOURCE_REVIEW, '42', 'reviewer', 'body', null, null, self::A, self::A, false, self::A);
    }

    public function testRejectsAMalformedSha(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('commit_id');
        Finding::fromGitHub(Finding::SOURCE_REVIEW, '42', 'reviewer', 'body', null, null, 'not-a-sha', self::A, self::A);
    }

    public function testRejectsAnUnknownSourceType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('source type');
        Finding::immutableId('label', '42');
    }

    public function testRejectsANonNumericSourceId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('numeric GitHub id');
        Finding::immutableId(Finding::SOURCE_REVIEW, '42 -->');
    }

    public function testFromArrayRejectsMissingProvenance(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('original_commit_id');
        Finding::fromArray([
            'id' => 'review:1', 'source_type' => 'review', 'source_id' => '1', 'author' => 'r',
            'body' => 'b', 'commit_id' => self::A, 'collected_head' => self::A,
        ]);
    }
}
