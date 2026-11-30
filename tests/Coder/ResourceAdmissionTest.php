<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\Coder\Config;
use GpsLab\WorkspaceAssistant\Coder\ResourceAdmission;
use GpsLab\WorkspaceAssistant\Coder\ResourceBudget;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Coder\SystemResources;
use GpsLab\WorkspaceAssistant\Coder\Worker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResourceAdmission::class)]
#[CoversClass(ResourceBudget::class)]
#[CoversClass(Worker::class)]
final class ResourceAdmissionTest extends TestCase
{
    private const int GB = 1024 * 1024 * 1024;
    private const int MB = 1024 * 1024;

    /** @var array<string, string> */
    private array $originalEnvironment = [];
    /** @var array<string, mixed> */
    private array $originalEnviron = [];
    /** @var array<string, mixed> */
    private array $originalServer = [];

    protected function setUp(): void
    {
        $this->originalEnvironment = getenv();
        $this->originalEnviron = $_ENV;
        $this->originalServer = $_SERVER;
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment();
    }

    /**
     * Constructing a Worker runs prepareTmpDir() and ExecutionEnvironment::apply(), which mutate the
     * process-wide environment (putenv, plus TMPDIR in $_ENV and $_SERVER). Restore every mutation so
     * no later test in the same PHPUnit process inherits a stale/deleted TMPDIR or the sanitized git
     * configuration.
     */
    private function restoreEnvironment(): void
    {
        /** @var array<string, string> $current */
        $current = getenv();
        foreach (array_diff_key($current, $this->originalEnvironment) as $name => $value) {
            putenv($name);
        }
        foreach ($this->originalEnvironment as $name => $value) {
            putenv($name.'='.$value);
        }
        $_ENV = $this->originalEnviron;
        $_SERVER = $this->originalServer;
    }

    public function testAdmitsWhenEveryBudgetAndHeadroomIsSatisfied(): void
    {
        $admission = new ResourceAdmission(
            self::resources(freeMemory: 10 * self::GB, totalMemory: 16 * self::GB, load: 1.0, freeDisk: 5 * self::GB, totalDisk: 10 * self::GB),
            self::budget(minFreeMemory: self::GB, memoryHeadroom: 0.05, maxCpuLoad: 2.0, minFreeDisk: self::GB, diskHeadroom: 0.05, diskHighWatermark: 0.9),
            '/scratch',
        );

        self::assertNull($admission->admit());
    }

    public function testRefusesWhenFreeRamIsBelowBudget(): void
    {
        $admission = new ResourceAdmission(
            self::resources(freeMemory: 512 * self::MB, totalMemory: 16 * self::GB),
            self::budget(minFreeMemory: self::GB),
            '/scratch',
        );

        self::assertStringContainsString('insufficient free RAM', (string) $admission->admit());
    }

    public function testRefusesWhenFreeRamIsBelowOsHeadroom(): void
    {
        $admission = new ResourceAdmission(
            self::resources(freeMemory: self::GB, totalMemory: 16 * self::GB),
            self::budget(memoryHeadroom: 0.2),
            '/scratch',
        );

        self::assertStringContainsString('RAM is below the OS headroom', (string) $admission->admit());
    }

    public function testRefusesWhenCpuLoadExceedsBudget(): void
    {
        $admission = new ResourceAdmission(
            self::resources(load: 5.0),
            self::budget(maxCpuLoad: 2.0),
            '/scratch',
        );

        self::assertStringContainsString('CPU load average', (string) $admission->admit());
    }

    public function testRefusesWhenFreeDiskIsBelowBudget(): void
    {
        $admission = new ResourceAdmission(
            self::resources(freeDisk: 512 * self::MB, totalDisk: 100 * self::GB),
            self::budget(minFreeDisk: self::GB),
            '/scratch',
        );

        self::assertStringContainsString('insufficient free disk', (string) $admission->admit());
    }

    public function testRefusesWhenFreeDiskIsBelowOsHeadroom(): void
    {
        $admission = new ResourceAdmission(
            self::resources(freeDisk: 2 * self::GB, totalDisk: 100 * self::GB),
            self::budget(diskHeadroom: 0.05),
            '/scratch',
        );

        self::assertStringContainsString('free disk is below the OS headroom', (string) $admission->admit());
    }

    public function testRefusesWhenDiskUsageIsAboveHighWatermark(): void
    {
        $admission = new ResourceAdmission(
            self::resources(freeDisk: 5 * self::GB, totalDisk: 100 * self::GB),
            self::budget(diskHighWatermark: 0.9),
            '/scratch',
        );

        self::assertStringContainsString('high-watermark', (string) $admission->admit());
    }

    public function testRefusedJobDoesNotStartAndStaysQueued(): void
    {
        $root = sys_get_temp_dir().'/coder-admission-'.uniqid('', true);
        $stateDir = $root.'/state';
        $worktreeDir = $root.'/worktrees';
        mkdir($worktreeDir, 0700, true);
        $store = new Store($stateDir);
        try {
            $config = new Config($root.'/repository', $stateDir, $worktreeDir, 'Fixture', 'fixture@example.test');
            // A single worker is a concurrency limit, never a substitute for the resource budgets.
            $store->registerWorker();
            $id = $store->enqueue('acme/repo', 'fixture', diagnostics: ['prompt' => 'Implement fixture']);
            $admission = new ResourceAdmission(
                self::resources(freeMemory: 512 * self::MB, totalMemory: 16 * self::GB),
                self::budget(minFreeMemory: self::GB),
                $root.'/tmp',
            );
            $worker = new Worker(
                $config,
                $store,
                fn (string $worktree): AgentRunner => throw new \RuntimeException('The refused job must never run an engine.'),
                admission: $admission,
            );

            self::assertNull($worker->runNext(), 'A resource refusal must not start a job.');
            self::assertSame(Store::QUEUED, $store->job($id)['state'] ?? null, 'A refused job must remain queued.');
        } finally {
            $store->disconnect();
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    public function testExpiredLeaseIsRecoveredEvenWhenAdmissionRefuses(): void
    {
        $root = sys_get_temp_dir().'/coder-admission-'.uniqid('', true);
        $stateDir = $root.'/state';
        $worktreeDir = $root.'/worktrees';
        mkdir($worktreeDir, 0700, true);
        $store = new Store($stateDir);
        try {
            $config = new Config($root.'/repository', $stateDir, $worktreeDir, 'Fixture', 'fixture@example.test');
            $workerId = $store->registerWorker(null, 100);
            $id = $store->enqueue('acme/repo', 'fixture', diagnostics: ['prompt' => 'Implement fixture'], now: 100);
            $lease = $store->assign($workerId, 1, 100);
            self::assertNotNull($lease);
            // The lease has already expired: recovery must reconcile it regardless of admission.
            self::assertSame([$id], $store->reconcileExpiredLeases(101));

            $admission = new ResourceAdmission(
                self::resources(freeMemory: 512 * self::MB, totalMemory: 16 * self::GB),
                self::budget(minFreeMemory: self::GB),
                $root.'/tmp',
            );
            $worker = new Worker(
                $config,
                $store,
                fn (string $worktree): AgentRunner => throw new \RuntimeException('A refused job must never run an engine.'),
                admission: $admission,
            );

            self::assertNull($worker->runNext(), 'A resource refusal must not start a job.');
            self::assertSame(Store::QUEUED, $store->job($id)['state'] ?? null, 'Recovery must requeue the expired lease even when admission refuses.');
        } finally {
            $store->disconnect();
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    public function testWorkerConstructionRestoresTheProcessEnvironment(): void
    {
        $originalTmp = getenv('TMPDIR');
        $originalGitConfigCount = getenv('GIT_CONFIG_COUNT');

        $root = sys_get_temp_dir().'/coder-env-restore-'.uniqid('', true);
        $stateDir = $root.'/state';
        $worktreeDir = $root.'/worktrees';
        mkdir($worktreeDir, 0700, true);
        $store = new Store($stateDir);
        $tmpDir = $root.'/coder-tmp';
        $config = new Config($root.'/repository', $stateDir, $worktreeDir, 'Fixture', 'fixture@example.test', tmpDir: $tmpDir);
        try {
            $worker = new Worker(
                $config,
                $store,
                fn (string $worktree): AgentRunner => throw new \RuntimeException('The environment-restore fixture must never run an engine.'),
            );
            // Positive controls: prepareTmpDir() exports the configured TMPDIR and
            // ExecutionEnvironment::apply() sanitizes the git configuration.
            self::assertSame($tmpDir, getenv('TMPDIR'));
            self::assertSame('2', getenv('GIT_CONFIG_COUNT'));
        } finally {
            $this->restoreEnvironment();
        }

        self::assertSame($originalTmp, getenv('TMPDIR'), 'TMPDIR must be restored after Worker construction.');
        self::assertSame($this->originalEnviron, $_ENV, '$_ENV must be restored after Worker construction.');
        self::assertSame($this->originalServer, $_SERVER, '$_SERVER must be restored after Worker construction.');
        self::assertSame($originalGitConfigCount, getenv('GIT_CONFIG_COUNT'), 'The sanitized git configuration must not leak into later tests.');
    }

    public function testBudgetRejectsHeadroomFractionOutsideZeroAndOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ResourceBudget(0, 1.5, 1.0, 0, 0.0, 0.5);
    }

    public function testBudgetRejectsHighWatermarkThatIsNotAnExclusiveFraction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ResourceBudget(0, 0.0, 1.0, 0, 0.0, 1.0);
    }

    private static function resources(
        int $freeMemory = 0,
        int $totalMemory = 0,
        float $load = 0.0,
        int $freeDisk = 0,
        int $totalDisk = 0,
    ): SystemResources {
        return new class($freeMemory, $totalMemory, $load, $freeDisk, $totalDisk) implements SystemResources {
            public function __construct(
                private int $freeMemory,
                private int $totalMemory,
                private float $load,
                private int $freeDisk,
                private int $totalDisk,
            ) {
            }

            public function freeMemoryBytes(): int
            {
                return $this->freeMemory;
            }

            public function totalMemoryBytes(): int
            {
                return $this->totalMemory;
            }

            public function loadAverage1(): float
            {
                return $this->load;
            }

            public function freeDiskBytes(string $path): int
            {
                return $this->freeDisk;
            }

            public function totalDiskBytes(string $path): int
            {
                return $this->totalDisk;
            }
        };
    }

    private static function budget(
        int $minFreeMemory = 0,
        float $memoryHeadroom = 0.0,
        float $maxCpuLoad = 100.0,
        int $minFreeDisk = 0,
        float $diskHeadroom = 0.0,
        float $diskHighWatermark = 0.99,
    ): ResourceBudget {
        return new ResourceBudget($minFreeMemory, $memoryHeadroom, $maxCpuLoad, $minFreeDisk, $diskHeadroom, $diskHighWatermark);
    }
}
