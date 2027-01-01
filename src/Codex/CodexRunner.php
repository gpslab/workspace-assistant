<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\BuiltinAgents;
use GpsLab\WorkspaceAssistant\ClaudeErrorText;
use GpsLab\WorkspaceAssistant\Coder\Process;
use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\FailedRunEvidence;
use GpsLab\WorkspaceAssistant\FileSystem\Removal;
use GpsLab\WorkspaceAssistant\GitHooks;
use GpsLab\WorkspaceAssistant\InstanceAgents;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Log;
use GpsLab\WorkspaceAssistant\Memory\MemoryContext;
use GpsLab\WorkspaceAssistant\PmGateHook;
use GpsLab\WorkspaceAssistant\RunAnswer;
use GpsLab\WorkspaceAssistant\RunnerState;
use GpsLab\WorkspaceAssistant\SecretScanner;
use GpsLab\WorkspaceAssistant\SystemPrompt;
use GpsLab\WorkspaceAssistant\TurnRecord;

/**
 * Asynchronous launch of `codex exec` in JSON mode.
 *
 * The engine-neutral contract of {@see AgentRunner}; the Codex counterpart of {@see ClaudeRunner}.
 * The process starts non-blocking and the bot polls {@see poll()}.
 *
 * Every run gets its own home (`state/codex-<runId>/home/`) passed as `CODEX_HOME`, mode 0700. The
 * renderer writes `config.toml` (with the `model_instructions_file` pointer and, on a gated run,
 * `[agents] max_concurrent_threads_per_session = 1`), `instructions.md` (the assembled system
 * prompt), `hooks.json` (the native Codex hooks: the secret guard on every run, plus the PM gate and
 * the `SubagentStart` / `SubagentStop` recorders on a gated run; a review run also carries the review
 * `Stop` hook and its commit hook) and `agents/*.toml`; `auth.json` is a symlink into the login home
 * (`CODEX_HOME`, default `~/.codex`), so the credential is never copied. The home is never under the
 * system temp dir: Codex refuses to create its helper binaries when `CODEX_HOME` resolves there.
 *
 * The model is pinned by the instance ({@see Config::$codexModel}, passed as `-m`); the `$model` of
 * a {@see JobRunner::launchJob()} call is a Claude Code alias and is deliberately ignored. A resumed
 * run re-reads the run home's instructions file itself, so no instructions-update block is needed.
 *
 * stdout is JSONL; the parser ({@see CodexJsonlParser}) reads the session id, the final answer, the
 * tool calls and the usage. A transient `error` event is never fatal: the outcome is the exit code.
 * A failure is classified by {@see CodexLimit}. The memory of the instance (`MEMORY_3LAYER_BIN`) is
 * injected into `instructions.md`: this engine reads no user scope, so the memory comes from the bot.
 *
 * Arguments are passed as an array to proc_open: no shell, no injection.
 */
final class CodexRunner implements AgentRunner
{
    /** How long (sec) poll() keeps reading the run files for first output after the process has exited. */
    private const int EOF_WAIT_SEC = 5;

    private const int CLIP_LENGTH = 60;

    /**
     * Codex CLI versions whose read-only diagnosis isolation has been proven by the smoke entry point
     * (bin/codex-diagnosis-smoke.php) against the real CLI under a separate account. Only the full
     * build identity of `codex --version` is matched (see {@see parseVersion()}); anything else refuses
     * before any `codex exec` starts.
     *
     * `0.180.0` is the version the smoke verified under the revised failure-diagnosis policy: writes,
     * shell and apps are blocked (read-only sandbox + `shell_tool = false` + `apps = false`), while web
     * search, MCP and collaboration are accepted and kept visible.
     *
     * @var list<string>
     */
    public const array VERIFIED_READONLY_VERSIONS = ['0.180.0'];

    /** @var resource|null */
    private $proc;

    /**
     * Run files receiving the process stdout (1) and stderr (2); read by offset.
     *
     * @var array<int, string>
     */
    private array $files = [];

    /** @var array<int, int> */
    private array $offsets = [1 => 0, 2 => 0];

    /** Home of this run passed as CODEX_HOME; removed together with the run files. */
    private ?string $runHome = null;

    private string $runId = '';

    private ?float $exitedAt = null;

    private int $startedAt = 0;
    private int $lastProgressAt = 0;
    private int $pid = 0;
    private ?RunAnswer $result = null;
    private string $timeoutReason = '';

    /** sessionID from the event stream; known already while the run is in progress. */
    private ?string $sessionId = null;

    /** Whether a sub-agent has been launched: the stall timer is suspended from then on. */
    private bool $stallSuspended = false;

    /** Incomplete JSONL line carried over between pipe reads. */
    private string $lineBuf = '';

    /** Everything the process wrote to stderr, kept for the failed-run evidence. */
    private string $stderr = '';

    /** @var list<string> every complete JSONL line of the run, for {@see CodexJsonlParser::parse()} */
    private array $lines = [];

    /** @var list<string> human-readable lines for tool calls (live progress) */
    private array $progressLines = [];

    /** @var list<string> */
    private array $promptWarnings = [];

    private ?string $promptHash = null;

    /** The turn of the finished run, from its `--json` stdout ({@see AgentRunner::turnRecord()}). */
    private ?TurnRecord $turnRecord = null;

    /** @var list<array{category: string, tool: string, command: string|null, status: string|null}> every tool call of the run */
    private array $toolCalls = [];

    /** @var list<array<string, mixed>> the raw `item` payloads of every `item.*` event, in event order */
    private array $observedItems = [];

    /**
     * @param list<string>          $extraArgs                extra argv for the run (`CODEX_EXTRA_ARGS`)
     * @param int                   $timeout                  overall ceiling for a run (sec); 0 disables it
     * @param int                   $stallTimeout             if the process emits no byte for longer than this (sec)
     *                                                        it is considered hung and killed; 0 disables it
     * @param array<string, string> $extraEnv                 extra process environment variables on top of the bot's
     * @param string                $stateDir                 where the run files and the per-run home go; the home is
     *                                                        always under it, never a temp directory
     * @param bool                  $withAgents               render the built-in sub-agents (not for /compact)
     * @param string                $homeDir                  home of the user the bot runs as, for `~/.claude/agents`
     * @param string                $codexModel               model passed as `-m`; '' passes none
     * @param string                $codexHome                login home of the Codex CLI (`CODEX_HOME`); '' means
     *                                                        `<homeDir>/.codex`
     * @param bool                  $readOnly                 run the isolated one-shot diagnosis profile: a fresh
     *                                                        `exec` in a scratch directory with no bypass, a
     *                                                        read-only sandbox, approval policy `never` and no
     *                                                        shell or apps, with the CLI version verified against
     *                                                        {@see VERIFIED_READONLY_VERSIONS}. MCP and
     *                                                        collaboration remain in the model's tool set and are
     *                                                        accepted/kept visible by the diagnosis smoke.
     * @param bool                  $disableWebTools          render the web tools off into the run config (the
     *                                                        coder works from local code, not the web)
     * @param list<string>          $verifiedReadOnlyVersions the Codex CLI versions whose read-only
     *                                                        isolation has been proven; empty (the default) refuses
     *                                                        every version
     * @param bool                  $recordObservedItems      record the raw `item` payloads for
     *                                                        {@see observedItems()} (the diagnosis smoke sets this;
     *                                                        off keeps normal runs from buffering large
     *                                                        `command_execution` output)
     * @param MemoryContext|null    $memory                   memory of the instance (`MEMORY_3LAYER_BIN`), injected
     *                                                        into `instructions.md`; null = off
     */
    public function __construct(
        private readonly string $codexBin,
        private readonly string $repoPath,
        private readonly int $timeout,
        private readonly array $extraArgs,
        private readonly int $stallTimeout = 0,
        private readonly string $appendSystemPrompt = '',
        private readonly string $mode = SystemPrompt::MODE_ARCH,
        private readonly array $extraEnv = [],
        private readonly string $promptsDir = '',
        private readonly Locale $locale = new Locale(),
        private readonly string $stateDir = '',
        private readonly bool $withAgents = true,
        private readonly string $homeDir = '',
        private readonly string $forge = Config::FORGE_GITHUB,
        private readonly string $codexModel = '',
        private readonly string $codexHome = '',
        /** Age limit of the evidence kept for a run that ended with an engine error; 0 = no age limit */
        private readonly int $failedRunEvidenceDays = 14,
        private readonly ?MemoryContext $memory = null,
        private readonly bool $readOnly = false,
        private readonly bool $disableWebTools = false,
        private readonly array $verifiedReadOnlyVersions = self::VERIFIED_READONLY_VERSIONS,
        private readonly bool $recordObservedItems = false,
    ) {
    }

    /** Hash of the system prompt passed to the run by the last start(); null before it. */
    public function promptHash(): ?string
    {
        return $this->promptHash;
    }

    /**
     * Persona-file problems of the last start() (see {@see SystemPrompt::build()}).
     *
     * @return list<string>
     */
    public function promptWarnings(): array
    {
        return $this->promptWarnings;
    }

    public function start(string $prompt, ?string $sessionId): void
    {
        if ($this->stateDir === '') {
            throw new \RuntimeException('The Codex run requires a STATE_DIR: the per-run home must never live under the system temp dir.');
        }
        // The read-only diagnosis profile must never run a CLI whose isolation has not been verified:
        // prompt instructions and DIAGNOSIS_ENV do not enforce read-only in Codex, so the sandbox and
        // approval policy of the argv are the only guarantee. An unverified version fails here, before
        // any process is started, and the supervisor reports it as a diagnosis failure — never a
        // fallback to the privileged (bypass) runner.
        if ($this->readOnly) {
            $this->assertReadOnlyVersionVerified();
        }
        $this->resetState();
        $systemPrompt = $this->systemPrompt();
        $this->promptHash = hash('sha256', $systemPrompt);
        $builtinAgents = $this->builtinAgents();
        $instanceAgents = $this->instanceAgents();

        [$outFile, $errFile] = $this->openRunFiles();

        try {
            $runHome = $this->prepareRunHome();
            $this->runHome = $runHome;
            $this->writeRunHome($runHome, $systemPrompt, $builtinAgents, $instanceAgents);

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => $outFile,
                2 => $errFile,
            ];
            [$argv, $environment] = Process::preserveEmptyEnv($this->argv($prompt, $sessionId), $this->processEnv());
            $proc = proc_open($argv, $descriptors, $pipes, $this->repoPath, $environment);
        } catch (\Throwable $e) {
            fclose($outFile);
            fclose($errFile);
            $this->removeRunFiles();

            throw $e;
        }

        // The child has its own copies of the descriptors.
        fclose($outFile);
        fclose($errFile);
        if (!is_resource($proc)) {
            $this->removeRunFiles();

            throw new \RuntimeException('Failed to start codex.');
        }

        $this->proc = $proc;
        fclose($pipes[0]);
        $this->offsets = [1 => 0, 2 => 0];
        $this->exitedAt = null;

        $this->startedAt = time();
        $this->lastProgressAt = time();
        $this->pid = (int) proc_get_status($proc)['pid'];
    }

    /** Reason for forced termination (for RunnerState::Timeout). */
    public function timeoutReason(): string
    {
        return $this->timeoutReason;
    }

    /** sessionID of the current run as soon as it is seen; null until then. */
    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    /**
     * Accumulated live-progress lines (tool calls) as work progresses.
     *
     * @return list<string>
     */
    public function getProgressLines(): array
    {
        return $this->progressLines;
    }

    /** Codex writes no separate diagnostics file. */
    public function diagnosticsPath(): ?string
    {
        return null;
    }

    /** Codex reports no model in its event stream; the instance pin is the only model source. */
    public function actualModel(): ?string
    {
        return null;
    }

    /** The turn of the finished run: its shell calls with the outcome of each and its final text. */
    public function turnRecord(): ?TurnRecord
    {
        return $this->turnRecord;
    }

    /**
     * Every tool call the run made, in event order, as its event category plus display name. The
     * smoke entry point uses this as observable evidence of what the read-only sandbox actually
     * denied, never the model's self-report.
     *
     * @return list<array{category: string, tool: string, command: string|null, status: string|null}>
     */
    public function observedToolCalls(): array
    {
        return $this->toolCalls;
    }

    /**
     * The raw `item` payloads of every `item.*` event, in event order. Only populated when the run was
     * built with `recordObservedItems` (the diagnosis smoke); off, this stays empty so a normal run
     * never buffers large `command_execution` output in memory. The smoke classifies these itself,
     * before {@see CodexJsonlParser} drops the item types it does not know, so a tool-call item type the
     * normal parser does not recognize is still visible and can fail the smoke closed instead of being
     * silently discarded.
     *
     * @return list<array<string, mixed>>
     */
    public function observedItems(): array
    {
        return $this->observedItems;
    }

    public function pid(): int
    {
        return $this->pid;
    }

    public function poll(): RunnerState
    {
        $proc = $this->proc;
        if (!is_resource($proc)) {
            throw new \RuntimeException('poll() without an active process.');
        }

        $this->drain();
        $status = proc_get_status($proc);

        if ($this->timeout > 0 && time() - $this->startedAt > $this->timeout) {
            $this->timeoutReason = $this->locale->t('runner.timeout_total', ['seconds' => $this->timeout]);
            $this->kill();

            return RunnerState::Timeout;
        }

        // Before the first sub-agent a silent process is hung. Once a sub-agent is launched the
        // timer is suspended for the rest of the run: Codex runs sub-agents in the background and
        // stdout stays silent while they work, so silence no longer means "hung".
        if (!$this->stallSuspended && $this->stallTimeout > 0 && time() - $this->lastProgressAt > $this->stallTimeout) {
            $this->timeoutReason = $this->locale->t('runner.timeout_stall', ['seconds' => $this->stallTimeout]);
            $this->kill();

            return RunnerState::Timeout;
        }

        if ($status['running'] === true) {
            return RunnerState::Running;
        }

        $exit = (int) $status['exitcode'];
        // Bytes written between the previous drain() and the exit.
        $this->drain();
        // A descendant may still append output after the parent exited: keep reading on the next
        // passes, without blocking the main loop.
        $this->exitedAt ??= microtime(true);
        if ($this->lines === [] && microtime(true) - $this->exitedAt < self::EOF_WAIT_SEC) {
            return RunnerState::Running;
        }
        if ($this->lineBuf !== '') {
            $this->handleLine($this->lineBuf);
            $this->lineBuf = '';
        }

        $this->result = $this->buildResult($exit);
        try {
            $this->recordFailedRun($this->result, $exit);
        } finally {
            $this->closeProc();
        }

        return RunnerState::Done;
    }

    /**
     * Result of a finished call. Valid only after poll() === RunnerState::Done.
     */
    public function result(): RunAnswer
    {
        if ($this->result === null) {
            throw new \RuntimeException('result() before the process finished.');
        }

        return $this->result;
    }

    /**
     * The complete environment of the process: the bot's, the run variables, the per-run home and
     * the `core.hooksPath` of the bot's git hooks ({@see GitHooks}), exactly as
     * {@see ClaudeRunner::processEnv()} builds it.
     *
     * @return array<string, string>
     */
    public function processEnv(): array
    {
        return GitHooks::apply(array_merge(getenv(), $this->extraEnv, [
            'CODEX_HOME' => (string) $this->runHome,
        ]));
    }

    /**
     * The read-only diagnosis profile runs only a CLI whose isolation has been proven by the smoke
     * entry point. The version is read from `codex --version`; anything unparseable or not in
     * {@see VERIFIED_READONLY_VERSIONS} refuses before a process starts, so the supervisor reports a
     * diagnosis failure — never a fallback to the privileged (bypass) runner.
     */
    private function assertReadOnlyVersionVerified(): void
    {
        $result = Process::run([$this->codexBin, '--version'], $this->repoPath, 30, $this->processEnv());
        $version = self::parseVersion($result['stdout']);
        if ($result['exit'] !== 0 || $version === null || !in_array($version, $this->verifiedReadOnlyVersions, true)) {
            throw new \RuntimeException('Codex read-only diagnosis refused: the CLI version '.($version ?? 'unknown').' has not been verified for read-only isolation.');
        }
    }

    /**
     * The complete build identity of a `codex --version` line, or null when it is missing, malformed
     * or ambiguous. The whole whitespace-delimited token must match, so `codex-cli 0.180.0.1` is never
     * read as the release `0.180.0` and a trailing `.x` is rejected; a line that names more than one
     * distinct version is rejected rather than guessed.
     */
    private static function parseVersion(string $output): ?string
    {
        preg_match_all('/(?:^|\s)(\d+(?:\.\d+)+(?:-[0-9A-Za-z][0-9A-Za-z.-]*)?(?:\+[0-9A-Za-z][0-9A-Za-z.-]*)?)(?=\s|$)/', $output, $matches);
        $versions = array_values(array_unique($matches[1]));

        return count($versions) === 1 ? $versions[0] : null;
    }

    /**
     * Argv of the run: the fixed `codex exec` flags, the optional resume, the pinned model, the
     * instance's extra arguments, then `--` with the prompt last.
     *
     * The prompt is chat input: it goes after the end-of-options marker so a message starting with
     * `-` / `--` is never parsed as a codex flag. The run renders hooks ({@see CodexConfigRenderer::HOOKS_FILE}),
     * so it passes the hook-trust bypass as well: `--dangerously-bypass-approvals-and-sandbox`
     * suppresses the approval *prompt* and `--dangerously-bypass-hook-trust` lets the untrusted hooks
     * of a fresh per-run `CODEX_HOME` run headless, so the secret guard and the PM gate actually run.
     *
     * @return list<string>
     */
    private function argv(string $prompt, ?string $sessionId): array
    {
        $argv = [$this->codexBin, 'exec'];
        if (!$this->readOnly && $sessionId !== null) {
            $argv[] = 'resume';
            $argv[] = $sessionId;
        }
        if ($this->readOnly) {
            // The isolated diagnosis profile: a fresh one-shot `exec`, never a resume, with no bypass
            // and no hook trust. `--sandbox read-only` is the one sandbox flag `exec` accepts; the
            // `never` approval policy has no `exec` flag, so it lives only in the generated config's
            // top-level `approval_policy = "never"` (see writeRunHome). A prompt-injected tool call can
            // therefore not write or run shell/apps, but web search, MCP and collaboration remain
            // available (and are accepted and kept visible by the diagnosis smoke).
            array_push($argv, '--json', '--skip-git-repo-check', '--sandbox', 'read-only');
        } else {
            array_push(
                $argv,
                '--json',
                '--skip-git-repo-check',
                '--dangerously-bypass-approvals-and-sandbox',
                '--dangerously-bypass-hook-trust',
            );
        }
        if ($this->codexModel !== '') {
            $argv[] = '-m';
            $argv[] = $this->codexModel;
        }
        foreach ($this->extraArgs as $arg) {
            $argv[] = $arg;
        }
        // End of options: the prompt is chat input and must never be parsed as a flag.
        $argv[] = '--';
        $argv[] = $prompt;

        return $argv;
    }

    /**
     * The assembled system prompt, exactly as {@see OpencodeRunner} builds it: mode contract and
     * personas, the instance's `CLAUDE_APPEND_SYSTEM_PROMPT` and the chat-language line last. The
     * memory of the instance (when `MEMORY_3LAYER_BIN` is set) follows the mode prompt: this engine
     * reads no user scope, so the memory comes from the bot ({@see MemoryContext}).
     */
    private function systemPrompt(): string
    {
        $built = SystemPrompt::build(
            $this->mode,
            $this->promptsDir !== '' ? $this->repoPath.'/'.$this->promptsDir : null,
            $this->promptsDir !== '' ? $this->promptsDir : null,
            $this->forge,
            // This runner IS the Codex engine: the engine tokens of the prompt take its wording.
            Config::ENGINE_CODEX,
        );
        $this->promptWarnings = $built['warnings'];
        $systemPrompt = $built['text'];
        $memory = $this->memory?->block($this->promptWarnings) ?? '';
        if ($memory !== '') {
            $systemPrompt .= "\n\n".$memory;
        }
        if ($this->appendSystemPrompt !== '') {
            $systemPrompt .= "\n\n".$this->appendSystemPrompt;
        }
        // The language line goes last: it must override the persona and the append text.
        $systemPrompt .= "\n\n".SystemPrompt::languageLine($this->locale->languageName(), $this->promptWarnings);

        return $systemPrompt;
    }

    /**
     * The built-in sub-agents in the renderer's shape (empty for /compact runs or when disabled).
     *
     * @return list<CodexAgent>
     */
    private function builtinAgents(): array
    {
        if (!$this->withAgents) {
            return [];
        }

        $agents = [];
        foreach (BuiltinAgents::build($this->repoPath, $this->homeDir, Config::ENGINE_CODEX, $this->promptWarnings) as $name => $agent) {
            $agents[] = new CodexAgent($name, $agent['description'], $agent['prompt'], $agent['tools']);
        }

        return $agents;
    }

    /**
     * The agents the instance defines itself, in the renderer's shape (empty for /compact runs or when
     * disabled). Codex loads none of the instance's agent directories on its own, so they are rendered
     * here exactly like OpenCode does; a `tools:` frontmatter is reported by the renderer, not here.
     *
     * @return list<CodexAgent>
     */
    private function instanceAgents(): array
    {
        if (!$this->withAgents) {
            return [];
        }

        $agents = [];
        foreach (InstanceAgents::load($this->repoPath, $this->homeDir, Config::ENGINE_CODEX) as $name => $agent) {
            $agents[] = new CodexAgent($name, $agent['description'], $agent['prompt'], $agent['tools']);
        }

        return $agents;
    }

    /**
     * Writes the renderer's artefacts into the per-run home and links `auth.json` from the login home.
     *
     * @param list<CodexAgent> $builtinAgents
     * @param list<CodexAgent> $instanceAgents
     */
    private function writeRunHome(string $dir, string $systemPrompt, array $builtinAgents, array $instanceAgents): void
    {
        $warnings = [];
        // A gated run carries the gate kind and run id in its environment (set by JobRunner); an
        // arch or /compact run has none and renders the secret guard alone. The state dir is the
        // runner's own: the gate hooks pass it to the PHP hooks that read the snapshot and side file.
        // The forge and the `--json` stdout file are the review Stop hook's own inputs.
        $kind = $this->extraEnv[PmGateHook::KIND_ENV] ?? '';
        $runId = $this->extraEnv[PmGateHook::RUN_ENV] ?? '';
        $renderer = new CodexConfigRenderer(
            $systemPrompt,
            $dir.'/'.CodexConfigRenderer::INSTRUCTIONS_FILE,
            $builtinAgents,
            $instanceAgents,
            $this->stateDir,
            $kind,
            $runId,
            $this->forge,
            $this->files[1],
            readOnly: $this->readOnly,
            disableWebTools: $this->disableWebTools,
        );

        foreach ($renderer->render($warnings) as $relative => $content) {
            $path = $dir.'/'.$relative;
            $parent = dirname($path);
            if (!is_dir($parent) && !@mkdir($parent, 0700, true) && !is_dir($parent)) {
                throw new \RuntimeException('Cannot create the Codex run home directory.');
            }
            @chmod($parent, 0700);
            $old = umask(0177);
            $written = @file_put_contents($path, $content);
            umask($old);
            if ($written === false) {
                throw new \RuntimeException('Cannot write the Codex run home file.');
            }
            @chmod($path, 0600);
        }
        foreach ($warnings as $warning) {
            Log::line($warning);
        }

        $this->linkAuth($dir);
        // The read-only diagnosis profile never resumes, so it must not reach the login home's
        // retained sessions: only `auth.json` is linked, never the `sessions/` directory.
        if (!$this->readOnly) {
            $this->linkSessions($dir);
        }
    }

    /** The login home of the Codex CLI the run links `auth.json` and `sessions` from. */
    private function sourceHome(): string
    {
        if ($this->codexHome !== '') {
            return rtrim($this->codexHome, '/');
        }
        $home = $this->homeDir !== '' ? $this->homeDir : (string) getenv('HOME');

        return rtrim($home, '/').'/.codex';
    }

    /** Symlinks `auth.json` from the login home; a missing credential is left for the engine to report. */
    private function linkAuth(string $dir): void
    {
        $source = $this->sourceHome().'/auth.json';
        if (!is_file($source)) {
            return;
        }
        if (!@symlink($source, $dir.'/auth.json')) {
            throw new \RuntimeException('Cannot link auth.json into the Codex run home.');
        }
    }

    /**
     * Symlinks the login home's `sessions/` directory into the run home. Codex keeps its thread
     * rollouts there (`sessions/YYYY/MM/DD/rollout-*.jsonl`), and a resumed run must reach the same
     * rollouts the original run wrote — so they live in the login home, never in the per-run home
     * that is removed after the run. The directory is created on first use. As with `auth.json`, the
     * credential/session data is never copied.
     */
    private function linkSessions(string $dir): void
    {
        $source = $this->sourceHome().'/sessions';
        if (!is_dir($source) && !@mkdir($source, 0700, true) && !is_dir($source)) {
            throw new \RuntimeException('Cannot create the Codex sessions directory in the login home.');
        }
        @chmod($source, 0700);
        if (!@symlink($source, $dir.'/sessions')) {
            throw new \RuntimeException('Cannot link sessions into the Codex run home.');
        }
    }

    /** The run home: `state/codex-<runId>/home/`, mode 0700, never a temp directory. */
    private function prepareRunHome(): string
    {
        if ($this->stateDir === '') {
            throw new \RuntimeException('The Codex run home requires a STATE_DIR: it must never live under the system temp dir.');
        }
        $dir = CodexConfigRenderer::runHomePath($this->stateDir, $this->runId);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the Codex run home.');
        }
        @chmod($dir, 0700);

        return $dir;
    }

    private function resetState(): void
    {
        $this->proc = null;
        $this->files = [];
        $this->offsets = [1 => 0, 2 => 0];
        $this->runHome = null;
        $this->runId = '';
        $this->exitedAt = null;
        $this->pid = 0;
        $this->result = null;
        $this->timeoutReason = '';
        $this->sessionId = null;
        $this->stallSuspended = false;
        $this->lineBuf = '';
        $this->stderr = '';
        $this->lines = [];
        $this->progressLines = [];
        $this->promptWarnings = [];
        $this->promptHash = null;
        $this->turnRecord = null;
        $this->toolCalls = [];
        $this->observedItems = [];
    }

    private function drain(): void
    {
        $got = false;

        $chunk = $this->readNew(1);
        if ($chunk !== '') {
            $got = true;
            $this->ingestStdout($chunk);
        }
        $err = $this->readNew(2);
        if ($err !== '') {
            $got = true;
            $this->stderr .= $err;
        }

        // Any byte of an event is a heartbeat for stallTimeout.
        if ($got) {
            $this->lastProgressAt = time();
        }
    }

    /** New bytes of a run file since the last read. */
    private function readNew(int $fd): string
    {
        if (!isset($this->files[$fd])) {
            return '';
        }
        $h = @fopen($this->files[$fd], 'r');
        if ($h === false) {
            return '';
        }
        $chunk = '';
        if (fseek($h, $this->offsets[$fd]) === 0) {
            $chunk = stream_get_contents($h) ?: '';
        }
        fclose($h);
        $this->offsets[$fd] += strlen($chunk);

        return $chunk;
    }

    /**
     * Creates the run files (0600, regardless of umask) and returns them open for writing.
     *
     * @return array{resource, resource}
     */
    private function openRunFiles(): array
    {
        $dir = $this->stateDir.'/runs';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the run directory.');
        }

        $id = date('Ymd-His').'-'.getmypid().'-'.bin2hex(random_bytes(4));
        $this->runId = $id;
        $this->files = [1 => $dir.'/'.$id.'.out', 2 => $dir.'/'.$id.'.err'];
        $handles = [];
        foreach ($this->files as $fd => $path) {
            $h = fopen($path, 'w');
            if ($h === false) {
                $this->removeRunFiles();

                throw new \RuntimeException('Cannot create a run file.');
            }
            chmod($path, 0600);
            $handles[$fd] = $h;
        }

        return [$handles[1], $handles[2]];
    }

    /** Appends the chunk to the buffer and processes all completed lines (JSONL). */
    private function ingestStdout(string $chunk): void
    {
        $this->lineBuf .= $chunk;
        while (($nl = strpos($this->lineBuf, "\n")) !== false) {
            $line = substr($this->lineBuf, 0, $nl);
            $this->lineBuf = substr($this->lineBuf, $nl + 1);
            $this->handleLine($line);
        }
    }

    /** Keeps one JSONL line: sessionID, the sub-agent marker and live progress. */
    private function handleLine(string $line): void
    {
        $line = trim($line);
        if ($line === '') {
            return;
        }
        $this->lines[] = $line;

        /** @var array<string, mixed>|null $event */
        $event = json_decode($line, true);
        if (!is_array($event)) {
            return;
        }

        $type = $event['type'] ?? null;
        if ($type === 'thread.started') {
            $threadId = $event['thread_id'] ?? null;
            if (is_string($threadId) && $threadId !== '' && $this->sessionId === null) {
                $this->sessionId = $threadId;
            }

            return;
        }

        if (!is_string($type) || !str_starts_with($type, 'item.')) {
            return;
        }
        $item = is_array($event['item'] ?? null) ? $event['item'] : [];
        if ($this->recordObservedItems) {
            $this->observedItems[] = $item;
        }
        if (($item['type'] ?? null) === 'spawn_agent' || ($item['tool'] ?? null) === 'spawn_agent') {
            // From here on stdout may stay silent for the whole sub-agent run: stop treating
            // silence as a hang for the rest of this run.
            $this->stallSuspended = true;
        }
        $progress = $this->progressLine($item);
        if ($progress !== null) {
            $this->progressLines[] = $progress;
        }
    }

    /**
     * Human-readable line for an `item.*` event, or null when the item is not a tool call.
     *
     * @param array<string, mixed> $item
     */
    private function progressLine(array $item): ?string
    {
        $type = $item['type'] ?? null;
        $scanner = SecretScanner::shared();
        if ($type === 'command_execution') {
            $command = is_string($item['command'] ?? null) ? $item['command'] : '';

            return '🔧 '.self::firstRealBashLine($scanner->mask($command));
        }
        $tool = is_string($item['tool'] ?? null) ? $item['tool'] : '';
        if ($type === 'mcp_tool_call' || $type === 'spawn_agent' || $tool === 'spawn_agent') {
            if ($type === 'spawn_agent' || $tool === 'spawn_agent') {
                $description = is_string($item['description'] ?? null) ? $item['description'] : '';

                return '🤖 '.self::clip($scanner->mask($description));
            }

            return '🔨 '.($tool !== '' ? $tool : 'Tool');
        }
        if (in_array($type, ['file_change', 'web_search'], true)) {
            return '🔨 '.(string) $type;
        }

        return null;
    }

    private static function clip(string $s): string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', $s));
        if ($s === '') {
            return '?';
        }

        return mb_strlen($s) > self::CLIP_LENGTH ? mb_substr($s, 0, self::CLIP_LENGTH).'…' : $s;
    }

    /**
     * First non-comment line of a bash command (skipping # and blank ones).
     * If the command consists only of comments, take the whole text as a fallback.
     */
    private static function firstRealBashLine(string $command): string
    {
        $lines = preg_split('/\r?\n/', $command) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                return self::clip($line);
            }
        }

        return self::clip($command);
    }

    /**
     * The run result from the collected JSONL and the exit code. The limit classification of
     * {@see CodexLimit} is carried to {@see JobRunner} in {@see RunAnswer::$limitClass}.
     */
    private function buildResult(int $exit): RunAnswer
    {
        $turn = CodexJsonlParser::parse($this->lines);
        // The same turn in the neutral shape the review status check works on, built from the bot's
        // own `--json` stdout (never from Codex's `transcript_path`). The review Stop hook enforces
        // the status in-run; the record remains for a diagnostic of the finished turn.
        $this->turnRecord = TurnRecord::fromToolCalls($turn->toolCalls, $turn->finalText);
        $this->toolCalls = $turn->toolCalls;

        $engineError = $turn->error ?? (trim($this->stderr) !== '' ? trim($this->stderr) : null);

        $isError = $exit !== 0;
        $text = $turn->finalText;
        $exitedWithoutResult = false;
        if ($text === '') {
            // No final answer: the engine error (a failed turn or stderr) is the reason when there is
            // one; otherwise a clean exit with nothing to show is reported as "no output".
            if ($engineError !== null) {
                $isError = true;
                $text = $engineError;
            } else {
                $exitedWithoutResult = $exit === 0;
                $isError = true;
                $text = $this->locale->t('claude.no_output', ['code' => $exit]);
            }
        }

        $limitClass = $isError ? CodexLimit::classify($engineError, new ClaudeErrorText($this->locale)) : null;
        $errorText = ($isError && $engineError !== null) ? $engineError : null;
        // A resume of a thread whose rollout is gone must clear the stored session id (the same
        // `session_not_found` class Kimi uses), so the next message starts a new session instead of
        // failing forever on the stale id.
        $errorClass = ($isError && $engineError !== null) ? CodexErrorClass::classify($engineError)?->value : null;

        return new RunAnswer(
            isError: $isError,
            text: $text,
            sessionId: $turn->sessionId ?? $this->sessionId,
            totals: $turn->usage,
            exitedWithoutResult: $exitedWithoutResult,
            limitClass: $limitClass,
            errorClass: $errorClass,
            errorText: $errorText,
        );
    }

    /**
     * Keeps the raw event stream and stderr tail of a run that ended with an engine error,
     * masked, so the failure can be investigated after the run files are gone.
     */
    private function recordFailedRun(RunAnswer $result, int $exit): void
    {
        if (!$result->isError) {
            return;
        }
        FailedRunEvidence::record(
            $this->stateDir,
            'codex',
            $this->runId,
            $exit,
            implode("\n", self::tailLines($this->lines, FailedRunEvidence::STREAM_TAIL_BYTES)),
            $this->stderr,
            $result->text,
            $this->failedRunEvidenceDays,
        );
    }

    /**
     * The last whole lines up to $bytes (newest first reversed back to original order), so the
     * evidence stream stays bounded; at least the last line is always kept.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function tailLines(array $lines, int $bytes): array
    {
        $tail = [];
        $total = 0;
        for ($i = count($lines) - 1; $i >= 0; --$i) {
            $tail[] = $lines[$i];
            $total += strlen($lines[$i]) + 1; // + the "\n" join separator
            if ($total >= $bytes) {
                break;
            }
        }

        return array_reverse($tail);
    }

    private function removeRunFiles(): void
    {
        foreach ($this->files as $path) {
            @unlink($path);
        }
        $this->files = [];
        if ($this->runHome !== null) {
            Removal::removeTree(dirname($this->runHome));
            $this->runHome = null;
        }
    }

    /**
     * Removes leftover per-run home directories of previous bot runs; called once at bot start.
     * A directory named after a live process belongs to a running instance and is kept.
     *
     * Only entries matching the full run-home shape `codex-YYYYMMDD-HHMMSS-pid-…` are removed: the
     * glob's `codex-[0-9]*` prefix narrows the scan, and the shape check below skips anything that
     * merely starts with a digit without matching the shape.
     */
    public static function purgeRunHomes(string $stateDir): void
    {
        if ($stateDir === '') {
            return;
        }
        foreach (glob($stateDir.'/codex-[0-9]*') ?: [] as $path) {
            if (preg_match('/^codex-\d{8}-\d{6}-(\d+)-/', basename($path), $m) !== 1) {
                continue;
            }
            if (self::isAlive((int) $m[1])) {
                continue;
            }
            Removal::removeTree($path);
        }
    }

    private static function isAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (function_exists('posix_kill')) {
            // EPERM (1) means the process exists but belongs to another user.
            return posix_kill($pid, 0) || posix_get_last_error() === 1;
        }

        return is_dir('/proc/'.$pid);
    }

    public function kill(): void
    {
        if (is_resource($this->proc)) {
            $this->terminate();
            $this->closeProc();
        }
    }

    /** SIGTERM, then SIGKILL if still alive. */
    private function terminate(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc, 15); // SIGTERM
            usleep(300000);
            $status = proc_get_status($this->proc);
            if ($status['running'] === true) {
                proc_terminate($this->proc, 9); // SIGKILL
            }
        }
    }

    private function closeProc(): void
    {
        if (is_resource($this->proc)) {
            proc_close($this->proc);
        }
        $this->proc = null;
        $this->removeRunFiles();
    }
}
