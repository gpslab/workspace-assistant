<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Ci;

use GpsLab\WorkspaceAssistant\Env;

/**
 * Bounded rerun/wait ceilings of the standalone coder CI controller.
 *
 * These are initial, unmeasured defaults. Environment overrides are clamped to the hard maximums in
 * code, so an operator cannot widen them past the documented ceilings.
 */
final readonly class Config
{
    public const int MAX_INFRASTRUCTURE_RERUNS = 2;
    public const int MAX_FLAKY_RERUNS = 1;
    public const int MAX_TOTAL_RERUNS = 3;
    public const int MAX_RERUN_BACKOFF_SECONDS = 3600;
    public const int MAX_PENDING_WAIT_SECONDS = 7200;
    public const int MAX_CONFLICT_RESOLVE_ATTEMPTS = 5;

    /**
     * @param list<int> $rerunBackoffSeconds backoff before each rerun, measured from the failed check's `completed_at`
     */
    public function __construct(
        public int $infrastructureReruns = 2,
        public int $flakyReruns = 1,
        public int $totalReruns = 3,
        public array $rerunBackoffSeconds = [300, 900],
        public int $pendingWaitSeconds = 7200,
        public int $conflictResolveAttempts = 3,
    ) {
        foreach ([
            'infrastructureReruns' => $infrastructureReruns,
            'flakyReruns' => $flakyReruns,
            'totalReruns' => $totalReruns,
            'pendingWaitSeconds' => $pendingWaitSeconds,
            'conflictResolveAttempts' => $conflictResolveAttempts,
        ] as $name => $value) {
            if ($value < 0) {
                throw new \InvalidArgumentException("Coder CI {$name} cannot be negative.");
            }
        }
        foreach ($rerunBackoffSeconds as $backoff) {
            if ($backoff < 0) {
                throw new \InvalidArgumentException('A coder CI rerun backoff cannot be negative.');
            }
        }
    }

    public static function fromEnv(Env $env): self
    {
        $backoff = array_values(array_map(
            static fn (string $seconds): int => min(self::MAX_RERUN_BACKOFF_SECONDS, max(0, (int) $seconds)),
            $env->list('CODER_CI_RERUN_BACKOFF_SECONDS', '300,900'),
        ));

        return new self(
            min(self::MAX_INFRASTRUCTURE_RERUNS, max(0, (int) $env->get('CODER_CI_INFRASTRUCTURE_RERUNS', '2'))),
            min(self::MAX_FLAKY_RERUNS, max(0, (int) $env->get('CODER_CI_FLAKY_RERUNS', '1'))),
            min(self::MAX_TOTAL_RERUNS, max(0, (int) $env->get('CODER_CI_TOTAL_RERUNS', '3'))),
            $backoff === [] ? [300, 900] : $backoff,
            min(self::MAX_PENDING_WAIT_SECONDS, max(0, (int) $env->get('CODER_CI_PENDING_WAIT_SECONDS', '7200'))),
            min(self::MAX_CONFLICT_RESOLVE_ATTEMPTS, max(0, (int) $env->get('CODER_CI_CONFLICT_RESOLVE_ATTEMPTS', '3'))),
        );
    }
}
