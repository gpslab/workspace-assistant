<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Env;

/**
 * Configured resource budgets and OS-headroom rules for the coder admission preflight.
 *
 * The one-worker setting is a concurrency limit only; these budgets are the resource limits.
 */
final readonly class ResourceBudget
{
    public function __construct(
        public int $minFreeMemoryBytes,
        public float $memoryHeadroomFraction,
        public float $maxCpuLoad,
        public int $minFreeDiskBytes,
        public float $diskHeadroomFraction,
        public float $diskHighWatermarkFraction,
    ) {
        if ($minFreeMemoryBytes < 0 || $minFreeDiskBytes < 0) {
            throw new \InvalidArgumentException('Coder resource budgets cannot be negative.');
        }
        if ($maxCpuLoad < 0.0) {
            throw new \InvalidArgumentException('The coder CPU load budget cannot be negative.');
        }
        self::assertFraction($memoryHeadroomFraction, 'memory headroom');
        self::assertFraction($diskHeadroomFraction, 'disk headroom');
        if ($diskHighWatermarkFraction <= 0.0 || $diskHighWatermarkFraction >= 1.0) {
            throw new \InvalidArgumentException('The coder disk high-watermark must be an exclusive fraction of one.');
        }
    }

    public static function fromEnv(Env $env): self
    {
        return new self(
            minFreeMemoryBytes: self::megabytes((string) $env->get('CODER_RESOURCE_MIN_FREE_MEMORY_MB', '512')),
            memoryHeadroomFraction: self::percent((string) $env->get('CODER_RESOURCE_MEMORY_HEADROOM_PERCENT', '10')),
            maxCpuLoad: (float) $env->get('CODER_RESOURCE_MAX_CPU_LOAD', '4.0'),
            minFreeDiskBytes: self::megabytes((string) $env->get('CODER_RESOURCE_MIN_FREE_DISK_MB', '1024')),
            diskHeadroomFraction: self::percent((string) $env->get('CODER_RESOURCE_DISK_HEADROOM_PERCENT', '5')),
            diskHighWatermarkFraction: self::percent((string) $env->get('CODER_RESOURCE_DISK_HIGH_WATERMARK_PERCENT', '90')),
        );
    }

    private static function assertFraction(float $value, string $name): void
    {
        if ($value < 0.0 || $value > 1.0) {
            throw new \InvalidArgumentException("The coder {$name} fraction must be between zero and one.");
        }
    }

    private static function percent(string $value): float
    {
        return (float) $value / 100.0;
    }

    private static function megabytes(string $value): int
    {
        return (int) round((float) $value * 1024 * 1024);
    }
}
