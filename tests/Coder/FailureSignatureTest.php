<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\FailureSignature;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FailureSignature::class)]
final class FailureSignatureTest extends TestCase
{
    public function testLocalCheckExtractsTheCheckNameAndExitCode(): void
    {
        self::assertSame('composer stan exit 1', FailureSignature::localCheck('Local check failed: composer stan (exit 1).'));
    }

    public function testLocalCheckNormalizesCaseAndWhitespace(): void
    {
        self::assertSame(
            'composer test -- --filter=fixturetest exit 7',
            FailureSignature::localCheck('Local check failed: Composer test -- --filter=FixtureTest   (exit 7).'),
        );
    }

    public function testLocalCheckReturnsNullForANonCheckError(): void
    {
        self::assertNull(FailureSignature::localCheck('The coder engine failed for some other reason.'));
    }

    public function testComputePrefersTheCheckSignatureOverTheDiagnosis(): void
    {
        self::assertSame(
            'composer stan exit 1',
            FailureSignature::compute('Local check failed: composer stan (exit 1).', 'a different diagnosis reason'),
        );
    }

    public function testComputeUsesTheNormalizedDiagnosisWhenThereIsNoCheck(): void
    {
        self::assertSame('missing semicolon', FailureSignature::compute('Some engine error.', 'Missing semicolon.'));
    }

    public function testComputeFallsBackToTheNormalizedErrorText(): void
    {
        self::assertSame('some engine error', FailureSignature::compute('Some engine error.', null));
    }

    public function testTwoClassesWithDifferentSignaturesDiffer(): void
    {
        $one = FailureSignature::compute('Local check failed: composer stan (exit 1).', null);
        $two = FailureSignature::compute('Local check failed: composer cs:check (exit 1).', null);

        self::assertNotSame($one, $two, 'The same failure class with a different check must be a different signature.');
    }
}
