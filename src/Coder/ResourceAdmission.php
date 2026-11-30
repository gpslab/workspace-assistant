<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Preflight resource admission. It refuses to start a new coder job when a configured budget or
 * the OS-headroom rule is exhausted, returning an explicit, operator-visible refusal reason.
 */
final readonly class ResourceAdmission
{
    public function __construct(
        private SystemResources $resources,
        private ResourceBudget $budget,
        private string $scratchDirectory,
    ) {
    }

    /** @return string|null refusal reason, or null when the job is admitted */
    public function admit(): ?string
    {
        $freeMemory = $this->resources->freeMemoryBytes();
        if ($freeMemory < $this->budget->minFreeMemoryBytes) {
            return sprintf(
                'Coder admission refused: insufficient free RAM (%s bytes available, %s required).',
                number_format($freeMemory),
                number_format($this->budget->minFreeMemoryBytes),
            );
        }
        $totalMemory = $this->resources->totalMemoryBytes();
        $memoryFloor = (int) floor($totalMemory * $this->budget->memoryHeadroomFraction);
        if ($totalMemory > 0 && $freeMemory < $memoryFloor) {
            return sprintf(
                'Coder admission refused: free RAM is below the OS headroom (%s of %s bytes reserved).',
                number_format($memoryFloor),
                number_format($totalMemory),
            );
        }

        $load = $this->resources->loadAverage1();
        if ($load > $this->budget->maxCpuLoad) {
            return sprintf(
                'Coder admission refused: CPU load average %.2f exceeds the budget %.2f.',
                $load,
                $this->budget->maxCpuLoad,
            );
        }

        $freeDisk = $this->resources->freeDiskBytes($this->scratchDirectory);
        if ($freeDisk < $this->budget->minFreeDiskBytes) {
            return sprintf(
                'Coder admission refused: insufficient free disk on the scratch directory (%s bytes available, %s required).',
                number_format($freeDisk),
                number_format($this->budget->minFreeDiskBytes),
            );
        }
        $totalDisk = $this->resources->totalDiskBytes($this->scratchDirectory);
        $diskFloor = (int) floor($totalDisk * $this->budget->diskHeadroomFraction);
        if ($totalDisk > 0 && $freeDisk < $diskFloor) {
            return sprintf(
                'Coder admission refused: free disk is below the OS headroom (%s of %s bytes reserved).',
                number_format($diskFloor),
                number_format($totalDisk),
            );
        }
        if ($totalDisk > 0 && $freeDisk < (int) floor($totalDisk * (1.0 - $this->budget->diskHighWatermarkFraction))) {
            return sprintf(
                'Coder admission refused: scratch disk usage is above the %.0f%% high-watermark.',
                $this->budget->diskHighWatermarkFraction * 100.0,
            );
        }

        return null;
    }
}
