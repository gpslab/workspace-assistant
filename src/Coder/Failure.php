<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\ClaudeErrorText;
use GpsLab\WorkspaceAssistant\Config as BotConfig;
use GpsLab\WorkspaceAssistant\Kimi\KimiErrorClass;

/**
 * Engine-aware classification of a coder engine failure into a closed class set.
 *
 * The engine's own structured signals are read from {@see \GpsLab\WorkspaceAssistant\RunAnswer} and
 * persisted by {@see ProcessSupervisor}: `limit_class` (`rate`/`quota`, produced by
 * {@see \GpsLab\WorkspaceAssistant\Opencode\OpencodeLimit} and {@see KimiErrorClass::limitClass()}),
 * `error_class` (a {@see KimiErrorClass} value, Kimi only) and `error_text` (the actual engine error).
 * The classifier is deliberately engine-aware:
 *
 * - opencode: `limit_class` (rate/quota) plus `error_text`; it never reports a rolling `window`.
 * - claude (the default): text only, through {@see ClaudeErrorText::parseLimit()} (the reset moment of
 *   a "session"/"weekly" limit) and {@see ClaudeErrorText::foreignLimit()} (a foreign provider).
 * - kimi: `limit_class` + `error_class` + `error_text`.
 *
 * The window-phrase check runs strictly BEFORE the quota-word check: the verbatim Kimi window message
 * carries both "window ends" and the word "quota", and a quota-word-first check would misclassify it.
 */
final readonly class Failure
{
    public const string QUOTA = 'quota';
    public const string WINDOW = 'window';
    public const string LONG_LIMIT = 'long_limit';
    public const string RATE = 'rate';
    public const string ENVIRONMENTAL = 'environmental';
    public const string CODE = 'code';
    public const string UNKNOWN = 'unknown';

    public const array CLASSES = [
        self::QUOTA, self::WINDOW, self::LONG_LIMIT, self::RATE, self::ENVIRONMENTAL, self::CODE, self::UNKNOWN,
    ];

    /** Kimi rolling-window duration, seconds, when the error names no "N-hour". */
    public const int WINDOW_SEC_DEFAULT = 5 * 3600;

    /** The engine fingerprint of the default (Claude) engine. */
    private const string ENGINE_CLAUDE = BotConfig::DEFAULT_ENGINE_FINGERPRINT;

    private const string ENGINE_KIMI = BotConfig::ENGINE_KIMI;

    public function __construct(
        public readonly string $class,
        /** A Claude short-limit reset moment (unix), when the error text names it. */
        public readonly ?int $resetTimestamp = null,
        /** A Kimi rolling-window duration (seconds): "N-hour" parsed, else the default. */
        public readonly ?int $windowSeconds = null,
        /** A rate limit's `Retry-After` duration (seconds), when the engine surfaces it. */
        public readonly ?int $retryAfterSeconds = null,
    ) {
        if (!in_array($class, self::CLASSES, true)) {
            throw new \InvalidArgumentException("Unknown coder failure class '{$class}'.");
        }
    }

    public static function classify(
        string $engine,
        ?string $limitClass,
        ?string $errorClass,
        ?string $errorText,
        ClaudeErrorText $claudeErrorText,
    ): self {
        $text = trim((string) $errorText);

        if (self::isEnvironmental($text)) {
            return new self(self::ENVIRONMENTAL);
        }

        if (self::isWindow($engine, $text)) {
            return new self(
                self::WINDOW,
                resetTimestamp: self::claudeResetTimestamp($text, $claudeErrorText),
                windowSeconds: $engine === self::ENGINE_KIMI ? self::kimiWindowSeconds($text) : null,
            );
        }

        if (self::isLongLimit($engine, $text)) {
            return new self(self::LONG_LIMIT);
        }

        // The engine's own limit class wins; otherwise the shared foreign-provider text parser.
        $limit = $limitClass ?? $claudeErrorText->foreignLimit($text);
        if ($limit === self::RATE) {
            return new self(self::RATE, retryAfterSeconds: self::retryAfter($text));
        }
        if ($limit === self::QUOTA) {
            return new self(self::QUOTA);
        }

        // A code failure carries an error text (or a Kimi `failed` class) an LLM could diagnose;
        // a failure with no text at all is unknown.
        if ($text !== '' || ($engine === self::ENGINE_KIMI && $errorClass === KimiErrorClass::Failed->value)) {
            return new self(self::CODE);
        }

        return new self(self::UNKNOWN);
    }

    /**
     * An environmental failure: the worker does not own the files it must write (the recurring
     * `.git/config: Permission denied`). Ownership of the shared `.git` is never repaired here.
     */
    private static function isEnvironmental(string $text): bool
    {
        return preg_match('/permission denied/i', $text) === 1;
    }

    /** A short rolling limit: Kimi "window ends"/"N-hour usage limit" and Claude "session limit". */
    private static function isWindow(string $engine, string $text): bool
    {
        if ($engine === self::ENGINE_KIMI) {
            // "window ends" and the "N-hour usage limit" phrase; a bare "usage limit" would also match
            // the long-term "monthly usage limit", so the hour window is required.
            return preg_match('/window ends|hours?\s+usage limit/i', $text) === 1;
        }
        if ($engine === self::ENGINE_CLAUDE) {
            return preg_match('/session limit/i', $text) === 1;
        }

        // opencode has no rolling-window signal.
        return false;
    }

    /** A long-term limit: Claude "weekly limit" and Kimi "monthly". */
    private static function isLongLimit(string $engine, string $text): bool
    {
        if ($engine === self::ENGINE_KIMI) {
            return preg_match('/monthly/i', $text) === 1;
        }
        if ($engine === self::ENGINE_CLAUDE) {
            return preg_match('/weekly limit/i', $text) === 1;
        }

        return false;
    }

    /** The reset moment of a Claude "session limit", parsed through {@see ClaudeErrorText::parseLimit()}. */
    private static function claudeResetTimestamp(string $text, ClaudeErrorText $claudeErrorText): ?int
    {
        if (preg_match('/session limit/i', $text) !== 1) {
            return null;
        }
        $limit = $claudeErrorText->parseLimit($text);

        return $limit['reset_at'] ?? null;
    }

    /** The Kimi window duration from an "N-hour" phrase, else {@see self::WINDOW_SEC_DEFAULT}. */
    private static function kimiWindowSeconds(string $text): int
    {
        if (preg_match('/(\d+)\s*-?\s*hour/i', $text, $m) === 1) {
            return ((int) $m[1]) * 3600;
        }

        return self::WINDOW_SEC_DEFAULT;
    }

    /** A `Retry-After` value (seconds) the engine surfaced in the error text, when present. */
    private static function retryAfter(string $text): ?int
    {
        if (preg_match('/retry[-\s]after\s*:?\s*(\d+)/i', $text, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }
}
