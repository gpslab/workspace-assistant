<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * A parsed single-shot diagnosis: a one-line reason, a retry verdict and a fix hint.
 */
final readonly class Diagnosis
{
    public const string RETRYABLE = 'retryable';
    public const string NOT_RETRYABLE = 'not_retryable';

    public function __construct(
        public readonly string $reason,
        public readonly string $verdict,
        public readonly string $fixHint,
    ) {
        if (!in_array($verdict, [self::RETRYABLE, self::NOT_RETRYABLE], true)) {
            throw new \InvalidArgumentException("Unknown diagnosis verdict '{$verdict}'.");
        }
    }
}
