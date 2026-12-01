<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Per-invocation neutralization of repository-config-driven command execution.
 *
 * The coder engine writes into the shared managed repository's `.git` and into coder worktrees as the
 * worker's OS user. The controller later runs `git status`, `diff`, `rev-parse` and `push` in those
 * directories, and push carries the coder credential in its environment. Repository-local hooks,
 * `core.fsmonitor`, clean/smudge/process filters and other config-driven commands would otherwise run
 * in that context, and `url.*.insteadOf` / proxy / TLS keys would redirect the credential-bearing
 * network operation.
 *
 * This helper builds the `-c key=value` arguments that disable every such key for one invocation. It
 * is applied only to controller-side git calls (the diff guard, the push head check, push and remote
 * branch deletion); it never mutates the shared {@see ExecutionEnvironment} sanitizer, which also
 * feeds the engine environment. Each neutralized key is documented in `.claude-docs/coder.md`.
 *
 * `filter.<driver>.*` drivers and `url.<name>.insteadOf` rewrites are configured by subsection name,
 * so they cannot be enumerated ahead of time; the configured names are read with a pure
 * `git config --get-regexp` (no command is executed) and overridden for the invocation.
 */
final class GitNeutralizer
{
    /** Command-executing / network-redirecting keys and their safe value for the used subcommands. */
    private const array NEUTRALIZED = [
        // Hooks run for commit, push, checkout and worktree operations. Pointing core.hooksPath at a
        // guaranteed-empty directory disables repository-local hooks without removing any file.
        'core.hooksPath' => null,
        // The deprecated command form and the hook form of the filesystem monitor both run during
        // status/diff; disable both.
        'core.fsmonitor' => 'false',
        'core.fsmonitorHookPath' => '',
        // A pager command would run for diff/log. Disable it.
        'core.pager' => '',
        // A custom ssh command would run on push. Push uses an explicit HTTPS URL anyway.
        'core.sshCommand' => '',
        // Askpass and credential helpers are command-shaped and are disabled in the environment too;
        // the overrides are defense in depth for a repository-level setting.
        'core.askPass' => '/bin/false',
        'credential.helper' => '',
        // An external diff command would run for diff (diff drivers are additionally disabled by the
        // existing --no-ext-diff / --no-textconv flags).
        'diff.external' => '',
        // A proxy or a disabled TLS check would redirect or weaken the credential-bearing push.
        'http.proxy' => '',
        'http.sslVerify' => 'true',
    ];

    private static ?string $emptyHooks = null;

    /**
     * @return list<string> the complete per-invocation argument list for a git call run in $directory
     */
    public static function arguments(string $directory): array
    {
        $args = self::fixedArguments($directory);
        foreach (self::driverNames($directory) as $driver) {
            foreach (['clean', 'smudge', 'process'] as $operation) {
                $args[] = '-c';
                $args[] = "filter.{$driver}.{$operation}=";
            }
        }
        foreach (self::rewriteNames($directory) as $name) {
            $args[] = '-c';
            $args[] = "url.{$name}.insteadOf=";
            $args[] = '-c';
            $args[] = "url.{$name}.pushInsteadOf=";
        }

        return $args;
    }

    /**
     * The fixed keys plus the exact `safe.directory` for the directory the command runs in. The push
     * path ignores the global git configuration (`GIT_CONFIG_GLOBAL=/dev/null`), so a per-user
     * `safe.directory` setting would not reach it; it must be passed per invocation.
     *
     * @return list<string>
     */
    private static function fixedArguments(string $directory): array
    {
        $args = [];
        foreach (self::NEUTRALIZED as $key => $value) {
            $args[] = '-c';
            $args[] = $key.'='.($value ?? self::emptyHooksDirectory());
        }
        $args[] = '-c';
        $args[] = 'safe.directory='.self::canonical($directory);

        return $args;
    }

    /** @return list<string> every configured clean/smudge/process filter driver name */
    private static function driverNames(string $directory): array
    {
        return self::configSubsectionNames($directory, '^filter[.]', '/^filter\.(.+)\.(clean|smudge|process)$/i');
    }

    /** @return list<string> every configured url rewrite subsection name */
    private static function rewriteNames(string $directory): array
    {
        return self::configSubsectionNames($directory, '^url[.]', '/^url\.(.+)\.(insteadof|pushinsteadof)$/i');
    }

    /**
     * Read subsection names from the effective configuration without executing any command. `git
     * config` performs no hooks, filters, fsmonitor or pager, so the fixed neutralization (including
     * `safe.directory`) is enough for this read. The git pattern uses POSIX ERE (a character class for
     * the literal dot); the subsection name is extracted with a PCRE pattern in PHP. Exit 1 means
     * "no matches".
     *
     * @return list<string>
     */
    private static function configSubsectionNames(string $directory, string $gitPattern, string $phpPattern): array
    {
        $result = Process::run(
            ['git', ...self::fixedArguments($directory), 'config', '--get-regexp', '--name-only', $gitPattern],
            $directory,
            30,
            ExecutionEnvironment::sanitize(),
        );
        if ($result['exit'] !== 0) {
            return [];
        }
        $names = [];
        foreach (preg_split('/\R/', trim($result['stdout'])) ?: [] as $line) {
            if (preg_match($phpPattern, $line, $match) === 1 && !in_array($match[1], $names, true)) {
                $names[] = $match[1];
            }
        }

        return $names;
    }

    /** A guaranteed-empty directory used to disable repository-local hooks. */
    private static function emptyHooksDirectory(): string
    {
        if (self::$emptyHooks !== null) {
            return self::$emptyHooks;
        }
        $directory = sys_get_temp_dir().'/workspace-assistant-empty-hooks-'.bin2hex(random_bytes(16));
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create the empty git hooks directory.');
        }
        self::$emptyHooks = $directory;

        return $directory;
    }

    private static function canonical(string $directory): string
    {
        $resolved = realpath($directory);

        return $resolved === false ? $directory : $resolved;
    }
}
