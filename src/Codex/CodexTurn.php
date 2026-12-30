<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

use GpsLab\WorkspaceAssistant\UsageTotals;

/**
 * The engine-neutral record of one Codex run, parsed from its JSONL stdout
 * ({@see CodexJsonlParser::parse()}): the session, the answer, the tool calls, the usage and the
 * last transient `error` message of the run.
 *
 * An `error` event is never fatal: it is a transient tool-level error, and the run's outcome is
 * decided by the process exit code, not by any `error` event. The message is kept only for
 * diagnostics and limit classification.
 */
final class CodexTurn
{
    /**
     * @param list<array{tool: string, command: string|null, status: string|null}> $toolCalls
     *                                                                                        tool calls of the run in event order (`item.*` with a
     *                                                                                        `command_execution` / `tool_call` type)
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
