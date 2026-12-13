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
 * This helper appends the `GIT_CONFIG_KEY_n`/`GIT_CONFIG_VALUE_n` overrides that disable every such
 * key for one invocation. Key and value stay in separate environment variables, so a subsection name
 * containing `=` cannot redirect an override to an unrelated key (the way `git -c key=value` would,
 * which splits at the first `=`). The indexes continue those the caller already set (the credential
 * entries from {@see ExecutionEnvironment} or the push credential provider). It is applied only to
 * controller-side git calls (the diff guard, the push head check, push and remote branch deletion);
 * it never mutates the shared {@see ExecutionEnvironment} sanitizer, which also feeds the engine
 * environment. Each neutralized key is documented in `.claude-docs/coder.md`.
 *
 * `filter.<driver>.*` drivers and `url.<name>.insteadOf` rewrites are configured by subsection name,
 * so they cannot be enumerated ahead of time; the configured names are read with a pure
 * `git config --get-regexp` (no command is executed) and overridden for the invocation.
 */
final class GitNeutralizer
{
    /** Filename prefix of the empty git hooks directory, shared with the cleanup janitor so it never
     *  evicts a live directory of any worker (not just this process). */
    public const string EMPTY_HOOKS_DIR_PREFIX = 'workspace-assistant-empty-hooks-';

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
        // A proxy or a disabled TLS check would redirect or weaken the credential-bearing push. The
        // generic keys are overridden here; URL-scoped `http.<url>.<key>` keys, which override the
        // generic keys, are refused instead (see rejectRepoScopedHttp).
        'http.proxy' => '',
        'http.sslVerify' => 'true',
    ];

    private static ?string $emptyHooks = null;

    /**
     * Append every per-invocation override to $environment as GIT_CONFIG_KEY_n/GIT_CONFIG_VALUE_n,
     * continuing the indexes the caller already set. Key and value are separate, so no `=` splitting
     * happens and a subsection name containing `=` cannot bypass the override.
     *
     * When $forNetwork is true the network-bearing subcommands (push, remote branch deletion) also
     * fail closed if the repository's own configuration holds any `http.*` key: a URL-scoped
     * `http.<url>.<key>` wins over the generic `http.proxy`/`http.sslVerify` overrides, and some
     * `http.*` keys (the multivalued `http.curloptResolve`) cannot be reliably disabled with a single
     * empty value, so the only safe response is to refuse the network operation.
     *
     * @param array<string, string> $environment
     *
     * @return array<string, string>
     */
    public static function environment(array $environment, string $directory, bool $forNetwork = false): array
    {
        if ($forNetwork) {
            self::rejectRepoScopedHttp($directory);
        }
        $index = (int) ($environment['GIT_CONFIG_COUNT'] ?? 0);
        foreach (self::pairs($directory) as [$key, $value]) {
            $environment['GIT_CONFIG_KEY_'.$index] = $key;
            $environment['GIT_CONFIG_VALUE_'.$index] = $value;
            ++$index;
        }
        $environment['GIT_CONFIG_COUNT'] = (string) $index;

        return $environment;
    }

    /** @return list<array{string, string}> the fixed keys, safe.directory and every enumerated override */
    private static function pairs(string $directory): array
    {
        $pairs = self::fixedPairs($directory);
        foreach (self::driverNames($directory) as $driver) {
            foreach (['clean', 'smudge', 'process'] as $operation) {
                $pairs[] = ["filter.{$driver}.{$operation}", ''];
            }
        }
        foreach (self::rewriteNames($directory) as $name) {
            $pairs[] = ["url.{$name}.insteadOf", ''];
            $pairs[] = ["url.{$name}.pushInsteadOf", ''];
        }

        return $pairs;
    }

    /**
     * The fixed keys plus the exact `safe.directory` for the directory the command runs in. The push
     * path ignores the global git configuration (`GIT_CONFIG_GLOBAL=/dev/null`), so a per-user
     * `safe.directory` setting would not reach it; it must be passed per invocation.
     *
     * @return list<array{string, string}>
     */
    private static function fixedPairs(string $directory): array
    {
        $pairs = [];
        foreach (self::NEUTRALIZED as $key => $value) {
            $pairs[] = [$key, $value ?? self::ensureEmptyHooksDirectory()];
        }
        $pairs[] = ['safe.directory', self::canonical($directory)];

        return $pairs;
    }

    /**
     * The sanitized environment plus the fixed neutralization. Used for the configuration reads this
     * class performs (git config performs no hooks, filters, fsmonitor or pager, so the fixed keys —
     * including `safe.directory` — are enough for them).
     *
     * @return array<string, string>
     */
    private static function fixedEnvironment(string $directory): array
    {
        $environment = ExecutionEnvironment::sanitize();
        $index = (int) ($environment['GIT_CONFIG_COUNT'] ?? 0);
        foreach (self::fixedPairs($directory) as [$key, $value]) {
            $environment['GIT_CONFIG_KEY_'.$index] = $key;
            $environment['GIT_CONFIG_VALUE_'.$index] = $value;
            ++$index;
        }
        $environment['GIT_CONFIG_COUNT'] = (string) $index;

        return $environment;
    }

    /**
     * Refuse the network operation when the repository's own configuration holds any `http.*` key.
     * The `--local` and `--worktree` scopes together cover both the shared `.git/config` and the
     * linked worktree's `config.worktree`, the two engine-controlled files; global and system http
     * configuration is the operator's own and is not refused here (its generic proxy/TLS keys are
     * still overridden by the fixed neutralization).
     */
    private static function rejectRepoScopedHttp(string $directory): void
    {
        foreach (['--local', '--worktree'] as $scope) {
            $result = Process::run(
                ['git', 'config', $scope, '--get-regexp', '^http[.]'],
                $directory,
                30,
                self::fixedEnvironment($directory),
            );
            if ($result['exit'] === 0) {
                throw new \RuntimeException('Coder push refused: the managed repository configuration contains http.* settings.');
            }
            if ($result['exit'] !== 1) {
                throw new \RuntimeException('Coder push refused: unable to inspect the managed repository http configuration.');
            }
        }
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
            ['git', 'config', '--get-regexp', '--name-only', $gitPattern],
            $directory,
            30,
            self::fixedEnvironment($directory),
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

    /**
     * The guaranteed-empty git hooks directory cached for this process, or null before it is created.
     *
     * The worker points `core.hooksPath` at this directory for its whole lifetime, so the cleanup
     * janitor must never delete it.
     */
    public static function emptyHooksDirectory(): ?string
    {
        return self::$emptyHooks;
    }

    /** A guaranteed-empty directory used to disable repository-local hooks. */
    private static function ensureEmptyHooksDirectory(): string
    {
        if (self::$emptyHooks !== null) {
            return self::$emptyHooks;
        }
        $directory = sys_get_temp_dir().'/'.self::EMPTY_HOOKS_DIR_PREFIX.bin2hex(random_bytes(16));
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
