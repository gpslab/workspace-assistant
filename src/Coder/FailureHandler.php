<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Config as BotConfig;
use GpsLab\WorkspaceAssistant\Kimi\KimiLimit;

/**
 * The rule layer: maps a classified {@see Failure} to a {@see FailureAction} without ever invoking an
 * LLM. The `quota`/`window`/`long_limit`/`rate`/`environmental` classes are all handled by fixed rules
 * (terminal, park or self-heal); only `code`/`unknown` fall through to `DIAGNOSE`.
 *
 * The tunables are constructor parameters so a test can lower a ceiling (the "after N consecutive
 * rate" threshold) without waiting for the production defaults.
 */
final class FailureHandler
{
    public const int RATE_NOTIFY_AFTER = 3;
    public const int RATE_COOLDOWN_SEC = 300;
    /** Ceiling on consecutive rate parks: after this many the job escalates instead of parking forever. */
    public const int RATE_PARK_CEILING = 10;
    public const int WINDOW_RETRY_SEC = 1800;
    public const int WINDOW_FALLBACK_SEC = 3600;
    /** Cooldown between retries of a transient forge (SSH authentication) failure. */
    public const int FORGE_COOLDOWN_SEC = 300;
    /** Ceiling on consecutive forge parks: after this many the job escalates instead of parking forever. */
    public const int FORGE_PARK_CEILING = 10;

    public function __construct(
        private readonly int $rateNotifyAfter = self::RATE_NOTIFY_AFTER,
        private readonly int $rateCooldownSeconds = self::RATE_COOLDOWN_SEC,
        private readonly int $rateParkCeiling = self::RATE_PARK_CEILING,
        private readonly int $windowRetrySeconds = self::WINDOW_RETRY_SEC,
        private readonly int $windowFallbackSeconds = self::WINDOW_FALLBACK_SEC,
        private readonly int $forgeParkCeiling = self::FORGE_PARK_CEILING,
    ) {
    }

    /**
     * @param array<string, mixed> $state the persisted failure state (`diagnostics.failure`)
     */
    public function action(Failure $failure, string $engine, ?int $now = null, array $state = []): FailureAction
    {
        $now ??= time();

        return match ($failure->class) {
            Failure::QUOTA => new FailureAction(
                FailureAction::TERMINAL,
                reason: 'budget_exhausted',
                humanReason: 'Provider quota/budget exhausted — top up the balance to resume.',
                notifyKind: Failure::QUOTA,
            ),
            Failure::LONG_LIMIT => new FailureAction(
                FailureAction::TERMINAL,
                reason: 'long_term_limit',
                humanReason: 'Long-term provider limit exhausted (weekly/monthly).',
                notifyKind: Failure::LONG_LIMIT,
            ),
            Failure::WINDOW => $this->windowAction($failure, $engine, $now, $state),
            Failure::RATE => $this->rateAction($failure, $now, $state),
            Failure::ENVIRONMENTAL => new FailureAction(
                FailureAction::SELF_HEAL,
                state: ['self_healed' => (bool) ($state['self_healed'] ?? false)],
            ),
            Failure::FORGE => $this->forgeAction($now, $state),
            default => new FailureAction(FailureAction::DIAGNOSE),
        };
    }

    /**
     * @param array<string, mixed> $state
     */
    private function windowAction(Failure $failure, string $engine, int $now, array $state): FailureAction
    {
        if ($engine === BotConfig::DEFAULT_ENGINE_FINGERPRINT) {
            // Claude: the error text carries the reset moment; park until it (fallback pause otherwise).
            return new FailureAction(
                FailureAction::PARK,
                parkUntil: $failure->resetTimestamp ?? $now + $this->windowFallbackSeconds,
            );
        }

        // Kimi: no reset timestamp. Park for the retry interval, repeating until the rolling window
        // elapses (windowSec from the first-seen error); persisting past that point is not a transient
        // window, so the job escalates instead of parking forever.
        $windowSeconds = $failure->windowSeconds ?? KimiLimit::DEFAULT_WINDOW_SEC;
        $firstSeen = (int) ($state['window_first_seen_at'] ?? $now);
        if ($now - $firstSeen >= $windowSeconds) {
            return new FailureAction(
                FailureAction::TERMINAL,
                reason: 'window_exhausted',
                humanReason: 'Rolling usage window did not reset in time.',
                notifyKind: Failure::WINDOW,
            );
        }

        return new FailureAction(
            FailureAction::PARK,
            parkUntil: $now + $this->windowRetrySeconds,
            state: ['window_first_seen_at' => $firstSeen, 'window_seconds' => $windowSeconds],
        );
    }

    /**
     * @param array<string, mixed> $state
     */
    private function rateAction(Failure $failure, int $now, array $state): FailureAction
    {
        $count = (int) ($state['rate_count'] ?? 0) + 1;
        // A rate limit is short-lived; persisting past the ceiling means it is not actually a rate
        // limit, so the job escalates instead of parking forever.
        if ($count >= $this->rateParkCeiling) {
            return new FailureAction(
                FailureAction::TERMINAL,
                reason: 'rate_limit_exhausted',
                humanReason: 'Repeatedly rate-limited (HTTP 429).',
                notifyKind: Failure::RATE,
            );
        }
        $parkUntil = $now + ($failure->retryAfterSeconds ?? $this->rateCooldownSeconds);

        return new FailureAction(
            FailureAction::PARK,
            parkUntil: $parkUntil,
            notifyKind: $count >= $this->rateNotifyAfter ? Failure::RATE : null,
            state: ['rate_count' => $count],
        );
    }

    /**
     * @param array<string, mixed> $state
     */
    private function forgeAction(int $now, array $state): FailureAction
    {
        $count = (int) ($state['forge_count'] ?? 0) + 1;
        // A transient forge (SSH authentication) failure is short-lived; persisting past the ceiling
        // means it is not actually transient, so the job escalates instead of parking forever.
        if ($count >= $this->forgeParkCeiling) {
            return new FailureAction(
                FailureAction::TERMINAL,
                reason: 'forge_failure_exhausted',
                humanReason: 'Could not authenticate to the forge after repeated retries.',
                notifyKind: Failure::FORGE,
            );
        }

        return new FailureAction(
            FailureAction::PARK,
            parkUntil: $now + self::FORGE_COOLDOWN_SEC,
            state: ['forge_count' => $count],
        );
    }
}
