<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\ExecutionEnvironment;
use GpsLab\WorkspaceAssistant\Coder\GitNeutralizer;
use GpsLab\WorkspaceAssistant\Coder\Process;
use GpsLab\WorkspaceAssistant\PatchSecrets;

/** Revalidates the complete committed diff immediately before every controller write. */
final readonly class DiffGuard
{
    private const array ALWAYS_PROTECTED = [
        '.github/workflows/*', '.env', '.env.*', '*.pem', '*.key', '*credentials*',
    ];

    /**
     * Committed env templates the coder may legitimately update: they are tracked in git, hold no
     * secrets and are exempt only from the built-in `.env.*` protection above, which exists to stop
     * a secret env file (`.env.local`, `.env.production`, …) from being committed. An operator's
     * `CODER_PROTECTED_PATHS` globs still apply to these templates unchanged, and a token-shaped or
     * known secret placed inside one of them is still caught by the patch secret scan below.
     *
     * @var list<string>
     */
    private const array ENV_TEMPLATES = [
        '.env.dist',
    ];

    /** @param list<string> $protectedPaths */
    public function __construct(private array $protectedPaths = [])
    {
    }

    /** @return list<string> every old and new path in the base-to-head diff */
    public function validate(string $worktree, string $baseHead, string $expectedHead): array
    {
        if (preg_match('/^[0-9a-f]{40}$/i', $baseHead) !== 1 || preg_match('/^[0-9a-f]{40}$/i', $expectedHead) !== 1) {
            throw new PublicationRefused('Coder publication requires complete base and expected head SHAs.', PublicationRefused::MALFORMED_SHA);
        }
        // Neutralize engine-controlled repository configuration (hooks, fsmonitor, filters, network
        // redirects) and add the exact safe.directory once, for every git call in this validation.
        $environment = GitNeutralizer::environment(ExecutionEnvironment::sanitize(), $worktree);
        $head = $this->git($worktree, $environment, ['rev-parse', 'HEAD']);
        // A state race (a moving worktree or a concurrent writer) is transient, not a deterministic
        // refusal, so it goes through the bounded retry instead of cancelling a valid job at once.
        if (!hash_equals(strtolower($expectedHead), strtolower($head))) {
            throw new \RuntimeException('Coder publication rejected: the worktree head is stale.');
        }
        if ($this->git($worktree, $environment, ['status', '--porcelain']) !== '') {
            throw new \RuntimeException('Coder publication rejected: the worktree has an unvalidated working-tree diff.');
        }
        $raw = $this->git($worktree, $environment, ['diff', '--name-only', '--no-renames', '-z', $baseHead, $expectedHead], false);
        $paths = array_values(array_filter(explode("\0", $raw), static fn (string $path): bool => $path !== ''));
        foreach ($paths as $path) {
            $isEnvTemplate = in_array($path, self::ENV_TEMPLATES, true);
            foreach (self::ALWAYS_PROTECTED as $pattern) {
                if (!$isEnvTemplate && fnmatch($pattern, $path)) {
                    throw new PublicationRefused("Coder publication rejected: protected path '{$path}' changed.", PublicationRefused::PROTECTED_PATH);
                }
            }
            foreach ($this->protectedPaths as $pattern) {
                if (fnmatch($pattern, $path)) {
                    throw new PublicationRefused("Coder publication rejected: protected path '{$path}' changed.", PublicationRefused::PROTECTED_PATH);
                }
            }
        }
        $patch = $this->git($worktree, $environment, ['diff', '-p', '-U0', '--no-color', '--no-ext-diff', '--no-textconv', $baseHead, $expectedHead], false);
        if ((new PatchSecrets())->scan($patch, false) !== []) {
            throw new PublicationRefused('Coder publication rejected: the complete diff contains a secret.', PublicationRefused::SECRET);
        }

        return $paths;
    }

    /** @param array<string, string> $environment
     * @param non-empty-list<string> $args */
    private function git(string $worktree, array $environment, array $args, bool $trim = true): string
    {
        $result = Process::run(['git', ...$args], $worktree, 30, $environment);
        if ($result['exit'] !== 0) {
            throw new \RuntimeException('Coder full-diff validation failed: '.trim($result['stderr']));
        }

        return $trim ? trim($result['stdout']) : $result['stdout'];
    }
}
