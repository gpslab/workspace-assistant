<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Kimi;

/**
 * The Kimi subscription's rolling usage window: how its limit message reads and how long the
 * window is.
 *
 * The window limit is a `provider.api_error` whose `name` is `APIProviderQuotaExhaustedError` —
 * the same name a true balance exhaustion carries — and differs from it only by the message
 * text ("N-hour usage limit" / "… window ends"). The message names no concrete reset time, so
 * the pause horizon is the first moment the window was seen plus its length
 * ({@see \GpsLab\WorkspaceAssistant\JobRunner}).
 */
final class KimiLimit
{
    /** Kimi's known rolling window, when the message names no length (5 hours). */
    public const int DEFAULT_WINDOW_SEC = 5 * 3600;

    /**
     * Whether the message names the window limit — the word "window" (the rolling window) or an
     * "N-hour usage limit" phrase — as opposed to a true balance exhaustion ("exceeded your
     * current quota"). A bare "usage limit" without a duration is the long-term "monthly usage
     * limit", which is not a window. The match is on the window phrases only, never on the bare
     * words "quota" / "rate limit".
     */
    public static function isWindowMessage(?string $message): bool
    {
        if ($message === null) {
            return false;
        }

        return preg_match('/\bwindow\b/i', $message) === 1
            || (preg_match('/usage limit/i', $message) === 1
                && preg_match('/\d+\s*-?\s*hours?\b/i', $message) === 1);
    }

    /**
     * The length of the window (seconds) the message names: `N-hour` → N hours; the default when
     * the message names no length; null when there is no message text at all (nothing to parse).
     */
    public static function windowSeconds(?string $message): ?int
    {
        if ($message === null || trim($message) === '') {
            return null;
        }

        if (preg_match('/(\d+)\s*-?\s*hours?\b/i', $message, $m) === 1) {
            $hours = (int) $m[1];
            if ($hours > 0) {
                return $hours * 3600;
            }
        }

        return self::DEFAULT_WINDOW_SEC;
    }
}
