<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Coder\Store;

/*
 * Explicit maintainer resume of a failed coder job: php bin/coder-resume.php <job-id> [--state-dir=<dir>].
 *
 * Returns a failed job to its resumable state through `Store::resumeJob()`: a fix-run job resumes as
 * `running` (re-acquired by `Store::assignFixRun()`), any other failed job resumes as `queued`
 * (re-acquired by `Store::assign()`). The state directory comes from `--state-dir` or the
 * `CODER_STATE_DIR` environment variable; without either, a usage line is printed and the command
 * exits 2 (mirroring `bin/coder-status.php`). No GitHub credential, no `.env` read, no engine: the
 * resume only mutates the durable coder store and never creates a missing store.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__.'/../bootstrap.php';

$stateDir = '';
$jobId = null;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--state-dir=')) {
        $stateDir = substr($arg, strlen('--state-dir='));
    } elseif ($jobId === null && ctype_digit($arg)) {
        $jobId = (int) $arg;
    }
}
if ($stateDir === '') {
    $stateDir = (string) getenv('CODER_STATE_DIR');
}
if ($stateDir === '' || $jobId === null || $jobId < 1) {
    fwrite(STDERR, "Usage: php bin/coder-resume.php <job-id> [--state-dir=<dir>]\n");
    exit(2);
}

if (!is_file($stateDir.'/coder.sqlite')) {
    fwrite(STDERR, "no coder state\n");
    exit(1);
}

try {
    $store = new Store($stateDir);
    $job = $store->job($jobId);
    if ($job === null) {
        fwrite(STDERR, "Coder job {$jobId} does not exist.\n");
        exit(1);
    }
    if ($job['state'] !== Store::FAILED) {
        fwrite(STDERR, "Coder job {$jobId} is not failed (state '{$job['state']}').\n");
        exit(1);
    }
    if (!$store->resumeJob($jobId)) {
        fwrite(STDERR, "Coder job {$jobId} cannot be resumed.\n");
        exit(1);
    }
    $resumed = $store->job($jobId);
    $state = $resumed['state'] ?? '?';
    fwrite(STDOUT, "Coder job {$jobId} resumed (state '{$state}').\n");
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
