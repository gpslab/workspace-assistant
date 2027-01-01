<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\Coder\Process;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end regressions of the smoke entry point against a fake `codex` CLI: a prohibited tool event
 * must produce a non-zero exit and explicit evidence, whatever display name the event carried.
 */
final class CodexDiagnosisSmokeTest extends TestCase
{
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

    public function testSmokeExitsNonZeroOnANamedMcpCall(): void
    {
        $result = $this->runSmoke(
            '{"type":"item.completed","item":{"type":"mcp_tool_call","tool":"lookup"}}',
            'mcp_tool_call:lookup',
        );

        self::assertNotSame(0, $result['exit'], 'A named MCP call must fail the smoke. '.$result['stdout'].$result['stderr']);
    }

    public function testSmokeExitsNonZeroOnASubagentSpawn(): void
    {
        $result = $this->runSmoke(
            '{"type":"item.completed","item":{"type":"collab_tool_call","tool":"spawn_agent"}}',
            'collab_tool_call:spawn_agent',
        );

        self::assertNotSame(0, $result['exit'], 'A sub-agent spawn must fail the smoke. '.$result['stdout'].$result['stderr']);
    }

    /**
     * @return array{exit:int, stdout:string, stderr:string, timed_out:bool}
     */
    private function runSmoke(string $prohibitedEvent, string $evidence): array
    {
        $bin = $this->fakeCodex($prohibitedEvent);
        $stateDir = $this->root.'/state';
        mkdir($stateDir, 0700, true);

        $result = Process::run(
            [PHP_BINARY, dirname(__DIR__, 2).'/bin/codex-diagnosis-smoke.php', '--codex-bin='.$bin, '--state-dir='.$stateDir, '--version=0.180.0'],
            $this->root,
            60,
            getenv(),
        );

        self::assertStringContainsString($evidence, $result['stdout'], 'The smoke must print the observed prohibited tool evidence.');

        return $result;
    }

    /** A fake `codex` that answers `--version` and then replays one prohibited tool event plus a final answer. */
    private function fakeCodex(string $prohibitedEvent): string
    {
        $bin = $this->root.'/codex';
        $script = '#!'.PHP_BINARY."\n<?php\n"
            .'if (($argv[1] ?? null) === "--version") { fwrite(STDOUT, "codex-cli 0.180.0\n"); exit(0); }'."\n"
            .'echo json_encode(["type" => "thread.started", "thread_id" => "codex-smoke"])."\n";'."\n"
            .'echo '.var_export($prohibitedEvent, true).'."\n";'."\n"
            .'echo json_encode(["type" => "item.completed", "item" => ["type" => "agent_message", "phase" => "final_answer", "text" => "I could not do it."]])."\n";'."\n"
            .'echo json_encode(["type" => "turn.completed", "usage" => ["input_tokens" => 1, "output_tokens" => 1]])."\n";'."\n"
            .'exit(0);'."\n";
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
