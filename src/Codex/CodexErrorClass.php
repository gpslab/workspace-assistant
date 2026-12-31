<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

/**
 * What kind of error a Codex run ended with, as decided by {@see self::classify()}.
 *
 * The only class that drives a reaction today is {@see self::SessionNotFound}: it makes
 * {@see \GpsLab\WorkspaceAssistant\JobRunner} drop the stored session id and rerun the request in a
 * new session, exactly as the Kimi {@see \GpsLab\WorkspaceAssistant\Kimi\KimiErrorClass::SessionNotFound}
 * does. The two engines share the `session_not_found` value on purpose, so the fallback stays one
 * path.
 */
enum CodexErrorClass: string
{
    /** A `codex exec resume` of a thread whose rollout is gone: drop the stored id and start a new session. */
    case SessionNotFound = 'session_not_found';

    public static function classify(?string $error): ?self
    {
        if ($error === null || trim($error) === '') {
            return null;
        }

        if (preg_match('/no rollout found for thread/i', $error) === 1) {
            return self::SessionNotFound;
        }

        return null;
    }
}
