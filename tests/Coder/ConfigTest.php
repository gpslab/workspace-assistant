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

    public function testBaseBranchDefaultsToMaster(): void
    {
        self::assertSame('master', $this->config('')->baseBranch);
    }

    public function testBaseBranchIsReadFromTheCoderEnv(): void
    {
        self::assertSame('main', $this->config('CODER_BASE_BRANCH=main')->baseBranch);
    }

    public function testWorkersDefaultsToOne(): void
    {
        self::assertSame(1, $this->config('')->workers);
    }

    public function testWorkersIsReadFromTheCoderEnvAndClampedToAtLeastOne(): void
    {
        self::assertSame(3, $this->config('CODER_WORKERS=3')->workers);
        self::assertSame(1, $this->config('CODER_WORKERS=0')->workers);
    }

    public function testPinnedBaseTimeoutDefaultsToFiveMinutes(): void
    {
        self::assertSame(300, $this->config('')->pinnedBaseTimeoutSeconds);
    }

    public function testPinnedBaseTimeoutIsReadFromTheCoderEnv(): void
    {
        self::assertSame(60, $this->config('CODER_PINNED_BASE_TIMEOUT_SECONDS=60')->pinnedBaseTimeoutSeconds);
    }

    public function testNonPositivePinnedBaseTimeoutIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CODER_PINNED_BASE_TIMEOUT_SECONDS must be a positive integer.');

        $this->config('CODER_PINNED_BASE_TIMEOUT_SECONDS=0');
    }

    public function testConcurrencyLimitsDefaultToUnlimited(): void
    {
        $config = $this->config('');

        self::assertNull($config->maxConcurrentJobs);
        self::assertNull($config->maxConcurrentJobsPerRepository);
    }

    public function testConcurrencyLimitsAreReadFromTheCoderEnv(): void
    {
        $config = $this->config("CODER_MAX_CONCURRENT_JOBS=3\nCODER_MAX_CONCURRENT_JOBS_PER_REPOSITORY=1");

        self::assertSame(3, $config->maxConcurrentJobs);
        self::assertSame(1, $config->maxConcurrentJobsPerRepository);
    }

    public function testEmptyConcurrencyLimitsAreUnlimited(): void
    {
        $config = $this->config("CODER_MAX_CONCURRENT_JOBS=\nCODER_MAX_CONCURRENT_JOBS_PER_REPOSITORY=");

        self::assertNull($config->maxConcurrentJobs);
        self::assertNull($config->maxConcurrentJobsPerRepository);
    }

    public function testNonNumericConcurrencyLimitIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CODER_MAX_CONCURRENT_JOBS must be a positive integer or empty.');

        $this->config('CODER_MAX_CONCURRENT_JOBS=3x');
    }

    public function testNonPositivePerRepositoryConcurrencyLimitIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CODER_MAX_CONCURRENT_JOBS_PER_REPOSITORY must be a positive integer or empty.');

        $this->config('CODER_MAX_CONCURRENT_JOBS_PER_REPOSITORY=0');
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

    public function testCodexKeysAreReadFromTheCoderEnv(): void
    {
        $config = $this->config("CODER_ENGINE=opencode\nCODEX_BIN=/opt/codex\nCODEX_HOME=/home/codex\nCODEX_MODEL=gpt-5-codex");

        self::assertSame('/opt/codex', $config->codexBin);
        self::assertSame('/home/codex', $config->codexHome);
        self::assertSame('gpt-5-codex', $config->codexModel);
    }

    public function testCodexKeysDefaultToCodexAndEmpty(): void
    {
        $config = $this->config('');

        self::assertSame('codex', $config->codexBin);
        self::assertSame('', $config->codexHome);
        self::assertSame('', $config->codexModel);
    }

    public function testRelativeCodexHomeIsIgnoredOnNonCodexEngines(): void
    {
        $config = $this->config("CODER_ENGINE=opencode\nCODEX_HOME=.codex");

        self::assertSame('.codex', $config->codexHome);
    }

    public function testCodexEngineIsAcceptedViaTheCoderEngineKey(): void
    {
        self::assertSame('codex', $this->config('CODER_ENGINE=codex')->engine);
    }

    public function testCodexEngineIsAcceptedViaTheEngineKeyFallback(): void
    {
        self::assertSame('codex', $this->config('ENGINE=codex')->engine);
    }

    public function testCoderEngineWinsOverEngineForCodex(): void
    {
        self::assertSame('codex', $this->config("ENGINE=kimi\nCODER_ENGINE=codex")->engine);
    }

    public function testRelativeCodexHomeIsRejectedOnTheCodexEngine(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CODEX_HOME=.codex in coder env must be an absolute path');

        $this->config("CODER_ENGINE=codex\nCODEX_HOME=.codex");
    }

    public function testTmpRetentionAndPhpstanCapAreReadFromTheCoderEnv(): void
    {
        $config = $this->config("CODER_TMP_RETENTION_SECONDS=3600\nCODER_TMP_PHPSTAN_MAX_BYTES=1048576");

        self::assertSame(3600, $config->tmpRetentionSeconds);
        self::assertSame(1048576, $config->phpstanCacheMaxBytes);
    }

    public function testTmpRetentionAndPhpstanCapDefaultToOneDayAndHalfAGibibyte(): void
    {
        $config = $this->config('');

        self::assertSame(86400, $config->tmpRetentionSeconds);
        self::assertSame(536870912, $config->phpstanCacheMaxBytes);
    }

    public function testNonNumericTmpRetentionIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CODER_TMP_RETENTION_SECONDS must be a positive integer.');

        $this->config('CODER_TMP_RETENTION_SECONDS=1d');
    }

    public function testNonPositiveTmpRetentionIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CODER_TMP_RETENTION_SECONDS must be a positive integer.');

        $this->config('CODER_TMP_RETENTION_SECONDS=0');
    }

    public function testNonNumericPhpstanCapIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CODER_TMP_PHPSTAN_MAX_BYTES must be a positive integer.');

        $this->config('CODER_TMP_PHPSTAN_MAX_BYTES=512M');
    }

    public function testNonPositivePhpstanCapIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CODER_TMP_PHPSTAN_MAX_BYTES must be a positive integer.');

        $this->config('CODER_TMP_PHPSTAN_MAX_BYTES=0');
    }

    public function testCheckoutsDirDefaultsToASiblingOfRepoPath(): void
    {
        $file = $this->root.'/coder.env';
        file_put_contents($file, "REPO_PATH=/srv/repo\nCODER_GIT_USER_NAME=Fixture\nCODER_GIT_USER_EMAIL=fixture@example.test\n");

        self::assertSame('/srv/coder-checkouts', Config::fromEnv(Env::load($file, true), '/base', $file)->checkoutsDirectory());
    }

    public function testCheckoutsDirIsReadFromTheCoderEnv(): void
    {
        self::assertSame('/var/lib/coder-checkouts', $this->config('CODER_CHECKOUTS_DIR=/var/lib/coder-checkouts')->checkoutsDirectory());
    }

    public function testForgeRepoDefaultsToEmpty(): void
    {
        self::assertSame('', $this->config('')->forgeRepo);
    }

    public function testForgeRepoIsReadFromTheCoderEnv(): void
    {
        self::assertSame('acme/widget', $this->config('FORGE_REPO=acme/widget')->forgeRepo);
    }

    public function testGithubRepoIsADeprecatedAliasForForgeRepo(): void
    {
        self::assertSame('acme/widget', $this->config('GITHUB_REPO=acme/widget')->forgeRepo);
    }

    private function config(string $extra): Config
    {
        $file = $this->root.'/coder.env';
        file_put_contents($file, "REPO_PATH=/repo\nCODER_GIT_USER_NAME=Fixture\nCODER_GIT_USER_EMAIL=fixture@example.test\n".$extra);

        return Config::fromEnv(Env::load($file, true), '/base', $file);
    }
}
