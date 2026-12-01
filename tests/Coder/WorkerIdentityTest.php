<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Coder\WorkerIdentity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WorkerIdentity::class)]
#[CoversClass(Store::class)]
final class WorkerIdentityTest extends TestCase
{
    private string $root;
    private string $stateDir;
    private Store $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-worker-identity-'.uniqid('', true);
        $this->stateDir = $this->root.'/state';
        $this->store = new Store($this->stateDir);
    }

    protected function tearDown(): void
    {
        $this->store->disconnect();
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testSameIdentityIsReusedAcrossRestarts(): void
    {
        $identity = new WorkerIdentity($this->stateDir);
        $first = $identity->load($this->store, static fn (): int => 100);
        $second = $identity->load($this->store, static fn (): int => 200);

        self::assertSame($first, $second, 'Restarts must reuse the persisted worker identity.');
        self::assertCount(1, $this->store->workers(), 'No new worker row may be created per restart.');
    }

    public function testFirstLoadPersistsTheIdentityFile(): void
    {
        $identity = new WorkerIdentity($this->stateDir);
        $id = $identity->load($this->store);

        self::assertSame((string) $id, (string) file_get_contents(WorkerIdentity::path($this->stateDir)));
    }

    public function testCorruptIdentityFileIsReplacedWithAFreshIdentity(): void
    {
        file_put_contents(WorkerIdentity::path($this->stateDir), 'not-a-number');

        $identity = new WorkerIdentity($this->stateDir);
        $id = $identity->load($this->store);

        self::assertGreaterThan(0, $id);
        self::assertSame((string) $id, (string) file_get_contents(WorkerIdentity::path($this->stateDir)));
    }

    // Positive control: fails when the identity is not persisted (every load would allocate a new row).

    public function testPositiveControlReloadDoesNotCreateASecondRow(): void
    {
        $identity = new WorkerIdentity($this->stateDir);
        $identity->load($this->store);
        $identity->load($this->store);

        self::assertCount(1, $this->store->workers(), 'A second load must reuse the persisted row, not register another worker.');
    }
}
