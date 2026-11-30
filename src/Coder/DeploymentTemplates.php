<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Secret-free service and environment templates for the standalone coder lane.
 *
 * These templates consume the existing C1d named identity variables
 * (CODER_REVIEWER_GITHUB_* and CODER_GITHUB_*) and add no provider, cache or startup validation.
 * They are disabled-by-default placeholders: a maintainer fills them in as an M1 operation.
 */
final class DeploymentTemplates
{
    public static function root(): string
    {
        return dirname(__DIR__, 2).'/resources/deploy';
    }

    public static function botUnit(): string
    {
        return self::read('systemd/workspace-assistant-bot.service.dist');
    }

    public static function coderUnit(): string
    {
        return self::read('systemd/workspace-assistant-coder.service.dist');
    }

    public static function resourceDropIn(): string
    {
        return self::read('systemd/workspace-assistant-coder.service.d/10-resources.conf.dist');
    }

    public static function reviewerEnvironment(): string
    {
        return self::read('env/reviewer.env.dist');
    }

    public static function coderEnvironment(): string
    {
        return self::read('env/coder.env.dist');
    }

    /**
     * @return list<string> validation errors for a service unit template (empty = valid)
     */
    public static function validateUnit(string $unit): array
    {
        $errors = self::validateNoRealSecrets($unit);
        if (preg_match('/^\[Install\]/m', $unit) === 1 || preg_match('/^\s*WantedBy\s*=/m', $unit) === 1) {
            $errors[] = 'The service unit must be a disabled-by-default template (no [Install] / WantedBy).';
        }
        if (preg_match('/^\s*User\s*=\s*(?!__)/m', $unit) === 1) {
            $errors[] = 'The service unit must not embed a concrete OS user.';
        }

        return $errors;
    }

    /**
     * @return list<string> validation errors for a resource drop-in (empty = valid)
     */
    public static function validateDropIn(string $dropIn): array
    {
        $errors = self::validateNoRealSecrets($dropIn);
        foreach (['CPUQuota=', 'MemoryMax='] as $directive) {
            if (!str_contains($dropIn, $directive)) {
                $errors[] = "The resource drop-in must set an enforceable {$directive} directive.";
            }
        }

        return $errors;
    }

    /**
     * @return list<string> validation errors for an actor environment template (empty = valid)
     */
    public static function validateEnvironment(string $environment, string $actor): array
    {
        $errors = self::validateNoRealSecrets($environment);
        $assignments = self::assignments($environment);
        if (isset($assignments['GH_TOKEN']) || isset($assignments['GH_CONFIG_DIR'])) {
            $errors[] = 'The environment template must not switch a mutable global GH_TOKEN/GH_CONFIG_DIR.';
        }
        if ($actor === 'reviewer') {
            if (!isset($assignments['CODER_REVIEWER_GITHUB_TOKEN'])) {
                $errors[] = 'The reviewer environment must inject the per-run reviewer credential.';
            }
            if (isset($assignments['CODER_GITHUB_TOKEN'])) {
                $errors[] = 'The reviewer environment must not carry the coder write credential.';
            }
        } elseif ($actor === 'coder') {
            if (isset($assignments['CODER_GITHUB_TOKEN']) || isset($assignments['GH_TOKEN'])) {
                $errors[] = 'The coder engine/worker environment must not carry a GitHub write credential.';
            }
            if (!isset($assignments['CODER_GITHUB_LOGIN'])) {
                $errors[] = 'The coder environment must name the existing C1d coder identity.';
            }
        } else {
            $errors[] = 'Unknown deployment actor for environment validation.';
        }

        return $errors;
    }

    /** @return list<string> every committed template's validation errors (empty = valid) */
    public static function validateTemplates(): array
    {
        return [
            ...self::validateUnit(self::botUnit()),
            ...self::validateUnit(self::coderUnit()),
            ...self::validateDropIn(self::resourceDropIn()),
            ...self::validateEnvironment(self::reviewerEnvironment(), 'reviewer'),
            ...self::validateEnvironment(self::coderEnvironment(), 'coder'),
        ];
    }

    private static function read(string $relative): string
    {
        $contents = @file_get_contents(self::root().'/'.$relative);
        if ($contents === false) {
            throw new \RuntimeException("The deployment template {$relative} is missing.");
        }

        return $contents;
    }

    /** @return list<string> */
    private static function validateNoRealSecrets(string $template): array
    {
        $errors = [];
        foreach (preg_split('/\R/', $template) ?: [] as $line) {
            if (preg_match('/^(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $match) === 1
                && str_contains($match[1], 'TOKEN')
                && trim($match[2]) !== ''
                && !str_starts_with(trim($match[2]), '__')) {
                $errors[] = "The template embeds a real credential in {$match[1]}.";
            }
        }

        return $errors;
    }

    /** @return array<string, string> non-comment KEY=VALUE assignments */
    private static function assignments(string $template): array
    {
        $assignments = [];
        foreach (preg_split('/\R/', $template) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            if (preg_match('/^(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $match) === 1) {
                $assignments[$match[1]] = trim($match[2]);
            }
        }

        return $assignments;
    }
}
