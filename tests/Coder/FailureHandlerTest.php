<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Failure;
use GpsLab\WorkspaceAssistant\Coder\FailureAction;
use GpsLab\WorkspaceAssistant\Coder\FailureHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FailureHandler::class)]
#[CoversClass(FailureAction::class)]
final class FailureHandlerTest extends TestCase
{
    private function handler(int $notifyAfter = 3, int $cooldown = 300, int $windowRetry = 1800, int $parkCeiling = FailureHandler::RATE_PARK_CEILING, int $forgeParkCeiling = FailureHandler::FORGE_PARK_CEILING): FailureHandler
    {
        return new FailureHandler(
            rateNotifyAfter: $notifyAfter,
            rateCooldownSeconds: $cooldown,
            rateParkCeiling: $parkCeiling,
            windowRetrySeconds: $windowRetry,
            forgeParkCeiling: $forgeParkCeiling,
        );
    }

    public function testQuotaIsTerminalBudgetExhaustedWithANotification(): void
    {
        $action = $this->handler()->action(new Failure(Failure::QUOTA), 'opencode', 100);

        self::assertSame(FailureAction::TERMINAL, $action->kind);
        self::assertSame('budget_exhausted', $action->reason);
        self::assertSame(Failure::QUOTA, $action->notifyKind);
    }

    public function testLongLimitIsTerminalWithoutWaitOrRetry(): void
    {
        $action = $this->handler()->action(new Failure(Failure::LONG_LIMIT), 'kimi', 100);

        self::assertSame(FailureAction::TERMINAL, $action->kind);
        self::assertNull($action->parkUntil, 'A long-term limit must not park.');
        self::assertSame(Failure::LONG_LIMIT, $action->notifyKind);
    }

    public function testClaudeWindowParksUntilTheResetTimestamp(): void
    {
        $action = $this->handler()->action(new Failure(Failure::WINDOW, resetTimestamp: 500), 'claude', 100);

        self::assertSame(FailureAction::PARK, $action->kind);
        self::assertSame(500, $action->parkUntil);
        self::assertNull($action->notifyKind);
    }

    public function testClaudeWindowWithoutResetTimestampParksForTheFallback(): void
    {
        $action = $this->handler(windowRetry: 1800)->action(new Failure(Failure::WINDOW), 'claude', 100);

        self::assertSame(FailureAction::PARK, $action->kind);
        self::assertSame(100 + FailureHandler::WINDOW_FALLBACK_SEC, $action->parkUntil);
    }

    public function testKimiWindowParksThirtyMinutesAndRecordsTheWindow(): void
    {
        $action = $this->handler()->action(new Failure(Failure::WINDOW, windowSeconds: 5 * 3600), 'kimi', 100);

        self::assertSame(FailureAction::PARK, $action->kind);
        self::assertSame(100 + FailureHandler::WINDOW_RETRY_SEC, $action->parkUntil);
        self::assertSame(100, $action->state['window_first_seen_at']);
        self::assertSame(5 * 3600, $action->state['window_seconds']);
    }

    public function testKimiWindowKeepsTheFirstSeenTimeUntilTheWindowElapses(): void
    {
        $state = ['window_first_seen_at' => 100, 'window_seconds' => 5 * 3600];
        $within = $this->handler()->action(new Failure(Failure::WINDOW, windowSeconds: 5 * 3600), 'kimi', 200, $state);

        self::assertSame(FailureAction::PARK, $within->kind);
        self::assertSame(100, $within->state['window_first_seen_at'], 'A window not yet elapsed keeps its first-seen time.');

        // 5 hours elapsed and still window: escalate instead of parking forever.
        $elapsed = $this->handler()->action(new Failure(Failure::WINDOW, windowSeconds: 5 * 3600), 'kimi', 100 + 5 * 3600, $state);
        self::assertSame(FailureAction::TERMINAL, $elapsed->kind);
        self::assertSame('window_exhausted', $elapsed->reason);
        self::assertSame(Failure::WINDOW, $elapsed->notifyKind);
    }

    public function testRateEscalatesAfterTheParkCeiling(): void
    {
        $handler = $this->handler(parkCeiling: 10);
        $below = $handler->action(new Failure(Failure::RATE), 'opencode', 100, ['rate_count' => 8]);
        self::assertSame(FailureAction::PARK, $below->kind, 'Just below the ceiling the job still parks.');

        $at = $handler->action(new Failure(Failure::RATE), 'opencode', 100, ['rate_count' => 9]);
        self::assertSame(FailureAction::TERMINAL, $at->kind, 'At the ceiling the job escalates instead of parking forever.');
        self::assertSame('rate_limit_exhausted', $at->reason);
        self::assertSame(Failure::RATE, $at->notifyKind);
    }

    public function testRateParksForRetryAfterWhenTheEngineSurfacesIt(): void
    {
        $action = $this->handler()->action(new Failure(Failure::RATE, retryAfterSeconds: 42), 'opencode', 100);

        self::assertSame(FailureAction::PARK, $action->kind);
        self::assertSame(142, $action->parkUntil);
        self::assertNull($action->notifyKind, 'The first rate result never notifies.');
        self::assertSame(1, $action->state['rate_count']);
    }

    public function testRateParksForTheCooldownWithoutRetryAfter(): void
    {
        $action = $this->handler(cooldown: 300)->action(new Failure(Failure::RATE), 'opencode', 100);

        self::assertSame(FailureAction::PARK, $action->kind);
        self::assertSame(400, $action->parkUntil);
        self::assertNull($action->notifyKind);
    }

    public function testRateNotifiesOnlyAfterTheConsecutiveCeiling(): void
    {
        $handler = $this->handler(notifyAfter: 3);
        // The first result counts one and never notifies.
        self::assertNull($handler->action(new Failure(Failure::RATE), 'opencode', 100)->notifyKind);
        // The second result counts two and still never notifies.
        self::assertNull($handler->action(new Failure(Failure::RATE), 'opencode', 100, ['rate_count' => 1])->notifyKind);
        // The third consecutive result reaches the ceiling and notifies once.
        self::assertSame(Failure::RATE, $handler->action(new Failure(Failure::RATE), 'opencode', 100, ['rate_count' => 2])->notifyKind);
    }

    public function testEnvironmentalSelfHeals(): void
    {
        self::assertSame(FailureAction::SELF_HEAL, $this->handler()->action(new Failure(Failure::ENVIRONMENTAL), 'claude', 100)->kind);
    }

    public function testEnvironmentalCarriesTheSelfHealedFlagThroughTheState(): void
    {
        $action = $this->handler()->action(new Failure(Failure::ENVIRONMENTAL), 'claude', 100, ['self_healed' => true]);

        self::assertSame(FailureAction::SELF_HEAL, $action->kind);
        self::assertTrue($action->state['self_healed'], 'A second environmental failure must carry the prior self-heal marker.');
    }

    public function testForgeParksForTheCooldown(): void
    {
        $action = $this->handler()->action(new Failure(Failure::FORGE), 'claude', 100);

        self::assertSame(FailureAction::PARK, $action->kind);
        self::assertSame(100 + FailureHandler::FORGE_COOLDOWN_SEC, $action->parkUntil);
        self::assertNull($action->notifyKind);
        self::assertSame(1, $action->state['forge_count']);
    }

    public function testForgeEscalatesAfterTheParkCeiling(): void
    {
        $handler = $this->handler(forgeParkCeiling: 5);
        $action = $handler->action(new Failure(Failure::FORGE), 'claude', 100, ['forge_count' => 4]);

        self::assertSame(FailureAction::TERMINAL, $action->kind);
        self::assertSame('forge_failure_exhausted', $action->reason);
        self::assertSame(Failure::FORGE, $action->notifyKind);
    }

    public function testCodeAndUnknownDiagnose(): void
    {
        self::assertSame(FailureAction::DIAGNOSE, $this->handler()->action(new Failure(Failure::CODE), 'claude', 100)->kind);
        self::assertSame(FailureAction::DIAGNOSE, $this->handler()->action(new Failure(Failure::UNKNOWN), 'claude', 100)->kind);
    }

    public function testLimitClassesNeverDiagnose(): void
    {
        foreach ([Failure::QUOTA, Failure::WINDOW, Failure::LONG_LIMIT, Failure::RATE, Failure::FORGE] as $class) {
            $action = $this->handler()->action(new Failure($class, resetTimestamp: 500, retryAfterSeconds: 42), 'claude', 100);
            self::assertNotSame(FailureAction::DIAGNOSE, $action->kind, "{$class} must never invoke an LLM diagnosis.");
        }
    }

    public function testRateWaitsNeverCountAsATerminalRetry(): void
    {
        $action = $this->handler()->action(new Failure(Failure::RATE), 'opencode', 100);

        self::assertSame(FailureAction::PARK, $action->kind, 'A rate wait is a park, not a terminal failure that counts a retry.');
    }

    public function testEveryRuleLayerTerminalReasonCarriesAHumanReadableSentence(): void
    {
        // A positive control: dropping any of these `humanReason` mappings fails this test, so the
        // machine token must never be posted to GitHub as the whole reason.
        $cases = [
            'budget_exhausted' => [
                $this->handler()->action(new Failure(Failure::QUOTA), 'opencode', 100),
                'Provider quota/budget exhausted — top up the balance to resume.',
            ],
            'long_term_limit' => [
                $this->handler()->action(new Failure(Failure::LONG_LIMIT), 'kimi', 100),
                'Long-term provider limit exhausted (weekly/monthly).',
            ],
            'window_exhausted' => [
                $this->handler()->action(
                    new Failure(Failure::WINDOW, windowSeconds: 5 * 3600), 'kimi', 100 + 5 * 3600,
                    ['window_first_seen_at' => 100, 'window_seconds' => 5 * 3600],
                ),
                'Rolling usage window did not reset in time.',
            ],
            'rate_limit_exhausted' => [
                $this->handler()->action(new Failure(Failure::RATE), 'opencode', 100, ['rate_count' => 9]),
                'Repeatedly rate-limited (HTTP 429).',
            ],
            'forge_failure_exhausted' => [
                $this->handler(forgeParkCeiling: 5)->action(new Failure(Failure::FORGE), 'claude', 100, ['forge_count' => 4]),
                'Could not authenticate to the forge after repeated retries.',
            ],
        ];

        foreach ($cases as $reason => [$action, $humanReason]) {
            self::assertSame(FailureAction::TERMINAL, $action->kind, "{$reason} must be a terminal stop.");
            self::assertSame($reason, $action->reason, "{$reason} keeps its machine token.");
            self::assertSame($humanReason, $action->humanReason, "{$reason} must map to its human-readable sentence.");
        }
    }
}
