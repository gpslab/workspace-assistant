<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Shell-command guard against ownership and permission changes inside `.git`.
 *
 * The engine runs shell commands under its own dedicated OS user, and a stray `chown`, `chmod` or
 * `chgrp` on the shared repository's `.git` (or anything under it) corrupts its metadata and blocks
 * the author's own pull, which a manual re-init then "fixes" by dropping the worker's access again.
 * The worker cannot repair that (it has no sudo and must never rewrite ownership), so the guard
 * prevents the command instead: it denies a command that names a `.git` path as the target of an
 * ownership/permission-changing command.
 *
 * The forbidden word is matched only in command position — the first word of a simple command, after
 * a separator (`;`, `&&`, `||`, `|`, `(`, newline) or after a `sudo`/`command`/`env`/`xargs`/`-exec`
 * prefix, optionally with a path prefix — and `.git` is checked only in that command's arguments. So a
 * commit message, a PR body, a grep pattern or a `chmod` whose target lies outside `.git` (restore
 * mode, `composer install`) is never blocked. It is a text inspection, exactly like
 * {@see \GpsLab\WorkspaceAssistant\SecretGuard}: a command the guard can read is denied fail-closed,
 * and a command that hides its `.git` target through a file, an indirection or an unspelled `-R .`
 * walk is the accepted cost. Only the literal `.git` path component is matched, so a chmod of a
 * directory named `fixture.git` or of a `.gitignore` file is not refused.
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
     * Words that introduce a command word, so a forbidden command may follow them (and a forbidden
     * command that follows them is still in command position).
     */
    private const array COMMAND_PREFIXES = ['sudo', 'command', 'env', 'xargs', '-exec'];

    /**
     * The reason to deny a command, or null when it does not change ownership or permissions of `.git`.
     */
    public static function decide(string $command): ?string
    {
        foreach (self::simpleCommands($command) as $segment) {
            if (self::segmentTouchesGit($segment)) {
                return self::DENY_REASON;
            }
        }

        return null;
    }

    /**
     * The simple commands of the shell line, split on `;`, `&&`, `||`, `|`, `&`, parentheses and
     * newlines. Each element is the span of text of one simple command (no separators).
     *
     * @return list<string>
     */
    private static function simpleCommands(string $command): array
    {
        $segments = preg_split('/(?:&&|\|\||[;|&()\n])/', $command);

        return $segments === false ? [] : $segments;
    }

    /**
     * True when the simple command invokes a forbidden command in command position and names a `.git`
     * path among that command's arguments.
     */
    private static function segmentTouchesGit(string $segment): bool
    {
        $tokens = preg_split('/\s+/', trim($segment));
        if ($tokens === false) {
            return false;
        }
        $tokens = array_values(array_filter($tokens, static fn (string $token): bool => $token !== ''));

        // The start of a simple command is a command position; a prefix word re-opens one right after
        // itself. Every other token is an argument and never makes the next token a command.
        $expectCommand = true;
        foreach ($tokens as $index => $token) {
            if (!$expectCommand) {
                $expectCommand = in_array($token, self::COMMAND_PREFIXES, true);
                continue;
            }
            if (in_array(basename($token), self::FORBIDDEN, true)) {
                $arguments = implode(' ', array_slice($tokens, $index + 1));
                if (self::hasGitPath($arguments)) {
                    return true;
                }
            }
            $expectCommand = in_array($token, self::COMMAND_PREFIXES, true);
        }

        return false;
    }

    /**
     * True when the text names the `.git` path component, optionally with a `/`-separated tail
     * (`.git`, `.git/objects`, `./.git`, `/repo/.git/config`). A longer name that merely contains the
     * characters (`.gitignore`, `fixture.git`, `.git-modules`) is not the git directory and is allowed.
     */
    private static function hasGitPath(string $text): bool
    {
        return preg_match('/(?:^|[^A-Za-z0-9_.-])\.git(?:$|[^A-Za-z0-9_.-])/', $text) === 1;
    }
}
