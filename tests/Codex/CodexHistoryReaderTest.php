<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\Codex\CodexHistoryReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodexHistoryReader::class)]
final class CodexHistoryReaderTest extends TestCase
{
    public function testACompletedStageIsCountedFromTheRolloutAndTheSideFile(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                self::activity('started', 'agent-1'),
                self::activity('completed', 'agent-1'),
            ],
            [
                self::start('critic', 'agent-1'),
                self::stop('agent-1'),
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
                self::activity('started', 'agent-1'),
            ],
            [
                self::start('critic', 'agent-1'),
            ],
        );

        self::assertSame(
            [
                ['agent' => 'critic', 'callAt' => 0, 'resultAt' => null, 'completed' => false, 'asyncLaunched' => false, 'isSidechain' => false],
            ],
            $calls,
        );
    }

    /** The rollout carries no agent name: without the side file there is nothing to count. */
    public function testWithoutTheSideFileNoStageIsCounted(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                self::activity('started', 'agent-1'),
                self::activity('completed', 'agent-1'),
            ],
            [],
        );

        self::assertSame([], $calls);
    }

    /**
     * The pairing is by `agent_thread_id`, not by array position: a rollout launch that never gets a
     * side-file record (a failed spawn) must not shift the following stage onto the wrong launch.
     */
    public function testMatchingIsByIdNotByPosition(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                self::activity('started', 'agent-orphan'),
                self::activity('completed', 'agent-orphan'),
                self::activity('started', 'agent-1'),
                self::activity('completed', 'agent-1'),
            ],
            [
                self::start('critic', 'agent-1'),
                self::stop('agent-1'),
            ],
        );

        self::assertSame(
            [
                ['agent' => 'critic', 'callAt' => 2, 'resultAt' => 3, 'completed' => true, 'asyncLaunched' => false, 'isSidechain' => false],
            ],
            $calls,
        );
    }

    /**
     * Only the `item_completed` `SubAgentActivity` events count: the launch is also present as a
     * `response_item` `spawn_agent` function call, and a hypothetical `item_started` event must not be
     * counted, otherwise the same stage would be counted twice.
     */
    public function testOnlyCompletedSubAgentActivityEventsAreCounted(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                '{"type":"response_item","payload":{"type":"function_call","name":"spawn_agent","status":"completed","call_id":"call_1"}}',
                '{"type":"event_msg","payload":{"type":"item_started","item":{"type":"SubAgentActivity","kind":"started","agent_thread_id":"agent-1"}}}',
                self::activity('started', 'agent-1'),
                self::activity('completed', 'agent-1'),
            ],
            [
                self::start('critic', 'agent-1'),
                self::stop('agent-1'),
            ],
        );

        self::assertCount(1, $calls);
        self::assertSame('critic', $calls[0]['agent']);
        self::assertSame(2, $calls[0]['callAt']);
        self::assertSame(3, $calls[0]['resultAt']);
    }

    /** A repeated `wait`/completion for one agent keeps a single call, positioned at the completed event. */
    public function testARepeatedCompletionKeepsOneCall(): void
    {
        $calls = CodexHistoryReader::agentCalls(
            [
                self::activity('started', 'agent-1'),
                self::activity('completed', 'agent-1'),
                self::activity('completed', 'agent-1'),
            ],
            [
                self::start('critic', 'agent-1'),
                self::stop('agent-1'),
            ],
        );

        self::assertCount(1, $calls);
        self::assertSame('critic', $calls[0]['agent']);
        self::assertSame(2, $calls[0]['resultAt']);
    }

    public function testTheRealRolloutFixtureYieldsBothStages(): void
    {
        $jsonl = self::fixtureLines('rollout-spawn-wait');
        $side = [
            self::start('critic', 'agent-1'),
            self::stop('agent-1'),
            self::start('verifier', 'agent-2'),
            self::stop('agent-2'),
        ];

        $calls = CodexHistoryReader::agentCalls($jsonl, $side);

        self::assertCount(2, $calls);
        self::assertSame('critic', $calls[0]['agent']);
        self::assertTrue($calls[0]['completed']);
        // The verifier launches only after the critic's result returned.
        self::assertLessThan($calls[1]['callAt'], $calls[0]['resultAt']);
        self::assertSame('verifier', $calls[1]['agent']);
        self::assertTrue($calls[1]['completed']);
    }

    public function testFromFilesReadsBothSources(): void
    {
        $dir = sys_get_temp_dir().'/codex-history-'.bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        $jsonl = $dir.'/rollout.jsonl';
        $side = $dir.'/subagents.jsonl';
        file_put_contents($jsonl, self::activity('started', 'a')."\n".self::activity('completed', 'a')."\n");
        file_put_contents($side, self::start('critic', 'a')."\n".self::stop('a')."\n");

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

        CodexHistoryReader::fromFiles('/nonexistent/rollout.jsonl', '/nonexistent/subagents.jsonl');
    }

    /** One `event_msg` line whose payload is an `item_completed` `SubAgentActivity` of the given kind. */
    private static function activity(string $kind, string $threadId): string
    {
        return json_encode([
            'type' => 'event_msg',
            'payload' => [
                'type' => 'item_completed',
                'thread_id' => 'thread-main',
                'turn_id' => 'turn-1',
                'item' => [
                    'type' => 'SubAgentActivity',
                    'id' => 'activity-'.$kind.'-'.$threadId,
                    'kind' => $kind,
                    'agent_thread_id' => $threadId,
                    'agent_path' => '/root/'.$threadId,
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private static function start(string $agentType, string $agentId): string
    {
        return json_encode(['event' => 'SubagentStart', 'agent_type' => $agentType, 'agent_id' => $agentId, 'turn_id' => 'turn-1'], JSON_THROW_ON_ERROR);
    }

    private static function stop(string $agentId): string
    {
        return json_encode(['event' => 'SubagentStop', 'agent_type' => 'critic', 'agent_id' => $agentId, 'last_assistant_message' => 'done'], JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    private static function fixtureLines(string $name): array
    {
        $lines = file(__DIR__.'/../fixtures/codex/'.$name.'.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return is_array($lines) ? $lines : [];
    }
}
