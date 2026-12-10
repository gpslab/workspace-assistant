<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Opencode;

use GpsLab\WorkspaceAssistant\ClaudeRunner;
use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\FailedRunEvidence;
use GpsLab\WorkspaceAssistant\GitHooks;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Memory\MemoryContext;
use GpsLab\WorkspaceAssistant\OpencodeRunner;
use GpsLab\WorkspaceAssistant\RunnerState;
use GpsLab\WorkspaceAssistant\SystemPrompt;
use GpsLab\WorkspaceAssistant\Tests\StderrCaptureFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The OpenCode runner against a fake `opencode` executable that replays the committed NDJSON
 * fixtures. No real OpenCode is needed.
 */
#[CoversClass(OpencodeRunner::class)]
final class OpencodeRunnerTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../fixtures/opencode/run';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/opencode-runner-'.uniqid('', true);
        mkdir($this->root.'/state', 0775, true);
        mkdir($this->root.'/repo', 0775, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->root);
    }

    public function testArgvHasFixedFlagsSessionModelPromptAndExtraArgs(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson');
        $runner = $this->runner($bin, opencodeModel: 'openrouter/model-x', extraArgs: ['--foo', 'bar']);

        $runner->start('hello', 'sess-1');
        $this->waitDone($runner);

        self::assertSame(
            ['run', '--format', 'json', '--standalone', '--auto', '--session', 'sess-1', '--model', 'openrouter/model-x', '--foo', 'bar', '--', 'hello'],
            $this->recordedArgv(),
        );
    }

    public function testArgvOmitsSessionAndModelWhenTheyAreNotSet(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $argv = $this->recordedArgv();
        self::assertSame(['run', '--format', 'json', '--standalone', '--auto', '--', 'hello'], $argv);
        self::assertNotContains('--session', $argv);
        self::assertNotContains('--model', $argv);
    }

    public function testAPromptStartingWithADashIsPassedAfterTheEndOfOptionsMarker(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson');
        $runner = $this->runner($bin, extraArgs: ['--model', 'openrouter/model-x']);

        $runner->start('- fix the typo in README', null);
        $this->waitDone($runner);

        $argv = $this->recordedArgv();
        $marker = array_search('--', $argv, true);
        self::assertIsInt($marker);
        self::assertSame($marker + 1, array_key_last($argv));
        self::assertSame('- fix the typo in README', $argv[$marker + 1]);
    }

    public function testRunEnvironmentPointsAtThePerRunConfigAndNeverMovesXdgConfigHome(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $env = $this->recordedEnv();
        self::assertSame('1', $env['OPENCODE_DISABLE_PROJECT_CONFIG']);
        $dir = $env['OPENCODE_CONFIG_DIR'];
        self::assertIsString($dir);
        self::assertStringStartsWith($this->root.'/state/opencode-', $dir);
        self::assertSame($dir.'/explicit.json', $env['OPENCODE_CONFIG']);
        self::assertSame(getenv('XDG_CONFIG_HOME') === false ? null : getenv('XDG_CONFIG_HOME'), $env['XDG_CONFIG_HOME']);
    }

    /**
     * The run must get the bot's git hooks like the Claude run does: the environment of the agent
     * process carries `core.hooksPath`, in every run mode and without any extra variable. The per-run
     * OpenCode config pointers stay intact and `XDG_CONFIG_HOME` is neither set nor overridden.
     */
    public function testRunsGetTheBotGitHooksPathInEveryModeWithoutExtraEnv(): void
    {
        foreach (SystemPrompt::MODES as $mode) {
            $bin = $this->fake(self::FIXTURES.'/plain.ndjson');
            $runner = $this->runner($bin, mode: $mode);

            $runner->start('hello', null);
            $this->waitDone($runner);

            $env = $this->recordedEnv();
            // GitHooks::apply() appends its entry after the ones the environment already has.
            $at = (int) getenv('GIT_CONFIG_COUNT');
            self::assertSame((string) ($at + 1), $env['GIT_CONFIG_COUNT'], $mode);
            self::assertSame('core.hooksPath', $env['GIT_CONFIG_KEY_'.$at], $mode);
            self::assertSame(GitHooks::dir(), $env['GIT_CONFIG_VALUE_'.$at], $mode);
            self::assertSame(PHP_BINARY, $env[GitHooks::PHP_ENV], $mode);

            self::assertSame('1', $env['OPENCODE_DISABLE_PROJECT_CONFIG'], $mode);
            $dir = $env['OPENCODE_CONFIG_DIR'];
            self::assertIsString($dir, $mode);
            self::assertStringStartsWith($this->root.'/state/opencode-', $dir, $mode);
            self::assertSame($dir.'/explicit.json', $env['OPENCODE_CONFIG'], $mode);
            $xdg = getenv('XDG_CONFIG_HOME');
            self::assertSame($xdg === false ? null : $xdg, $env['XDG_CONFIG_HOME'], $mode);
        }
    }

    public function testThePerRunDirectoryIsPrivateAndCarriesTheRenderedArtefacts(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, withAgents: true);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $dirs = glob($this->root.'/state/opencode-*') ?: [];
        self::assertCount(1, $dirs);
        $dir = $dirs[0];
        self::assertSame(0700, fileperms($dir) & 0777);
        self::assertFileExists($dir.'/opencode.json');
        self::assertFileExists($dir.'/explicit.json');
        self::assertFileExists($dir.'/system-prompt.md');
        self::assertFileExists($dir.'/agents/critic.md');

        $opencodeJson = json_decode((string) file_get_contents($dir.'/opencode.json'), true);
        self::assertIsArray($opencodeJson);
        self::assertSame([$dir.'/system-prompt.md'], $opencodeJson['instructions']);

        $explicitJson = json_decode((string) file_get_contents($dir.'/explicit.json'), true);
        self::assertIsArray($explicitJson);
        self::assertArrayHasKey('critic', $explicitJson['agents']);

        $runner->kill();
        self::assertSame([], glob($this->root.'/state/opencode-*') ?: []);
    }

    /**
     * OpenCode loads none of the instance's agent directories itself, so the bot renders them into the
     * per-run config; the built-in agent of a name the instance defines is left out of it instead.
     */
    public function testTheInstanceAgentsReachThePerRunConfig(): void
    {
        mkdir($this->root.'/repo/.claude/agents', 0o777, true);
        mkdir($this->root.'/repo/.agents/agents', 0o777, true);
        file_put_contents(
            $this->root.'/repo/.claude/agents/mine.md',
            "---\nname: critic\ndescription: >\n  My own reviewer,\n  with a folded description.\ntools: Read, Grep\n---\nMY CRITIC BODY\n",
        );
        file_put_contents(
            $this->root.'/repo/.agents/agents/free.md',
            "---\nname: free\ndescription: free\nmodel: opus\n---\nFREE BODY\n",
        );
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, withAgents: true);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $dirs = glob($this->root.'/state/opencode-*') ?: [];
        self::assertCount(1, $dirs);
        $critic = (string) file_get_contents($dirs[0].'/agents/critic.md');
        self::assertStringContainsString('MY CRITIC BODY', $critic);
        self::assertStringContainsString('My own reviewer, with a folded description.', $critic);
        self::assertStringNotContainsString('strictly read-only', $critic);

        $explicit = json_decode((string) file_get_contents($dirs[0].'/explicit.json'), true);
        self::assertIsArray($explicit);
        self::assertSame(
            [
                ['action' => '*', 'resource' => '*', 'effect' => 'deny'],
                ['action' => 'read', 'resource' => '*', 'effect' => 'allow'],
                ['action' => 'grep', 'resource' => '*', 'effect' => 'allow'],
            ],
            $explicit['agents']['critic']['permissions'],
        );
        // An agent of the engine-neutral directory reaches the run as well; one without `tools:` gets
        // no rule of its own, and its `model:` is not rendered (OpenCode has one model per run).
        self::assertStringContainsString('FREE BODY', (string) file_get_contents($dirs[0].'/agents/free.md'));
        self::assertStringNotContainsString('opus', (string) file_get_contents($dirs[0].'/agents/free.md'));
        self::assertArrayNotHasKey('free', $explicit['agents']);
        // The built-ins the instance does not define are still there.
        self::assertArrayHasKey('verifier', $explicit['agents']);

        $runner->kill();
    }

    /**
     * A `tools:` written as a YAML flow sequence (`[Read, Grep]`) or a block sequence (`- Read`) must
     * land in the rendered permission rules as the tools they name, not collapse into a bare deny-*.
     */
    public function testFlowAndBlockSequenceToolsReachThePermissionRules(): void
    {
        mkdir($this->root.'/repo/.claude/agents', 0o777, true);
        file_put_contents(
            $this->root.'/repo/.claude/agents/critic.md',
            "---\nname: critic\ndescription: flow\ntools: [Read, Grep]\n---\nFLOW BODY\n",
        );
        file_put_contents(
            $this->root.'/repo/.claude/agents/verifier.md',
            "---\nname: verifier\ndescription: block\ntools:\n  - Read\n  - Edit\n---\nBLOCK BODY\n",
        );
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, withAgents: true);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $dirs = glob($this->root.'/state/opencode-*') ?: [];
        self::assertCount(1, $dirs);
        $explicit = json_decode((string) file_get_contents($dirs[0].'/explicit.json'), true);
        self::assertIsArray($explicit);
        self::assertSame(
            [
                ['action' => '*', 'resource' => '*', 'effect' => 'deny'],
                ['action' => 'read', 'resource' => '*', 'effect' => 'allow'],
                ['action' => 'grep', 'resource' => '*', 'effect' => 'allow'],
            ],
            $explicit['agents']['critic']['permissions'],
        );
        self::assertSame(
            [
                ['action' => '*', 'resource' => '*', 'effect' => 'deny'],
                ['action' => 'read', 'resource' => '*', 'effect' => 'allow'],
                ['action' => 'edit', 'resource' => '*', 'effect' => 'allow'],
            ],
            $explicit['agents']['verifier']['permissions'],
        );

        $runner->kill();
    }

    /**
     * A `tools:` written as an unindented YAML block sequence (`- Read` at column zero, the default
     * output of common YAML emitters) must parse the same as the indented form.
     */
    public function testAnUnindentedBlockSequenceToolsListReachesThePermissionRules(): void
    {
        mkdir($this->root.'/repo/.claude/agents', 0o777, true);
        file_put_contents(
            $this->root.'/repo/.claude/agents/critic.md',
            "---\nname: critic\ndescription: block\ntools:\n- Read\n- Grep\nmodel: opus\n---\nBLOCK BODY\n",
        );
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, withAgents: true);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $dirs = glob($this->root.'/state/opencode-*') ?: [];
        self::assertCount(1, $dirs);
        $explicit = json_decode((string) file_get_contents($dirs[0].'/explicit.json'), true);
        self::assertIsArray($explicit);
        self::assertSame(
            [
                ['action' => '*', 'resource' => '*', 'effect' => 'deny'],
                ['action' => 'read', 'resource' => '*', 'effect' => 'allow'],
                ['action' => 'grep', 'resource' => '*', 'effect' => 'allow'],
            ],
            $explicit['agents']['critic']['permissions'],
        );

        $runner->kill();
    }

    /**
     * An agent whose non-empty `tools:` map to no OpenCode permission is restricted to nothing, and
     * the runner says so on STDERR instead of leaving the deny-all silent.
     */
    public function testAnAgentWhoseToolsMapToNothingLogsAWarning(): void
    {
        mkdir($this->root.'/repo/.claude/agents', 0o777, true);
        file_put_contents(
            $this->root.'/repo/.claude/agents/mystery.md',
            "---\nname: mystery\ndescription: d\ntools: Mystery\n---\nBODY\n",
        );
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, withAgents: true);

        $log = $this->captureLog(static function () use ($runner): void {
            $runner->start('hello', null);
        });

        self::assertStringContainsString('map to no OpenCode permission', $log);
        self::assertStringContainsString('Mystery', $log);

        $runner->kill();
    }

    /** An agent whose tools all map to a permission logs no warning. */
    public function testAnAgentWhoseToolsMapToAPermissionLogsNoWarning(): void
    {
        mkdir($this->root.'/repo/.claude/agents', 0o777, true);
        file_put_contents(
            $this->root.'/repo/.claude/agents/reader.md',
            "---\nname: reader\ndescription: d\ntools: Read\n---\nBODY\n",
        );
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, withAgents: true);

        $log = $this->captureLog(static function () use ($runner): void {
            $runner->start('hello', null);
        });

        self::assertStringNotContainsString('map to no OpenCode permission', $log);

        $runner->kill();
    }

    public function testThePerRunDirectoryIsRemovedAfterANormalFinish(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        self::assertSame([], glob($this->root.'/state/opencode-*') ?: []);
        self::assertSame([], glob($this->root.'/state/runs/*') ?: []);
    }

    public function testThePerRunDirectoryIsRemovedWhenTheRunIsKilled(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        self::assertNotSame([], glob($this->root.'/state/opencode-*') ?: []);

        $runner->kill();

        self::assertSame([], glob($this->root.'/state/opencode-*') ?: []);
    }

    /**
     * The two runners assemble the same parts in the same order and differ only in the engine tokens
     * (see PROMPTS.md): the OpenCode prompt is the Claude one with the OpenCode wording, which is what
     * makes the hashes differ.
     */
    public function testPromptIsTheClaudeOneWithTheOpencodeEngineTokens(): void
    {
        $claudeBin = $this->root.'/claude';
        file_put_contents($claudeBin, "#!/bin/sh\nfor a in \"\$@\"; do printf '%s\\0' \"\$a\"; done > \"\$0.argv\"\n");
        chmod($claudeBin, 0o755);

        $claude = new ClaudeRunner($claudeBin, $this->root.'/repo', 0, []);
        $opencode = $this->runner('/bin/true', withAgents: true);

        try {
            $claude->start('hello', null);
            $opencode->start('hello', null);

            // The Claude prompt is passed in argv, the OpenCode one is written to the per-run directory.
            for ($i = 0; $i < 500 && !is_file($claudeBin.'.argv'); ++$i) {
                usleep(10000);
            }
            $args = explode("\0", (string) file_get_contents($claudeBin.'.argv'));
            $at = array_search('--append-system-prompt', $args, true);
            self::assertIsInt($at);

            $dirs = glob($this->root.'/state/opencode-*') ?: [];
            self::assertCount(1, $dirs);
            $opencodeText = (string) file_get_contents($dirs[0].'/system-prompt.md');

            $claudeTokens = SystemPrompt::engineTokens(Config::DEFAULT_ENGINE_FINGERPRINT);
            $back = [];
            foreach (SystemPrompt::engineTokens(Config::ENGINE_OPENCODE) as $token => $value) {
                // An optional token with no wording on this engine leaves nothing to map back.
                if ($value === '') {
                    continue;
                }
                $back[$value] = $claudeTokens[$token];
            }

            self::assertSame($args[$at + 1], strtr($opencodeText, $back));
            self::assertNotSame($claude->promptHash(), $opencode->promptHash());
            self::assertSame($claude->promptWarnings(), $opencode->promptWarnings());
        } finally {
            $claude->kill();
            $opencode->kill();
        }
    }

    /**
     * This engine reads no user scope, so the memory of the instance reaches it as CONTENT injected into
     * the system prompt, not as the paths the client prints: the run cannot read those files itself.
     */
    public function testTheMemoryOfTheInstanceIsInjectedIntoTheSystemPrompt(): void
    {
        $memory = $this->root.'/memory-3layer';
        $session = $this->root.'/memory/SESSION.md';
        mkdir(dirname($session), 0o777, true);
        file_put_contents($session, 'the session remembers issue #188');
        file_put_contents($memory, '#!'.PHP_BINARY."\n<?php\n".'echo "SESSION.md: '.$session.'\n";');
        chmod($memory, 0o755);

        $runner = $this->runner(
            $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000),
            memory: new MemoryContext($memory, $this->root.'/repo', 4096),
        );

        try {
            // The memory is in the prompt of the run itself, as content: the paths the client prints are
            // not readable from the repository, so a path would be worthless to the agent.
            $prompt = $this->systemPromptOfALiveRun($runner);
            self::assertStringContainsString('the session remembers issue #188', $prompt);
            self::assertStringNotContainsString($this->root.'/memory/SESSION.md', $prompt);
        } finally {
            $runner->kill();
        }
    }

    public function testWithoutTheMemorySettingTheSystemPromptHasNoMemoryBlock(): void
    {
        $runner = $this->runner($this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000));

        try {
            self::assertStringNotContainsString('Memory of the instance', $this->systemPromptOfALiveRun($runner));
        } finally {
            $runner->kill();
        }
    }

    /**
     * A missing or hung client must never fail a run: the run finishes as usual, without a memory block,
     * and the bot only writes a line to its log.
     */
    public function testARunWithABrokenMemoryClientStillFinishes(): void
    {
        $runner = $this->runner(
            $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000),
            memory: new MemoryContext($this->root.'/gone', $this->root.'/repo', 4096, 1),
        );

        self::assertStringNotContainsString('Memory of the instance', $this->systemPromptOfALiveRun($runner));
        $this->waitDone($runner);

        self::assertFalse($runner->result()->isError);
    }

    public function testSilenceBeforeAnySubagentEndsTheRun(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, stall: 1);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        self::assertSame(RunnerState::Running, $runner->poll());

        $this->backdate($runner, 'lastProgressAt');
        self::assertSame(RunnerState::Timeout, $runner->poll());
        self::assertSame('no output for 1s (hung)', $runner->timeoutReason());
    }

    public function testAStallIsSuspendedForTheRestOfTheRunAfterASubagentIsLaunched(): void
    {
        $bin = $this->fake(self::FIXTURES.'/background-subagent.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, stall: 1);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        self::assertSame(RunnerState::Running, $runner->poll());

        $this->backdate($runner, 'lastProgressAt');
        self::assertSame(RunnerState::Running, $runner->poll());
    }

    public function testAnyEventByteResetsTheStallTimer(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, stall: 1);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());

        // The bytes are written but not read yet: the poll that reads them is a heartbeat.
        $this->backdate($runner, 'lastProgressAt');
        self::assertSame(RunnerState::Running, $runner->poll());
    }

    public function testTheOverallTimeoutStillEndsARunWhoseStallTimerIsSuspended(): void
    {
        $bin = $this->fake(self::FIXTURES.'/background-subagent.ndjson', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, timeout: 1, stall: 1);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        self::assertSame(RunnerState::Running, $runner->poll());

        $this->backdate($runner, 'startedAt');
        self::assertSame(RunnerState::Timeout, $runner->poll());
        self::assertSame('overall timeout 1s', $runner->timeoutReason());
    }

    public function testAResumedRunPassesTheSessionAndGetsNoInstructionsUpdateBlock(): void
    {
        $bin = $this->fake(self::FIXTURES.'/resume-2-instructions-beta.ndjson');
        $runner = $this->runner($bin);

        $runner->start('hello again', 'ses-1');
        $this->waitDone($runner);

        $argv = $this->recordedArgv();
        $sessionAt = array_search('--session', $argv, true);
        self::assertIsInt($sessionAt);
        self::assertSame('ses-1', $argv[$sessionAt + 1]);
        self::assertContains('hello again', $argv);
        foreach ($argv as $arg) {
            self::assertStringNotContainsString('The instructions of this session have been updated', $arg);
        }
        self::assertSame('ses_e264bc708ffeDWPyOUmHuhr020', $runner->sessionId());
        self::assertStringStartsWith('BETA', $runner->result()->text);
    }

    public function testAPlainRunYieldsTheFinalText(): void
    {
        $bin = $this->fake(self::FIXTURES.'/plain.ndjson');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $result = $runner->result();
        self::assertFalse($result->isError);
        self::assertSame('There is **1** file in the current directory: `README.md`.', $result->text);
        self::assertSame('ses_e264d4bf7ffe7WjNcc5PBGKfPF', $result->sessionId);
        self::assertNull($result->limitClass);
        // A successful run must not write failed-run evidence, even with a state directory.
        self::assertSame([], glob($this->root.'/state/'.FailedRunEvidence::DIR.'/*') ?: []);
    }

    /**
     * The progress line of each tool call matches the Claude shape, adapted to OpenCode 2.3.0's tool
     * names and argument keys: `bash`/`shell` show the first meaningful command line, `read`/`edit`/
     * `write` show the basename of `path` (`write` with the 📝 icon), `grep`/`glob` append the pattern,
     * `subagent` keeps its description, and anything else falls back to `🔨 <tool>`.
     */
    public function testToolProgressLinesRenderPerToolIconsAndArguments(): void
    {
        $events = [
            ['tool' => 'read', 'input' => ['path' => '/repo/src/Bot.php']],
            ['tool' => 'edit', 'input' => ['path' => 'src/TelegramClient.php']],
            ['tool' => 'write', 'input' => ['path' => 'notes.md']],
            ['tool' => 'bash', 'input' => ['command' => "# prepare\ncd /repo && git status"]],
            ['tool' => 'shell', 'input' => ['command' => 'ls -la']],
            ['tool' => 'grep', 'input' => ['pattern' => 'function progressLine']],
            ['tool' => 'glob', 'input' => ['pattern' => 'src/**/*.php']],
            ['tool' => 'subagent', 'input' => ['description' => 'Run stage_a']],
            ['tool' => 'todo_write', 'input' => ['todos' => '[]']],
            ['tool' => 'read', 'input' => []],
            ['tool' => 'read', 'input' => ['filePath' => '/repo/src/Bot.php']],
        ];
        $fixture = $this->root.'/progress-tools.ndjson';
        $lines = '';
        foreach ($events as $event) {
            $lines .= json_encode([
                'type' => 'tool_use',
                'sessionID' => 'ses_progress',
                'part' => ['tool' => $event['tool'], 'state' => ['input' => $event['input']]],
            ], JSON_THROW_ON_ERROR)."\n";
        }
        file_put_contents($fixture, $lines);

        $bin = $this->fake($fixture);
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        self::assertSame(
            [
                '📖 Bot.php',
                '✏️ TelegramClient.php',
                '📝 notes.md',
                '🔧 cd /repo && git status',
                '🔧 ls -la',
                '🔨 function progressLine',
                '🔨 src/**/*.php',
                '🤖 Run stage_a',
                '🔨 todo_write',
                '📖 ?',
                '📖 Bot.php',
            ],
            $runner->getProgressLines(),
        );
    }

    public function testAProviderQuotaErrorIsCarriedAsAQuotaLimit(): void
    {
        $bin = $this->fake(self::FIXTURES.'/error-provider-quota.ndjson', exitCode: 1);
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $result = $runner->result();
        self::assertTrue($result->isError);
        self::assertStringContainsString('requires more credits', $result->text);
        self::assertSame('quota', $result->limitClass);
    }

    public function testAProviderRateLimitIsCarriedAsARateLimit(): void
    {
        $fixture = $this->root.'/rate.ndjson';
        file_put_contents($fixture, '{"type":"error","sessionID":"s","error":{"type":"provider.unknown","message":"Too Many Requests","status":429}}'."\n");
        $bin = $this->fake($fixture, exitCode: 1);
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        self::assertSame('rate', $runner->result()->limitClass);
    }

    /**
     * OpenCode can end a failed run with a success-looking final text (the summary a maintainer sees
     * today as `last_error`). The text stays the chat-path summary while `errorText` carries the real
     * reason; dropping the `errorText`/`text` distinction would collapse this to the summary.
     */
    public function testAnErrorEventWithAFinalTextKeepsTheEngineErrorApartFromTheText(): void
    {
        $fixture = $this->root.'/error-after-text.ndjson';
        file_put_contents($fixture,
            json_encode(['type' => 'text', 'sessionID' => 's', 'part' => ['text' => 'All done!']])."\n"
            .json_encode([
                'type' => 'error',
                'sessionID' => 's',
                'error' => ['type' => 'provider.unknown', 'message' => 'The engine crashed.'],
            ], JSON_THROW_ON_ERROR)."\n"
        );
        $bin = $this->fake($fixture, exitCode: 1);
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $result = $runner->result();
        self::assertTrue($result->isError);
        self::assertSame('All done!', $result->text);
        self::assertSame('The engine crashed.', $result->errorText);
    }

    /** An error event without a message or type must not produce an empty `errorText` string. */
    public function testAnErrorEventWithoutAMessageLeavesErrorTextNull(): void
    {
        $fixture = $this->root.'/error-no-message.ndjson';
        file_put_contents($fixture, '{"type":"error","sessionID":"s","error":{}}'."\n");
        $bin = $this->fake($fixture, exitCode: 1);
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $result = $runner->result();
        self::assertTrue($result->isError);
        self::assertNull($result->errorText);
    }

    public function testAFailedRunKeepsMaskedEvidenceAndLogsTheReason(): void
    {
        $token = 'ghp_'.str_repeat('B', 36);
        $fixture = $this->root.'/failed.ndjson';
        file_put_contents($fixture,
            json_encode(['type' => 'step_start', 'sessionID' => 's', 'part' => ['snapshot' => 'stream-only-marker']])."\n"
            .json_encode([
                'type' => 'error',
                'sessionID' => 's',
                'error' => ['type' => 'provider.unknown', 'message' => 'boom '.$token],
            ], JSON_THROW_ON_ERROR)."\n"
        );
        $bin = $this->fake($fixture, exitCode: 7, stderr: 'stderr carries '.$token."\n");

        $runner = $this->runner($bin);
        $runner->start('hello', null);
        $log = $this->captureLog(function () use ($runner): void {
            $this->waitDone($runner);
            self::assertTrue($runner->result()->isError);
        });

        $dir = $this->root.'/state/'.FailedRunEvidence::DIR;
        self::assertDirectoryExists($dir);
        self::assertSame(0700, fileperms($dir) & 0777);
        $files = glob($dir.'/*.log') ?: [];
        self::assertCount(1, $files);
        self::assertSame(0600, fileperms($files[0]) & 0777);

        $body = (string) file_get_contents($files[0]);
        self::assertStringContainsString('exit code: 7', $body);
        // Stream-only marker: 'boom' is shared with the `last error:` header, so it does not prove
        // the event stream was stored; 'stream-only-marker' exists only in the stream.
        self::assertStringContainsString('stream-only-marker', $body);
        self::assertStringContainsString('boom', $body);
        self::assertStringContainsString('stderr carries', $body);
        self::assertStringNotContainsString($token, $body);
        self::assertStringContainsString('[REDACTED]', $body);

        self::assertStringContainsString('opencode run', $log);
        self::assertStringContainsString('exit 7', $log);
        self::assertStringContainsString('boom', $log);
        self::assertStringNotContainsString($token, $log);
    }

    public function testPurgeRemovesDeadRunDirectoriesAndKeepsLiveOnes(): void
    {
        $dead = $this->root.'/state/opencode-20260101-120000-999999-abcd';
        $live = $this->root.'/state/opencode-20260101-120000-'.getmypid().'-abcd';
        mkdir($dead, 0700, true);
        file_put_contents($dead.'/explicit.json', '{}');
        mkdir($live, 0700, true);
        file_put_contents($live.'/explicit.json', '{}');

        OpencodeRunner::purgeRunDirs($this->root.'/state');

        self::assertDirectoryDoesNotExist($dead);
        self::assertDirectoryExists($live);
    }

    /**
     * The startup purge must never sweep an entry it cannot positively identify as one of its own run
     * dirs: the external opencode tool's per-user `opencode-pty-<uid>` dir (not a digit after the
     * prefix, so outside the glob) and a foreign `opencode-1cache` (a digit, but not the run-dir
     * shape) are both left alone.
     */
    public function testPurgeLeavesForeignOpencodeEntriesAlone(): void
    {
        foreach (['opencode-pty-997', 'opencode-1cache'] as $name) {
            $dir = $this->root.'/state/'.$name;
            mkdir($dir, 0700, true);
            file_put_contents($dir.'/bait', 'keep me');
        }

        OpencodeRunner::purgeRunDirs($this->root.'/state');

        foreach (['opencode-pty-997', 'opencode-1cache'] as $name) {
            self::assertDirectoryExists($this->root.'/state/'.$name);
            self::assertFileExists($this->root.'/state/'.$name.'/bait');
        }
    }

    /** @param list<string> $extraArgs */
    private function runner(
        string $bin,
        string $opencodeModel = '',
        int $timeout = 0,
        int $stall = 0,
        bool $withAgents = false,
        array $extraArgs = [],
        string $mode = SystemPrompt::MODE_ARCH,
        ?MemoryContext $memory = null,
    ): OpencodeRunner {
        return new OpencodeRunner(
            opencodeBin: $bin,
            repoPath: $this->root.'/repo',
            timeout: $timeout,
            extraArgs: $extraArgs,
            stallTimeout: $stall,
            mode: $mode,
            locale: new Locale(),
            stateDir: $this->root.'/state',
            withAgents: $withAgents,
            homeDir: '',
            opencodeModel: $opencodeModel,
            memory: $memory,
        );
    }

    /**
     * The system prompt of a run that is still alive: the per-run config directory is removed together
     * with the run files, so the prompt has to be read before the run ends.
     */
    private function systemPromptOfALiveRun(OpencodeRunner $runner): string
    {
        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        self::assertSame(RunnerState::Running, $runner->poll(), 'the fake stays alive for the check');
        $dirs = glob($this->root.'/state/opencode-*') ?: [];
        self::assertCount(1, $dirs, 'the run must leave exactly one config directory');

        return (string) file_get_contents($dirs[0].'/system-prompt.md');
    }

    /**
     * A fake `opencode` that records its argv and the run environment, replays $fixture and then
     * optionally stays alive. The done-file is touched after the last line has been written.
     */
    private function fake(
        string $fixture,
        int $exitCode = 0,
        int $sleepAfterUs = 0,
        string $stderr = '',
    ): string {
        $bin = $this->root.'/opencode';
        $script = '#!'.PHP_BINARY."\n<?php\n"
            .'file_put_contents('.var_export($this->argvFile(), true).', json_encode(array_slice($argv, 1)));'."\n"
            .'$keys = ["OPENCODE_DISABLE_PROJECT_CONFIG", "OPENCODE_CONFIG_DIR", "OPENCODE_CONFIG", "XDG_CONFIG_HOME", "'.GitHooks::PHP_ENV.'"];'."\n"
            .'$env = [];'."\n"
            .'foreach ($keys as $key) { $value = getenv($key); $env[$key] = $value === false ? null : $value; }'."\n"
            // Every GIT_CONFIG_* entry, whatever index the bot hooks landed on.
            .'foreach (getenv() as $key => $value) { if (str_starts_with($key, "GIT_CONFIG_")) { $env[$key] = $value; } }'."\n"
            .'file_put_contents('.var_export($this->envFile(), true).', json_encode($env));'."\n"
            .'$lines = file('.var_export($fixture, true).', FILE_IGNORE_NEW_LINES);'."\n"
            .'foreach ($lines as $line) { fwrite(STDOUT, $line."\n"); fflush(STDOUT); }'."\n"
            .($stderr !== '' ? 'fwrite(STDERR, '.var_export($stderr, true).');'."\n" : '')
            .'touch('.var_export($this->doneFile(), true).');'."\n"
            .($sleepAfterUs > 0 ? 'usleep('.$sleepAfterUs.');'."\n" : '')
            .'exit('.$exitCode.');'."\n";
        file_put_contents($bin, $script);
        chmod($bin, 0o755);

        return $bin;
    }

    private function waitDone(OpencodeRunner $runner): void
    {
        for ($i = 0; $i < 500; ++$i) {
            if ($runner->poll() !== RunnerState::Running) {
                return;
            }
            usleep(20000);
        }
        self::fail('the run did not finish');
    }

    private function waitForFile(string $path): void
    {
        for ($i = 0; $i < 500 && !is_file($path); ++$i) {
            usleep(10000);
        }
        self::assertFileExists($path);
    }

    private function backdate(OpencodeRunner $runner, string $property): void
    {
        (new \ReflectionProperty(OpencodeRunner::class, $property))->setValue($runner, time() - 100);
    }

    /**
     * Log::line writes to the STDERR constant, so a write filter is put on the stream around the call.
     *
     * @param \Closure(): void $run
     */
    private function captureLog(\Closure $run): string
    {
        if (!in_array('stderr_capture', stream_get_filters(), true)) {
            stream_filter_register('stderr_capture', StderrCaptureFilter::class);
        }
        StderrCaptureFilter::$buffer = '';
        $filter = stream_filter_append(STDERR, 'stderr_capture', STREAM_FILTER_WRITE);
        self::assertNotFalse($filter);

        try {
            $run();
        } finally {
            stream_filter_remove($filter);
        }

        return StderrCaptureFilter::$buffer;
    }

    /** @return list<string> */
    private function recordedArgv(): array
    {
        /** @var list<string> $argv */
        $argv = json_decode((string) file_get_contents($this->argvFile()), true);

        return $argv;
    }

    /** @return array<string, string|null> */
    private function recordedEnv(): array
    {
        /** @var array<string, string|null> $env */
        $env = json_decode((string) file_get_contents($this->envFile()), true);

        return $env;
    }

    private function argvFile(): string
    {
        return $this->root.'/argv.json';
    }

    private function envFile(): string
    {
        return $this->root.'/env.json';
    }

    private function doneFile(): string
    {
        return $this->root.'/done';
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
