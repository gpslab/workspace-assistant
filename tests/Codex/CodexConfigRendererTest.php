<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\Codex\CodexAgent;
use GpsLab\WorkspaceAssistant\Codex\CodexConfigRenderer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodexConfigRenderer::class)]
#[CoversClass(CodexAgent::class)]
final class CodexConfigRendererTest extends TestCase
{
    private const string INSTRUCTIONS_PATH = '/state/codex-run-1/home/instructions.md';

    public function testConfigTomlCarriesTheModelInstructionsFile(): void
    {
        $files = $this->render();

        self::assertStringContainsString('model_instructions_file = "'.self::INSTRUCTIONS_PATH.'"', $files['config.toml']);
    }

    public function testInstructionsFileCarriesTheAssembledPrompt(): void
    {
        $files = $this->render();

        self::assertSame("the system prompt\n", $files['instructions.md']);
    }

    public function testHooksJsonRendersTheSecretGuardAloneWithoutAGate(): void
    {
        $files = $this->render();

        $hooks = json_decode($files['hooks.json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($hooks);
        self::assertCount(1, $hooks['hooks']);
        self::assertCount(1, $hooks['hooks']['PreToolUse']);
        self::assertSame('Bash', $hooks['hooks']['PreToolUse'][0]['matcher']);
        self::assertCount(1, $hooks['hooks']['PreToolUse'][0]['hooks']);
        self::assertStringContainsString('secret-guard-hook.php', $hooks['hooks']['PreToolUse'][0]['hooks'][0]['command']);
        self::assertStringContainsString('"onFailure":"block"', $files['hooks.json']);
        self::assertArrayNotHasKey('SubagentStart', $hooks['hooks']);
        self::assertArrayNotHasKey('SubagentStop', $hooks['hooks']);
    }

    public function testGatedRunRendersThePmGateAndTheSubagentRecorders(): void
    {
        $files = $this->render(stateDir: '/state', kind: 'pm', runId: 'run-1');

        $hooks = json_decode($files['hooks.json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($hooks);
        self::assertSame('Bash', $hooks['hooks']['PreToolUse'][0]['matcher']);
        self::assertCount(2, $hooks['hooks']['PreToolUse'][0]['hooks']);
        self::assertStringContainsString('secret-guard-hook.php', $hooks['hooks']['PreToolUse'][0]['hooks'][0]['command']);
        $gate = $hooks['hooks']['PreToolUse'][0]['hooks'][1]['command'];
        self::assertStringContainsString('pm-gate-hook.php', $gate);
        self::assertStringContainsString("'/state' 'pm' 'run-1' 'codex'", $gate);

        self::assertArrayHasKey('SubagentStart', $hooks['hooks']);
        self::assertArrayHasKey('SubagentStop', $hooks['hooks']);
        self::assertStringContainsString('codex-subagent-hook.php', $hooks['hooks']['SubagentStart'][0]['hooks'][0]['command']);
        self::assertStringContainsString("'/state' 'run-1'", $hooks['hooks']['SubagentStop'][0]['hooks'][0]['command']);
    }

    public function testGatedRunPinsOneSubagentAtATimeAndAnArchRunKeepsParallelism(): void
    {
        $gated = $this->render(stateDir: '/state', kind: 'pm', runId: 'run-1');
        self::assertStringContainsString('max_concurrent_threads_per_session = 1', $gated['config.toml']);

        $arch = $this->render();
        self::assertStringNotContainsString('max_concurrent_threads_per_session', $arch['config.toml']);
    }

    public function testAReviewRunRendersTheReviewStopHookAndCommitHook(): void
    {
        $files = (new CodexConfigRenderer(
            'the system prompt',
            self::INSTRUCTIONS_PATH,
            [],
            [],
            '/state',
            'review',
            'run-review',
            'github',
            '/state/runs/x.out',
        ))->render();

        $hooks = json_decode($files['hooks.json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($hooks);
        $stop = $hooks['hooks']['Stop'][0]['hooks'][0]['command'] ?? '';
        self::assertStringContainsString('review-stop-hook.php', $stop);
        self::assertStringContainsString("'--forge=github'", $stop);
        self::assertStringContainsString("'--json-stdout=/state/runs/x.out'", $stop);

        $commands = array_column($hooks['hooks']['PreToolUse'][0]['hooks'], 'command');
        self::assertNotEmpty(array_filter($commands, static fn (string $c): bool => str_contains($c, 'review-commit-hook.php')));
    }

    /** An epic review keeps the commit hook but drops the Stop hook: its verdict is the signal's job. */
    public function testAnEpicReviewRunRendersTheCommitHookWithoutTheStopHook(): void
    {
        $files = (new CodexConfigRenderer(
            'the system prompt',
            self::INSTRUCTIONS_PATH,
            [],
            [],
            '/state',
            'epic_review',
            'run-epic-review',
            'github',
            '/state/runs/x.out',
        ))->render();

        $hooks = json_decode($files['hooks.json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('Stop', $hooks['hooks']);
        $commands = array_column($hooks['hooks']['PreToolUse'][0]['hooks'], 'command');
        self::assertNotEmpty(array_filter($commands, static fn (string $c): bool => str_contains($c, 'review-commit-hook.php')));
    }

    public function testBuiltinAndOverrideAgentsAreBothRenderedAsToml(): void
    {
        $files = $this->render(
            builtin: [new CodexAgent('critic', 'Reviews things', 'You are a critic.', null)],
            override: [new CodexAgent('patcher', 'Patches things', 'You patch.', null)],
        );

        self::assertSame(
            "name = \"critic\"\ndescription = \"Reviews things\"\ndeveloper_instructions = \"You are a critic.\"\n",
            $files['agents/critic.toml'],
        );
        self::assertSame(
            "name = \"patcher\"\ndescription = \"Patches things\"\ndeveloper_instructions = \"You patch.\"\n",
            $files['agents/patcher.toml'],
        );
    }

    public function testOverrideShadowsABuiltinOfTheSameName(): void
    {
        $files = $this->render(
            builtin: [new CodexAgent('critic', 'built-in', 'built-in body', null)],
            override: [new CodexAgent('critic', 'override', 'override body', null)],
        );

        self::assertStringContainsString('override body', $files['agents/critic.toml']);
        self::assertStringNotContainsString('built-in body', $files['agents/critic.toml']);
    }

    /** A `tools:` frontmatter maps to nothing on Codex: a warning, never an error. */
    public function testAToolsFrontmatterYieldsAWarningNotAnError(): void
    {
        $warnings = [];
        $files = $this->render(
            override: [new CodexAgent('reader', 'd', 'body', ['Read', 'Grep'])],
            warnings: $warnings,
        );

        // The agent is rendered; its tools are dropped, not an error.
        self::assertStringContainsString('developer_instructions = "body"', $files['agents/reader.toml']);
        self::assertStringNotContainsString('tools', $files['agents/reader.toml']);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Agent "reader" declares tools (Read, Grep)', $warnings[0]);
        self::assertStringContainsString('no Codex tool allowlist', $warnings[0]);
    }

    /** A built-in agent's fixed tools are dropped silently: they are not an operator frontmatter. */
    public function testABuiltinAgentWithToolsYieldsNoWarning(): void
    {
        $warnings = [];
        $this->render(
            builtin: [new CodexAgent('critic', 'd', 'body', ['Read', 'Bash'])],
            warnings: $warnings,
        );

        self::assertSame([], $warnings);
    }

    public function testAnOverrideNameWithPathTraversalIsSkipped(): void
    {
        $files = $this->render(override: [new CodexAgent('../instructions', 'd', 'ATTACKER PROMPT', null)]);

        self::assertSame(
            [CodexConfigRenderer::CONFIG_FILE, CodexConfigRenderer::INSTRUCTIONS_FILE, CodexConfigRenderer::HOOKS_FILE],
            array_keys($files),
        );
    }

    /** TOML basic strings forbid the other control characters, so they are escaped as `\uXXXX`. */
    public function testControlCharactersInAnAgentAreEscapedAsUnicode(): void
    {
        $files = $this->render(override: [new CodexAgent('critic', "desc\x0Cwith\x1Bescape", 'body', null)]);

        $toml = $files['agents/critic.toml'];
        self::assertStringContainsString('description = "desc\\u000Cwith\\u001Bescape"', $toml);
        self::assertStringNotContainsString("\x0C", $toml);
        self::assertStringNotContainsString("\x1B", $toml);
    }

    /** The per-run home is under STATE_DIR, never under the system temp dir. */
    public function testThePerRunHomeIsUnderStateDirNeverTmp(): void
    {
        $home = CodexConfigRenderer::runHomePath('/var/lib/state', '20260101-120000-1234-abcd');

        self::assertSame('/var/lib/state/codex-20260101-120000-1234-abcd/home', $home);
        self::assertStringStartsWith('/var/lib/state/codex-', $home);
        self::assertStringNotContainsString('/tmp', $home);
        self::assertStringNotContainsString(sys_get_temp_dir(), $home);
    }

    /**
     * @param list<CodexAgent> $builtin
     * @param list<CodexAgent> $override
     * @param list<string>     $warnings
     *
     * @return array<string, string>
     */
    private function render(
        array $builtin = [],
        array $override = [],
        array &$warnings = [],
        string $stateDir = '',
        string $kind = '',
        string $runId = '',
    ): array {
        return (new CodexConfigRenderer('the system prompt', self::INSTRUCTIONS_PATH, $builtin, $override, $stateDir, $kind, $runId))->render($warnings);
    }
}
