<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Shell-command guard against ownership and permission changes inside `.git`.
 *
 * The coder engine runs shell commands under its own dedicated OS user, and a stray `chown`, `chmod`
 * or `chgrp` on the shared repository's `.git` (or anything under it) corrupts its metadata and blocks
 * the author's own pull, which a manual re-init then "fixes" by dropping the coder's access again. The
 * worker cannot repair that (it has no sudo and must never rewrite ownership), so the guard prevents
 * the command instead: it denies a command that names a `.git` path as the target of an
 * ownership/permission-changing command.
 *
 * It is a text inspection, exactly like {@see \GpsLab\WorkspaceAssistant\SecretGuard}: a command the
 * guard can read is denied fail-closed, and a command that hides its `.git` target through a file, an
 * indirection or an unspelled `-R .` walk is the accepted cost of guarding the shell call before it
 * runs. Only the literal `.git` path component is matched, so a chmod of a directory named
 * `fixture.git` or of a `.gitignore` file is not refused; the guard never blocks a chmod/chown/chgrp
 * whose target lies outside `.git` (restore mode, `composer install`).
 */
final class GitMetadataGuard
{
    /** What the model sees when the guard denies a command. */
    public const string DENY_REASON = 'The command was blocked: it would change the ownership or permissions of `.git` (or a path under it). Never chown, chmod or chgrp anything under `.git`: that corrupts the shared repository metadata and blocks the author\'s pull. Repairing already-broken `.git` ownership stays with the author.';

    /**
     * The ownership/permission-changing commands this guard refuses on a `.git` path. `chown` and
     * `chmod` are the issue's own terms; `chgrp` changes group ownership the same way and is refused
     * with them.
     */
    private const array FORBIDDEN = ['chown', 'chmod', 'chgrp'];

    /**
     * The reason to deny a command, or null when it does not change ownership or permissions of `.git`.
     */
    public static function decide(string $command): ?string
    {
        if ($command === '' || !self::hasMetadataCommand($command)) {
            return null;
        }
        if (!self::hasGitPath($command)) {
            return null;
        }

        return self::DENY_REASON;
    }

    /**
     * True when the command invokes one of {@see FORBIDDEN} as a standalone command word (also after a
     * path prefix or `sudo`, `command`, `\`), never as a substring of a longer name like `chmodx`.
     */
    private static function hasMetadataCommand(string $command): bool
    {
        $commands = implode('|', self::FORBIDDEN);

        return preg_match('/(?:^|[^A-Za-z0-9_])(?:'.$commands.')(?:$|[^A-Za-z0-9_])/', $command) === 1;
    }

    /**
     * True when the command names the `.git` path component, optionally with a `/`-separated tail
     * (`.git`, `.git/objects`, `./.git`, `/repo/.git/config`). A longer name that merely contains the
     * characters (`.gitignore`, `fixture.git`, `.git-modules`) is not the git directory and is allowed.
     */
    private static function hasGitPath(string $command): bool
    {
        return preg_match('/(?:^|[^A-Za-z0-9_.-])\.git(?:$|[^A-Za-z0-9_.-])/', $command) === 1;
    }
}
