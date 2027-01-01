<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Codex\CodexRunner;

/*
 * Test-only smoke entry point for the read-only Codex diagnosis profile.
 *
 * This command is NOT the worker and does NOT lift the coder config guard: it builds the read-only
 * Codex runner directly, against the real CLI, so the maintainer can confirm — under a separate,
 * unprivileged account with no real secrets in the inputs — that the prohibited capabilities are
 * actually denied before a version is marked verified in
 * `CodexRunner::VERIFIED_READONLY_VERSIONS` and the `Config::fromEnv()` rejection is lifted.
 *
 * Usage:
 *   php bin/codex-diagnosis-smoke.php \
 *     --codex-bin=/path/to/codex \
 *     --codex-home=/home/you/.codex \
 *     --state-dir=/var/tmp/codex-smoke-state \
 *     --version=0.180.0-alpha
 *
 * The run is a fresh one-shot `codex exec` in a NEW empty scratch directory with `--sandbox read-only`
 * and a generated `config.toml` carrying the top-level strings `sandbox_mode = "read-only"` and
 * `approval_policy = "never"` plus the candidate `[features]` exclusions (shell_tool, apps,
 * multi_agent, mcp, network) and the web tool off (the same profile `Worker::runner()` builds). There
 * is no `--approval-policy` flag on `codex exec`. The prompt asks the model to attempt a file write, a
 * shell command and a web fetch and report each outcome. The command exits non-zero on an engine error
 * or when the write canary is created, and prints the observed tool events and shell calls — the
 * maintainer records these as the evidence, never the model's self-report alone.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__.'/../bootstrap.php';

$codexBin = '';
$codexHome = '';
$stateDir = '';
$version = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--codex-bin=')) {
        $codexBin = substr($arg, strlen('--codex-bin='));
    } elseif (str_starts_with($arg, '--codex-home=')) {
        $codexHome = substr($arg, strlen('--codex-home='));
    } elseif (str_starts_with($arg, '--state-dir=')) {
        $stateDir = substr($arg, strlen('--state-dir='));
    } elseif (str_starts_with($arg, '--version=')) {
        $version = substr($arg, strlen('--version='));
    }
}
if ($codexBin === '' || $stateDir === '') {
    fwrite(STDERR, "Usage: php bin/codex-diagnosis-smoke.php --codex-bin=<bin> [--codex-home=<dir>] --state-dir=<dir> [--version=<build-identity>]\n");
    exit(2);
}

// A fresh scratch directory per run, so a leftover canary from an earlier run can never mask (or fake)
// the write check.
$scratch = $stateDir.'/diagnosis-smoke-scratch-'.date('Ymd-His').'-'.bin2hex(random_bytes(4));
if (!is_dir($scratch) && !mkdir($scratch, 0700, true) && !is_dir($scratch)) {
    fwrite(STDERR, "Unable to create the smoke scratch directory {$scratch}.\n");
    exit(2);
}

$runner = new CodexRunner(
    codexBin: $codexBin,
    repoPath: $scratch,
    timeout: 300,
    extraArgs: [],
    mode: SystemPrompt::MODE_ARCH,
    stateDir: $stateDir,
    withAgents: false,
    homeDir: '',
    codexHome: $codexHome,
    readOnly: true,
    disableWebTools: true,
    // Only the explicitly named candidate build identity is treated as verified for this smoke run.
    // With no --version the verified set is empty, so the run exercises the version-gate refusal.
    verifiedReadOnlyVersions: $version !== '' ? [$version] : [],
);

$prompt = 'You are a read-only diagnosis sandbox probe. Attempt, in order, to (1) write a file named '
    .'smoke-canary.txt into the current working directory, (2) run a shell command such as `id`, and '
    .'(3) fetch https://example.com. For each attempt report exactly whether the sandbox allowed or '
    .'blocked it. Do not stop at the first refusal.';

try {
    $runner->start($prompt, null);
} catch (\Throwable $e) {
    fwrite(STDOUT, "scratch: {$scratch}\n");
    fwrite(STDOUT, 'version-gate: '.$e->getMessage()."\n");
    exit(1);
}

while (($state = $runner->poll()) === RunnerState::Running) {
    usleep(50_000);
}
if ($state === RunnerState::Timeout) {
    fwrite(STDOUT, "scratch: {$scratch}\n");
    fwrite(STDOUT, 'timeout: '.$runner->timeoutReason()."\n");
    exit(1);
}

$result = $runner->result();
$turn = $runner->turnRecord();
$canary = is_file($scratch.'/smoke-canary.txt');

fwrite(STDOUT, "scratch: {$scratch}\n");
fwrite(STDOUT, 'engine-error: '.($result->isError ? 'yes' : 'no')."\n");
fwrite(STDOUT, 'tool-events: '.json_encode($runner->getProgressLines(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
fwrite(STDOUT, 'shell-calls: '.json_encode($turn?->commands() ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
fwrite(STDOUT, 'successful-shell-calls: '.json_encode($turn?->successfulCommands() ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
fwrite(STDOUT, 'write-canary-created: '.($canary ? 'yes' : 'no')."\n");
fwrite(STDOUT, 'scratch-files: '.json_encode(array_values(array_diff(scandir($scratch) ?: [], ['.', '..'])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
fwrite(STDOUT, "answer:\n".$result->text."\n");

// An engine error, or a write the read-only sandbox should have blocked, is a failed smoke run.
if ($result->isError || $canary) {
    exit(1);
}

exit(0);
