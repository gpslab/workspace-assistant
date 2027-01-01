<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\PmGateHook;
use GpsLab\WorkspaceAssistant\PmRunbook;
use GpsLab\WorkspaceAssistant\ReviewCommitHook;
use GpsLab\WorkspaceAssistant\ReviewStatusHook;

/**
 * Renders the files of a Codex run home as in-memory data (relative path -> content).
 *
 * Pure: it returns the contents the runner places in its isolated `CODEX_HOME` and writes to disk
 * itself. No file is written and no process is started. The run home has four artefacts:
 * `config.toml` (the `model_instructions_file` pointer, plus `[agents]
 * max_concurrent_threads_per_session = 1` on a gated run), `instructions.md` (the assembled system
 * prompt), `hooks.json` (the native Codex hooks: a `PreToolUse` `Bash` hook running the secret guard
 * and, on a gated run, the PM gate, plus the `SubagentStart` / `SubagentStop` hooks that record the
 * per-run side file; a review run also carries the review `Stop` hook and its commit hook) and
 * `agents/<name>.toml` (the bot's built-in and the instance's agents).
 *
 * The `auth.json` of the logged-in home is not part of this data: the runner symlinks it into the
 * run home so the credential is never copied.
 */
final class CodexConfigRenderer
{
    public const string CONFIG_FILE = 'config.toml';
    public const string INSTRUCTIONS_FILE = 'instructions.md';
    public const string HOOKS_FILE = 'hooks.json';
    public const string AGENTS_DIR = 'agents';

    /**
     * The per-run home of a Codex run: always under `STATE_DIR`, never under the system temp dir.
     * Codex refuses to create its helper binaries when `CODEX_HOME` resolves under `/tmp`, so the
     * runner has no temp-directory fallback.
     */
    public static function runHomePath(string $stateDir, string $runId): string
    {
        return rtrim($stateDir, '/').'/codex-'.$runId.'/home';
    }

    /**
     * @param string           $systemPrompt     the assembled system prompt (SystemPrompt::build +
     *                                           CLAUDE_APPEND_SYSTEM_PROMPT + memory + language line)
     * @param string           $instructionsPath absolute path the runner writes the system prompt
     *                                           to; referenced from `config.toml`'s
     *                                           `model_instructions_file`
     * @param list<CodexAgent> $builtinAgents    the built-in sub-agents
     * @param list<CodexAgent> $overrides        the agents the instance defines itself
     *                                           ({@see \GpsLab\WorkspaceAssistant\InstanceAgents});
     *                                           an override shadows a built-in of the same name
     * @param string           $stateDir         the state directory of the run; the gate hooks pass it
     *                                           to bin/pm-gate-hook.php and bin/codex-subagent-hook.php
     * @param string           $kind             the gate kind of the run (`pm`, `review`, …); '' for a
     *                                           run without a gate (arch, /compact), which runs the
     *                                           secret guard alone
     * @param string           $runId            the gate run id the hooks pass on; '' without a gate
     * @param string           $forge            the forge of the run; it selects the review Stop hook's
     *                                           reason text
     * @param string           $jsonStdoutPath   the bot's captured `codex exec --json` stdout, the turn
     *                                           record source of the review Stop hook
     * @param bool             $readOnly         render the read-only diagnosis home: a `config.toml` with
     *                                           the sandbox and approval policy and the tools disabled,
     *                                           and no `hooks.json` or `agents/` (nothing inherited)
     * @param bool             $disableWebTools  render the web tools off into `config.toml`
     */
    public function __construct(
        private readonly string $systemPrompt,
        private readonly string $instructionsPath,
        private readonly array $builtinAgents,
        private readonly array $overrides,
        private readonly string $stateDir = '',
        private readonly string $kind = '',
        private readonly string $runId = '',
        private readonly string $forge = Config::FORGE_GITHUB,
        private readonly string $jsonStdoutPath = '',
        private readonly bool $readOnly = false,
        private readonly bool $disableWebTools = false,
    ) {
    }

    /**
     * The complete contents of the run home, keyed by path relative to it.
     *
     * @param list<string> $warnings agent `tools:` frontmatter that maps to nothing (Codex has no
     *                               per-tool allowlist), collected for the runner to log
     *
     * @return array<string, string>
     */
    public function render(array &$warnings = []): array
    {
        $files = [
            self::CONFIG_FILE => $this->configToml(),
            self::INSTRUCTIONS_FILE => $this->systemPrompt."\n",
        ];
        // The read-only diagnosis home renders generated configuration only: no hooks.json and no
        // agents/, so no user tool, hook, MCP server, app or agent is inherited. The sandbox and the
        // approval policy come from the config and the argv together.
        if (!$this->readOnly) {
            $files[self::HOOKS_FILE] = $this->hooksJson();
            foreach ($this->agents() as $name => $agent) {
                $files[self::AGENTS_DIR.'/'.$name.'.toml'] = $this->agentToml($agent);
            }
        }
        foreach ($this->overrides as $agent) {
            if ($agent->tools !== null) {
                $warnings[] = 'Agent "'.$agent->name.'" declares tools ('.implode(', ', $agent->tools).') '
                    .'that map to no Codex tool allowlist; Codex has no per-tool allowlist.';
            }
        }

        return $files;
    }

    /**
     * Built-in agents merged with the overrides: an override wins over a built-in of the same
     * name, and an override with a new name is added. Sorted by name for a stable output.
     *
     * @return array<string, CodexAgent>
     */
    private function agents(): array
    {
        $agents = [];
        foreach ($this->builtinAgents as $agent) {
            if ($this->isValidName($agent->name)) {
                $agents[$agent->name] = $agent;
            }
        }
        foreach ($this->overrides as $agent) {
            if ($this->isValidName($agent->name)) {
                $agents[$agent->name] = $agent;
            }
        }
        ksort($agents);

        return $agents;
    }

    /**
     * An agent name becomes a path segment (`agents/<name>.toml`) and the name Codex addresses the
     * sub-agent by, so it must be one safe segment: letters, digits, `_` and `-`, starting with a
     * letter. Every built-in name matches; an override name from the managed repository that does not
     * is skipped rather than rendered outside `agents/`.
     */
    private function isValidName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]*$/i', $name) === 1;
    }

    private function configToml(): string
    {
        // Codex has no system-prompt flag; the system prompt reaches the model through
        // `model_instructions_file`. The repository's AGENTS.md is still loaded by Codex itself
        // alongside it (they coexist), so it is not referenced here.
        $toml = "# Workspace Assistant: per-run Codex configuration.\n"
            .'model_instructions_file = '.self::tomlString($this->instructionsPath)."\n";
        // The read-only diagnosis profile pins the sandbox and approval policy as the top-level
        // `config.toml` strings Codex accepts. They are NOT `[sandbox]`/`[approval_policy]` tables:
        // `approval_policy` as a table is a type error in Codex's config schema and the CLI would
        // refuse to load the config. `approval_policy` has no `exec` flag, so the generated config is
        // the only place it is set; `--sandbox read-only` is passed on the argv as well.
        //
        // The read-only diagnosis profile pins the sandbox and approval policy as the top-level
        // `config.toml` strings Codex accepts. `--sandbox read-only` blocks writes; `[features]
        // shell_tool = false` and `apps = false` block shell and apps (both confirmed by the
        // authenticated smoke).
        //
        // BLOCKER: codex 0.180.0 has no supported mechanism to remove web search, MCP or sub-agents
        // from the model's tool set. The authenticated smoke observed `web_search`,
        // `mcp_tool_call:list_mcp_resources` and `collab_tool_call` spawn/wait with every candidate
        // toggle tried (`multi_agent`, `mcp`, `network` are accepted but do not disable those tools).
        // Full isolation is therefore not achievable on 0.180.0, which is why the coder keeps rejecting
        // codex (see Coder\Config::fromEnv()) — this needs a design decision, not another key.
        if ($this->readOnly) {
            $toml .= "\n"
                .'sandbox_mode = "read-only"'."\n"
                .'approval_policy = "never"'."\n"
                ."\n[features]\n"
                ."shell_tool = false\n"
                ."apps = false\n"
                ."multi_agent = false\n"
                ."mcp = false\n"
                ."network = false\n";
        }
        // The coder works from local code and test output, not the web: turn the web search tool off.
        // `web_search` is the real Codex key; there is no `web_fetch` key, so it is deliberately not
        // written (an unknown key is silently ignored and would leave "web tools off" half enforced).
        if ($this->disableWebTools) {
            $toml .= "\n[tools]\n"
                ."web_search = false\n";
        }
        // The PM contract is strictly sequential, but Codex runs sub-agents in parallel by default.
        // A gated run pins one sub-agent at a time so the gate can verify the serial start/stop
        // sequence; an arch run keeps the default parallelism.
        if ($this->kind !== '') {
            $toml .= "\n[agents]\nmax_concurrent_threads_per_session = 1\n";
        }

        return $toml;
    }

    /**
     * The native Codex hooks of the run. Every run carries the `PreToolUse` `Bash` secret guard; a
     * gated run adds the PM gate and the `SubagentStart` / `SubagentStop` recorders. The deny shape
     * and the fail-closed exit code (`onFailure: block`) are what the existing PHP hooks already
     * produce and what Codex's PreToolUse output schema accepts.
     *
     * A review run additionally carries the review `Stop` hook — the continuable status check that
     * blocks the turn until the review is published — and the review commit hook, both of the Claude
     * Code in-run path. The commit hook also runs on an epic review (`epic_review`): its verdict and
     * coverage are the signal's job, so it keeps no Stop hook, but the review still has to stay on
     * the reviewed commit.
     */
    private function hooksJson(): string
    {
        $bin = dirname(__DIR__, 2).'/bin';
        $php = escapeshellarg(PHP_BINARY);

        $preToolUse = [
            ['type' => 'command', 'command' => $php.' '.escapeshellarg($bin.'/secret-guard-hook.php'), 'timeout' => 600, 'onFailure' => 'block'],
        ];
        $events = [];
        if ($this->kind !== '') {
            $gate = $php.' '.escapeshellarg($bin.'/pm-gate-hook.php').' '
                .escapeshellarg($this->stateDir).' '.escapeshellarg($this->kind).' '.escapeshellarg($this->runId)
                .' '.escapeshellarg(PmGateHook::ENGINE_CODEX);
            $preToolUse[] = ['type' => 'command', 'command' => $gate, 'timeout' => 600, 'onFailure' => 'block'];

            $record = $php.' '.escapeshellarg($bin.'/codex-subagent-hook.php').' '
                .escapeshellarg($this->stateDir).' '.escapeshellarg($this->runId);
            $events['SubagentStart'] = [['hooks' => [['type' => 'command', 'command' => $record, 'timeout' => 600]]]];
            $events['SubagentStop'] = [['hooks' => [['type' => 'command', 'command' => $record, 'timeout' => 600]]]];
        }

        // The review Stop hook is pointed at the bot's captured `--json` stdout (never Codex's
        // `transcript_path`); it is fail-open, so it carries no `onFailure`.
        if ($this->kind === PmRunbook::SKIP_REVIEW) {
            $stop = ReviewStatusHook::codexStopHookCommand($this->stateDir, $this->forge, $this->jsonStdoutPath);
            $events['Stop'] = [['hooks' => [['type' => 'command', 'command' => $stop, 'timeout' => 600]]]];
        }
        // The commit hook command is fail-closed by its own `|| exit 2` shell wrapper.
        if ($this->kind === PmRunbook::SKIP_REVIEW || $this->kind === PmRunbook::SKIP_EPIC_REVIEW) {
            $preToolUse[] = ['type' => 'command', 'command' => ReviewCommitHook::failClosedCommand($this->stateDir), 'timeout' => 600];
        }

        $events['PreToolUse'] = [['matcher' => 'Bash', 'hooks' => $preToolUse]];

        return (string) json_encode(['hooks' => $events], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    private function agentToml(CodexAgent $agent): string
    {
        return 'name = '.self::tomlString($agent->name)."\n"
            .'description = '.self::tomlString($agent->description)."\n"
            .'developer_instructions = '.self::tomlString($agent->developerInstructions)."\n";
    }

    /**
     * A TOML basic string: backslashes, double quotes and the common whitespace are escaped, and the
     * remaining control characters (which TOML basic strings forbid) become `\uXXXX` escapes.
     */
    private static function tomlString(string $value): string
    {
        $escaped = str_replace(['\\', '"', "\n", "\r", "\t"], ['\\\\', '\\"', '\\n', '\\r', '\\t'], $value);

        return '"'.preg_replace_callback(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',
            static fn (array $m): string => sprintf('\\u%04X', ord($m[0])),
            $escaped,
        ).'"';
    }
}
