<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Ci;

/** The matched base-SHA check. A null conclusion with a non-completed status is pending. */
final readonly class BaseCheck
{
    private const array FAILED_CONCLUSIONS = ['failure', 'cancelled', 'timed_out', 'startup_failure'];

    public function __construct(
        public ?string $conclusion,
        public string $status,
    ) {
    }

    public function failed(): bool
    {
        return $this->status === 'completed'
            && $this->conclusion !== null
            && in_array(strtolower($this->conclusion), self::FAILED_CONCLUSIONS, true);
    }
}
