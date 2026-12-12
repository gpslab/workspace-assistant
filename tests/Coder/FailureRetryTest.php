<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\FailureRetry;
use GpsLab\WorkspaceAssistant\Coder\FailureRetryDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FailureRetry::class)]
#[CoversClass(FailureRetryDecision::class)]
final class FailureRetryTest extends TestCase
{
    public function testFirstAttemptRetries(): void
    {
        self::assertSame(
            FailureRetryDecision::RETRY,
            (new FailureRetry())->decide(null, 'composer stan exit 1', 0)->kind,
        );
    }

    public function testSameSignatureTwiceInARowIsAPlateau(): void
    {
        self::assertSame(
            FailureRetryDecision::PLATEAU,
            (new FailureRetry())->decide('composer stan exit 1', 'composer stan exit 1', 1)->kind,
        );
    }

    public function testDifferentSignatureIsNotAPlateauAndKeepsRetrying(): void
    {
        // The same class (code) with a different failing check must keep retrying, not stop.
        self::assertSame(
            FailureRetryDecision::RETRY,
            (new FailureRetry())->decide('composer stan exit 1', 'composer cs:check exit 1', 1)->kind,
        );
    }

    public function testDifferentSignaturesReachTheCeiling(): void
    {
        $retry = new FailureRetry(3);

        self::assertSame(FailureRetryDecision::RETRY, $retry->decide('a', 'b', 1)->kind);
        self::assertSame(FailureRetryDecision::RETRY, $retry->decide('b', 'c', 2)->kind);
        self::assertSame(FailureRetryDecision::CEILING, $retry->decide('c', 'd', 3)->kind);
    }

    public function testPlateauWinsOverTheCeiling(): void
    {
        self::assertSame(
            FailureRetryDecision::PLATEAU,
            (new FailureRetry(3))->decide('same', 'same', 3)->kind,
        );
    }

    public function testTheCeilingMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FailureRetry(0);
    }
}
