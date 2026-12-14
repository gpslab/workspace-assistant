<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * A parsed single-shot diagnosis: a one-line reason, a retry verdict and a fix hint.
 *
 * `$originalVerdict` preserves the raw LLM verdict when {@see FailureDiagnosis::parse()} re-classifies
 * a contradictory `not_retryable` verdict to `retryable` (a concrete fix hint is incompatible with
 * "no code change can fix it"). It is `null` for every diagnosis that was not re-classified.
 */
final readonly class Diagnosis
{
    public const string RETRYABLE = 'retryable';
    public const string NOT_RETRYABLE = 'not_retryable';

    public function __construct(
        public readonly string $reason,
        public readonly string $verdict,
        public readonly string $fixHint,
        public readonly ?string $originalVerdict = null,
    ) {
        if (!in_array($verdict, [self::RETRYABLE, self::NOT_RETRYABLE], true)) {
            throw new \InvalidArgumentException("Unknown diagnosis verdict '{$verdict}'.");
        }
        if ($originalVerdict !== null && !in_array($originalVerdict, [self::RETRYABLE, self::NOT_RETRYABLE], true)) {
            throw new \InvalidArgumentException("Unknown original diagnosis verdict '{$originalVerdict}'.");
        }
    }
}
