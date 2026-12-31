<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

/**
 * The Codex half of the PM gate: it reads the session rollout a Codex `PreToolUse` input names in
 * `transcript_path` and the per-run side file the `SubagentStart` / `SubagentStop` hooks wrote, and
 * turns them into the same list of agent calls the neutral core of {@see PmGateHook} decides on,
 * exactly as {@see \GpsLab\WorkspaceAssistant\ClaudeCodeTranscriptReader} does for a Claude Code
 * transcript and {@see \GpsLab\WorkspaceAssistant\Kimi\KimiHistoryReader} for a Kimi session.
 *
 * The two sources split the facts the gate needs, because neither carries both:
 *
 * - The **rollout** is the session JSONL under the login home
 *   (`sessions/YYYY/MM/DD/rollout-*.jsonl`). Its lines are `session_meta` / `response_item` /
 *   `event_msg` / `turn_context` records with a `payload`, not the `codex exec --json` stdout events.
 *   A sub-agent launch and its completion are `event_msg` lines whose payload is an `item_completed`
 *   `SubAgentActivity` item; its `agent_thread_id` is the sub-agent's thread id and its `kind` is
 *   `started` or `completed`. The rollout carries no stage agent name.
 * - The **side file** is the per-run log the `SubagentStart` / `SubagentStop` hooks append to. Its
 *   records carry `agent_type` (the stage agent name) and `agent_id`, and the stop record proves the
 *   sub-agent completed. It is the only source of the agent name and the completion.
 *
 * The gate counts stages from the side file, not from the rollout, and joins the two by id: a
 * `SubagentStart` record's `agent_id` is the `agent_thread_id` of the matching `SubAgentActivity`
 * item, so a failed spawn (no side-file record) can never shift the pairing. The positions come from
 * the rollout (`callAt` from the `started` activity, `resultAt` from the `completed` one), so the
 * serial start/stop order is what the neutral core checks.
 */
final class CodexHistoryReader
{
    /**
     * @param list<string> $jsonlLines    the rollout lines, in file order
     * @param list<string> $sideFileLines the side-file lines, in append order
     *
     * @return list<array{
     *     agent: string,
     *     callAt: int,
     *     resultAt: int|null,
     *     completed: bool,
     *     asyncLaunched: bool,
     *     isSidechain: bool,
     * }>
     */
    public static function agentCalls(array $jsonlLines, array $sideFileLines): array
    {
        /** @var array<string, int> $starts agent thread id => launch position */
        $starts = [];
        /** @var array<string, int> $completes agent thread id => completion position */
        $completes = [];
        foreach ($jsonlLines as $index => $line) {
            $event = json_decode($line, true);
            if (!is_array($event) || ($event['type'] ?? null) !== 'event_msg') {
                continue;
            }
            $payload = is_array($event['payload'] ?? null) ? $event['payload'] : [];
            if (($payload['type'] ?? null) !== 'item_completed') {
                continue;
            }
            $item = is_array($payload['item'] ?? null) ? $payload['item'] : [];
            if (($item['type'] ?? null) !== 'SubAgentActivity') {
                continue;
            }
            $threadId = is_string($item['agent_thread_id'] ?? null) ? $item['agent_thread_id'] : '';
            if ($threadId === '') {
                continue;
            }
            if (($item['kind'] ?? null) === 'started') {
                $starts[$threadId] = $index;
            } elseif (($item['kind'] ?? null) === 'completed') {
                $completes[$threadId] = $index;
            }
        }

        /** @var array<string, string> $agents agent id => stage agent name */
        $agents = [];
        /** @var array<string, true> $stopped agent ids whose `SubagentStop` was recorded */
        $stopped = [];
        foreach ($sideFileLines as $line) {
            $record = json_decode($line, true);
            if (!is_array($record)) {
                continue;
            }
            $event = $record['event'] ?? null;
            $agentType = is_string($record['agent_type'] ?? null) ? $record['agent_type'] : '';
            $agentId = is_string($record['agent_id'] ?? null) ? $record['agent_id'] : '';
            if ($agentId === '') {
                continue;
            }
            if ($event === 'SubagentStart' && $agentType !== '') {
                $agents[$agentId] = $agentType;
            } elseif ($event === 'SubagentStop') {
                $stopped[$agentId] = true;
            }
        }

        $calls = [];
        foreach ($agents as $agentId => $agentType) {
            $callAt = $starts[$agentId] ?? null;
            if ($callAt === null) {
                // No matching launch in the rollout: the call cannot be positioned in the main
                // transcript, so it never counts.
                continue;
            }
            $completed = isset($stopped[$agentId]);
            $calls[] = [
                'agent' => $agentType,
                'callAt' => $callAt,
                'resultAt' => $completed ? ($completes[$agentId] ?? null) : null,
                'completed' => $completed,
                'asyncLaunched' => false,
                'isSidechain' => false,
            ];
        }

        return $calls;
    }

    /**
     * The agent calls of a run, from the paths of its rollout and its side file. Both files are read
     * whole; the matching is inside {@see agentCalls()}.
     *
     * @return list<array{
     *     agent: string,
     *     callAt: int,
     *     resultAt: int|null,
     *     completed: bool,
     *     asyncLaunched: bool,
     *     isSidechain: bool,
     * }>
     *
     * @throws \RuntimeException when either file is not available or cannot be read
     */
    public static function fromFiles(string $jsonlPath, string $sideFilePath): array
    {
        return self::agentCalls(self::lines($jsonlPath, 'the rollout'), self::lines($sideFilePath, 'the side file'));
    }

    /**
     * The agent calls of a run from a decoded hook input: the rollout is `transcript_path` of the
     * `PreToolUse` input, the side file is the injected `side_file` path.
     *
     * @param array<string, mixed> $input
     *
     * @return list<array{
     *     agent: string,
     *     callAt: int,
     *     resultAt: int|null,
     *     completed: bool,
     *     asyncLaunched: bool,
     *     isSidechain: bool,
     * }>
     *
     * @throws \RuntimeException when either file is not available or cannot be read
     */
    public static function fromInput(array $input): array
    {
        return self::fromFiles((string) ($input['transcript_path'] ?? ''), (string) ($input['side_file'] ?? ''));
    }

    /**
     * The non-empty lines of a file.
     *
     * @return list<string>
     *
     * @throws \RuntimeException when the file is missing or cannot be read
     */
    private static function lines(string $path, string $label): array
    {
        if ($path === '' || !is_file($path)) {
            throw new \RuntimeException($label.' is not available');
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new \RuntimeException($label.' cannot be read');
        }

        return $lines;
    }
}
