<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Review\Config;
use GpsLab\WorkspaceAssistant\Env;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Config::class)]
final class ConfigTest extends TestCase
{
    public function testDefaults(): void
    {
        $config = new Config();

        self::assertSame(3, $config->maxDisputeRounds);
        self::assertSame([], $config->trustedHumans);
    }

    public function testDisputeCeilingIsClampedAndTrustedHumansAreParsed(): void
    {
        $config = Config::fromEnv($this->env([
            'CODER_REVIEW_MAX_DISPUTE_ROUNDS' => '99',
            'CODER_REVIEW_TRUSTED_HUMANS' => 'alice,bob',
        ]));

        self::assertSame(Config::MAX_DISPUTE_ROUNDS, $config->maxDisputeRounds);
        self::assertSame(['alice', 'bob'], $config->trustedHumans);
    }

    public function testDefaultsLeaveTrustedHumansEmpty(): void
    {
        $config = Config::fromEnv($this->env([]));

        self::assertSame(3, $config->maxDisputeRounds);
        self::assertSame([], $config->trustedHumans);
    }

    public function testRejectsANegativeDisputeCeiling(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Config(maxDisputeRounds: -1);
    }

    /** @param array<string, string> $values */
    private function env(array $values): Env
    {
        $file = tempnam(sys_get_temp_dir(), 'review-env');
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
