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
        $config = $this->config('CODER_COMMIT_TRAILERS=Jane Doe <jane@example.test>,John Smith <john@example.test>');

        self::assertSame(['Jane Doe <jane@example.test>', 'John Smith <john@example.test>'], $config->commitTrailers);
    }

    public function testCommitTrailersDefaultToEmpty(): void
    {
        self::assertSame([], $this->config('')->commitTrailers);
    }

    public function testWhitespaceOnlyCommitTrailersYieldAnEmptyList(): void
    {
        self::assertSame([], $this->config("CODER_COMMIT_TRAILERS= ,\t,  ")->commitTrailers);
    }

    public function testEngineDefaultsToClaude(): void
    {
        self::assertSame('claude', $this->config('')->engine);
    }

    public function testMaxRetriesDefaultsToThree(): void
    {
        self::assertSame(3, $this->config('')->maxRetries);
    }

    public function testMaxRetriesIsReadFromTheCoderEnv(): void
    {
        self::assertSame(5, $this->config('CODER_MAX_RETRIES=5')->maxRetries);
    }

    public function testMaxRetriesIsClampedToAtLeastOne(): void
    {
        self::assertSame(1, $this->config('CODER_MAX_RETRIES=0')->maxRetries);
    }

    public function testCoderEngineOverridesEngine(): void
    {
        self::assertSame('opencode', $this->config("ENGINE=claude\nCODER_ENGINE=opencode")->engine);
    }

    public function testEngineFallsBackToTheEngineKey(): void
    {
        self::assertSame('kimi', $this->config('ENGINE=kimi')->engine);
    }

    public function testInvalidCoderEngineIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid CODER_ENGINE=foo');

        $this->config('CODER_ENGINE=foo');
    }

    public function testInvalidEngineIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid ENGINE=foo');

        $this->config('ENGINE=foo');
    }

    public function testOpencodeKeysAreReadFromTheCoderEnv(): void
    {
        $config = $this->config("CODER_ENGINE=opencode\nOPENCODE_BIN=/usr/bin/opencode\nOPENCODE_MODEL=anthropic/sonnet");

        self::assertSame('/usr/bin/opencode', $config->opencodeBin);
        self::assertSame('anthropic/sonnet', $config->opencodeModel);
    }

    public function testKimiKeysAreReadFromTheCoderEnv(): void
    {
        $config = $this->config("CODER_ENGINE=kimi\nKIMI_BIN=/opt/kimi\nKIMI_HOME=/home/kimi\nKIMI_MODEL=k2");

        self::assertSame('/opt/kimi', $config->kimiBin);
        self::assertSame('/home/kimi', $config->kimiHome);
        self::assertSame('k2', $config->kimiModel);
    }

    public function testRelativeKimiHomeIsRejectedOnTheKimiEngine(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('KIMI_HOME=.kimi-code in coder env must be an absolute path');

        $this->config("CODER_ENGINE=kimi\nKIMI_HOME=.kimi-code");
    }

    public function testRelativeKimiHomeIsIgnoredOnOtherEngines(): void
    {
        $config = $this->config("CODER_ENGINE=opencode\nKIMI_HOME=.kimi-code");

        self::assertSame('.kimi-code', $config->kimiHome);
    }

    private function config(string $extra): Config
    {
        $file = $this->root.'/coder.env';
        file_put_contents($file, "REPO_PATH=/repo\nCODER_GIT_USER_NAME=Fixture\nCODER_GIT_USER_EMAIL=fixture@example.test\n".$extra);

        return Config::fromEnv(Env::load($file, true), '/base', $file);
    }
}
