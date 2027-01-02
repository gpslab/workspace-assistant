<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Epic\ColdFindings;
use GpsLab\WorkspaceAssistant\Epic\Run;

/*
 * Stop hook of review mode (see ReviewStatusHook). Called by claude and by codex, not by the bot:
 * php bin/review-stop-hook.php <STATE_DIR> [--forge=<FORGE>] [--json-stdout=<FILE>], with the Stop
 * event JSON on stdin. A Claude call reads its stream-json `transcript_path`; a Codex call passes
 * `--json-stdout=<FILE>` (the bot's captured `codex exec --json` stdout) and never parses its own
 * `transcript_path` (a different internal schema).
 *
 * Fail-open: any hook error lets the turn go (exit 0), but it is written to
 * <STATE_DIR>/review-hook.log — it is not lost silently. stdout carries only the decision
 * JSON: a warning/deprecation before it would break claude's parsing.
 * The one exception: a block decision survives a failure to load the reason texts
 * (a hardcoded reason is returned), so the hook never turns a block into a pass.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__.'/../bootstrap.php';

// The hook is run by claude and does not load Config: apply TIMEZONE from .env separately.
try {
    Timezone::applyFromEnvFile(__DIR__.'/../.env');
} catch (\Throwable) {
    // Fail-open: keep UTC.
}

$stateDir = rtrim((string) ($argv[1] ?? ''), '/');
// Only selects the reason text; a missing or unknown value means github (older settings keep working).
$forge = Config::FORGE_GITHUB;
// A Codex call passes the bot's captured `codex exec --json` stdout; a Claude call does not. The
// turn record is then built from that file (see CodexJsonlParser), never from `transcript_path`.
$jsonStdoutPath = '';
foreach (array_slice($argv ?? [], 2) as $arg) {
    if ($arg === '--forge='.Config::FORGE_GITLAB) {
        $forge = Config::FORGE_GITLAB;
    } elseif (str_starts_with($arg, '--json-stdout=')) {
        $jsonStdoutPath = substr($arg, strlen('--json-stdout='));
    }
}
$log = static function (string $line) use ($stateDir): void {
    if ($stateDir !== '') {
        @file_put_contents($stateDir.'/review-hook.log', '['.date('Y-m-d H:i:sP').'] '.$line."\n", FILE_APPEND);
    }
};

try {
    $input = json_decode((string) stream_get_contents(STDIN), true);
    if (!is_array($input)) {
        throw new \RuntimeException('stdin is not JSON');
    }
    $sessionId = (string) ($input['session_id'] ?? '');
    $transcriptPath = (string) ($input['transcript_path'] ?? '');
    $lines = $transcriptPath !== '' && is_file($transcriptPath)
        ? (file($transcriptPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])
        : [];

    // Cold reviewer finding ids (manual review). In an epic run the id check
    // is skipped: coverage is checked there by the signal.
    $ids = null;
    $idsFile = (string) getenv(ColdFindings::IDS_ENV);
    if ($idsFile !== '' && (string) getenv(Run::SIGNAL_ENV) === '' && is_file($idsFile)) {
        $decoded = json_decode((string) file_get_contents($idsFile), true);
        $ids = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : null;
    }

    // Authenticated review marker (manual review): the run id and the reviewed SHAs the marker must be
    // bound to. Only a manual review carries the marker env; an epic review run keeps its `epic:` marker.
    $markerRunId = (string) getenv(ReviewStatusHook::MARKER_RUN_ENV);
    $markerShas = [];
    $shasFile = '';
    if ($markerRunId !== '') {
        $shasFile = (string) getenv(ReviewCommitHook::SHAS_ENV);
        if ($shasFile !== '' && is_file($shasFile)) {
            try {
                $markerShas = ReviewCommitHook::readShas($shasFile);
            } catch (\Throwable $e) {
                $log('marker shas not read: '.$e->getMessage());
            }
        }
    }

    // The turn as the check reads it: the Bash calls of the last turn with the outcome of each and the
    // reply. Shared with the Bot's post-run check of an engine without Stop hooks (see JobRunner). A
    // Codex call reads the bot's `--json` stdout (the same source the Bot's own turnRecord() uses);
    // a Claude call reads its stream-json transcript.
    if ($jsonStdoutPath !== '') {
        $jsonLines = is_file($jsonStdoutPath)
            ? (file($jsonStdoutPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])
            : [];
        $turn = ReviewStatusHook::codexTurnRecord($jsonLines, ReviewStatusHook::replyOf($input));
    } else {
        $turn = ReviewStatusHook::turnRecord($lines, ReviewStatusHook::replyOf($input));
    }

    $publication = new ReviewPublication(new GhClient(), $markerRunId, (int) getenv(ReviewPublication::START_ENV));
    $scopedRetry = $shasFile !== '' && is_file($shasFile.'.retry');
    $decision = $publication->decide($turn, ($input['stop_hook_active'] ?? false) === true || $scopedRetry, $ids, $forge, $markerShas, $scopedRetry);
    if ($decision === ReviewStatusHook::BLOCK && $publication->missing !== []) {
        try {
            ReviewCommitHook::writeRetry($shasFile, $publication->missing);
        } catch (\Throwable) {
            $decision = ReviewStatusHook::MISSING;
        }
    }
    $log("{$sessionId} {$decision}");

    if ($decision === ReviewStatusHook::BLOCK) {
        echo json_encode(['decision' => 'block', 'reason' => ReviewStatusHook::reasonForTurnOrFallback($turn, $ids, static fn (\Throwable $e) => $log('reason error: '.$e->getMessage()), $forge, $markerRunId, $publication->missing ?: $markerShas).$publication->scope()], JSON_UNESCAPED_UNICODE);
    } elseif ($decision === ReviewStatusHook::MISSING) {
        $publication->markMissing($stateDir, $sessionId, $turn, $ids);
    }
} catch (\Throwable $e) {
    $log('error: '.$e->getMessage());
}

exit(0);
