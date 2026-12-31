<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

use GpsLab\WorkspaceAssistant\UsageTotals;

/**
 * The engine-neutral record of one Codex run, parsed from its JSONL stdout
 * ({@see CodexJsonlParser::parse()}): the session, the answer, the tool calls, the usage and the
 * error text of the run.
 *
 * The `error` text comes from a `turn.failed` event (the turn's real reason) or a transient `error`
 * event. Neither is fatal by itself: the run's outcome is decided by the process exit code. The text
 * is kept only for diagnostics and limit classification.
 */
final class CodexTurn
{
    /**
     * @param list<array{tool: string, command: string|null, status: string|null}> $toolCalls
     *                                                                                        tool calls of the run in event order (`item.*` with a
     *                                                                                        `command_execution` / `mcp_tool_call` / `file_change` / … type)
     */
    public function __construct(
        public readonly ?string $sessionId,
        public readonly string $finalText,
        public readonly array $toolCalls,
        public readonly ?UsageTotals $usage,
        public readonly bool $hasSubagent,
        public readonly ?string $error,
    ) {
    }
}
