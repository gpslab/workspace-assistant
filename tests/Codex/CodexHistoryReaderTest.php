<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\Codex\CodexHistoryReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodexHistoryReader::class)]
final class CodexHistoryReaderTest extends TestCase
{
    public function testACompletedStageIsCountedFromTheJsonlAndTheSideFile(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"spawn_agent","id":"c1"}}',
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"wait","id":"c2"}}',
            ],
            [
                '{"event":"SubagentStart","agent_type":"critic","agent_id":"agent-1","turn_id":"t1"}',
                '{"event":"SubagentStop","agent_type":"critic","agent_id":"agent-1","last_assistant_message":"done"}',
            ],
        );

        self::assertSame(
            [
                ['agent' => 'critic', 'callAt' => 0, 'resultAt' => 1, 'completed' => true, 'asyncLaunched' => false, 'isSidechain' => false],
            ],
            $calls,
        );
    }

    public function testAStartWithoutAStopIsNotCompleted(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"spawn_agent","id":"c1"}}',
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"wait","id":"c2"}}',
            ],
            [
                '{"event":"SubagentStart","agent_type":"critic","agent_id":"agent-1","turn_id":"t1"}',
            ],
        );

        self::assertSame(
            [
                ['agent' => 'critic', 'callAt' => 0, 'resultAt' => null, 'completed' => false, 'asyncLaunched' => false, 'isSidechain' => false],
            ],
            $calls,
        );
    }

    /** The JSONL `spawn_agent` carries no agent name: without the side file there is nothing to count. */
    public function testWithoutTheSideFileNoStageIsCounted(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"spawn_agent","id":"c1"}}',
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"wait","id":"c2"}}',
            ],
            [],
        );

        self::assertSame([], $calls);
    }

    public function testTheWindowDropsStagesBeforeTheLastIssueCreationFollowedByAnAuthorMessage(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"spawn_agent","id":"c1"}}',
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"wait","id":"c2"}}',
                '{"type":"item.completed","item":{"type":"command_execution","command":"gh issue create --title t","exit_code":0}}',
                '{"type":"item.completed","item":{"type":"user_message","text":"reply"}}',
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"spawn_agent","id":"c3"}}',
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"wait","id":"c4"}}',
            ],
            [
                '{"event":"SubagentStart","agent_type":"critic","agent_id":"agent-1","turn_id":"t1"}',
                '{"event":"SubagentStop","agent_type":"critic","agent_id":"agent-1","last_assistant_message":"done"}',
                '{"event":"SubagentStart","agent_type":"verifier","agent_id":"agent-2","turn_id":"t2"}',
                '{"event":"SubagentStop","agent_type":"verifier","agent_id":"agent-2","last_assistant_message":"done"}',
            ],
        );

        self::assertSame(
            [
                ['agent' => 'verifier', 'callAt' => 4, 'resultAt' => 5, 'completed' => true, 'asyncLaunched' => false, 'isSidechain' => false],
            ],
            $calls,
        );
    }

    /** An argv-list command is joined, so an issue-creating command still opens the window. */
    public function testAnArgvListCommandIsJoinedForIssueDetection(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                '{"type":"item.completed","item":{"type":"command_execution","command":["gh","issue","create","--title","t"],"exit_code":0}}',
                '{"type":"item.completed","item":{"type":"user_message","text":"reply"}}',
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"spawn_agent","id":"c1"}}',
                '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"wait","id":"c2"}}',
            ],
            [
                '{"event":"SubagentStart","agent_type":"critic","agent_id":"agent-1","turn_id":"t1"}',
                '{"event":"SubagentStop","agent_type":"critic","agent_id":"agent-1","last_assistant_message":"done"}',
            ],
        );

        self::assertSame(
            [
                ['agent' => 'critic', 'callAt' => 2, 'resultAt' => 3, 'completed' => true, 'asyncLaunched' => false, 'isSidechain' => false],
            ],
            $calls,
        );
    }

    public function testFromFilesReadsBothSources(): void
    {
        $dir = sys_get_temp_dir().'/codex-history-'.bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        $jsonl = $dir.'/transcript.jsonl';
        $side = $dir.'/subagents.jsonl';
        file_put_contents($jsonl, "{\"type\":\"item.completed\",\"item\":{\"type\":\"collab_tool_call\",\"tool\":\"spawn_agent\"}}\n");
        file_put_contents($side, "{\"event\":\"SubagentStart\",\"agent_type\":\"critic\",\"agent_id\":\"a\"}\n{\"event\":\"SubagentStop\",\"agent_type\":\"critic\",\"agent_id\":\"a\"}\n");

        try {
            $calls = CodexHistoryReader::fromFiles($jsonl, $side);

            self::assertCount(1, $calls);
            self::assertSame('critic', $calls[0]['agent']);
            self::assertTrue($calls[0]['completed']);
        } finally {
            unlink($jsonl);
            unlink($side);
            rmdir($dir);
        }
    }

    public function testAMissingFileFailsClosed(): void
    {
        $this->expectException(\RuntimeException::class);

        CodexHistoryReader::fromFiles('/nonexistent/transcript.jsonl', '/nonexistent/subagents.jsonl');
    }
}
