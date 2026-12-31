<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

use GpsLab\WorkspaceAssistant\UsageTotals;

/**
 * Parses the JSONL of `codex exec --json` into one {@see CodexTurn}.
 *
 * Pure: it consumes a list of pre-read JSONL lines and performs no I/O. The event stream is the
 * Codex `codex-rs` thread-event JSONL: top-level types `thread.started`, `turn.started`,
 * `turn.completed`, `turn.failed`, `item.started` / `item.updated` / `item.completed` and `error`.
 * The assistant's text is an `item.*` event whose `item.type` is `agent_message`; the shell and
 * other tool calls are `item.*` events whose `item.type` is `command_execution`,
 * `mcp_tool_call`, `file_change`, `web_search` and so on. The schema is undocumented upstream, so
 * the parser is pinned by the fixtures in `tests/Codex/` that mirror a recorded `codex exec --json`
 * run; a Codex self-update that changes the stream is the same breakage risk as every other engine.
 *
 * - session id    ← `thread.started.thread_id`;
 * - final text    ← the last `agent_message` item in the `final_answer` phase (a missing `phase` is
 *                   taken as the answer too: some versions omit it on the completed item);
 * - shell call    ← `item.command_execution.command`; other tools ← `item.mcp_tool_call.tool`,
 *                   `item.file_change`, `item.web_search`, …;
 * - usage         ← `turn.completed.usage` (`input_tokens`, `cached_input_tokens`, `output_tokens`);
 * - error         ← `turn.failed.error.message` (or a transient `error` event), kept for diagnostics
 *                   and limit classification; a transient `error` event is never fatal.
 */
final class CodexJsonlParser
{
    /**
     * @param list<string> $lines the JSONL lines of one run, in order
     */
    public static function parse(array $lines): CodexTurn
    {
        $sessionId = null;
        $finalText = '';
        /** @var list<array{tool: string, command: string|null, status: string|null}> $toolCalls */
        $toolCalls = [];
        $usage = null;
        $hasSubagent = false;
        $error = null;

        foreach ($lines as $line) {
            $event = json_decode($line, true);
            if (!is_array($event)) {
                continue;
            }

            $type = $event['type'] ?? null;

            if ($type === 'thread.started') {
                $threadId = $event['thread_id'] ?? null;
                if (is_string($threadId) && $threadId !== '' && $sessionId === null) {
                    $sessionId = $threadId;
                }
            } elseif (is_string($type) && str_starts_with($type, 'item.')) {
                $item = is_array($event['item'] ?? null) ? $event['item'] : [];
                if (($item['type'] ?? null) === 'agent_message') {
                    $finalText = self::agentText($item, $finalText);
                }
                $toolCall = self::itemToolCall($item, $hasSubagent);
                if ($toolCall !== null) {
                    $toolCalls[] = $toolCall;
                }
            } elseif ($type === 'turn.completed') {
                $parsed = self::usage($event['usage'] ?? null);
                if ($parsed !== null) {
                    $usage = $parsed;
                }
            } elseif ($type === 'turn.failed') {
                $message = self::message($event['error'] ?? null);
                if ($message !== null) {
                    $error = $message;
                }
            } elseif ($type === 'error') {
                $message = self::message($event['error'] ?? null) ?? (is_string($event['message'] ?? null) ? $event['message'] : null);
                if ($message !== null) {
                    $error = $message;
                }
            }
        }

        return new CodexTurn($sessionId, $finalText, $toolCalls, $usage, $hasSubagent, $error);
    }

    /**
     * The text of an `agent_message` item: the final answer is the item in the `final_answer` phase.
     * A missing `phase` is taken as the answer too (the last such text wins), so a stream that omits
     * the phase still yields the answer.
     *
     * @param array<string, mixed> $item
     */
    private static function agentText(array $item, string $current): string
    {
        $phase = $item['phase'] ?? null;
        if ($phase !== null && $phase !== 'final_answer') {
            return $current;
        }
        $text = $item['text'] ?? null;

        return is_string($text) ? $text : $current;
    }

    /**
     * The neutral record of one `item.*` event, or null when the item is not a tool call.
     *
     * A `command_execution` item is a shell call (the `command`); the other tool calls
     * (`mcp_tool_call`, `file_change`, `web_search`, …) carry a tool name and no command. Codex
     * addresses a sub-agent through the `spawn_agent` tool, which marks {@see CodexTurn::$hasSubagent}.
     *
     * @param array<string, mixed> $item        the `item` object of an `item.*` event
     * @param bool                 $hasSubagent set when a `spawn_agent` call is seen
     *
     * @return array{tool: string, command: string|null, status: string|null}|null
     */
    private static function itemToolCall(array $item, bool &$hasSubagent): ?array
    {
        $type = $item['type'] ?? null;
        $tool = $item['tool'] ?? null;

        if ($type === 'spawn_agent' || $tool === 'spawn_agent') {
            $hasSubagent = true;
        }

        if ($type === 'command_execution') {
            return [
                'tool' => 'shell',
                'command' => is_string($item['command'] ?? null) ? $item['command'] : null,
                'status' => self::commandStatus($item),
            ];
        }
        if ($type === 'mcp_tool_call') {
            return [
                'tool' => is_string($tool) && $tool !== '' ? $tool : 'mcp_tool_call',
                'command' => null,
                'status' => null,
            ];
        }
        if (in_array($type, ['file_change', 'web_search', 'spawn_agent'], true)) {
            return [
                'tool' => (string) $type,
                'command' => null,
                'status' => null,
            ];
        }

        return null;
    }

    /**
     * The status of a `command_execution` item from its exit code; null when it carries none.
     *
     * @param array<string, mixed> $item
     */
    private static function commandStatus(array $item): ?string
    {
        $exit = $item['exit_code'] ?? null;
        if (!is_int($exit) && !is_float($exit)) {
            return null;
        }

        return (int) $exit === 0 ? 'completed' : 'error';
    }

    /**
     * The `usage` object of a `turn.completed` event as {@see UsageTotals}, or null when it carries
     * no token figures. Codex reports `input_tokens`, `cached_input_tokens` (the cache read) and
     * `output_tokens`; it reports no cache-creation figure.
     *
     * @param mixed $usage the `usage` object of a `turn.completed` event
     */
    private static function usage(mixed $usage): ?UsageTotals
    {
        if (!is_array($usage) || $usage === []) {
            return null;
        }

        $input = self::countTokens($usage['input_tokens'] ?? null);
        $output = self::countTokens($usage['output_tokens'] ?? null);
        $cacheRead = self::countTokens($usage['cached_input_tokens'] ?? null);

        if ($input === 0 && $output === 0 && $cacheRead === 0) {
            return null;
        }

        return new UsageTotals($input, 0, $cacheRead, $output, null);
    }

    /** The message of an `error` object (`turn.failed.error` / `error.error`), or null. */
    private static function message(mixed $error): ?string
    {
        if (!is_array($error)) {
            return null;
        }
        $message = $error['message'] ?? null;

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }

    /** A single token count, or 0 when the value is missing or not a non-negative number. */
    private static function countTokens(mixed $value): int
    {
        if ((is_int($value) || is_float($value)) && $value >= 0) {
            return (int) $value;
        }

        return 0;
    }
}
