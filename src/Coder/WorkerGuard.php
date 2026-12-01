<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Preflight refusal for the standalone coder worker.
 *
 * The worker must never start with a GitHub credential or an SSH agent socket in reach of the
 * engine, so it refuses before the Worker is constructed when the explicitly named coder env file
 * or the process environment carries such a value. It is a hard refusal, not sanitization: the
 * engine environment is sanitized separately, but a start with a forbidden key is an operator
 * error the command must name loudly instead of silently stripping.
 */
final class WorkerGuard
{
    /**
     * @param array<string, string> $environment
     *
     * @return list<string> the forbidden key names present in the file or the environment
     */
    public static function offendingKeys(string $envFile, array $environment): array
    {
        $names = [...self::fileKeys($envFile), ...array_keys($environment)];

        return array_values(array_unique(array_filter(
            $names,
            static fn (string $name): bool => self::isForbidden($name),
        )));
    }

    /**
     * @param array<string, string> $environment
     */
    public static function assertClean(string $envFile, array $environment): void
    {
        $offenders = self::offendingKeys($envFile, $environment);
        if ($offenders !== []) {
            throw new \RuntimeException('The coder worker refuses to start: the coder env file or the process environment carries a forbidden credential key ('.implode(', ', $offenders).'). The coder env file must carry no GitHub token and no SSH agent socket.');
        }
    }

    private static function isForbidden(string $name): bool
    {
        // Any key ending in GITHUB_TOKEN covers GITHUB_TOKEN and every namespaced form
        // (CODER_GITHUB_TOKEN, CODER_REVIEWER_GITHUB_TOKEN, ...); GH_TOKEN is a distinct key.
        return $name === 'GH_TOKEN'
            || str_ends_with($name, 'GITHUB_TOKEN')
            || $name === 'SSH_AUTH_SOCK';
    }

    /** @return list<string> */
    private static function fileKeys(string $envFile): array
    {
        if (!is_file($envFile)) {
            throw new \RuntimeException("The coder env file was not found at {$envFile}.");
        }
        $keys = [];
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            $key = (string) preg_replace('/^export\s+/', '', $key);
            if ($key !== '') {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
