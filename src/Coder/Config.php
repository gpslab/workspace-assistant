<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Config as BotConfig;
use GpsLab\WorkspaceAssistant\Env;

/** Independent settings of the explicitly invoked local coder worker. */
final readonly class Config
{
    public const int BASH_DEFAULT_TIMEOUT_MS = 600000;
    public const int BASH_MAX_TIMEOUT_MS = 1200000;

    /** Timeout of the single-shot failure diagnosis engine call. */
    public const int DIAGNOSIS_TIMEOUT = 300;

    /** @param list<string> $claudeExtraArgs
     * @param array<string, string> $providerEnv
     * @param list<string>          $commitTrailers
     */
    public function __construct(
        public string $repository,
        public string $stateDir,
        public string $worktreeDir,
        public string $authorName,
        public string $authorEmail,
        public string $claudeBin = 'claude',
        public array $claudeExtraArgs = ['--dangerously-skip-permissions'],
        public int $runTimeout = 3600,
        public int $leaseSeconds = 300,
        public int $checkTimeout = 1200,
        public string $envFile = '',
        public array $providerEnv = [],
        public string $tmpDir = '',
        public int $retentionSeconds = 604800,
        /** Age threshold for stale scratch in the coder tmpDir (`CODER_TMP_RETENTION_SECONDS`). */
        public int $tmpRetentionSeconds = 86400,
        /** Size cap for the PHPStan cache in the coder tmpDir (`CODER_TMP_PHPSTAN_MAX_BYTES`). */
        public int $phpstanCacheMaxBytes = 536870912,
        public array $commitTrailers = [],
        /** Effective coder engine: `CODER_ENGINE` when non-empty, else `ENGINE` from the coder env, else claude. */
        public string $engine = BotConfig::DEFAULT_ENGINE_FINGERPRINT,
        /** Path to the `opencode` binary (`OPENCODE_BIN`). */
        public string $opencodeBin = 'opencode',
        /** Model of an OpenCode run (`OPENCODE_MODEL`); '' = the default model of OpenCode. */
        public string $opencodeModel = '',
        /** Path to the `kimi` binary (`KIMI_BIN`). */
        public string $kimiBin = 'kimi',
        /** Home of the logged-in Kimi CLI (`KIMI_HOME`); '' = the default home. */
        public string $kimiHome = '',
        /** Model alias of a Kimi run (`KIMI_MODEL`); '' = the model the engine picks. */
        public string $kimiModel = '',
        /** Path to the `codex` binary (`CODEX_BIN`). */
        public string $codexBin = 'codex',
        /** Login home of the logged-in Codex CLI (`CODEX_HOME`); '' = the default home. */
        public string $codexHome = '',
        /** Model of a Codex run (`CODEX_MODEL`, passed as `-m`); '' = the model the engine picks. */
        public string $codexModel = '',
        /** Ceiling on the bounded resume-retry of a diagnosed `code`/`unknown` failure (`CODER_MAX_RETRIES`). */
        public int $maxRetries = 3,
        /** Number of worker processes in the pool (`CODER_WORKERS`); default 1 (a single worker). */
        public int $workers = 1,
        /** Global concurrency limit on active jobs (`CODER_MAX_CONCURRENT_JOBS`); null = unlimited. */
        public ?int $maxConcurrentJobs = null,
        /** Per-repository concurrency limit on active jobs (`CODER_MAX_CONCURRENT_JOBS_PER_REPOSITORY`); null = unlimited. */
        public ?int $maxConcurrentJobsPerRepository = null,
        /** Base branch name (`CODER_BASE_BRANCH`), used to verify a fix run that merged the base; mirrors `Publication\Config::$baseBranch`. */
        public string $baseBranch = 'master',
        /** Directory of per-repository coder checkouts (`CODER_CHECKOUTS_DIR`); '' means the default sibling of `repository`. */
        public string $checkoutsDir = '',
        /** The managed repository as `owner/repo` (`FORGE_REPO`/`GITHUB_REPO`); its jobs run from `repository`, not a checkout. */
        public string $forgeRepo = '',
    ) {
        if ($runTimeout < 1 || $leaseSeconds < 1 || $checkTimeout < 1) {
            throw new \InvalidArgumentException('Coder timeouts and leases must be positive.');
        }
        if ($baseBranch === '') {
            throw new \InvalidArgumentException('Coder needs a base branch name.');
        }
        if ($authorName === '' || $authorEmail === '') {
            throw new \InvalidArgumentException('CODER_GIT_USER_NAME and CODER_GIT_USER_EMAIL are required.');
        }
        if ($workers < 1) {
            throw new \InvalidArgumentException('The coder worker pool needs at least one worker.');
        }
        if ($maxConcurrentJobs !== null && $maxConcurrentJobs < 1) {
            throw new \InvalidArgumentException('The coder global concurrency limit must be positive.');
        }
        if ($maxConcurrentJobsPerRepository !== null && $maxConcurrentJobsPerRepository < 1) {
            throw new \InvalidArgumentException('The coder per-repository concurrency limit must be positive.');
        }
        if ($retentionSeconds < 1) {
            throw new \InvalidArgumentException('The coder diagnostic retention must be positive.');
        }
        if ($tmpRetentionSeconds < 1 || $phpstanCacheMaxBytes < 1) {
            throw new \InvalidArgumentException('The coder tmp retention and the PHPStan cache cap must be positive.');
        }
    }

    public static function fromEnv(Env $env, string $baseDir, string $envFile): self
    {
        $repository = BotConfig::resolvePath($env->require('REPO_PATH'), $baseDir);
        $stateDir = BotConfig::resolvePath((string) $env->get('STATE_DIR', $baseDir.'/state'), $baseDir);
        $stateDir = BotConfig::resolvePath((string) $env->get('CODER_STATE_DIR', dirname($stateDir).'/coder-state'), $baseDir);
        $worktreeDir = BotConfig::resolvePath((string) $env->get('CODER_WORKTREE_DIR', dirname($repository).'/coder-worktrees'), $baseDir);
        $checkoutsDir = BotConfig::resolvePath((string) $env->get('CODER_CHECKOUTS_DIR', dirname($repository).'/coder-checkouts'), $baseDir);

        // The coder engine: `CODER_ENGINE` wins, then `ENGINE` from the coder env file (kept in sync
        // with the assistant's `.env` by the deployment), then claude. Both override keys accept only
        // the bot's engine set; any other non-empty value fails the start, exactly like `Config::fromEnv()`.
        $coderEngine = trim((string) $env->get('CODER_ENGINE', ''));
        $engine = trim((string) $env->get('ENGINE', ''));
        $engineSource = $coderEngine !== '' ? 'CODER_ENGINE' : ($engine !== '' ? 'ENGINE' : null);
        $effectiveEngine = $coderEngine !== '' ? $coderEngine : ($engine !== '' ? $engine : BotConfig::DEFAULT_ENGINE_FINGERPRINT);
        if ($engineSource !== null && !in_array($effectiveEngine, BotConfig::ENGINES, true)) {
            throw new \RuntimeException("Invalid {$engineSource}={$effectiveEngine} in coder env: expected ".BotConfig::engineListText().'.');
        }

        // The coder worker gains a Codex branch only once the read-only diagnosis isolation has been
        // proven by the smoke entry point (bin/codex-diagnosis-smoke.php) against the real CLI under a
        // separate account. Until then accepting `codex` here would hand the Claude argv built by the
        // worker's `default` branch to a CodexRunner, and the read-only diagnosis guarantee
        // (`--permission-mode plan`, the DIAGNOSIS_ENV marker) would silently vanish. Reject it until
        // the smoke test establishes isolation; if isolation cannot be guaranteed, the rejection stays.
        if ($effectiveEngine === BotConfig::ENGINE_CODEX) {
            throw new \RuntimeException('The coder does not run Codex yet: '.$engineSource.'='.$effectiveEngine.' is not supported by the coder worker.');
        }

        // The same absolute-path rule as the bot's Config::fromEnv(): on Kimi a relative KIMI_HOME
        // makes the credential/session symlinks dangle, so the job fails later with an auth error.
        $kimiHome = trim((string) $env->get('KIMI_HOME', ''));
        BotConfig::assertAbsoluteKimiHome($effectiveEngine, $kimiHome, 'coder env');

        // The Codex keys are read from the coder env under the same rules as the bot's Config. The
        // absolute-home rule for CODEX_HOME fires only when the engine is codex; while the rejection
        // above is in place that branch is unreachable, but the read keeps the keys populated so the
        // smoke entry point and a future lift of the rejection share one source of truth.
        $codexHome = trim((string) $env->get('CODEX_HOME', ''));
        if ($effectiveEngine === BotConfig::ENGINE_CODEX) {
            BotConfig::assertAbsoluteLoginHome($codexHome, 'CODEX_HOME', 'coder env');
        }

        return new self(
            repository: rtrim($repository, '/'),
            stateDir: rtrim($stateDir, '/'),
            worktreeDir: rtrim($worktreeDir, '/'),
            authorName: $env->require('CODER_GIT_USER_NAME'),
            authorEmail: $env->require('CODER_GIT_USER_EMAIL'),
            claudeBin: (string) $env->get('CODER_CLAUDE_BIN', $env->get('CLAUDE_BIN', 'claude')),
            claudeExtraArgs: array_values($env->list('CODER_CLAUDE_EXTRA_ARGS', '--dangerously-skip-permissions')),
            runTimeout: (int) $env->get('CODER_RUN_TIMEOUT', '3600'),
            leaseSeconds: (int) $env->get('CODER_LEASE_SECONDS', '300'),
            checkTimeout: (int) $env->get('CODER_CHECK_TIMEOUT', '1200'),
            envFile: $envFile,
            providerEnv: $env->providerEnv(),
            tmpDir: rtrim(BotConfig::resolvePath((string) $env->get('CODER_TMPDIR', dirname($repository).'/coder-tmp'), $baseDir), '/'),
            retentionSeconds: max(1, (int) $env->get('CODER_DIAGNOSTIC_RETENTION_SECONDS', '604800')),
            tmpRetentionSeconds: self::positiveInt($env, 'CODER_TMP_RETENTION_SECONDS', 86400),
            phpstanCacheMaxBytes: self::positiveInt($env, 'CODER_TMP_PHPSTAN_MAX_BYTES', 536870912),
            commitTrailers: array_values($env->list('CODER_COMMIT_TRAILERS')),
            engine: $effectiveEngine,
            opencodeBin: trim((string) $env->get('OPENCODE_BIN', 'opencode')) ?: 'opencode',
            opencodeModel: trim((string) $env->get('OPENCODE_MODEL', '')),
            kimiBin: trim((string) $env->get('KIMI_BIN', 'kimi')) ?: 'kimi',
            kimiHome: $kimiHome,
            kimiModel: trim((string) $env->get('KIMI_MODEL', '')),
            codexBin: trim((string) $env->get('CODEX_BIN', 'codex')) ?: 'codex',
            codexHome: $codexHome,
            codexModel: trim((string) $env->get('CODEX_MODEL', '')),
            maxRetries: max(1, (int) $env->get('CODER_MAX_RETRIES', '3')),
            workers: max(1, (int) $env->get('CODER_WORKERS', '1')),
            maxConcurrentJobs: self::optionalPositiveInt($env, 'CODER_MAX_CONCURRENT_JOBS'),
            maxConcurrentJobsPerRepository: self::optionalPositiveInt($env, 'CODER_MAX_CONCURRENT_JOBS_PER_REPOSITORY'),
            baseBranch: (string) $env->get('CODER_BASE_BRANCH', 'master'),
            checkoutsDir: rtrim($checkoutsDir, '/'),
            forgeRepo: trim((string) $env->get('FORGE_REPO', (string) $env->get('GITHUB_REPO', '')), '/'),
        );
    }

    /** The per-repository checkout directory, defaulting to `dirname(repository)/coder-checkouts` when unset. */
    public function checkoutsDirectory(): string
    {
        return $this->checkoutsDir !== '' ? $this->checkoutsDir : dirname($this->repository).'/coder-checkouts';
    }

    /** @return array<string, string> */
    public function engineEnvironment(): array
    {
        return [
            'BASH_DEFAULT_TIMEOUT_MS' => (string) self::BASH_DEFAULT_TIMEOUT_MS,
            'BASH_MAX_TIMEOUT_MS' => (string) self::BASH_MAX_TIMEOUT_MS,
        ];
    }

    /**
     * Read a positive-integer coder setting, failing fast on non-numeric input instead of silently
     * casting a typo such as `1d` or `512M` to a wrong (and harmful) value.
     */
    private static function positiveInt(Env $env, string $key, int $default): int
    {
        $raw = (string) $env->get($key, (string) $default);
        if (!ctype_digit($raw) || (int) $raw < 1) {
            throw new \RuntimeException("{$key} must be a positive integer.");
        }

        return (int) $raw;
    }

    /**
     * Read an optional positive-integer concurrency limit. An unset or empty value means unlimited
     * (null); a non-empty value must be a positive integer, so a typo such as `3x` fails fast instead
     * of silently reading as unlimited.
     */
    private static function optionalPositiveInt(Env $env, string $key): ?int
    {
        $raw = trim((string) $env->get($key, ''));
        if ($raw === '') {
            return null;
        }
        if (!ctype_digit($raw) || (int) $raw < 1) {
            throw new \RuntimeException("{$key} must be a positive integer or empty.");
        }

        return (int) $raw;
    }
}
