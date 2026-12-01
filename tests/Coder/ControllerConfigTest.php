<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\ControllerConfig;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Env;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ControllerConfig::class)]
final class ControllerConfigTest extends TestCase
{
    public function testFromEnvReadsAndClampsBudgets(): void
    {
        $dir = sys_get_temp_dir().'/coder-controller-config-'.uniqid('', true);
        mkdir($dir);
        $path = $dir.'/.env';
        file_put_contents($path, "REPOSITORY_EXECUTORS=acme/repo:coder\nCODER_CONTROLLER_POLL_SECONDS=1\nCODER_CONTROLLER_TICK_BUDGET=0\nCODER_CONTROLLER_MAX_JOBS=0\nCODER_CONTROLLER_MAX_ATTEMPTS=0\n");
        try {
            $config = ControllerConfig::fromEnv(Env::load($path, true));
            self::assertSame(['acme/repo'], $config->routing->coderRepositories());
            self::assertSame(5, $config->pollSeconds, 'poll seconds is clamped to its minimum.');
            self::assertSame(1, $config->tickBudgetSeconds);
            self::assertSame(1, $config->maxJobs);
            self::assertSame(1, $config->maxAttempts);
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    public function testValidationRejectsNonPositiveBudgets(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ControllerConfig(new Routing(['acme/repo' => 'coder']), 0, 10, 2, 3, 300);
    }
}
