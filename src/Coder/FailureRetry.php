<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * The bounded resume-retry rule for a diagnosed `code`/`unknown` failure.
 *
 * It compares normalized {@see FailureSignature} values (never the failure class): the same signature
 * twice in a row is a plateau and stops; different signatures keep retrying up to the configured
 * ceiling. The ceiling is a constructor parameter so a test can lower it without waiting for the
 * production default.
 */
final class FailureRetry
{
    public const int DEFAULT_MAX_RETRIES = 3;

    public function __construct(private readonly int $maxRetries = self::DEFAULT_MAX_RETRIES)
    {
        if ($maxRetries < 1) {
            throw new \InvalidArgumentException('The coder retry ceiling must be positive.');
        }
    }

    /**
     * @param string|null $previousSignature the signature of the immediately previous attempt, when any
     * @param int         $retriesDone       the number of retries already performed (prior attempts)
     */
    public function decide(?string $previousSignature, string $signature, int $retriesDone): FailureRetryDecision
    {
        if ($previousSignature !== null && $previousSignature === $signature) {
            return new FailureRetryDecision(FailureRetryDecision::PLATEAU);
        }
        if ($retriesDone >= $this->maxRetries) {
            return new FailureRetryDecision(FailureRetryDecision::CEILING);
        }

        return new FailureRetryDecision(FailureRetryDecision::RETRY);
    }
}
