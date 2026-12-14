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

    public function testComputePrefersTheCheckSignatureOverTheClassAndErrorText(): void
    {
        self::assertSame(
            'composer stan exit 1',
            FailureSignature::compute('Local check failed: composer stan (exit 1).', 'code'),
        );
    }

    public function testComputeUsesTheClassAndFirstLineOfTheErrorText(): void
    {
        self::assertSame(
            'code some engine error',
            FailureSignature::compute("Some engine error.\nmore detail follows", 'code'),
        );
    }

    public function testComputeUsesOnlyTheFirstLineOfTheErrorText(): void
    {
        self::assertSame(
            'unknown first line',
            FailureSignature::compute("first line\nsecond line\nthird line", 'unknown'),
        );
    }

    public function testComputeFallsBackToTheErrorTextWhenThereIsNoClass(): void
    {
        self::assertSame('some engine error', FailureSignature::compute('Some engine error.', null));
    }

    public function testComputeFallsBackToTheClassWhenThereIsNoText(): void
    {
        self::assertSame('code', FailureSignature::compute('', 'code'));
    }

    public function testTheSignatureIsDeterministicNotTheDiagnosisWording(): void
    {
        // A repeated non-check failure must produce the same signature regardless of how the LLM words
        // its diagnosis, so the plateau rule can actually fire.
        self::assertSame(
            FailureSignature::compute('The coder engine failed.', 'code'),
            FailureSignature::compute('The coder engine failed.', 'code'),
        );
    }

    public function testTwoClassesWithDifferentSignaturesDiffer(): void
    {
        $one = FailureSignature::compute('Local check failed: composer stan (exit 1).', 'code');
        $two = FailureSignature::compute('Local check failed: composer cs:check (exit 1).', 'code');

        self::assertNotSame($one, $two, 'The same failure class with a different check must be a different signature.');
    }
}
