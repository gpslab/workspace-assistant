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
}
