<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

/**
 * Entry point. Run: php bin/bot.php.
 *
 * Can be daemonized via systemd / supervisor / tmux.
 */

require __DIR__.'/../bootstrap.php';

$envPath = __DIR__.'/../.env';

try {
    $env = Env::load($envPath);
    $config = Config::fromEnv($env);
    date_default_timezone_set($config->timezone);
    foreach ($config->startupWarnings() as $warning) {
        Log::line('warning: '.$warning);
    }
    SecretScanner::setShared(new SecretScanner(new SecretSources($envPath, $config->secretEnvFiles)));
    $db = new Database($config->stateDir);
    $locale = Locale::fromConfig($config);
    $tg = new TelegramClient($config->botToken, $locale);
    $git = new GitManager($config->repoPath, $config->gitTimeout, $locale, $config->forge, $config->forgeHost, $config->secretScanExclude);
    $sessionFiles = new SessionFiles();
    $github = $config->epicsAvailable() ? new GhClient($config->forgeOwners, coderLogins: $config->coderLogins) : null;
    $coderStateDir = Config::resolvePath((string) $env->get('CODER_STATE_DIR', dirname($config->stateDir).'/coder-state'), dirname(__DIR__));
    $coderIntake = null;
    if ($github !== null && $config->coderIntake->routing->coderRepositories() !== []) {
        $reactor = null;
        try {
            $reactor = Coder\Github\CredentialProviders::coderClient(
                $env,
                $config->stateDir,
                new Coder\Github\GhCliTransport($config->repoPath),
                $config->coderIntake->requestTimeoutSeconds,
            );
        } catch (\Throwable $e) {
            // Intake keeps starting without reactions when the coder credential is absent or invalid.
            Log::line('warning: coder intake reactions disabled: '.$e->getMessage());
        }
        $coderIntake = new Coder\IntakeController(
            $config->coderIntake,
            new Coder\Store($coderStateDir),
            new GhClient($config->forgeOwners, timeout: $config->coderIntake->requestTimeoutSeconds),
            reactor: $reactor,
            git: $git,
            refreshAllowed: fn (): bool => $config->autoCommit && $db->queueRunning() === [] && $db->queueHead() === null,
        );
    }
    $coderController = $config->forge === Config::FORGE_GITHUB
        ? Coder\ControllerDriver::fromEnv(
            $env,
            $config->repoPath,
            $config->stateDir,
            $coderStateDir,
            Config::resolvePath((string) $env->get('CODER_WORKTREE_DIR', dirname($config->repoPath).'/coder-worktrees'), dirname(__DIR__)),
            $tg,
            $config->allowedUserIds[0] ?? 0,
            $locale,
        )
        : null;

    $bot = new Bot($config, $db, $tg, $git, $sessionFiles, $github, $locale, coderIntake: $coderIntake, coderController: $coderController, coderStateDir: $coderStateDir);
    $bot->run();
} catch (\Throwable $e) {
    Log::line('fatal error: '.$e->getMessage());
    exit(1);
}
