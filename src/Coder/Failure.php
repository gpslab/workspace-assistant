<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\ClaudeErrorText;
use GpsLab\WorkspaceAssistant\Config as BotConfig;
use GpsLab\WorkspaceAssistant\Kimi\KimiErrorClass;
use GpsLab\WorkspaceAssistant\Kimi\KimiLimit;

/**
 * Engine-aware classification of a coder engine failure into a closed class set.
 *
 * The engine's own structured signals are read from {@see \GpsLab\WorkspaceAssistant\RunAnswer} and
 * persisted by {@see ProcessSupervisor}: `limit_class` (`rate`/`quota`/`window`, produced by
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
 * The Kimi window detection and window length are the single source of truth in
 * {@see KimiLimit}, shared with the chat-queue classifier.
 */
final readonly class Failure
{
    public const string QUOTA = 'quota';
    public const string WINDOW = 'window';
    public const string LONG_LIMIT = 'long_limit';
    public const string RATE = 'rate';
    public const string ENVIRONMENTAL = 'environmental';
    public const string FORGE = 'forge';
    public const string CODE = 'code';
    public const string UNKNOWN = 'unknown';

    public const array CLASSES = [
        self::QUOTA, self::WINDOW, self::LONG_LIMIT, self::RATE, self::ENVIRONMENTAL, self::FORGE, self::CODE, self::UNKNOWN,
    ];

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

        if (self::isSshAuth($text)) {
            return new self(self::FORGE);
        }

        if (self::isWindow($engine, $text)) {
            return new self(
                self::WINDOW,
                resetTimestamp: self::claudeResetTimestamp($text, $claudeErrorText),
                windowSeconds: $engine === self::ENGINE_KIMI ? KimiLimit::windowSeconds($text) : null,
            );
        }

        if (self::isLongLimit($engine, $text)) {
            return new self(self::LONG_LIMIT);
        }

        // The engine's own limit class wins; otherwise the shared foreign-provider text parser.
        $limit = $limitClass ?? $claudeErrorText->foreignLimit($text);
        if ($limit === self::WINDOW) {
            return new self(self::WINDOW, windowSeconds: KimiLimit::windowSeconds($text));
        }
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
        // SSH authentication ("git@…: Permission denied (publickey)") is a forge/credential failure,
        // not a file-ownership problem; it must never trigger the `.git`-oriented self-heal.
        if (self::isSshAuth($text)) {
            return false;
        }

        return preg_match('/permission denied/i', $text) === 1;
    }

    /**
     * An SSH-authentication failure (the sanitized worker's `git@github.com` with `IdentityFile=/dev/null`
     * is rejected by the forge). It is a transient forge/credential failure, classified `forge` and parked
     * for a retry — never a file-ownership self-heal and never an LLM diagnosis. The marker is the exact
     * `Permission denied (publickey)` phrase; a bare `git@` address in otherwise unrelated error text is
     * deliberately not enough.
     */
    private static function isSshAuth(string $text): bool
    {
        return preg_match('/permission denied\s*\(publickey\)/i', $text) === 1;
    }

    /** A short rolling limit: Kimi "window"/"N-hour usage limit" and Claude "session limit". */
    private static function isWindow(string $engine, string $text): bool
    {
        if ($engine === self::ENGINE_KIMI) {
            return KimiLimit::isWindowMessage($text);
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

    /** A `Retry-After` value (seconds) the engine surfaced in the error text, when present. */
    private static function retryAfter(string $text): ?int
    {
        if (preg_match('/retry[-\s]after\s*:?\s*(\d+)/i', $text, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }
}
