<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Config;
use GpsLab\WorkspaceAssistant\Env;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Config::class)]
final class ConfigTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-config-'.uniqid('', true);
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testCommitTrailersAreParsedIntoANameEmailList(): void
    {
        $config = $this->config('CODER_COMMIT_TRAILERS=Claude Code <noreply@anthropic.com>,Peter Gribanov <info@peter-gribanov.ru>');

        self::assertSame(['Claude Code <noreply@anthropic.com>', 'Peter Gribanov <info@peter-gribanov.ru>'], $config->commitTrailers);
    }

    public function testCommitTrailersDefaultToEmpty(): void
    {
        self::assertSame([], $this->config('')->commitTrailers);
    }

    public function testWhitespaceOnlyCommitTrailersYieldAnEmptyList(): void
    {
        self::assertSame([], $this->config("CODER_COMMIT_TRAILERS= ,\t,  ")->commitTrailers);
    }

    private function config(string $extra): Config
    {
        $file = $this->root.'/coder.env';
        file_put_contents($file, "REPO_PATH=/repo\nCODER_GIT_USER_NAME=Fixture\nCODER_GIT_USER_EMAIL=fixture@example.test\n".$extra);

        return Config::fromEnv(Env::load($file, true), '/base', $file);
    }
}
