<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Review\ReviewMarker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewMarker::class)]
final class ReviewMarkerTest extends TestCase
{
    private const string SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testProducesAndParsesABoundMarker(): void
    {
        $marker = ReviewMarker::produce('run-1', self::SHA);

        self::assertSame('<!-- openronin:review run=run-1 sha='.self::SHA.' -->', $marker);
        self::assertSame(['run' => 'run-1', 'sha' => self::SHA], ReviewMarker::parse("Some body\n{$marker}\n"));
    }

    public function testValidateAcceptsTheExpectedRunAndSha(): void
    {
        self::assertNull(ReviewMarker::validate(ReviewMarker::produce('run-9', self::SHA), 'run-9', self::SHA));
    }

    public function testValidateRejectsAWrongRunId(): void
    {
        $error = ReviewMarker::validate(ReviewMarker::produce('run-1', self::SHA), 'run-2', self::SHA);

        self::assertNotNull($error);
        self::assertStringContainsString('run-1', $error);
    }

    public function testValidateRejectsAWrongSha(): void
    {
        $other = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        $error = ReviewMarker::validate(ReviewMarker::produce('run-1', $other), 'run-1', self::SHA);

        self::assertNotNull($error);
        self::assertStringContainsString($other, $error);
    }

    public function testParseRejectsAMissingOrRepeatedMarker(): void
    {
        self::assertNull(ReviewMarker::parse('no marker'));
        self::assertNull(ReviewMarker::parse(ReviewMarker::produce('a', self::SHA).' '.ReviewMarker::produce('b', self::SHA)));
        self::assertNull(ReviewMarker::parse('<!-- openronin:review run=x sha=not-a-sha -->'));
    }

    public function testMarkerOnlyIsNotEnoughWithoutMatchingRunAndSha(): void
    {
        // A copied marker from another run is rejected by validate even though parse() accepts it.
        $copied = ReviewMarker::produce('other-run', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');

        self::assertNotNull(ReviewMarker::validate($copied, 'run-1', self::SHA));
    }
}
