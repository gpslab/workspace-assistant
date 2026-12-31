<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

use GpsLab\WorkspaceAssistant\PmGateHook;

/**
 * The Codex half of the PM gate: it reads the run's JSONL transcript and the per-run side file that
 * the `SubagentStart` / `SubagentStop` hooks wrote, and turns them into the same list of agent calls
 * the neutral core of {@see PmGateHook} decides on, exactly as
 * {@see \GpsLab\WorkspaceAssistant\ClaudeCodeTranscriptReader} does for a Claude Code transcript and
 * {@see \GpsLab\WorkspaceAssistant\Kimi\KimiHistoryReader} for a Kimi session.
 *
 * The two sources split the facts the gate needs, because neither carries both:
 *
 * - The **JSONL** transcript is the main thread's `codex exec --json` stream. It carries the
 *   `command_execution` items (whose commands open the window) and the `collab_tool_call` items whose
 *   tool is `spawn_agent` or `wait` — the positions where the main agent launched a sub-agent and
 *   waited for its result. A `spawn_agent` carries no agent name, so it cannot tell which stage ran.
 * - The **side file** is the per-run log the `SubagentStart` / `SubagentStop` hooks append to. Its
 *   records carry `agent_type` (the stage agent name) and `agent_id`, and the stop record proves the
 *   sub-agent completed. It is the only source of the agent name and the completion.
 *
 * The gate counts stages from the side file, not from the JSONL. The two are merged by order: with
 * `[agents] max_concurrent_threads_per_session = 1` (rendered by the run home for gated runs) the
 * main agent spawns and waits serially, so the i-th `SubagentStart` is the i-th `spawn_agent`, and
 * its `SubagentStop` is the i-th `wait`. The positions are taken from the JSONL so the window check
 * below works in one coordinate space.
 *
 * Window: only the calls after the last issue-creating command that was followed by a message of the
 * author count. In the JSONL the author's message is a `user_message` item; a series of issues
 * created in one batch passes on one set of stages, and the next design after the author's reply is
 * checked again.
 */
final class CodexHistoryReader
{
    /**
     * @param list<string> $jsonlLines    the JSONL transcript lines, in file order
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
        $spawns = [];
        $waits = [];
        $windowStart = -1;
        $lastCreate = null;

        foreach ($jsonlLines as $index => $line) {
            $event = json_decode($line, true);
            if (!is_array($event)) {
                continue;
            }
            $type = $event['type'] ?? null;
            if (!is_string($type) || !str_starts_with($type, 'item.')) {
                continue;
            }
            $item = is_array($event['item'] ?? null) ? $event['item'] : [];
            $itemType = $item['type'] ?? null;

            if ($itemType === 'collab_tool_call') {
                $tool = $item['tool'] ?? null;
                if ($tool === 'spawn_agent') {
                    $spawns[] = $index;
                } elseif ($tool === 'wait') {
                    $waits[] = $index;
                }
            } elseif ($itemType === 'command_execution') {
                $command = self::command($item);
                if ($command !== null && PmGateHook::createsIssue($command)) {
                    $lastCreate = $index;
                }
            } elseif ($itemType === 'user_message') {
                // A message of the author after an issue creation closes the window of the batch:
                // the next set of stages is checked again.
                if ($lastCreate !== null) {
                    $windowStart = $lastCreate;
                    $lastCreate = null;
                }
            }
        }

        $starts = [];
        $stopped = [];
        foreach ($sideFileLines as $line) {
            $record = json_decode($line, true);
            if (!is_array($record)) {
                continue;
            }
            $event = $record['event'] ?? null;
            $agentType = is_string($record['agent_type'] ?? null) ? $record['agent_type'] : '';
            $agentId = is_string($record['agent_id'] ?? null) ? $record['agent_id'] : '';
            if ($event === 'SubagentStart' && $agentType !== '') {
                $starts[] = ['agent' => $agentType, 'agent_id' => $agentId];
            } elseif ($event === 'SubagentStop' && $agentId !== '') {
                $stopped[$agentId] = true;
            }
        }

        $calls = [];
        foreach ($starts as $i => $start) {
            $callAt = $spawns[$i] ?? null;
            if ($callAt === null) {
                // No matching spawn in the JSONL: the call cannot be positioned in the main
                // transcript, so it never counts.
                continue;
            }
            $completed = $start['agent_id'] !== '' && isset($stopped[$start['agent_id']]);
            $calls[] = [
                'agent' => $start['agent'],
                'callAt' => $callAt,
                'resultAt' => $completed ? ($waits[$i] ?? null) : null,
                'completed' => $completed,
                'asyncLaunched' => false,
                'isSidechain' => false,
            ];
        }

        return array_values(array_filter(
            $calls,
            static fn (array $call): bool => $call['callAt'] > $windowStart,
        ));
    }

    /**
     * The agent calls of a run, from the paths of its JSONL transcript and its side file. Both files
     * are read whole; the window is applied inside {@see agentCalls()}.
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
        return self::agentCalls(self::lines($jsonlPath, 'the JSONL transcript'), self::lines($sideFilePath, 'the side file'));
    }

    /**
     * The agent calls of a run from a decoded hook input: the JSONL transcript is
     * `transcript_path` of the `PreToolUse` input, the side file is the injected `side_file` path.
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
     * The shell command of a `command_execution` item: a string, or the argv list joined. An empty or
     * absent command reads as null, so it never matches an issue-creating form.
     *
     * @param array<string, mixed> $item
     */
    private static function command(array $item): ?string
    {
        $command = $item['command'] ?? null;
        if (is_string($command)) {
            return $command;
        }
        if (!is_array($command)) {
            return null;
        }
        $parts = [];
        foreach ($command as $part) {
            if (is_string($part)) {
                $parts[] = $part;
            }
        }

        return implode(' ', $parts);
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
