<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

/*
 * Maintainer-only reset tool for a finished epic: php bin/epic-reset.php <slug> [--dry-run].
 *
 * Stop the bot before running this: the tool commits, pull --rebases, pushes and deletes DB rows in
 * the same working tree and database the running bot uses, and a concurrent bot run can collide.
 *
 * A `done` epic is one-shot; every start path refuses on the persisted record. This tool removes that
 * record so the same plan can be started again with `/epic start <slug>`: it rotates the journal
 * (`<slug>.journal.md` -> `<slug>.journal.md.round-<n>`, committed and pushed), deletes the epic's DB
 * rows in one transaction, and truncates the failure log / deletes the signal. It is not reachable
 * from Telegram and changes no product behaviour. `--dry-run` prints the full ordered plan and changes
 * nothing. Refusals print the reason on stderr and exit non-zero.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__.'/../bootstrap.php';

$slug = '';
$dryRun = false;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif ($slug === '' && !str_starts_with($arg, '-')) {
        $slug = $arg;
    } else {
        fwrite(STDERR, "Usage: php bin/epic-reset.php <slug> [--dry-run]\n");
        exit(2);
    }
}
if ($slug === '') {
    fwrite(STDERR, "Usage: php bin/epic-reset.php <slug> [--dry-run]\n");
    exit(2);
}

try {
    $envPath = getenv(GitHooks::ENV_FILE_ENV) ?: __DIR__.'/../.env';
    $config = Config::fromEnv(Env::load($envPath));
    // The ownership guard runs before the DB is opened: opening it would create state.sqlite (and run
    // migrations) under the wrong uid when the file is missing.
    Epic\EpicReset::assertStateSqliteOwner($config->stateDir);
    $db = new Database($config->stateDir);
    $output = (new Epic\EpicReset($config, $db))->run($slug, $dryRun);

    fwrite(STDOUT, implode("\n", $output)."\n");
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
