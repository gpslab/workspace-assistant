<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

use GpsLab\WorkspaceAssistant\UsageTotals;

/**
 * Parses the JSONL of `codex exec --json` into one {@see CodexTurn}.
 *
 * Pure: it consumes a list of pre-read JSONL lines and performs no I/O. The event schema is
 * undocumented upstream, so the parser is verified only against the events the runner's fixtures
 * exercise:
 *
 * - session id     ← `thread.started.thread_id`;
 * - final text     ← the last `agent_message` whose `phase` is `final_answer`;
 * - shell/tool call ← `item.*` events whose `item.type` is `command_execution` (the `command`) or
 *                     `tool_call` (the `tool`);
 * - usage          ← `turn.completed.usage`;
 * - `error` events are transient and never fatal: the message is kept, but the run's outcome comes
 *   from the process exit code.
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
            } elseif ($type === 'agent_message' && ($event['phase'] ?? null) === 'final_answer') {
                $text = $event['text'] ?? null;
                if (is_string($text)) {
                    $finalText = $text;
                }
            } elseif (is_string($type) && str_starts_with($type, 'item.')) {
                $item = is_array($event['item'] ?? null) ? $event['item'] : [];
                $toolCall = self::itemToolCall($item, $hasSubagent);
                if ($toolCall !== null) {
                    $toolCalls[] = $toolCall;
                }
            } elseif ($type === 'turn.completed') {
                $parsed = self::usage($event['usage'] ?? null);
                if ($parsed !== null) {
                    $usage = $parsed;
                }
            } elseif ($type === 'error') {
                $message = $event['message'] ?? null;
                if (is_string($message) && trim($message) !== '') {
                    $error = trim($message);
                }
            }
        }

        return new CodexTurn($sessionId, $finalText, $toolCalls, $usage, $hasSubagent, $error);
    }

    /**
     * The neutral record of one `item.*` event, or null when the item is not a tool call.
     *
     * A `command_execution` item is a shell call (the `command`); a `tool_call` item carries the
     * tool name (`tool`). Codex addresses a sub-agent through the `spawn_agent` tool.
     *
     * @param array<string, mixed> $item        the `item` object of an `item.*` event
     * @param bool                 $hasSubagent set when a `spawn_agent` call is seen
     *
     * @return array{tool: string, command: string|null, status: string|null}|null
     */
    private static function itemToolCall(array $item, bool &$hasSubagent): ?array
    {
        $type = $item['type'] ?? null;
        $status = is_string($item['status'] ?? null) ? $item['status'] : null;

        if ($type === 'command_execution') {
            $command = $item['command'] ?? null;

            return [
                'tool' => 'shell',
                'command' => is_string($command) ? $command : null,
                'status' => $status,
            ];
        }
        if ($type === 'tool_call') {
            $tool = $item['tool'] ?? null;
            if ($tool === 'spawn_agent') {
                $hasSubagent = true;
            }

            return [
                'tool' => is_string($tool) ? $tool : '',
                'command' => null,
                'status' => $status,
            ];
        }

        return null;
    }

    /**
     * The `usage` object of a `turn.completed` event as {@see UsageTotals}, or null when it carries
     * no token figures.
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
        $cacheRead = self::countTokens($usage['cache_read_input_tokens'] ?? null);
        $cacheWrite = self::countTokens($usage['cache_creation_input_tokens'] ?? null);
        $cost = $usage['total_cost_usd'] ?? null;

        if ($input === 0 && $output === 0 && $cacheRead === 0 && $cacheWrite === 0 && !is_int($cost) && !is_float($cost)) {
            return null;
        }

        return new UsageTotals(
            $input,
            $cacheWrite,
            $cacheRead,
            $output,
            is_int($cost) || is_float($cost) ? (float) $cost : null,
        );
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
