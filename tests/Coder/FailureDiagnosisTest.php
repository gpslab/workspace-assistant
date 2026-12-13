<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Diagnosis;
use GpsLab\WorkspaceAssistant\Coder\FailureDiagnosis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FailureDiagnosis::class)]
#[CoversClass(Diagnosis::class)]
final class FailureDiagnosisTest extends TestCase
{
    public function testPromptCarriesTheErrorAndDiagnostics(): void
    {
        $prompt = FailureDiagnosis::prompt('composer stan (exit 1)', ['phase' => 'engine']);

        self::assertStringContainsString('composer stan (exit 1)', $prompt);
        self::assertStringContainsString('"phase":"engine"', $prompt);
    }

    public function testRetryPromptCarriesTheReasonAndFixHint(): void
    {
        $prompt = FailureDiagnosis::retryPrompt('Implement the fixture', 'a missing import', 'add the import');

        self::assertStringStartsWith('Implement the fixture', $prompt);
        self::assertStringContainsString('a missing import', $prompt);
        self::assertStringContainsString('add the import', $prompt);
    }

    public function testRetryPromptOmitsEmptyReasonAndFixHint(): void
    {
        $prompt = FailureDiagnosis::retryPrompt('Implement the fixture', '', '');

        self::assertStringStartsWith('Implement the fixture', $prompt);
        self::assertStringNotContainsString('Failure reason:', $prompt);
        self::assertStringNotContainsString('Suggested fix:', $prompt);
    }

    public function testParseReadsReasonVerdictAndFix(): void
    {
        $diagnosis = FailureDiagnosis::parse("Reason: a missing import\nVerdict: retryable\nFix: add the import\n");

        self::assertNotNull($diagnosis);
        self::assertSame('a missing import', $diagnosis->reason);
        self::assertSame(Diagnosis::RETRYABLE, $diagnosis->verdict);
        self::assertSame('add the import', $diagnosis->fixHint);
    }

    public function testParseNormalizesTheNotRetryableVerdict(): void
    {
        $diagnosis = FailureDiagnosis::parse("Reason: cannot be fixed\nVerdict: not_retryable\nFix: none\n");

        self::assertNotNull($diagnosis);
        self::assertSame(Diagnosis::NOT_RETRYABLE, $diagnosis->verdict);
    }

    public function testParseAcceptsSpacedNotRetryable(): void
    {
        $diagnosis = FailureDiagnosis::parse("Reason: cannot be fixed\nVerdict: not retryable\nFix: none\n");

        self::assertNotNull($diagnosis);
        self::assertSame(Diagnosis::NOT_RETRYABLE, $diagnosis->verdict);
    }

    public function testParseFailsClosedOnAMissingReason(): void
    {
        self::assertNull(FailureDiagnosis::parse("Verdict: retryable\nFix: none\n"));
    }

    public function testParseFailsClosedOnAnUnknownVerdict(): void
    {
        self::assertNull(FailureDiagnosis::parse("Reason: something\nVerdict: maybe\nFix: none\n"));
    }

    public function testPromptStatesTheConcreteCodeChangeRule(): void
    {
        $prompt = FailureDiagnosis::prompt('composer stan (exit 1)', ['phase' => 'engine']);

        self::assertStringContainsString('a concrete code change', $prompt);
        self::assertStringContainsString('If you name a concrete code change in `Fix`, the verdict must be `retryable`.', $prompt);
        self::assertStringContainsString('`Verdict: not_retryable` means no code change can fix it', $prompt);
    }

    public function testParseReclassifiesNotRetryableWithAConcreteFixToRetryable(): void
    {
        $diagnosis = FailureDiagnosis::parse("Reason: type mismatch\nVerdict: not_retryable\nFix: correct the parameter and return type declarations\n");

        self::assertNotNull($diagnosis);
        self::assertSame(Diagnosis::RETRYABLE, $diagnosis->verdict, 'A named code change is a fix, so the verdict is retryable.');
        self::assertSame(Diagnosis::NOT_RETRYABLE, $diagnosis->originalVerdict, 'The raw verdict is preserved for observability.');
    }

    public function testParseReclassifiesAnUnrecognizedNonEmptyFixTowardRetry(): void
    {
        $diagnosis = FailureDiagnosis::parse("Reason: upstream bug\nVerdict: not_retryable\nFix: escalate to the author\n");

        self::assertNotNull($diagnosis);
        self::assertSame(Diagnosis::RETRYABLE, $diagnosis->verdict, 'A non-placeholder fix fails toward retry, never an unhandled state.');
        self::assertSame(Diagnosis::NOT_RETRYABLE, $diagnosis->originalVerdict);
    }

    public function testParseKeepsNotRetryableWithARefusalPlaceholderFix(): void
    {
        foreach (['none', 'n/a', 'not applicable', 'not needed', 'not possible', '-', '—'] as $fix) {
            $diagnosis = FailureDiagnosis::parse("Reason: needs a human decision\nVerdict: not_retryable\nFix: {$fix}\n");

            self::assertNotNull($diagnosis);
            self::assertSame(Diagnosis::NOT_RETRYABLE, $diagnosis->verdict, "Fix: {$fix} must stay not_retryable.");
            self::assertNull($diagnosis->originalVerdict, "Fix: {$fix} must not set an original verdict.");
        }
    }

    public function testParseKeepsNotRetryableWithAnEmptyFix(): void
    {
        $diagnosis = FailureDiagnosis::parse("Reason: needs a human decision\nVerdict: not_retryable\nFix: \n");

        self::assertNotNull($diagnosis);
        self::assertSame(Diagnosis::NOT_RETRYABLE, $diagnosis->verdict);
        self::assertNull($diagnosis->originalVerdict);
    }

    public function testParseKeepsNotRetryableWithAMissingFixLine(): void
    {
        $diagnosis = FailureDiagnosis::parse("Reason: needs a human decision\nVerdict: not_retryable\n");

        self::assertNotNull($diagnosis);
        self::assertSame(Diagnosis::NOT_RETRYABLE, $diagnosis->verdict);
        self::assertNull($diagnosis->originalVerdict);
    }

    public function testParseLeavesNoOriginalVerdictForARetryableVerdict(): void
    {
        $diagnosis = FailureDiagnosis::parse("Reason: a missing import\nVerdict: retryable\nFix: add the import\n");

        self::assertNotNull($diagnosis);
        self::assertSame(Diagnosis::RETRYABLE, $diagnosis->verdict);
        self::assertNull($diagnosis->originalVerdict);
    }
}
