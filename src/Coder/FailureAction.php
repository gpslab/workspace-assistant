<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * The rule-layer decision for a classified {@see Failure}.
 *
 * `DIAGNOSE` is the fallthrough for `code`/`unknown` (an LLM diagnosis, tracked in a later task); the
 * terminal, park and self-heal kinds are the rule-based actions that run before any LLM call.
 */
final readonly class FailureAction
{
    public const string DIAGNOSE = 'diagnose';
    public const string TERMINAL = 'terminal';
    public const string PARK = 'park';
    public const string SELF_HEAL = 'self_heal';

    public const array KINDS = [self::DIAGNOSE, self::TERMINAL, self::PARK, self::SELF_HEAL];

    /**
     * @param array<string, mixed> $state the durable failure state to persist on park
     */
    public function __construct(
        public readonly string $kind,
        /** The terminal reason (`budget_exhausted`, `long_term_limit`). */
        public readonly ?string $reason = null,
        /** The human-readable sentence surfaced as `last_error`; `reason` stays the machine token. */
        public readonly ?string $humanReason = null,
        /** The unix moment to park until. */
        public readonly ?int $parkUntil = null,
        /** The notification kind to record, when one is due. */
        public readonly ?string $notifyKind = null,
        public readonly array $state = [],
    ) {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown coder failure action '{$kind}'.");
        }
    }
}
