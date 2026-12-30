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
            '{"type":"agent_message","phase":"final_answer","text":"done"}',
        ]);

        self::assertSame('codex-thread-123', $turn->sessionId);
    }

    public function testFinalTextIsTheLastFinalAnswerAgentMessage(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"thread.started","thread_id":"t"}',
            '{"type":"agent_message","phase":"final_answer","text":"the first answer"}',
            '{"type":"agent_message","phase":"final_answer","text":"the last answer"}',
        ]);

        self::assertSame('the last answer', $turn->finalText);
    }

    public function testAnAgentMessageWithoutTheFinalAnswerPhaseIsNotTheAnswer(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"agent_message","phase":"thinking","text":"let me think"}',
            '{"type":"agent_message","phase":"final_answer","text":"the answer"}',
        ]);

        self::assertSame('the answer', $turn->finalText);
    }

    public function testTransientErrorEventsAreNotFatal(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"thread.started","thread_id":"t1"}',
            '{"type":"error","message":"a transient tool error"}',
            '{"type":"agent_message","phase":"final_answer","text":"Still finished."}',
        ]);

        self::assertSame('t1', $turn->sessionId);
        self::assertSame('Still finished.', $turn->finalText);
        // The transient error is recorded for diagnostics only, never as a run failure.
        self::assertSame('a transient tool error', $turn->error);
    }

    public function testACommandExecutionItemIsAShellCallAndAToolCallIsATool(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"item.completed","item":{"type":"command_execution","command":"ls -la","status":"completed"}}',
            '{"type":"item.completed","item":{"type":"tool_call","tool":"read","status":"completed"}}',
        ]);

        self::assertSame(
            [
                ['tool' => 'shell', 'command' => 'ls -la', 'status' => 'completed'],
                ['tool' => 'read', 'command' => null, 'status' => 'completed'],
            ],
            $turn->toolCalls,
        );
    }

    public function testASpawnAgentToolCallMarksTheRun(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"item.completed","item":{"type":"tool_call","tool":"spawn_agent","status":"completed"}}',
        ]);

        self::assertTrue($turn->hasSubagent);
    }

    public function testUsageComesFromTurnCompleted(): void
    {
        $turn = CodexJsonlParser::parse([
            '{"type":"turn.completed","usage":{"input_tokens":100,"output_tokens":50,"cache_read_input_tokens":10,"cache_creation_input_tokens":5}}',
        ]);

        self::assertEquals(new UsageTotals(100, 5, 10, 50, null), $turn->usage);
    }

    public function testMalformedLinesAreSkipped(): void
    {
        $turn = CodexJsonlParser::parse([
            'not json',
            '{"type":"thread.started","thread_id":"t"}',
            '42',
            '{"type":"agent_message","phase":"final_answer","text":"a"}',
        ]);

        self::assertSame('t', $turn->sessionId);
        self::assertSame('a', $turn->finalText);
    }
}
