<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * `bin/coder-status.php` end to end: the report on stdout, the exit codes for a missing/unreadable
 * store, the `CODER_STATE_DIR` fallback, the usage line, and that no `.env` or GitHub credential is
 * read.
 */
#[CoversClass(Store::class)]
final class CoderStatusCliTest extends TestCase
{
    /** @var list<Store> */
    private array $stores = [];

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->stores as $store) {
            $store->disconnect();
        }
        $this->stores = [];
        foreach ($this->dirs as $dir) {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        $this->dirs = [];
    }

    private function dir(): string
    {
        $dir = sys_get_temp_dir().'/coder-status-cli-'.uniqid('', true);
        $this->dirs[] = $dir;

        return $dir;
    }

    private function seededStore(): string
    {
        $dir = $this->dir();
        $store = new Store($dir);
        $this->stores[] = $store;
        $store->enqueue('example/one', 'branch', 311);
        $store->disconnect();

        return $dir;
    }

    /**
     * @param list<string>          $args
     * @param array<string, string> $env
     *
     * @return array{int, string, string}
     */
    private function runCli(array $args = [], array $env = [], ?string $cwd = null): array
    {
        $cmd = array_merge([\PHP_BINARY, dirname(__DIR__, 2).'/bin/coder-status.php'], $args);
        $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['PATH' => (string) getenv('PATH'), ...$env]);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    public function testPrintsTheReportAndExitsZero(): void
    {
        $dir = $this->seededStore();

        [$code, $out, $err] = $this->runCli(['--state-dir='.$dir]);

        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Coder status', $out);
        self::assertStringContainsString('example/one issue 311', $out);
        self::assertStringContainsString('Counts by state:', $out);
        self::assertSame('', $err);
    }

    public function testExitsNonZeroOnAnAbsentStore(): void
    {
        $dir = $this->dir();

        [$code, , $err] = $this->runCli(['--state-dir='.$dir]);

        self::assertSame(1, $code);
        self::assertStringContainsString('no coder state', $err);
        self::assertDirectoryDoesNotExist($dir);
    }

    public function testExitsNonZeroOnAnUnreadableStore(): void
    {
        $dir = $this->dir();
        mkdir($dir);
        file_put_contents($dir.'/coder.sqlite', 'not a database');

        [$code, , $err] = $this->runCli(['--state-dir='.$dir]);

        self::assertSame(1, $code);
        self::assertStringContainsString('coder state unreadable: ', $err);
    }

    public function testUsageLineWhenNoStateDirIsGiven(): void
    {
        [$code, , $err] = $this->runCli();

        self::assertSame(2, $code);
        self::assertStringContainsString('Usage:', $err);
    }

    public function testReadsTheStateDirFromTheEnvironment(): void
    {
        $dir = $this->seededStore();

        [$code, $out, $err] = $this->runCli([], ['CODER_STATE_DIR' => $dir]);

        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Coder status', $out);
        self::assertStringContainsString('example/one issue 311', $out);
    }

    public function testDoesNotReadAnEnvFile(): void
    {
        $cwd = sys_get_temp_dir().'/coder-status-cwd-'.uniqid('', true);
        mkdir($cwd);
        file_put_contents($cwd.'/.env', "CODER_STATE_DIR=/nonexistent\nBOT_TOKEN=secret\n");

        try {
            [$code, , $err] = $this->runCli([], [], $cwd);

            self::assertSame(2, $code);
            self::assertStringContainsString('Usage:', $err);
        } finally {
            unlink($cwd.'/.env');
            rmdir($cwd);
        }
    }
}
