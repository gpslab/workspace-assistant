<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Env;

/**
 * Bounded standalone controller pass settings.
 *
 * The Bot loop is single-threaded and every GitHub call blocks it, so each pass is capped by a
 * job-count budget and a wall-clock budget. Leftover work resumes on the next pass through the
 * existing idempotency keys. A publication attempt is additionally bounded by a retry ceiling so a
 * transient failure can never loop a job forever.
 */
final readonly class ControllerConfig
{
    public function __construct(
        public Routing $routing = new Routing(),
        public int $pollSeconds = 30,
        public int $tickBudgetSeconds = 10,
        public int $maxJobs = 2,
        public int $maxAttempts = 3,
        public int $leaseSeconds = 300,
    ) {
        if ($pollSeconds < 1 || $tickBudgetSeconds < 1 || $maxJobs < 1 || $maxAttempts < 1 || $leaseSeconds < 1) {
            throw new \InvalidArgumentException('Coder controller intervals, budgets and ceilings must be positive.');
        }
    }

    public static function fromEnv(Env $env): self
    {
        return new self(
            routing: Routing::fromEnv($env),
            pollSeconds: max(5, (int) $env->get('CODER_CONTROLLER_POLL_SECONDS', '30')),
            tickBudgetSeconds: max(1, (int) $env->get('CODER_CONTROLLER_TICK_BUDGET', '10')),
            maxJobs: min(100, max(1, (int) $env->get('CODER_CONTROLLER_MAX_JOBS', '2'))),
            maxAttempts: max(1, (int) $env->get('CODER_CONTROLLER_MAX_ATTEMPTS', '3')),
            leaseSeconds: max(1, (int) $env->get('CODER_LEASE_SECONDS', '300')),
        );
    }
}
