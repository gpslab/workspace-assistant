<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Review;

use GpsLab\WorkspaceAssistant\Env;

/**
 * Bounded dispute/retry ceilings for standalone review feedback.
 *
 * Dispute rounds are tracked separately from reviewed commits: a dispute increments the job's durable
 * `dispute_count` (never `retry_count`, which tracks fresh author intake), and a reviewed commit is
 * recorded by its head SHA, so a repeated dispute without new evidence stops and escalates at the
 * configured ceiling instead of advancing the pull request automatically.
 */
final readonly class Config
{
    public const int MAX_DISPUTE_ROUNDS = 3;

    /** @param list<string> $trustedHumans explicitly allowlisted human logins (empty by default) */
    public function __construct(
        public int $maxDisputeRounds = 3,
        public array $trustedHumans = [],
    ) {
        if ($maxDisputeRounds < 0) {
            throw new \InvalidArgumentException('The coder review dispute ceiling cannot be negative.');
        }
        foreach ($trustedHumans as $login) {
            if (trim($login) === '') {
                throw new \InvalidArgumentException('A trusted human login cannot be empty.');
            }
        }
    }

    public static function fromEnv(Env $env): self
    {
        return new self(
            min(self::MAX_DISPUTE_ROUNDS, max(0, (int) $env->get('CODER_REVIEW_MAX_DISPUTE_ROUNDS', '3'))),
            array_values($env->list('CODER_REVIEW_TRUSTED_HUMANS')),
        );
    }
}
