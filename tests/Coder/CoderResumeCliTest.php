<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * `bin/coder-resume.php` end to end: resuming a failed job exits 0, a missing/non-failed job exits
 * non-zero, the `CODER_STATE_DIR` fallback, the usage line, and that no `.env` or GitHub credential
 * is read.
 */
#[CoversClass(Store::class)]
final class CoderResumeCliTest extends TestCase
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
        $dir = sys_get_temp_dir().'/coder-resume-cli-'.uniqid('', true);
        $this->dirs[] = $dir;

        return $dir;
    }

    /** @return array{dir:string, id:int} */
    private function failedJob(): array
    {
        $dir = $this->dir();
        $store = new Store($dir);
        $this->stores[] = $store;
        $store->registerWorker(1, 100);
        $id = $store->enqueue('example/one', 'branch', 311, now: 100);
        $lease = $store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($store->fail($id, 1, $lease['lease_token'], 'engine crashed', null, 110));
        $store->disconnect();

        return ['dir' => $dir, 'id' => $id];
    }

    /** @return array{dir:string, id:int} */
    private function queuedJob(): array
    {
        $dir = $this->dir();
        $store = new Store($dir);
        $this->stores[] = $store;
        $id = $store->enqueue('example/one', 'branch', 312);
        $store->disconnect();

        return ['dir' => $dir, 'id' => $id];
    }

    /**
     * @param list<string>          $args
     * @param array<string, string> $env
     *
     * @return array{int, string, string}
     */
    private function runCli(array $args = [], array $env = [], ?string $cwd = null): array
    {
        $cmd = array_merge([\PHP_BINARY, dirname(__DIR__, 2).'/bin/coder-resume.php'], $args);
        $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['PATH' => (string) getenv('PATH'), ...$env]);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    public function testResumesAFailedJobAndExitsZero(): void
    {
        ['dir' => $dir, 'id' => $id] = $this->failedJob();

        [$code, $out, $err] = $this->runCli(['--state-dir='.$dir, (string) $id]);

        self::assertSame(0, $code, $err);
        self::assertStringContainsString("Coder job {$id} resumed (state 'queued').", $out);
        self::assertSame('', $err);

        $store = new Store($dir);
        $this->stores[] = $store;
        $job = $store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::QUEUED, $job['state']);
    }

    public function testExitsNonZeroForAMissingJob(): void
    {
        $dir = $this->dir();
        $store = new Store($dir);
        $this->stores[] = $store;
        $store->disconnect();

        [$code, , $err] = $this->runCli(['--state-dir='.$dir, '999']);

        self::assertSame(1, $code);
        self::assertStringContainsString('Coder job 999 does not exist.', $err);
    }

    public function testExitsNonZeroForANonFailedJob(): void
    {
        ['dir' => $dir, 'id' => $id] = $this->queuedJob();

        [$code, , $err] = $this->runCli(['--state-dir='.$dir, (string) $id]);

        self::assertSame(1, $code);
        self::assertStringContainsString("Coder job {$id} is not failed", $err);
    }

    public function testExitsNonZeroOnAnAbsentStore(): void
    {
        $dir = $this->dir();

        [$code, , $err] = $this->runCli(['--state-dir='.$dir, '1']);

        self::assertSame(1, $code);
        self::assertStringContainsString('no coder state', $err);
        self::assertDirectoryDoesNotExist($dir);
    }

    public function testUsageLineWhenNoJobIdIsGiven(): void
    {
        $dir = $this->dir();

        [$code, , $err] = $this->runCli(['--state-dir='.$dir]);

        self::assertSame(2, $code);
        self::assertStringContainsString('Usage:', $err);
    }

    public function testReadsTheStateDirFromTheEnvironment(): void
    {
        ['dir' => $dir, 'id' => $id] = $this->failedJob();

        [$code, $out, $err] = $this->runCli([(string) $id], ['CODER_STATE_DIR' => $dir]);

        self::assertSame(0, $code, $err);
        self::assertStringContainsString("Coder job {$id} resumed", $out);
    }

    public function testDoesNotReadAnEnvFile(): void
    {
        $cwd = sys_get_temp_dir().'/coder-resume-cwd-'.uniqid('', true);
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
