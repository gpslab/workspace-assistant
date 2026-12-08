<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Ci;

use GpsLab\WorkspaceAssistant\Coder\Ci\BaseCheck;
use GpsLab\WorkspaceAssistant\Coder\Ci\Check;
use GpsLab\WorkspaceAssistant\Coder\Ci\CheckClassifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CheckClassifier::class)]
#[CoversClass(Check::class)]
#[CoversClass(BaseCheck::class)]
final class CheckClassifierTest extends TestCase
{
    /** @return iterable<string, array{?string, bool}> */
    public static function greenConclusions(): iterable
    {
        foreach (CheckClassifier::GREEN_CONCLUSIONS as $conclusion) {
            yield $conclusion => [$conclusion, true];
        }
        yield 'failure' => ['failure', false];
        yield 'cancelled' => ['cancelled', false];
        yield 'null' => [null, false];
        yield 'unknown' => ['unknown', false];
    }

    #[DataProvider('greenConclusions')]
    public function testIsGreen(?string $conclusion, bool $expected): void
    {
        self::assertSame($expected, (new CheckClassifier())->isGreen($conclusion));
    }

    /** @return iterable<string, array{string}> */
    public static function uncertainConclusions(): iterable
    {
        foreach (CheckClassifier::UNCERTAIN_CONCLUSIONS as $conclusion) {
            yield $conclusion => [$conclusion];
        }
    }

    #[DataProvider('uncertainConclusions')]
    public function testUncertainConclusionsAreUncertain(string $conclusion): void
    {
        self::assertSame(CheckClassifier::UNCERTAIN, $this->classify(conclusion: $conclusion));
    }

    /** @return iterable<string, array{string}> */
    public static function infrastructureConclusions(): iterable
    {
        foreach (CheckClassifier::INFRASTRUCTURE_CONCLUSIONS as $conclusion) {
            yield $conclusion => [$conclusion];
        }
    }

    #[DataProvider('infrastructureConclusions')]
    public function testInfrastructureConclusions(string $conclusion): void
    {
        self::assertSame(CheckClassifier::INFRASTRUCTURE, $this->classify(conclusion: $conclusion));
    }

    /** @return iterable<string, array{string}> */
    public static function runnerLossSignatures(): iterable
    {
        foreach (CheckClassifier::RUNNER_LOSS_SIGNATURES as $signature) {
            yield $signature => [$signature];
        }
    }

    #[DataProvider('runnerLossSignatures')]
    public function testFailureWithRunnerLossSignatureIsInfrastructure(string $signature): void
    {
        self::assertSame(CheckClassifier::INFRASTRUCTURE, $this->classify(annotations: ['The '.$signature.'.']));
    }

    public function testFailureWithoutRunnerLossSignatureIsNotInfrastructure(): void
    {
        self::assertSame(CheckClassifier::REGRESSION, $this->classify(annotations: ['no space left on device']));
    }

    public function testUnknownConclusionIsUncertain(): void
    {
        self::assertSame(CheckClassifier::UNCERTAIN, $this->classify(conclusion: 'unknown_conclusion'));
    }

    public function testCancelledIsUncertainNotInfrastructure(): void
    {
        // `cancelled` is a cancel-in-progress artifact, not a rerun-able infrastructure failure.
        self::assertSame(CheckClassifier::UNCERTAIN, $this->classify(conclusion: 'cancelled'));
    }

    public function testEmptyCheckNameIsUncertain(): void
    {
        self::assertSame(CheckClassifier::UNCERTAIN, $this->classify(name: ''));
    }

    public function testEmptyAppSlugIsUncertain(): void
    {
        self::assertSame(CheckClassifier::UNCERTAIN, $this->classify(appSlug: ''));
    }

    public function testActionsCheckWithoutWorkflowNameIsUncertain(): void
    {
        self::assertSame(CheckClassifier::UNCERTAIN, $this->classify(workflowName: null));
    }

    public function testUnreadableAnnotationsAreUncertain(): void
    {
        self::assertSame(CheckClassifier::UNCERTAIN, $this->classify(annotations: null));
    }

    public function testUnreadableWorkflowRunIsUncertain(): void
    {
        self::assertSame(CheckClassifier::UNCERTAIN, $this->classify(workflowRunStatus: null));
    }

    public function testMatchingBaseFailureIsBaseFailure(): void
    {
        self::assertSame(CheckClassifier::BASE_FAILURE, $this->classify(base: new BaseCheck('failure', 'completed')));
    }

    public function testDifferentIdentityConclusionIsFlaky(): void
    {
        self::assertSame(CheckClassifier::FLAKY, $this->classify(identityConclusions: ['success']));
    }

    public function testSameIdentityConclusionIsNotFlaky(): void
    {
        self::assertSame(CheckClassifier::REGRESSION, $this->classify(identityConclusions: ['failure']));
    }

    public function testGreenBaseIsRegression(): void
    {
        self::assertSame(CheckClassifier::REGRESSION, $this->classify(base: new BaseCheck('success', 'completed')));
    }

    public function testAbsentBaseIsRegression(): void
    {
        self::assertSame(CheckClassifier::REGRESSION, $this->classify(base: null));
    }

    public function testPendingBaseIsBasePending(): void
    {
        self::assertSame(CheckClassifier::BASE_PENDING, $this->classify(base: new BaseCheck(null, 'in_progress')));
    }

    /**
     * @param list<string>|null $annotations
     * @param list<string|null> $identityConclusions
     */
    private function classify(
        ?string $conclusion = 'failure',
        string $name = 'ci',
        string $appSlug = CheckClassifier::ACTIONS_APP_SLUG,
        ?string $workflowName = 'CI',
        ?string $workflowRunStatus = 'completed',
        ?array $annotations = [],
        array $identityConclusions = [],
        ?BaseCheck $base = null,
    ): string {
        $check = new Check(
            1, $name, $appSlug, $conclusion, 'completed',
            10, $workflowName, $workflowRunStatus, 1, $identityConclusions, null,
        );

        return (new CheckClassifier())->classify($check, $base, $annotations);
    }
}
