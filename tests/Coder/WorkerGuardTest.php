<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\WorkerGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WorkerGuard::class)]
final class WorkerGuardTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-guard-'.uniqid('', true);
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testCleanFileAndEnvironmentPass(): void
    {
        $envFile = $this->writeEnv("REPO_PATH=/repo\nCODER_GIT_USER_NAME=Fixture\n");

        self::assertSame([], WorkerGuard::offendingKeys($envFile, []));
        WorkerGuard::assertClean($envFile, []);
    }

    public function testGithubTokenKeyInFileIsRefused(): void
    {
        $envFile = $this->writeEnv("CODER_GITHUB_TOKEN=ghp_fixture\n");

        self::assertSame(['CODER_GITHUB_TOKEN'], WorkerGuard::offendingKeys($envFile, []));
        $this->assertRefused($envFile, [], 'CODER_GITHUB_TOKEN');
    }

    public function testAnyKeyEndingInGithubTokenIsRefused(): void
    {
        $envFile = $this->writeEnv("REPO_PATH=/repo\n");

        self::assertSame(['REVIEWER_GITHUB_TOKEN'], WorkerGuard::offendingKeys($envFile, ['REVIEWER_GITHUB_TOKEN' => 'x']));
        $this->assertRefused($envFile, ['REVIEWER_GITHUB_TOKEN' => 'x'], 'REVIEWER_GITHUB_TOKEN');
    }

    public function testGhTokenInEnvironmentIsRefused(): void
    {
        $envFile = $this->writeEnv("REPO_PATH=/repo\n");

        self::assertSame(['GH_TOKEN'], WorkerGuard::offendingKeys($envFile, ['GH_TOKEN' => 'x']));
        $this->assertRefused($envFile, ['GH_TOKEN' => 'x'], 'GH_TOKEN');
    }

    public function testForgeCredentialKeysSharedWithExecutionEnvironmentAreRefused(): void
    {
        $envFile = $this->writeEnv("REPO_PATH=/repo\n");

        foreach (['GITHUB_PAT', 'GH_ENTERPRISE_TOKEN', 'GITLAB_TOKEN', 'GIT_ASKPASS'] as $name) {
            self::assertContains($name, WorkerGuard::offendingKeys($envFile, [$name => 'x']), $name.' must be refused.');
        }
    }

    public function testNamespacedPatAndGhTokenFormsAreRefused(): void
    {
        $envFile = $this->writeEnv("REPO_PATH=/repo\n");

        foreach (['CODER_GH_TOKEN', 'REVIEWER_GITHUB_PAT', 'CODER_GITLAB_PAT'] as $name) {
            self::assertContains($name, WorkerGuard::offendingKeys($envFile, [$name => 'x']), $name.' must be refused.');
        }
    }

    public function testForgeCiContextVariablesAreNotRefused(): void
    {
        // GITHUB_EVENT_PATH shares the `_PAT` substring with `_PAT`, GITHUB_REF and GITHUB_SHA are
        // ordinary GitHub Actions context variables: none of them is a credential and none may be
        // refused, otherwise the worker cannot start inside a GitHub Actions run.
        $envFile = $this->writeEnv("REPO_PATH=/repo\n");

        foreach (['GITHUB_EVENT_PATH', 'GITHUB_REF', 'GITHUB_SHA'] as $name) {
            self::assertNotContains($name, WorkerGuard::offendingKeys($envFile, [$name => '/tmp/event.json']), $name.' must not be refused.');
        }
    }

    public function testSshAgentSocketInEnvironmentIsRefused(): void
    {
        $envFile = $this->writeEnv("REPO_PATH=/repo\n");

        self::assertSame(['SSH_AUTH_SOCK'], WorkerGuard::offendingKeys($envFile, ['SSH_AUTH_SOCK' => '/tmp/agent.sock']));
        $this->assertRefused($envFile, ['SSH_AUTH_SOCK' => '/tmp/agent.sock'], 'SSH_AUTH_SOCK');
    }

    public function testMissingEnvFileIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('coder env file was not found');
        WorkerGuard::offendingKeys($this->root.'/missing.env', []);
    }

    public function testExportedGithubTokenKeyInFileIsRefused(): void
    {
        $envFile = $this->writeEnv("export GH_TOKEN=ghp_fixture\n");

        self::assertSame(['GH_TOKEN'], WorkerGuard::offendingKeys($envFile, []));
    }

    // Positive controls: each guard below fails when the refusal is removed.

    public function testPositiveControlEveryGitHubTokenKeyFormIsRefused(): void
    {
        foreach (['GH_TOKEN', 'GITHUB_TOKEN', 'CODER_GITHUB_TOKEN', 'SOME_GITHUB_TOKEN'] as $name) {
            $envFile = $this->writeEnv("REPO_PATH=/repo\n");
            self::assertContains($name, WorkerGuard::offendingKeys($envFile, [$name => 'x']), $name.' must be refused.');
        }
    }

    /** @param array<string, string> $environment */
    private function assertRefused(string $envFile, array $environment, string $expectedKey): void
    {
        try {
            WorkerGuard::assertClean($envFile, $environment);
            self::fail('A forbidden credential key must refuse the worker start.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($expectedKey, $e->getMessage());
        }
    }

    private function writeEnv(string $contents): string
    {
        $path = $this->root.'/coder.env';
        file_put_contents($path, $contents);

        return $path;
    }
}
