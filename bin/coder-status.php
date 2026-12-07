<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Coder\Status;
use GpsLab\WorkspaceAssistant\Coder\Store;

/*
 * Read-only coder status report: php bin/coder-status.php [--state-dir=<dir>].
 *
 * Reads only the durable coder store (`coder-state/coder.sqlite`) through `Store::readOnly()`. No
 * GitHub credential, no `.env` read, no engine: a status peek never creates a missing store, never
 * applies a pending migration and never mutates the store. The state directory comes from
 * `--state-dir` or the `CODER_STATE_DIR` environment variable; without either, a usage line is
 * printed and the command exits 2 (mirroring `bin/coder-worker.php`).
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__.'/../bootstrap.php';

$stateDir = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--state-dir=')) {
        $stateDir = substr($arg, strlen('--state-dir='));
        break;
    }
}
if ($stateDir === '') {
    $stateDir = (string) getenv('CODER_STATE_DIR');
}
if ($stateDir === '') {
    fwrite(STDERR, "Usage: php bin/coder-status.php [--state-dir=<dir>]\n");
    exit(2);
}

try {
    $store = Store::readOnly($stateDir);
    fwrite(STDOUT, (new Status($store))->report());
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
