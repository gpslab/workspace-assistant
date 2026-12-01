<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Coder\Config;
use GpsLab\WorkspaceAssistant\Coder\LinuxSystemResources;
use GpsLab\WorkspaceAssistant\Coder\ResourceAdmission;
use GpsLab\WorkspaceAssistant\Coder\ResourceBudget;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Coder\WorkerGuard;
use GpsLab\WorkspaceAssistant\Coder\WorkerRunner;

/*
 * Standalone coder worker — the one explicitly invoked long-running process that leases and
 * executes coder jobs locally. Run: php bin/coder-worker.php <coder-env-file>.
 *
 * The coder env file is an explicitly named file that carries no GitHub credential (see
 * resources/deploy/env/coder.env.dist). Only that file is passed to the engine; the shared `.env`
 * that holds both service tokens is never read here. The command refuses to start when that file
 * or the process environment contains a GitHub token key or an SSH agent socket.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__.'/../bootstrap.php';

$envFile = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--env=')) {
        $envFile = substr($arg, strlen('--env='));
        break;
    }
    if ($envFile === '' && !str_starts_with($arg, '-')) {
        $envFile = $arg;
    }
}
if ($envFile === '') {
    $envFile = (string) getenv('CODER_ENV_FILE');
}
if ($envFile === '') {
    fwrite(STDERR, "Usage: php bin/coder-worker.php <coder-env-file>\n");
    exit(2);
}

// Resolve once, up front: a relative path would otherwise make Config::$envFile (and the
// secret-guard/pre-push hooks that read WORKSPACE_ASSISTANT_ENV_FILE) and the STATE_DIR/REPO_PATH
// defaults resolve against the wrong cwd. Fail loudly instead of starting with a missing file.
$resolved = realpath($envFile);
if ($resolved === false || !is_file($resolved)) {
    fwrite(STDERR, "coder env file not found: {$envFile}\n");
    exit(2);
}
$envFile = $resolved;

try {
    // The credential check runs before the Worker is constructed.
    WorkerGuard::assertClean($envFile, getenv());
    $env = Env::load($envFile);
    $config = Config::fromEnv($env, dirname($envFile), $envFile);
    $store = new Store($config->stateDir);
    $admission = new ResourceAdmission(new LinuxSystemResources(), ResourceBudget::fromEnv($env), $config->tmpDir);

    $stopped = false;
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $signal) {
        pcntl_signal($signal, static function () use (&$stopped): void {
            $stopped = true;
        });
    }

    $runner = new WorkerRunner(
        $config,
        $store,
        $admission,
        stopFlag: static function () use (&$stopped): bool {
            return $stopped;
        },
    );

    exit($runner->run());
} catch (\Throwable $e) {
    Log::line('fatal error: '.$e->getMessage());
    exit(1);
}
