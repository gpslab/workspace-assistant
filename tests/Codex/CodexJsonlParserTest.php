<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\Codex\CodexJsonlParser;
use GpsLab\WorkspaceAssistant\Codex\CodexTurn;
use GpsLab\WorkspaceAssistant\UsageTotals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodexJsonlParser::class)]
#[CoversClass(CodexTurn::class)]
final class CodexJsonlParserTest extends TestCase
{
    public function testSessionIdComesFromThreadStarted(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"thread.started","thread_id":"codex-thread-123"}',
            '{"type":"item.completed","item":{"type":"agent_message","text":"done"}}',
        ]);

        self::assertSame('codex-thread-123', $turn->sessionId);
    }

    public function testFinalTextIsTheLastFinalAnswerAgentMessageItem(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"thread.started","thread_id":"t"}',
            '{"type":"item.completed","item":{"type":"agent_message","phase":"final_answer","text":"the first answer"}}',
            '{"type":"item.completed","item":{"type":"agent_message","phase":"final_answer","text":"the last answer"}}',
        ]);

        self::assertSame('the last answer', $turn->finalText);
    }

    public function testAnAgentMessageInAnotherPhaseIsNotTheAnswer(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"item.updated","item":{"type":"agent_message","phase":"running","text":"let me think"}}',
            '{"type":"item.completed","item":{"type":"agent_message","phase":"final_answer","text":"the answer"}}',
        ]);

        self::assertSame('the answer', $turn->finalText);
    }

    /** A stream that omits the `phase` on the completed message still yields the answer. */
    public function testAnAgentMessageWithoutAPhaseIsTakenAsTheAnswer(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"item.completed","item":{"type":"agent_message","text":"the answer"}}',
        ]);

        self::assertSame('the answer', $turn->finalText);
    }

    public function testTransientErrorEventsAreNotFatal(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"thread.started","thread_id":"t1"}',
            '{"type":"error","error":{"message":"a transient tool error"}}',
            '{"type":"item.completed","item":{"type":"agent_message","phase":"final_answer","text":"Still finished."}}',
        ]);

        self::assertSame('t1', $turn->sessionId);
        self::assertSame('Still finished.', $turn->finalText);
        // The transient error is recorded for diagnostics only, never as a run failure.
        self::assertSame('a transient tool error', $turn->error);
    }

    public function testACommandExecutionItemIsAShellCallAndAnMcpToolCallIsATool(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"item.completed","item":{"type":"command_execution","command":"ls -la","exit_code":0}}',
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"read","server":"fs"}}',
        ]);

        self::assertSame(
            [
                ['category' => 'command_execution', 'tool' => 'shell', 'command' => 'ls -la', 'status' => 'completed'],
                ['category' => 'mcp_tool_call', 'tool' => 'read', 'command' => null, 'status' => null],
            ],
            $turn->toolCalls,
        );
    }

    public function testACommandExecutionWithANonZeroExitIsAnError(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"item.completed","item":{"type":"command_execution","command":"false","exit_code":1}}',
        ]);

        self::assertSame([['category' => 'command_execution', 'tool' => 'shell', 'command' => 'false', 'status' => 'error']], $turn->toolCalls);
    }

    public function testANamedMcpCallPreservesItsCategoryAndName(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"lookup"}}',
        ]);

        self::assertSame(
            [['category' => 'mcp_tool_call', 'tool' => 'lookup', 'command' => null, 'status' => null]],
            $turn->toolCalls,
        );
    }

    public function testACollabToolCallIsASubagentSpawn(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"spawn_agent"}}',
        ]);

        self::assertSame(
            [['category' => 'collab_tool_call', 'tool' => 'spawn_agent', 'command' => null, 'status' => null]],
            $turn->toolCalls,
        );
        self::assertTrue($turn->hasSubagent);
    }

    public function testASpawnAgentCallMarksTheRun(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"spawn_agent"}}',
        ]);

        self::assertTrue($turn->hasSubagent);
    }

    public function testUsageComesFromTurnCompleted(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"turn.completed","usage":{"input_tokens":100,"output_tokens":50,"cached_input_tokens":10}}',
        ]);

        // Codex reports no cache-creation figure: cached_input_tokens is the cache read.
        self::assertEquals(new UsageTotals(100, 0, 10, 50, null), $turn->usage);
    }

    public function testAFailedTurnCapturesItsError(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"thread.started","thread_id":"t"}',
            '{"type":"turn.failed","error":{"message":"Your plan has reached its usage limit."}}',
        ]);

        self::assertSame('Your plan has reached its usage limit.', $turn->error);
        self::assertSame('', $turn->finalText);
    }

    public function testMalformedLinesAreSkipped(): void
    {
        $turn = CodexJsonlParser::parse([
            'not json',
            '{"type":"thread.started","thread_id":"t"}',
            '42',
            '{"type":"item.completed","item":{"type":"agent_message","phase":"final_answer","text":"a"}}',
        ]);

        self::assertSame('t', $turn->sessionId);
        self::assertSame('a', $turn->finalText);
    }
}
