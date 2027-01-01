<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Config as BotConfig;

/**
 * Session-id ownership at the worker/store boundary.
 *
 * `coder_jobs.session_id` is engine-agnostic, but a Codex thread id is only meaningful to the Codex
 * CLI. To stop a resume from crossing the Codex/non-Codex boundary (a Claude session resumed by
 * Codex, or a Codex session resumed by Claude) the worker marks a persisted Codex id with a prefix
 * and passes only the native id to the CLI. Legacy unmarked ids belong to the existing engines: a
 * Codex run never resumes an unmarked id, and a non-Codex run never resumes a marked one.
 */
final class EngineSession
{
    public const string CODEX_PREFIX = 'codex:';

    /**
     * The native id to pass to the CLI for a run of $engine, or null when the stored id must not
     * resume: a Codex run resumes only a marked id (prefix stripped), a non-Codex run resumes only an
     * unmarked id.
     */
    public static function native(string $engine, ?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }
        $marked = str_starts_with($stored, self::CODEX_PREFIX);
        if ($engine === BotConfig::ENGINE_CODEX) {
            return $marked ? substr($stored, strlen(self::CODEX_PREFIX)) : null;
        }

        return $marked ? null : $stored;
    }

    /** The id to persist for a run of $engine: a Codex id is marked so a later resume stays native. */
    public static function persisted(string $engine, ?string $native): ?string
    {
        if ($native === null || $native === '') {
            return null;
        }

        return $engine === BotConfig::ENGINE_CODEX ? self::CODEX_PREFIX.$native : $native;
    }
}
