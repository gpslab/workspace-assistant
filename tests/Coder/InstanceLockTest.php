<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\InstanceLock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InstanceLock::class)]
final class InstanceLockTest extends TestCase
{
    private string $root;
    private string $stateDir;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-instance-lock-'.uniqid('', true);
        $this->stateDir = $this->root.'/state';
        mkdir($this->stateDir, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testFirstInstanceAcquiresTheLock(): void
    {
        $lock = new InstanceLock($this->stateDir);

        self::assertTrue($lock->acquire());
        $lock->release();
    }

    public function testSecondInstanceIsRefusedWhileTheFirstHoldsTheLock(): void
    {
        $first = new InstanceLock($this->stateDir);
        $second = new InstanceLock($this->stateDir);

        self::assertTrue($first->acquire());
        self::assertFalse($second->acquire(), 'A second instance must be refused.');
        $first->release();
        $second->release();
    }

    public function testReleaseAllowsAFreshAcquire(): void
    {
        $first = new InstanceLock($this->stateDir);
        self::assertTrue($first->acquire());
        $first->release();

        $second = new InstanceLock($this->stateDir);
        self::assertTrue($second->acquire(), 'After release a fresh instance must acquire the lock.');
        $second->release();
    }

    // Positive control: fails when the non-blocking exclusivity is removed.

    public function testPositiveControlSecondAcquireIsNotAdvisory(): void
    {
        $first = new InstanceLock($this->stateDir);
        $second = new InstanceLock($this->stateDir);
        $first->acquire();

        // The lock is exclusive and non-blocking: the second acquire must return false, not block or succeed.
        self::assertFalse($second->acquire());
        $first->release();
        $second->release();
    }

    public function testDistinctSlotsDoNotContendOnTheSameLock(): void
    {
        $slotOne = new InstanceLock($this->stateDir, 1);
        $slotTwo = new InstanceLock($this->stateDir, 2);

        self::assertTrue($slotOne->acquire());
        self::assertTrue($slotTwo->acquire(), 'A second pool slot must acquire its own lock.');
        $slotOne->release();
        $slotTwo->release();
    }

    public function testSlotOneKeepsTheHistoricalLockPath(): void
    {
        self::assertSame($this->stateDir.'/coder-worker.lock', InstanceLock::path($this->stateDir, 1));
        self::assertSame($this->stateDir.'/coder-worker-2.lock', InstanceLock::path($this->stateDir, 2));
    }

    public function testANonPositiveSlotIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new InstanceLock($this->stateDir, 0);
    }
}
