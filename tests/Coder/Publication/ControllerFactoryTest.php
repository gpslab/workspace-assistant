<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Publication\ControllerFactory;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Env;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ControllerFactory::class)]
final class ControllerFactoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-controller-factory-'.uniqid('', true);
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    /** @return array{env:Env, store:Store, transport:FakeGithubTransport} */
    private function context(): array
    {
        $envFile = $this->root.'/coder.env';
        file_put_contents($envFile, implode("\n", [
            'CODER_INTAKE_AUTHOR=peter',
            'CODER_REVIEWER_GITHUB_LOGIN=reviewer',
            'CODER_REVIEWER_GITHUB_TOKEN=reviewer-token',
            'CODER_GITHUB_LOGIN=coder',
            'CODER_GITHUB_TOKEN=coder-token',
        ])."\n");
        $transport = new FakeGithubTransport();
        $transport->actors = ['reviewer-token' => 'reviewer', 'coder-token' => 'coder'];

        return ['env' => Env::load($envFile, true), 'store' => new Store($this->root.'/coder-state'), 'transport' => $transport];
    }

    /** @param array{env:Env, store:Store, transport:FakeGithubTransport} $context */
    private function capability(array $context): string
    {
        $controllers = ControllerFactory::fromEnv(
            $context['env'], $context['store'], 'acme/repo', $this->root.'/state', $this->root.'/worktrees', $context['transport'],
        );

        return $controllers['ci']->rerunCapability();
    }

    public function testWorkflowScopeResolvesToCan(): void
    {
        $context = $this->context();
        $context['transport']->selfScopes = ['coder' => ['repo', 'workflow']];

        self::assertSame(CiController::RERUN_CAN, $this->capability($context));
    }

    public function testMissingWorkflowScopeResolvesToCannot(): void
    {
        $context = $this->context();
        $context['transport']->selfScopes = ['coder' => ['repo']];

        self::assertSame(CiController::RERUN_CANNOT, $this->capability($context));
    }

    public function testProbeFailureResolvesToUnknownAndStillBuildsTheLane(): void
    {
        $context = $this->context();
        $context['transport']->crashBefore = 'self_scopes';

        $controllers = ControllerFactory::fromEnv(
            $context['env'], $context['store'], 'acme/repo', $this->root.'/state', $this->root.'/worktrees', $context['transport'],
        );

        // The probe is non-fatal: `fromEnv()` still returns the full lane (it did not throw) and the
        // composed CiController reports the fallback `unknown` capability.
        self::assertSame(CiController::RERUN_UNKNOWN, $controllers['ci']->rerunCapability());
    }
}
