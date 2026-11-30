<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/** Host resources read from /proc and the filesystem, without any external dependency. */
final readonly class LinuxSystemResources implements SystemResources
{
    public function freeMemoryBytes(): int
    {
        return self::meminfo('MemAvailable') ?? self::meminfo('MemFree') ?? 0;
    }

    public function totalMemoryBytes(): int
    {
        return self::meminfo('MemTotal') ?? 0;
    }

    public function loadAverage1(): float
    {
        $load = sys_getloadavg();

        return $load === false ? 0.0 : (float) $load[0];
    }

    public function freeDiskBytes(string $path): int
    {
        $free = @disk_free_space($path);

        return $free === false ? 0 : (int) $free;
    }

    public function totalDiskBytes(string $path): int
    {
        $total = @disk_total_space($path);

        return $total === false ? 0 : (int) $total;
    }

    /** @return int|null bytes (the kernel reports kilobytes) */
    private static function meminfo(string $key): ?int
    {
        $lines = @file('/proc/meminfo');
        if (!is_array($lines)) {
            return null;
        }
        foreach ($lines as $line) {
            if (!str_starts_with($line, $key.':')) {
                continue;
            }
            if (preg_match('/\d+/', $line, $match) !== 1) {
                return null;
            }

            return (int) $match[0] * 1024;
        }

        return null;
    }
}
