<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * The outcome of the bounded resume-retry rule: retry (requeue), or stop because the same signature
 * repeated (plateau) or because the retry ceiling is exhausted (ceiling).
 */
final readonly class FailureRetryDecision
{
    public const string RETRY = 'retry';
    public const string PLATEAU = 'plateau';
    public const string CEILING = 'ceiling';

    public const array KINDS = [self::RETRY, self::PLATEAU, self::CEILING];

    public function __construct(public readonly string $kind)
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown coder retry decision '{$kind}'.");
        }
    }
}
