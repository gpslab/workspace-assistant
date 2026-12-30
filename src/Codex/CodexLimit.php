<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

use GpsLab\WorkspaceAssistant\ClaudeErrorText;

/**
 * Classification of a Codex error into the limit class of {@see ClaudeErrorText::foreignLimit()}.
 *
 * `rate` pauses the queue (a transient rate or context limit), `quota` does not (waiting does not
 * refill a plan quota, so it is non-retryable). null means not a limit.
 *
 * The plan/quota-limit error is matched BEFORE the rate-limit wording: its message may carry the
 * words "rate limit" while naming the plan, and pausing the queue would never clear it. Its exact
 * string is captured on the first occurrence — it cannot be probed without exhausting the plan — and
 * the match is on the "plan" and limit/usage wording so a plan limit is never retried as a transient
 * rate limit.
 */
final class CodexLimit
{
    /**
     * @return 'rate'|'quota'|null
     */
    public static function classify(?string $error, ClaudeErrorText $claudeErrorText): ?string
    {
        if ($error === null || trim($error) === '') {
            return null;
        }

        if (self::isPlanQuota($error)) {
            return 'quota';
        }

        // The shared foreign-provider text classifier answers the transient rate/context limits
        // ("429", "rate limit") and the balance wording ("quota", "balance", "insufficient").
        return $claudeErrorText->foreignLimit($error);
    }

    /** A plan/quota-limit error: non-retryable, whatever transient "rate limit" wording it carries. */
    private static function isPlanQuota(string $error): bool
    {
        if (preg_match('/\b(?:quota|balance|insufficient)\b/i', $error) === 1) {
            return true;
        }

        return preg_match('/\bplan\b/i', $error) === 1
            && preg_match('/\b(?:limit|usage|exhausted|reached)\b/i', $error) === 1;
    }
}
