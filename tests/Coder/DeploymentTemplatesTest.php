<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\DeploymentTemplates;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeploymentTemplates::class)]
final class DeploymentTemplatesTest extends TestCase
{
    public function testCommittedTemplatesAreValid(): void
    {
        self::assertSame([], DeploymentTemplates::validateTemplates(), (string) json_encode(DeploymentTemplates::validateTemplates(), JSON_THROW_ON_ERROR));
    }

    public function testCoderEnvironmentCarriesNoGithubWriteCredential(): void
    {
        $environment = DeploymentTemplates::coderEnvironment();

        self::assertSame([], DeploymentTemplates::validateEnvironment($environment, 'coder'));
        self::assertStringNotContainsString('GH_TOKEN=', $environment);
        self::assertStringContainsString('CODER_GITHUB_LOGIN', $environment);
    }

    public function testCoderEnvironmentCarriesRepositoryAndStatePaths(): void
    {
        $environment = DeploymentTemplates::coderEnvironment();

        self::assertStringContainsString('REPO_PATH=__REPO_PATH__', $environment);
        self::assertStringContainsString('CODER_STATE_DIR=__CODER_STATE_DIR__', $environment);
    }

    public function testCoderUnitRunsTheWorkerCommandAndHasNoStaleM2Reference(): void
    {
        $unit = DeploymentTemplates::coderUnit();

        self::assertStringContainsString('bin/coder-worker.php', $unit);
        self::assertStringContainsString('__CODER_ENV_FILE__', $unit);
        self::assertStringNotContainsString('__CODER_WORKER_COMMAND__', $unit);
        self::assertStringNotContainsString('M2', $unit);
    }

    public function testCoderUnitRestartsOnFailure(): void
    {
        $unit = DeploymentTemplates::coderUnit();

        self::assertStringContainsString('Restart=on-failure', $unit);
        self::assertStringContainsString('RestartSec=', $unit);
    }

    public function testReviewerEnvironmentCarriesOnlyThePerRunReviewerCredential(): void
    {
        $environment = DeploymentTemplates::reviewerEnvironment();

        self::assertSame([], DeploymentTemplates::validateEnvironment($environment, 'reviewer'));
        self::assertStringContainsString('CODER_REVIEWER_GITHUB_TOKEN', $environment);
    }

    public function testUnitsAreDisabledByDefault(): void
    {
        foreach ([DeploymentTemplates::botUnit(), DeploymentTemplates::coderUnit()] as $unit) {
            self::assertSame([], DeploymentTemplates::validateUnit($unit));
            self::assertStringNotContainsString('WantedBy=', $unit);
        }
    }

    public function testDropInSetsEnforceableCpuQuotaAndMemoryMax(): void
    {
        $dropIn = DeploymentTemplates::resourceDropIn();

        self::assertStringContainsString('CPUQuota=', $dropIn);
        self::assertStringContainsString('MemoryMax=', $dropIn);
    }

    public function testTemplatesContainNoRealSecret(): void
    {
        foreach (DeploymentTemplates::validateTemplates() as $error) {
            self::assertStringNotContainsString('real credential', $error);
        }
        self::assertStringNotContainsString('ghp_', DeploymentTemplates::botUnit().DeploymentTemplates::coderUnit());
    }

    // Positive controls: each guard below must fail when the corresponding protection is removed.

    public function testUnitValidatorRejectsAutoStart(): void
    {
        self::assertNotSame([], DeploymentTemplates::validateUnit("[Unit]\nDescription=x\n[Install]\nWantedBy=multi-user.target\n"));
    }

    public function testDropInValidatorRequiresCpuQuotaAndMemoryMax(): void
    {
        $errors = DeploymentTemplates::validateDropIn("[Service]\n");
        self::assertStringContainsString('CPUQuota', (string) json_encode($errors, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('MemoryMax', (string) json_encode($errors, JSON_THROW_ON_ERROR));
    }

    public function testEnvironmentValidatorRejectsCoderWriteCredentialLeak(): void
    {
        self::assertNotSame([], DeploymentTemplates::validateEnvironment("CODER_GITHUB_TOKEN=__X__\n", 'coder'));
    }

    public function testEnvironmentValidatorRejectsReviewerCarryingTheCoderCredential(): void
    {
        self::assertNotSame([], DeploymentTemplates::validateEnvironment("CODER_REVIEWER_GITHUB_TOKEN=__R__\nCODER_GITHUB_TOKEN=__C__\n", 'reviewer'));
    }

    public function testEnvironmentValidatorRejectsGlobalCredentialSwitching(): void
    {
        self::assertNotSame([], DeploymentTemplates::validateEnvironment("GH_TOKEN=__X__\n", 'reviewer'));
        self::assertNotSame([], DeploymentTemplates::validateEnvironment("GH_CONFIG_DIR=__X__\n", 'reviewer'));
    }

    public function testEnvironmentValidatorRejectsARealSecret(): void
    {
        self::assertNotSame([], DeploymentTemplates::validateEnvironment("CODER_GITHUB_TOKEN=ghp_notARealToken\n", 'coder'));
    }
}
