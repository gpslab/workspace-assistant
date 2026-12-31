<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

/**
 * Renders the files of a Codex run home as in-memory data (relative path -> content).
 *
 * Pure: it returns the contents the runner places in its isolated `CODEX_HOME` and writes to disk
 * itself. No file is written and no process is started. The run home has four artefacts:
 * `config.toml` (the `model_instructions_file` pointer), `instructions.md` (the assembled system
 * prompt), `hooks.json` (empty by default; a review run carries its Stop hook and its commit hook,
 * see {@see ReviewStatusHook::codexHooksJson()}) and `agents/<name>.toml` (the bot's built-in and
 * the instance's agents).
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
     * @param string           $hooksJson        the complete `hooks.json` content; `"{}\n"` by default
     */
    public function __construct(
        private readonly string $systemPrompt,
        private readonly string $instructionsPath,
        private readonly array $builtinAgents,
        private readonly array $overrides,
        private readonly string $hooksJson = "{}\n",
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
            self::HOOKS_FILE => $this->hooksJson,
        ];
        foreach ($this->agents() as $name => $agent) {
            $files[self::AGENTS_DIR.'/'.$name.'.toml'] = $this->agentToml($agent);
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
        return "# Workspace Assistant: per-run Codex configuration.\n"
            .'model_instructions_file = '.self::tomlString($this->instructionsPath)."\n";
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
