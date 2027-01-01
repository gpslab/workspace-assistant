<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\Codex\CodexRunner;
use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Memory\MemoryContext;
use GpsLab\WorkspaceAssistant\PmGateHook;
use GpsLab\WorkspaceAssistant\RunnerFactory;
use GpsLab\WorkspaceAssistant\RunnerState;
use GpsLab\WorkspaceAssistant\SystemPrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The Codex runner against a fake `codex` executable that replays committed JSONL. No real Codex is
 * needed.
 */
#[CoversClass(CodexRunner::class)]
final class CodexRunnerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/codex-runner-'.uniqid('', true);
        mkdir($this->root.'/state', 0775, true);
        mkdir($this->root.'/repo', 0775, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->root);
    }

    public function testArgvHasFixedFlagsModelResumeAndExtraArgs(): void
    {
        $bin = $this->fake('plain.jsonl');
        $runner = $this->runner($bin, codexModel: 'gpt-5-codex', extraArgs: ['--foo', 'bar']);

        $runner->start('hello', null);
        $this->waitDone($runner);

        self::assertSame(
            ['exec', '--json', '--skip-git-repo-check', '--dangerously-bypass-approvals-and-sandbox', '--dangerously-bypass-hook-trust', '-m', 'gpt-5-codex', '--foo', 'bar', '--', 'hello'],
            $this->recordedArgv(),
        );
    }

    public function testArgvResumesAThreadAndKeepsTheSameFlags(): void
    {
        $bin = $this->fake('plain.jsonl');
        $runner = $this->runner($bin, codexModel: 'gpt-5-codex');

        $runner->start('hello again', 'thread-1');
        $this->waitDone($runner);

        self::assertSame(
            ['exec', 'resume', 'thread-1', '--json', '--skip-git-repo-check', '--dangerously-bypass-approvals-and-sandbox', '--dangerously-bypass-hook-trust', '-m', 'gpt-5-codex', '--', 'hello again'],
            $this->recordedArgv(),
        );
    }

    /** The factory builds a CodexRunner that launches with the fixed argv and the instance keys. */
    public function testFactoryBuildsACodexRunnerWithTheInstanceKeys(): void
    {
        $bin = $this->fake('plain.jsonl');
        $config = new Config(
            botToken: 't',
            allowedUserIds: [1],
            repoPath: $this->root.'/repo',
            forgeRepo: '',
            claudeBin: 'claude',
            claudeTimeout: 0,
            claudeStallTimeout: 0,
            claudeExtraArgs: [],
            claudeAppendSystemPrompt: '',
            stateDir: $this->root.'/state',
            outboxDir: $this->root.'/state/outbox',
            inboxDir: $this->root.'/state/inbox',
            pollTimeout: 30,
            gitTimeout: 30,
            engine: Config::ENGINE_CODEX,
            codexBin: $bin,
            codexModel: 'gpt-5-codex',
            codexExtraArgs: ['--foo'],
        );

        $runner = (new RunnerFactory($config, new Locale()))->create(
            SystemPrompt::MODE_ARCH,
            '',
            [],
            Locale::DEFAULT,
            true,
            false,
            null,
            null,
        );

        self::assertInstanceOf(CodexRunner::class, $runner);
        $runner->start('hello', null);
        while ($runner->poll() === RunnerState::Running) {
            usleep(50000);
        }

        $argv = $this->recordedArgv();
        self::assertSame($bin, $this->recordedBin());
        self::assertContains('--json', $argv);
        self::assertContains('--dangerously-bypass-approvals-and-sandbox', $argv);
        self::assertContains('--dangerously-bypass-hook-trust', $argv);
        $modelAt = array_search('-m', $argv, true);
        self::assertIsInt($modelAt);
        self::assertSame('gpt-5-codex', $argv[$modelAt + 1]);
        self::assertContains('--foo', $argv);
    }

    public function testAPlainRunYieldsTheFinalTextAndSessionId(): void
    {
        $bin = $this->fake('plain.jsonl');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $result = $runner->result();
        self::assertFalse($result->isError);
        self::assertSame('There is one file: README.md.', $result->text);
        self::assertSame('codex-thread-1', $result->sessionId);
    }

    /** The turn record comes from the bot's own `--json` stdout, never from Codex's `transcript_path`. */
    public function testTurnRecordIsBuiltFromTheJsonStdout(): void
    {
        $bin = $this->fake('plain.jsonl');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $turn = $runner->turnRecord();
        self::assertNotNull($turn);
        self::assertSame(['ls'], $turn->commands());
        self::assertSame('There is one file: README.md.', $turn->finalText);
    }

    /** A transient `error` event with a clean exit and a final answer is not a run failure. */
    public function testATransientErrorEventIsNotFatal(): void
    {
        $bin = $this->fake('transient-error.jsonl');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $result = $runner->result();
        self::assertFalse($result->isError);
        self::assertSame('Still finished.', $result->text);
    }

    /** A failed turn surfaces its real reason as the answer and classifies the limit. */
    public function testAFailedTurnSurfacesItsReasonAndClassifiesTheLimit(): void
    {
        $bin = $this->fake('turn-failed.jsonl', exitCode: 1);
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $result = $runner->result();
        self::assertTrue($result->isError);
        self::assertSame('Your plan has reached its usage limit.', $result->text);
        self::assertSame('quota', $result->limitClass);
        self::assertSame('Your plan has reached its usage limit.', $result->errorText);
    }

    /** A non-zero exit with no final answer reports stderr and is an error. */
    public function testANonZeroExitWithoutAResultReportsStderr(): void
    {
        $bin = $this->fake('thread-only.jsonl', exitCode: 2, stderr: 'codex: the model is not configured');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        $result = $runner->result();
        self::assertTrue($result->isError);
        self::assertSame('codex: the model is not configured', $result->text);
    }

    /** A resume of a thread whose rollout is gone is classified `session_not_found`. */
    public function testAMissingRolloutOnResumeIsClassifiedAsSessionNotFound(): void
    {
        $bin = $this->fake('no-rollout.jsonl', exitCode: 1);
        $runner = $this->runner($bin);

        $runner->start('continue', 'thread-1');
        $this->waitDone($runner);

        $result = $runner->result();
        self::assertTrue($result->isError);
        self::assertSame('session_not_found', $result->errorClass);
        self::assertSame('No rollout found for thread id thread-1', $result->text);
    }

    /** The run home symlinks the login home's sessions dir, so a resume can reach the rollout. */
    public function testSessionsAreLinkedIntoTheLoginHomeSoAResumeCanFindThem(): void
    {
        $loginHome = $this->root.'/login-home';
        mkdir($loginHome, 0775, true);
        $seen = $this->root.'/seen';
        $bin = $this->root.'/codex';
        file_put_contents($bin, $this->sessionFake($seen));
        chmod($bin, 0o755);

        // Run 1 writes a rollout under CODEX_HOME/sessions (the symlink) and ends with a session.
        $first = $this->runner($bin, codexHome: $loginHome);
        $first->start('hello', null);
        $this->waitDone($first);
        // The rollout landed in the login home, not in the per-run home that is removed after the run.
        self::assertFileExists($loginHome.'/sessions/rollout-run1.jsonl');

        // Run 2 resumes the first run's thread: its per-run home symlinks the same login-home
        // sessions dir, so the rollout written by run 1 is still visible.
        $second = $this->runner($bin, codexHome: $loginHome);
        $second->start('continue', 'thread-1');
        $this->waitDone($second);
        self::assertSame('visible', (string) file_get_contents($seen));
    }

    /** The fake `codex` of {@see testSessionsAreLinkedIntoTheLoginHomeSoAResumeCanFindThem}. */
    private function sessionFake(string $seen): string
    {
        return '#!'.PHP_BINARY."\n<?php\n"
            .'$home = getenv("CODEX_HOME");'."\n"
            .'$rollout = $home."/sessions/rollout-run1.jsonl";'."\n"
            .'if (in_array("resume", $argv, true)) {'."\n"
            .'    file_put_contents('.var_export($seen, true).', is_file($rollout) ? "visible" : "missing");'."\n"
            .'    echo json_encode(["type" => "item.completed", "item" => ["type" => "agent_message", "phase" => "final_answer", "text" => "resumed"]])."\n";'."\n"
            .'} else {'."\n"
            .'    $sessions = $home."/sessions";'."\n"
            .'    if (!is_dir($sessions)) { mkdir($sessions, 0700, true); }'."\n"
            .'    file_put_contents($rollout, "rollout");'."\n"
            .'    echo json_encode(["type" => "thread.started", "thread_id" => "thread-1"])."\n";'."\n"
            .'    echo json_encode(["type" => "item.completed", "item" => ["type" => "agent_message", "phase" => "final_answer", "text" => "started"]])."\n";'."\n"
            .'}'."\n"
            .'exit(0);'."\n";
    }

    public function testThePerRunHomeIsUnderStateDirAndLinksAuthJson(): void
    {
        $loginHome = $this->root.'/login-home';
        mkdir($loginHome, 0775, true);
        file_put_contents($loginHome.'/auth.json', '{"OPENAI_API_KEY":"x"}');
        $bin = $this->fake('plain.jsonl', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, codexHome: $loginHome, withAgents: true);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $homes = glob($this->root.'/state/codex-*') ?: [];
        self::assertCount(1, $homes);
        $home = $homes[0].'/home';
        // The home is under STATE_DIR (never a temp-directory fallback); the renderer test pins the
        // "never /tmp" path itself, since this test's STATE_DIR lives under sys_get_temp_dir().
        self::assertStringStartsWith($this->root.'/state/codex-', $home);
        self::assertFileExists($home.'/config.toml');
        self::assertFileExists($home.'/instructions.md');
        self::assertFileExists($home.'/agents/critic.toml');
        self::assertTrue(is_link($home.'/auth.json'));
        self::assertSame($loginHome.'/auth.json', readlink($home.'/auth.json'));

        $env = $this->recordedEnv();
        self::assertSame($home, $env['CODEX_HOME']);

        $runner->kill();
    }

    /** A gated run's environment reaches the renderer: the gate hooks and the serial pin. */
    public function testAGatedRunRendersTheGateAndPinsParallelism(): void
    {
        $bin = $this->fake('plain.jsonl', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, extraEnv: [
            PmGateHook::KIND_ENV => 'pm',
            PmGateHook::RUN_ENV => 'run-gate',
        ]);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $homes = glob($this->root.'/state/codex-*') ?: [];
        self::assertCount(1, $homes);
        $home = $homes[0].'/home';
        self::assertStringContainsString('max_concurrent_threads_per_session = 1', (string) file_get_contents($home.'/config.toml'));
        $hooks = json_decode((string) file_get_contents($home.'/hooks.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('SubagentStart', $hooks['hooks']);
        self::assertStringContainsString('pm-gate-hook.php', $hooks['hooks']['PreToolUse'][0]['hooks'][1]['command']);

        $runner->kill();
    }

    /** This engine reads no user scope, so the memory of the instance reaches instructions.md. */
    public function testTheMemoryOfTheInstanceIsInjectedIntoInstructions(): void
    {
        $memory = $this->root.'/memory-3layer';
        $session = $this->root.'/memory/SESSION.md';
        mkdir(dirname($session), 0o777, true);
        file_put_contents($session, 'the session remembers issue #188');
        file_put_contents($memory, '#!'.PHP_BINARY."\n<?php\n".'echo "SESSION.md: '.$session.'\n";');
        chmod($memory, 0o755);

        $bin = $this->fake('plain.jsonl', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, memory: new MemoryContext($memory, $this->root.'/repo', 4096));

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $homes = glob($this->root.'/state/codex-*') ?: [];
        self::assertCount(1, $homes);
        self::assertStringContainsString('the session remembers issue #188', (string) file_get_contents($homes[0].'/home/instructions.md'));

        $runner->kill();
    }

    public function testThePerRunHomeIsRemovedAfterANormalFinish(): void
    {
        $bin = $this->fake('plain.jsonl');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        self::assertSame([], glob($this->root.'/state/codex-*') ?: []);
        self::assertSame([], glob($this->root.'/state/runs/*') ?: []);
    }

    /** A review run renders its Stop hook and its commit hook into the run home's `hooks.json`. */
    public function testAReviewRunRendersItsStopHookAndCommitHook(): void
    {
        $bin = $this->fake('plain.jsonl', sleepAfterUs: 3_000_000);
        // The review gate kind marks the run: the renderer then adds the Stop hook and the commit
        // hook to the native secret guard / PM gate hooks.
        $runner = $this->runner($bin, extraEnv: [
            PmGateHook::KIND_ENV => 'review',
            PmGateHook::RUN_ENV => 'run-review',
        ]);

        $runner->start('review pr', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $homes = glob($this->root.'/state/codex-*') ?: [];
        self::assertCount(1, $homes);
        $hooks = json_decode((string) file_get_contents($homes[0].'/home/hooks.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($hooks);
        $stop = $hooks['hooks']['Stop'][0]['hooks'][0]['command'] ?? '';
        self::assertStringContainsString('bin/review-stop-hook.php', $stop);
        self::assertStringContainsString('--json-stdout=', $stop);
        // The commit hook rides the PreToolUse Bash matcher alongside the secret guard and the PM gate.
        $commands = array_column($hooks['hooks']['PreToolUse'][0]['hooks'], 'command');
        self::assertNotEmpty(array_filter($commands, static fn (string $c): bool => str_contains($c, 'review-commit-hook.php')));

        $runner->kill();
    }

    /** The read-only diagnosis profile drops the bypass, never resumes, and pins only the sandbox flag. */
    public function testReadOnlyArgvPinsTheReadOnlySandboxWithoutBypassOrResume(): void
    {
        $bin = $this->versionFake('0.180.0', 'plain.jsonl');
        $runner = $this->runner($bin, codexModel: 'gpt-5-codex', readOnly: true, verifiedReadOnlyVersions: ['0.180.0']);

        $runner->start('diagnose this', 'thread-1');
        $this->waitDone($runner);

        $argv = $this->recordedArgv();
        self::assertSame(
            ['exec', '--json', '--skip-git-repo-check', '--sandbox', 'read-only', '-m', 'gpt-5-codex', '--', 'diagnose this'],
            $argv,
        );
        self::assertNotContains('resume', $argv, 'A diagnosis never resumes a thread.');
        self::assertNotContains('--dangerously-bypass-approvals-and-sandbox', $argv, 'The diagnosis must not bypass the sandbox.');
        self::assertNotContains('--dangerously-bypass-hook-trust', $argv);
        self::assertNotContains('--approval-policy', $argv, '`codex exec` has no --approval-policy flag; the policy is config-only.');
    }

    /** The read-only home renders generated config only: no hooks.json, no agents, no sessions link. */
    public function testReadOnlyRunRendersSandboxConfigWithoutHooksAgentsOrSessions(): void
    {
        $bin = $this->versionFake('0.180.0', 'plain.jsonl', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, readOnly: true, withAgents: true, disableWebTools: true, verifiedReadOnlyVersions: ['0.180.0']);

        $runner->start('diagnose this', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $homes = glob($this->root.'/state/codex-*') ?: [];
        self::assertCount(1, $homes);
        $home = $homes[0].'/home';
        $config = (string) file_get_contents($home.'/config.toml');
        self::assertStringContainsString('sandbox_mode = "read-only"', $config);
        self::assertStringContainsString('approval_policy = "never"', $config);
        self::assertStringNotContainsString('[sandbox]', $config, 'sandbox_mode is a top-level string, not a [sandbox] table.');
        self::assertStringNotContainsString('[approval_policy]', $config, 'approval_policy is a top-level string, not a table.');
        // The feature toggles that enforce isolation are `shell_tool` and `apps` (the two the
        // authenticated smoke confirmed effective); MCP and collaboration stay visible.
        foreach (['shell_tool', 'apps'] as $feature) {
            self::assertStringContainsString($feature.' = false', $config, 'The diagnosis must disable '.$feature.'.');
        }
        // The diagnosis keeps the #445 web-tools restriction: `web_search = false` is still written.
        self::assertStringContainsString('web_search = false', $config, 'The diagnosis must keep the web-search tool off.');
        self::assertStringNotContainsString('multi_agent = false', $config, 'The diagnosis must not claim to disable sub-agents it accepts.');
        self::assertStringNotContainsString('mcp = false', $config, 'The diagnosis must not claim to disable MCP it accepts.');
        self::assertStringNotContainsString('network = false', $config, 'The diagnosis must not claim to disable the network it accepts.');
        self::assertFileDoesNotExist($home.'/hooks.json', 'The diagnosis must not inherit hooks.');
        self::assertDirectoryDoesNotExist($home.'/agents', 'The diagnosis must not inherit agents.');
        self::assertFileDoesNotExist($home.'/sessions', 'The diagnosis must not reach the retained sessions.');

        $runner->kill();
    }

    /** An unverified CLI version (against the empty verified list) refuses before any `codex exec` starts. */
    public function testReadOnlyRefusesAnUnverifiedVersion(): void
    {
        $this->assertReadOnlyRefusesBeforeExec($this->versionFake('0.999.0', 'plain.jsonl'), '0.999.0', []);
    }

    /** The gate compares the probed version against a non-empty list, never just an empty-list check. */
    public function testReadOnlyRefusesAnUnverifiedVersionAgainstANonEmptyList(): void
    {
        $this->assertReadOnlyRefusesBeforeExec($this->versionFake('0.999.0', 'plain.jsonl'), '0.999.0', ['0.180.0']);
    }

    /** The version match is exact: a probed 0.180.0 is not accepted by a list holding 0.18.0. */
    public function testReadOnlyRefusesAPrefixSubstringVersion(): void
    {
        $this->assertReadOnlyRefusesBeforeExec($this->versionFake('0.180.0', 'plain.jsonl'), '0.180.0', ['0.18.0']);
    }

    /** A prerelease build identity is never read as its release: 0.180.0-alpha refuses against 0.180.0. */
    public function testReadOnlyRefusesAPrereleaseAgainstAReleaseAllowlist(): void
    {
        $this->assertReadOnlyRefusesBeforeExec($this->versionFake('0.180.0-alpha', 'plain.jsonl'), '0.180.0-alpha', ['0.180.0']);
    }

    /** A 4th numeric component is part of the identity: 0.180.0.1 refuses against 0.180.0. */
    public function testReadOnlyRefusesAFourthComponentVersion(): void
    {
        $this->assertReadOnlyRefusesBeforeExec($this->versionFake('0.180.0.1', 'plain.jsonl'), '0.180.0.1', ['0.180.0']);
    }

    /** Ambiguous version output (two distinct versions) refuses before any `codex exec` starts. */
    public function testReadOnlyRefusesAmbiguousVersionOutput(): void
    {
        $bin = $this->root.'/codex';
        file_put_contents($bin, '#!'.PHP_BINARY."\n<?php\n"
            .'if (($argv[1] ?? null) === "--version") { fwrite(STDOUT, "codex-cli 0.180.0-alpha\ncodex 0.180.0\n"); exit(0); }'."\n"
            .'exit(0);'."\n");
        chmod($bin, 0o755);

        $this->assertReadOnlyRefusesBeforeExec($bin, 'unknown', []);
    }

    /** A version probe that fails refuses before any `codex exec` starts. */
    public function testReadOnlyRefusesWhenTheVersionProbeFails(): void
    {
        $bin = $this->root.'/codex';
        file_put_contents($bin, '#!'.PHP_BINARY."\n<?php exit(2);\n");
        chmod($bin, 0o755);

        $this->assertReadOnlyRefusesBeforeExec($bin, 'not been verified', []);
    }

    /** The coder's normal Codex run disables only the real web-search key, not an invented web-fetch. */
    public function testDisableWebToolsRendersTheWebSearchToolOff(): void
    {
        $bin = $this->fake('plain.jsonl', sleepAfterUs: 3_000_000);
        $runner = $this->runner($bin, disableWebTools: true);

        $runner->start('hello', null);
        $this->waitForFile($this->doneFile());
        $runner->poll();

        $homes = glob($this->root.'/state/codex-*') ?: [];
        self::assertCount(1, $homes);
        $config = (string) file_get_contents($homes[0].'/home/config.toml');
        self::assertStringContainsString('[tools]', $config);
        self::assertStringContainsString('web_search = false', $config);
        self::assertStringNotContainsString('web_fetch', $config, '`web_fetch` is not a Codex key and must not be written.');

        $runner->kill();
    }

    /** The read-only diagnosis profile with the default verified set accepts a fake 0.180.0 CLI. */
    public function testReadOnlyAcceptsTheVerifiedZeroOneEightyByDefault(): void
    {
        $bin = $this->versionFake('0.180.0', 'plain.jsonl');
        $runner = $this->runner($bin, readOnly: true);

        $runner->start('diagnose this', null);
        $this->waitDone($runner);

        self::assertFalse($runner->result()->isError);
        self::assertSame(['exec', '--json', '--skip-git-repo-check', '--sandbox', 'read-only', '--', 'diagnose this'], $this->recordedArgv());
    }

    /** `observedItems()` exposes the raw `item` payloads, including types the normal parser drops. */
    public function testObservedItemsExposesTheRawItemPayloadsIncludingUnknownTypes(): void
    {
        $bin = $this->fake('raw-items.jsonl');
        $runner = $this->runner($bin, recordObservedItems: true);

        $runner->start('hello', null);
        $this->waitDone($runner);

        self::assertSame(
            ['command_execution', 'agent_message', 'web_search', 'new_tool_call'],
            array_map(static fn (array $item): string => (string) $item['type'], $runner->observedItems()),
        );
    }

    /** A second start resets the accumulated raw items, so a diagnosis never sees the prior run's tools. */
    public function testObservedItemsAreResetBetweenRuns(): void
    {
        $bin = $this->fake('raw-items.jsonl');
        $runner = $this->runner($bin, recordObservedItems: true);

        $runner->start('hello', null);
        $this->waitDone($runner);
        self::assertNotSame([], $runner->observedItems(), 'The first run records raw items.');

        $runner->start('again', null);
        self::assertSame([], $runner->observedItems(), 'start() resets the accumulated raw items before the new run.');
        $this->waitDone($runner);
        self::assertNotSame([], $runner->observedItems(), 'The second run records its own raw items.');
    }

    /** Without the flag a normal run does not buffer raw items: `observedItems()` stays empty. */
    public function testObservedItemsStayEmptyUnlessRecordingIsRequested(): void
    {
        $bin = $this->fake('raw-items.jsonl');
        $runner = $this->runner($bin);

        $runner->start('hello', null);
        $this->waitDone($runner);

        self::assertSame([], $runner->observedItems(), 'A normal run must not buffer raw item payloads in memory.');
    }

    public function testPurgeRemovesDeadRunHomesAndKeepsLiveOnes(): void
    {
        $dead = $this->root.'/state/codex-20260101-120000-999999-abcd';
        $live = $this->root.'/state/codex-20260101-120000-'.getmypid().'-abcd';
        mkdir($dead, 0700, true);
        file_put_contents($dead.'/config.toml', 'model_instructions_file = "x"');
        mkdir($live, 0700, true);
        file_put_contents($live.'/config.toml', 'model_instructions_file = "x"');

        CodexRunner::purgeRunHomes($this->root.'/state');

        self::assertDirectoryDoesNotExist($dead);
        self::assertDirectoryExists($live);
    }

    /** The purge removes only the orphaned home, never the symlink targets (credential, sessions). */
    public function testPurgeNeverFollowsSymlinksOrRemovesCredentialsOrRetainedSessions(): void
    {
        $loginHome = $this->root.'/login-home';
        mkdir($loginHome, 0700, true);
        file_put_contents($loginHome.'/auth.json', '{"OPENAI_API_KEY":"x"}');
        mkdir($loginHome.'/sessions', 0700, true);
        file_put_contents($loginHome.'/sessions/rollout.jsonl', '{"type":"thread.started"}');

        $dead = $this->root.'/state/codex-20260101-120000-999999-abcd';
        mkdir($dead, 0700, true);
        file_put_contents($dead.'/config.toml', 'model_instructions_file = "x"');
        symlink($loginHome.'/auth.json', $dead.'/auth.json');
        symlink($loginHome.'/sessions', $dead.'/sessions');

        CodexRunner::purgeRunHomes($this->root.'/state');

        self::assertDirectoryDoesNotExist($dead, 'The orphaned home is reclaimed.');
        self::assertFileExists($loginHome.'/auth.json', 'The login credential must survive.');
        self::assertFileExists($loginHome.'/sessions/rollout.jsonl', 'The retained sessions must survive.');
    }

    /**
     * @param list<string>          $extraArgs
     * @param array<string, string> $extraEnv
     * @param list<string>          $verifiedReadOnlyVersions
     */
    private function runner(
        string $bin,
        string $codexModel = '',
        int $timeout = 0,
        int $stall = 0,
        bool $withAgents = false,
        array $extraArgs = [],
        string $codexHome = '',
        ?MemoryContext $memory = null,
        array $extraEnv = [],
        bool $readOnly = false,
        bool $disableWebTools = false,
        array $verifiedReadOnlyVersions = CodexRunner::VERIFIED_READONLY_VERSIONS,
        bool $recordObservedItems = false,
    ): CodexRunner {
        return new CodexRunner(
            codexBin: $bin,
            repoPath: $this->root.'/repo',
            timeout: $timeout,
            extraArgs: $extraArgs,
            stallTimeout: $stall,
            mode: SystemPrompt::MODE_ARCH,
            extraEnv: $extraEnv,
            locale: new Locale(),
            stateDir: $this->root.'/state',
            withAgents: $withAgents,
            homeDir: '',
            codexModel: $codexModel,
            codexHome: $codexHome,
            memory: $memory,
            readOnly: $readOnly,
            disableWebTools: $disableWebTools,
            verifiedReadOnlyVersions: $verifiedReadOnlyVersions,
            recordObservedItems: $recordObservedItems,
        );
    }

    /**
     * A fake `codex` that records its argv and `CODEX_HOME`, replays $fixture and then optionally
     * stays alive. The done-file is touched after the last line has been written.
     */
    private function fake(string $fixture, int $exitCode = 0, int $sleepAfterUs = 0, string $stderr = ''): string
    {
        $bin = $this->root.'/codex';
        $fixturePath = $this->root.'/'.$fixture;
        $this->writeFixture($fixturePath, $fixture);
        $script = '#!'.PHP_BINARY."\n<?php\n"
            .'file_put_contents('.var_export($this->binFile(), true).', $argv[0]);'."\n"
            .'file_put_contents('.var_export($this->argvFile(), true).', json_encode(array_slice($argv, 1)));'."\n"
            .'file_put_contents('.var_export($this->envFile(), true).', json_encode(["CODEX_HOME" => getenv("CODEX_HOME")]));'."\n"
            .'$lines = file('.var_export($fixturePath, true).', FILE_IGNORE_NEW_LINES);'."\n"
            .'foreach ($lines as $line) { fwrite(STDOUT, $line."\n"); fflush(STDOUT); }'."\n"
            .($stderr !== '' ? 'fwrite(STDERR, '.var_export($stderr, true).');'."\n" : '')
            .'touch('.var_export($this->doneFile(), true).');'."\n"
            .($sleepAfterUs > 0 ? 'usleep('.$sleepAfterUs.');'."\n" : '')
            .'exit('.$exitCode.');'."\n";
        file_put_contents($bin, $script);
        chmod($bin, 0o755);

        return $bin;
    }

    /**
     * A fake `codex` that answers `--version` with $version, and otherwise records its argv and
     * `CODEX_HOME` and replays $fixture exactly like {@see fake()}.
     */
    private function versionFake(string $version, string $fixture, int $exitCode = 0, int $sleepAfterUs = 0): string
    {
        $bin = $this->root.'/codex';
        $fixturePath = $this->root.'/'.$fixture;
        $this->writeFixture($fixturePath, $fixture);
        $script = '#!'.PHP_BINARY."\n<?php\n"
            .'if (($argv[1] ?? null) === "--version") { fwrite(STDOUT, '.var_export('codex '.$version, true).'."\n"); exit(0); }'."\n"
            .'file_put_contents('.var_export($this->binFile(), true).', $argv[0]);'."\n"
            .'file_put_contents('.var_export($this->argvFile(), true).', json_encode(array_slice($argv, 1)));'."\n"
            .'file_put_contents('.var_export($this->envFile(), true).', json_encode(["CODEX_HOME" => getenv("CODEX_HOME")]));'."\n"
            .'$lines = file('.var_export($fixturePath, true).', FILE_IGNORE_NEW_LINES);'."\n"
            .'foreach ($lines as $line) { fwrite(STDOUT, $line."\n"); fflush(STDOUT); }'."\n"
            .'touch('.var_export($this->doneFile(), true).');'."\n"
            .($sleepAfterUs > 0 ? 'usleep('.$sleepAfterUs.');'."\n" : '')
            .'exit('.$exitCode.');'."\n";
        file_put_contents($bin, $script);
        chmod($bin, 0o755);

        return $bin;
    }

    /**
     * Asserts that a read-only `start()` refuses with $message, and that the refusal happened before
     * any `codex exec` was launched: the fake never recorded an exec argv and no run home was created.
     *
     * @param list<string> $verifiedReadOnlyVersions
     */
    private function assertReadOnlyRefusesBeforeExec(string $bin, string $message, array $verifiedReadOnlyVersions): void
    {
        $runner = $this->runner($bin, readOnly: true, verifiedReadOnlyVersions: $verifiedReadOnlyVersions);
        try {
            $runner->start('diagnose this', null);
            self::fail('The read-only runner must refuse an unverified CLI version.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertFileDoesNotExist($this->argvFile(), 'The version gate must refuse before any codex exec starts.');
        self::assertSame([], glob($this->root.'/state/codex-*') ?: [], 'The version gate must refuse before a run home is created.');
    }

    private function writeFixture(string $path, string $name): void
    {
        $lines = match ($name) {
            'plain.jsonl' => [
                '{"type":"thread.started","thread_id":"codex-thread-1"}',
                '{"type":"item.completed","item":{"type":"command_execution","command":"ls","exit_code":0}}',
                '{"type":"item.completed","item":{"type":"agent_message","phase":"final_answer","text":"There is one file: README.md."}}',
                '{"type":"turn.completed","usage":{"input_tokens":10,"output_tokens":5,"cached_input_tokens":2}}',
            ],
            'transient-error.jsonl' => [
                '{"type":"thread.started","thread_id":"codex-thread-2"}',
                '{"type":"error","error":{"message":"a transient tool error"}}',
                '{"type":"item.completed","item":{"type":"agent_message","phase":"final_answer","text":"Still finished."}}',
            ],
            'turn-failed.jsonl' => [
                '{"type":"thread.started","thread_id":"codex-thread-3"}',
                '{"type":"turn.failed","error":{"message":"Your plan has reached its usage limit."}}',
            ],
            'thread-only.jsonl' => [
                '{"type":"thread.started","thread_id":"codex-thread-4"}',
            ],
            'no-rollout.jsonl' => [
                '{"type":"thread.started","thread_id":"codex-thread-5"}',
                '{"type":"turn.failed","error":{"message":"No rollout found for thread id thread-1"}}',
            ],
            'raw-items.jsonl' => [
                '{"type":"item.completed","item":{"type":"command_execution","command":"ls","exit_code":0}}',
                '{"type":"item.completed","item":{"type":"agent_message","phase":"final_answer","text":"done"}}',
                '{"type":"item.completed","item":{"type":"web_search","query":"x"}}',
                '{"type":"item.started","item":{"type":"new_tool_call","name":"lookup"}}',
            ],
            default => throw new \RuntimeException("Unknown fixture {$name}."),
        };
        file_put_contents($path, implode("\n", $lines)."\n");
    }

    private function waitDone(CodexRunner $runner): void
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

    /** @return list<string> */
    private function recordedArgv(): array
    {
        /** @var list<string> $argv */
        $argv = json_decode((string) file_get_contents($this->argvFile()), true);

        return $argv;
    }

    private function recordedBin(): string
    {
        return (string) file_get_contents($this->binFile());
    }

    /** @return array<string, string|null> */
    private function recordedEnv(): array
    {
        /** @var array<string, string|null> $env */
        $env = json_decode((string) file_get_contents($this->envFile()), true);

        return $env;
    }

    private function binFile(): string
    {
        return $this->root.'/bin.txt';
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
