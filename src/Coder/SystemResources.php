<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/** Read-only probe of the host resources the coder admission preflight inspects. */
interface SystemResources
{
    public function freeMemoryBytes(): int;

    public function totalMemoryBytes(): int;

    /** One-minute load average, or 0.0 when it cannot be read. */
    public function loadAverage1(): float;

    public function freeDiskBytes(string $path): int;

    public function totalDiskBytes(string $path): int;
}
