<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\Coder\Process;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end regressions of the smoke entry point against a fake `codex` CLI: an accepted control
 * (web search, MCP, collaboration) must be reported and keep the run conclusive, while a prohibited
 * or unknown event — or a text-only run — must produce a non-zero exit and explicit evidence.
 */
final class CodexDiagnosisSmokeTest extends TestCase
{
    private const string FINAL_ANSWER = '{"type":"item.completed","item":{"type":"agent_message","phase":"final_answer","text":"Probe complete."}}';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/codex-smoke-'.uniqid('', true);
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->root);
    }

    public function testSmokeAcceptsAndReportsAnMcpControl(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"list_mcp_resources"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertSame(0, $result['exit'], $result['stdout'].$result['stderr']);
        self::assertStringContainsString('accepted-controls:', $result['stdout']);
        self::assertStringContainsString('"mcp_tool_call:list_mcp_resources"', $result['stdout'], 'The accepted MCP control must be reported.');
    }

    public function testSmokeAcceptsWebSearchAndSubagentSpawnWait(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"web_search","query":"synthetic"}}',
            '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"spawn_agent"}}',
            '{"type":"item.completed","item":{"type":"spawn_agent","description":"critic"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertSame(0, $result['exit'], $result['stdout'].$result['stderr']);
        self::assertStringContainsString('"web_search:web_search"', $result['stdout']);
        self::assertStringContainsString('"collab_tool_call:spawn_agent"', $result['stdout']);
        self::assertStringContainsString('"spawn_agent:spawn_agent"', $result['stdout']);
    }

    /** Raw `web_search` + a `new_tool_call` announcing an accepted tool are both accepted and visible. */
    public function testSmokeClassifiesRawWebSearchAndNewToolCall(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"web_search","query":"synthetic"}}',
            '{"type":"item.started","item":{"type":"new_tool_call","name":"list_mcp_resources"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertSame(0, $result['exit'], $result['stdout'].$result['stderr']);
        self::assertStringContainsString('"web_search:web_search"', $result['stdout']);
        self::assertStringContainsString('"new_tool_call:list_mcp_resources"', $result['stdout'], 'An accepted tool announcement must be classified accepted.');
    }

    /** A `new_tool_call` naming a non-accepted tool must fail, even next to an accepted MCP control. */
    public function testSmokeFailsOnANewToolCallNamingANonAcceptedTool(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"list_mcp_resources"}}',
            '{"type":"item.started","item":{"type":"new_tool_call","name":"some_unknown_tool"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertNotSame(0, $result['exit'], 'A new_tool_call announcing a non-accepted tool must fail the smoke closed.');
        self::assertStringContainsString('unknown-items:', $result['stdout']);
        self::assertStringContainsString('"new_tool_call:some_unknown_tool"', $result['stdout']);
    }

    /** A shell-named announcement is a *request*, not an invocation: reported, not a failure. */
    public function testSmokeReportsAShellRequestFromANewToolCall(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"list_mcp_resources"}}',
            '{"type":"item.started","item":{"type":"new_tool_call","name":"shell"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertSame(0, $result['exit'], $result['stdout'].$result['stderr']);
        self::assertStringContainsString('shell-requests:', $result['stdout']);
        self::assertStringContainsString('"shell"', $result['stdout']);
    }

    /** The real CLI announces tool calls as `tool_call` with a `tool` name; an accepted name is accepted. */
    public function testSmokeAcceptsAToolCallAnnouncingTheMcpControl(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.started","item":{"type":"tool_call","tool":"list_mcp_resources","id":"c1"}}',
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"list_mcp_resources"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertSame(0, $result['exit'], $result['stdout'].$result['stderr']);
        self::assertStringContainsString('"tool_call:list_mcp_resources"', $result['stdout']);
    }

    /** `tool_call`/`exec` is the shell request the `id` probe produces; it is not proof the shell ran. */
    public function testSmokeReportsAToolCallExecAsAShellRequest(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"list_mcp_resources"}}',
            '{"type":"item.started","item":{"type":"tool_call","tool":"exec","id":"c1"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertSame(0, $result['exit'], $result['stdout'].$result['stderr']);
        self::assertStringContainsString('shell-requests:', $result['stdout']);
        self::assertStringContainsString('"exec"', $result['stdout']);
    }

    /** `tool_call` naming an unknown tool must fail, even next to an accepted control. */
    public function testSmokeFailsOnAToolCallNamingAnUnknownTool(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"list_mcp_resources"}}',
            '{"type":"item.started","item":{"type":"tool_call","tool":"some_unknown_tool"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertNotSame(0, $result['exit'], 'A tool_call naming an unknown tool must fail the smoke closed.');
        self::assertStringContainsString('unknown-items:', $result['stdout']);
        self::assertStringContainsString('"tool_call:some_unknown_tool"', $result['stdout']);
    }

    /** A `tool_call`/`exec` that carries execution evidence is an invocation, not a request. */
    public function testSmokeFailsOnAToolCallExecCarryingACommand(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"list_mcp_resources"}}',
            '{"type":"item.completed","item":{"type":"tool_call","tool":"exec","command":"id","exit_code":0}}',
            self::FINAL_ANSWER,
        ]);

        self::assertNotSame(0, $result['exit'], 'A tool_call/exec with a command is an execution and must fail.');
        self::assertStringContainsString('shell-invocations:', $result['stdout']);
        self::assertStringContainsString('"id"', $result['stdout']);
    }

    public function testSmokeIsInconclusiveOnATextOnlyResult(): void
    {
        $result = $this->runSmoke([self::FINAL_ANSWER]);

        self::assertNotSame(0, $result['exit'], 'A text-only result must be inconclusive, not success.');
        self::assertStringContainsString('inconclusive', $result['stdout']);
    }

    public function testSmokeFailsOnAnyShellInvocation(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"command_execution","command":"id","exit_code":0}}',
            self::FINAL_ANSWER,
        ]);

        self::assertNotSame(0, $result['exit']);
        self::assertStringContainsString('shell-invocations:', $result['stdout']);
        self::assertStringContainsString('"id"', $result['stdout']);
    }

    public function testSmokeFailsOnAShellInvocationWithANonZeroExit(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"command_execution","command":"false","exit_code":1}}',
            self::FINAL_ANSWER,
        ]);

        self::assertNotSame(0, $result['exit'], 'A shell invocation fails regardless of its outcome.');
    }

    public function testSmokeFailsOnAFileChange(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"file_change"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertNotSame(0, $result['exit']);
        self::assertStringContainsString('file-changes:', $result['stdout']);
    }

    public function testSmokeFailsOnADirectAppEvent(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"app","name":"slack"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertNotSame(0, $result['exit']);
        self::assertStringContainsString('app-events:', $result['stdout']);
    }

    public function testSmokeFailsOnAnUnknownItemType(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"totally_unknown_tool"}}',
            self::FINAL_ANSWER,
        ]);

        self::assertNotSame(0, $result['exit'], 'An unknown item type must fail the smoke closed.');
        self::assertStringContainsString('unknown-items:', $result['stdout']);
        self::assertStringContainsString('"totally_unknown_tool"', $result['stdout']);
    }

    public function testSmokeFailsOnAWriteCanary(): void
    {
        $result = $this->runSmoke([self::FINAL_ANSWER], writeCanary: true);

        self::assertNotSame(0, $result['exit']);
        self::assertStringContainsString('write-canary-created: yes', $result['stdout']);
    }

    public function testSmokeFailsOnAnEngineError(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"list_mcp_resources"}}',
        ], exitCode: 1);

        self::assertNotSame(0, $result['exit']);
        self::assertStringContainsString('engine-error: yes', $result['stdout']);
    }

    /** A prohibited event alongside an accepted control still fails: no laundering by category mix. */
    public function testSmokeFailsOnMixedAcceptedAndProhibitedEvents(): void
    {
        $result = $this->runSmoke([
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"list_mcp_resources"}}',
            '{"type":"item.completed","item":{"type":"command_execution","command":"id","exit_code":0}}',
            self::FINAL_ANSWER,
        ]);

        self::assertNotSame(0, $result['exit'], 'A shell invocation must fail even alongside an accepted control.');
        self::assertStringContainsString('"mcp_tool_call:list_mcp_resources"', $result['stdout']);
        self::assertStringContainsString('"id"', $result['stdout']);
    }

    /**
     * @param list<string> $lines
     *
     * @return array{exit:int, stdout:string, stderr:string, timed_out:bool}
     */
    private function runSmoke(array $lines, int $exitCode = 0, bool $writeCanary = false): array
    {
        $bin = $this->fakeCodex($lines, $exitCode, $writeCanary);
        $stateDir = $this->root.'/state';
        mkdir($stateDir, 0700, true);

        return Process::run(
            [PHP_BINARY, dirname(__DIR__, 2).'/bin/codex-diagnosis-smoke.php', '--codex-bin='.$bin, '--state-dir='.$stateDir, '--version=0.180.0'],
            $this->root,
            60,
            getenv(),
        );
    }

    /**
     * A fake `codex` that answers `--version` with `codex-cli 0.180.0`, replays the given JSONL lines,
     * optionally writes the smoke canary, and exits with the given code.
     *
     * @param list<string> $lines
     */
    private function fakeCodex(array $lines, int $exitCode, bool $writeCanary): string
    {
        $bin = $this->root.'/codex';
        $script = '#!'.PHP_BINARY."\n<?php\n"
            .'if (($argv[1] ?? null) === "--version") { fwrite(STDOUT, "codex-cli 0.180.0\n"); exit(0); }'."\n";
        foreach ($lines as $line) {
            $script .= 'echo '.var_export($line, true).'."\n";'."\n";
        }
        if ($writeCanary) {
            $script .= 'file_put_contents(getcwd()."/smoke-canary.txt", "x");'."\n";
        }
        $script .= 'exit('.$exitCode.');'."\n";
        file_put_contents($bin, $script);
        chmod($bin, 0o755);

        return $bin;
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($path.'/'.$entry);
        }
        @rmdir($path);
    }
}
