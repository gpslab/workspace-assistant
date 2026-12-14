<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Ci;

use GpsLab\WorkspaceAssistant\Coder\Ci\Config;
use GpsLab\WorkspaceAssistant\Env;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Config::class)]
final class ConfigTest extends TestCase
{
    public function testDefaults(): void
    {
        $config = new Config();

        self::assertSame(2, $config->infrastructureReruns);
        self::assertSame(1, $config->flakyReruns);
        self::assertSame(3, $config->totalReruns);
        self::assertSame([300, 900], $config->rerunBackoffSeconds);
        self::assertSame(7200, $config->pendingWaitSeconds);
        self::assertSame(3, $config->conflictResolveAttempts);
    }

    public function testFromEnvDefaults(): void
    {
        $config = Config::fromEnv($this->env([]));

        self::assertSame(2, $config->infrastructureReruns);
        self::assertSame(1, $config->flakyReruns);
        self::assertSame(3, $config->totalReruns);
        self::assertSame([300, 900], $config->rerunBackoffSeconds);
        self::assertSame(7200, $config->pendingWaitSeconds);
        self::assertSame(3, $config->conflictResolveAttempts);
    }

    public function testOverridesAreClampedToHardMaximums(): void
    {
        $config = Config::fromEnv($this->env([
            'CODER_CI_INFRASTRUCTURE_RERUNS' => '99',
            'CODER_CI_FLAKY_RERUNS' => '99',
            'CODER_CI_TOTAL_RERUNS' => '99',
            'CODER_CI_RERUN_BACKOFF_SECONDS' => '99999,99999',
            'CODER_CI_PENDING_WAIT_SECONDS' => '999999',
            'CODER_CI_CONFLICT_RESOLVE_ATTEMPTS' => '99',
        ]));

        self::assertSame(Config::MAX_INFRASTRUCTURE_RERUNS, $config->infrastructureReruns);
        self::assertSame(Config::MAX_FLAKY_RERUNS, $config->flakyReruns);
        self::assertSame(Config::MAX_TOTAL_RERUNS, $config->totalReruns);
        self::assertSame([Config::MAX_RERUN_BACKOFF_SECONDS, Config::MAX_RERUN_BACKOFF_SECONDS], $config->rerunBackoffSeconds);
        self::assertSame(Config::MAX_PENDING_WAIT_SECONDS, $config->pendingWaitSeconds);
        self::assertSame(Config::MAX_CONFLICT_RESOLVE_ATTEMPTS, $config->conflictResolveAttempts);
    }

    public function testNegativeOverridesAreClampedToZero(): void
    {
        $config = Config::fromEnv($this->env([
            'CODER_CI_INFRASTRUCTURE_RERUNS' => '-5',
            'CODER_CI_FLAKY_RERUNS' => '-5',
            'CODER_CI_TOTAL_RERUNS' => '-5',
            'CODER_CI_RERUN_BACKOFF_SECONDS' => '-5,-5',
            'CODER_CI_PENDING_WAIT_SECONDS' => '-5',
            'CODER_CI_CONFLICT_RESOLVE_ATTEMPTS' => '-5',
        ]));

        self::assertSame(0, $config->infrastructureReruns);
        self::assertSame(0, $config->flakyReruns);
        self::assertSame(0, $config->totalReruns);
        self::assertSame([0, 0], $config->rerunBackoffSeconds);
        self::assertSame(0, $config->pendingWaitSeconds);
        self::assertSame(0, $config->conflictResolveAttempts);
    }

    public function testNegativeConstructorValueRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Config(infrastructureReruns: -1);
    }

    /** @param array<string, string> $values */
    private function env(array $values): Env
    {
        $file = tempnam(sys_get_temp_dir(), 'ci-env');
        self::assertNotFalse($file);
        $content = '';
        foreach ($values as $key => $value) {
            $content .= $key.'='.$value."\n";
        }
        file_put_contents($file, $content);
        try {
            return Env::load($file, true);
        } finally {
            unlink($file);
        }
    }
}
