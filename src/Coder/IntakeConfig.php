<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Env;

/** Bounded, explicitly configured standalone issue intake. */
final readonly class IntakeConfig
{
    public function __construct(
        public Routing $routing = new Routing(),
        public string $trustedAuthor = '',
        public int $pollSeconds = 30,
        public int $tickBudgetSeconds = 30,
        public int $workBudget = 4,
        public int $requestTimeoutSeconds = 10,
        public string $baseBranch = 'master',
    ) {
        if ($pollSeconds < 1 || $tickBudgetSeconds < 1 || $workBudget < 1 || $requestTimeoutSeconds < 1) {
            throw new \InvalidArgumentException('Coder intake intervals, budgets and timeouts must be positive.');
        }
        if ($requestTimeoutSeconds > $tickBudgetSeconds) {
            throw new \InvalidArgumentException('CODER_INTAKE_REQUEST_TIMEOUT cannot exceed CODER_INTAKE_TICK_BUDGET.');
        }
        if ($routing->coderRepositories() !== [] && trim($trustedAuthor) === '') {
            throw new \InvalidArgumentException('CODER_INTAKE_AUTHOR is required when a repository is routed to coder.');
        }
    }

    public static function fromEnv(Env $env): self
    {
        $tickBudgetSeconds = max(1, (int) $env->get('CODER_INTAKE_TICK_BUDGET', '30'));
        // An unset timeout falls back to 10, but must never exceed a lowered tick budget or the
        // constructor rejects the configuration and the whole bot fails to start. Only the unset
        // fallback is capped; an explicit value is validated by the constructor as usual.
        $timeout = $env->get('CODER_INTAKE_REQUEST_TIMEOUT');
        $requestTimeoutSeconds = $timeout === null
            ? min($tickBudgetSeconds, 10)
            : max(1, (int) $timeout);

        return new self(
            routing: Routing::fromEnv($env),
            trustedAuthor: trim((string) $env->get('CODER_INTAKE_AUTHOR', '')),
            pollSeconds: max(5, (int) $env->get('CODER_INTAKE_POLL_SECONDS', '30')),
            tickBudgetSeconds: $tickBudgetSeconds,
            workBudget: min(100, max(1, (int) $env->get('CODER_INTAKE_WORK_BUDGET', '4'))),
            requestTimeoutSeconds: $requestTimeoutSeconds,
            baseBranch: Publication\Config::fromEnv($env)->baseBranch,
        );
    }
}
