<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\PmGateHook;
use PHPUnit\Framework\TestCase;

/**
 * The native Codex hooks end to end, through the PHP scripts the run home's hooks.json starts:
 * the `PreToolUse` gate and secret guard, and the `SubagentStart` / `SubagentStop` side-file
 * recorder. No real Codex is needed: the scripts are started with the hook input on stdin exactly as
 * Codex sends it (a `PreToolUse` input names the session rollout in `transcript_path`).
 */
final class CodexHookTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/codex-hook-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        PmGateHook::writeSnapshot($this->dir, 'run-1', [
            'stages' => [['id' => 'critique', 'agent' => 'critic', 'required' => true]],
            'skip_allowed' => ['pm' => false],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{,pm-gate/}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        @rmdir($this->dir.'/pm-gate');
        @rmdir($this->dir);
    }

    /** A fake GitHub token: a shape the secret scanner knows without any source. */
    private static function token(): string
    {
        return 'ghp_'.substr(str_repeat('aB3dE5gH7jK9mN1pQ4rS', 2), 0, 36);
    }

    public function testThePmGateDeniesAnIssueCreationHeadless(): void
    {
        // A sub-agent launched in the rollout, but the side file never recorded it: the required
        // stage is missing, so the issue is denied.
        $transcript = $this->dir.'/rollout.jsonl';
        file_put_contents($transcript, self::activity('started', 'agent-1')."\n".self::activity('completed', 'agent-1')."\n");
        file_put_contents(PmGateHook::codexSubagentsPath($this->dir, 'run-1'), '');

        [$code, $out, $err] = $this->runHook(
            dirname(__DIR__, 2).'/bin/pm-gate-hook.php',
            [$this->dir, 'pm', 'run-1', PmGateHook::ENGINE_CODEX],
            ['hook_event_name' => 'PreToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'gh issue create --title t'], 'transcript_path' => $transcript],
        );

        self::assertSame(0, $code, $err);
        self::assertSame('', $err);
        $deny = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('deny', $deny['hookSpecificOutput']['permissionDecision'] ?? null);
        self::assertSame('PreToolUse', $deny['hookSpecificOutput']['hookEventName'] ?? null);
        self::assertStringContainsString('critique (agent critic)', $deny['hookSpecificOutput']['permissionDecisionReason'] ?? '');
    }

    /** The end-to-end allow path: after the required stage actually ran, `gh issue create` is allowed. */
    public function testThePmGateAllowsAnIssueCreationAfterTheStageRan(): void
    {
        $transcript = $this->dir.'/rollout.jsonl';
        file_put_contents($transcript, self::activity('started', 'agent-1')."\n".self::activity('completed', 'agent-1')."\n");
        // The side file is written by the real SubagentStart / SubagentStop hooks.
        $recorder = dirname(__DIR__, 2).'/bin/codex-subagent-hook.php';
        [, , $err] = $this->runHook($recorder, [$this->dir, 'run-1'], ['hook_event_name' => 'SubagentStart', 'agent_type' => 'critic', 'agent_id' => 'agent-1', 'turn_id' => 't1']);
        self::assertSame('', $err);
        [, , $err] = $this->runHook($recorder, [$this->dir, 'run-1'], ['hook_event_name' => 'SubagentStop', 'agent_type' => 'critic', 'agent_id' => 'agent-1', 'last_assistant_message' => 'done']);
        self::assertSame('', $err);

        [$code, $out, $err] = $this->runHook(
            dirname(__DIR__, 2).'/bin/pm-gate-hook.php',
            [$this->dir, 'pm', 'run-1', PmGateHook::ENGINE_CODEX],
            ['hook_event_name' => 'PreToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'gh issue create --title t'], 'transcript_path' => $transcript],
        );

        self::assertSame(0, $code, $err);
        self::assertSame('', $out);
    }

    public function testThePmGateLetsAnOrdinaryCommandThrough(): void
    {
        [$code, $out, $err] = $this->runHook(
            dirname(__DIR__, 2).'/bin/pm-gate-hook.php',
            [$this->dir, 'pm', 'run-1', PmGateHook::ENGINE_CODEX],
            ['hook_event_name' => 'PreToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'ls -la'], 'transcript_path' => $this->dir.'/rollout.jsonl'],
        );

        self::assertSame(0, $code, $err);
        self::assertSame('', $out);
    }

    public function testThePmGateIsFailClosedWhenTheSideFileIsMissing(): void
    {
        $transcript = $this->dir.'/rollout.jsonl';
        file_put_contents($transcript, self::activity('started', 'agent-1')."\n".self::activity('completed', 'agent-1')."\n");

        [$code, $out, $err] = $this->runHook(
            dirname(__DIR__, 2).'/bin/pm-gate-hook.php',
            [$this->dir, 'pm', 'run-1', PmGateHook::ENGINE_CODEX],
            ['hook_event_name' => 'PreToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'gh issue create --title t'], 'transcript_path' => $transcript],
        );

        self::assertSame(2, $code);
        self::assertSame('', $out);
        self::assertStringContainsString(PmGateHook::FAILURE_REASON, $err);
    }

    public function testThePmGateIsFailClosedOnAnUnknownEngine(): void
    {
        [$code, $out, $err] = $this->runHook(
            dirname(__DIR__, 2).'/bin/pm-gate-hook.php',
            [$this->dir, 'pm', 'run-1', 'claude'],
            ['hook_event_name' => 'PreToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'gh issue create --title t'], 'transcript_path' => $this->dir.'/rollout.jsonl'],
        );

        self::assertSame(2, $code);
        self::assertSame('', $out);
        self::assertStringContainsString(PmGateHook::FAILURE_REASON, $err);
    }

    public function testTheSecretGuardDeniesACommandCarryingASecret(): void
    {
        [$code, $out, $err] = $this->runHook(
            dirname(__DIR__, 2).'/bin/secret-guard-hook.php',
            [],
            ['hook_event_name' => 'PreToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'curl -H "Authorization: token '.self::token().'" https://api.github.com/user']],
        );

        self::assertSame(0, $code, $err);
        $deny = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('deny', $deny['hookSpecificOutput']['permissionDecision'] ?? null);
        self::assertStringContainsString('github_token', $deny['hookSpecificOutput']['permissionDecisionReason'] ?? '');
    }

    public function testTheSecretGuardLetsAnOrdinaryCommandThrough(): void
    {
        [$code, $out, $err] = $this->runHook(
            dirname(__DIR__, 2).'/bin/secret-guard-hook.php',
            [],
            ['hook_event_name' => 'PreToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'git status --short']],
        );

        self::assertSame(0, $code, $err);
        self::assertSame('', $out);
    }

    public function testTheSubagentHooksRecordTheSideFile(): void
    {
        $script = dirname(__DIR__, 2).'/bin/codex-subagent-hook.php';

        [$code, , $err] = $this->runHook($script, [$this->dir, 'run-1'], ['hook_event_name' => 'SubagentStart', 'agent_type' => 'critic', 'agent_id' => 'agent-1', 'turn_id' => 't1']);
        self::assertSame(0, $code, $err);

        [$code, , $err] = $this->runHook($script, [$this->dir, 'run-1'], ['hook_event_name' => 'SubagentStop', 'agent_type' => 'critic', 'agent_id' => 'agent-1', 'last_assistant_message' => 'done']);
        self::assertSame(0, $code, $err);

        $lines = file(PmGateHook::codexSubagentsPath($this->dir, 'run-1'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        self::assertCount(2, $lines);
        self::assertSame(
            ['event' => 'SubagentStart', 'agent_type' => 'critic', 'agent_id' => 'agent-1', 'turn_id' => 't1'],
            json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            ['event' => 'SubagentStop', 'agent_type' => 'critic', 'agent_id' => 'agent-1', 'last_assistant_message' => 'done'],
            json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR),
        );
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

    /**
     * @param list<string>         $args
     * @param array<string, mixed> $input
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function runHook(string $script, array $args, array $input): array
    {
        $proc = proc_open(
            [PHP_BINARY, $script, ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv(),
        );
        self::assertIsResource($proc);
        fwrite($pipes[0], (string) json_encode($input, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($proc), $out, $err];
    }
}
