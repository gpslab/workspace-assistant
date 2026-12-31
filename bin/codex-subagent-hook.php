<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

/*
 * SubagentStart / SubagentStop hook of a Codex run, registered by the run home's hooks.json (see
 * CodexConfigRenderer): php bin/codex-subagent-hook.php <STATE_DIR> <run id>, with the hook event
 * JSON on stdin. It appends one record per event to the per-run side file named by
 * PmGateHook::codexSubagentsPath(): `{event, agent_type, agent_id, turn_id}` for a start and
 * `{event, agent_type, agent_id, last_assistant_message}` for a stop. The PM gate merges that side
 * file with the JSONL transcript ({@see CodexHistoryReader}) to count the stages.
 *
 * Fail-closed: any failure (including the bootstrap not loading) exits 2 with a reason on stderr. The
 * hook is an observation hook, so the failure does not block the sub-agent itself — but a missing
 * record makes the gate deny, so an unrecorded stage can never pass silently.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

try {
    if ((include __DIR__.'/../bootstrap.php') === false) {
        throw new \RuntimeException('bootstrap cannot be loaded');
    }

    $stateDir = rtrim((string) ($argv[1] ?? ''), '/');
    $runId = (string) ($argv[2] ?? '');
    if ($stateDir === '' || preg_match('/^[A-Za-z0-9-]+$/', $runId) !== 1) {
        throw new \RuntimeException('bad arguments');
    }

    $input = json_decode((string) stream_get_contents(STDIN), true);
    if (!is_array($input)) {
        throw new \RuntimeException('stdin is not JSON');
    }

    $event = $input['hook_event_name'] ?? null;
    $agentType = is_string($input['agent_type'] ?? null) ? $input['agent_type'] : '';
    $agentId = is_string($input['agent_id'] ?? null) ? $input['agent_id'] : '';
    if ($agentType === '' || $agentId === '') {
        throw new \RuntimeException('the hook input carries no sub-agent identity');
    }

    $record = match ($event) {
        'SubagentStart' => [
            'event' => 'SubagentStart',
            'agent_type' => $agentType,
            'agent_id' => $agentId,
            'turn_id' => is_string($input['turn_id'] ?? null) ? $input['turn_id'] : null,
        ],
        'SubagentStop' => [
            'event' => 'SubagentStop',
            'agent_type' => $agentType,
            'agent_id' => $agentId,
            'last_assistant_message' => is_string($input['last_assistant_message'] ?? null) ? $input['last_assistant_message'] : null,
        ],
        default => throw new \RuntimeException('the hook input is neither SubagentStart nor SubagentStop'),
    };

    $path = PmGateHook::codexSubagentsPath($stateDir, $runId);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new \RuntimeException('cannot create the side-file directory');
    }
    if (@file_put_contents($path, json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND) === false) {
        throw new \RuntimeException('cannot append the sub-agent record');
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'the sub-agent hook failed: '.$e->getMessage()."\n");
    exit(2);
}

exit(0);
