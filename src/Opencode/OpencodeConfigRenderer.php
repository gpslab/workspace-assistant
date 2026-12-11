<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Opencode;

use GpsLab\WorkspaceAssistant\InstanceAgents;

/**
 * Renders the per-run OpenCode config directory as in-memory data (relative path -> content).
 *
 * Pure: no filesystem or network access. It returns the contents the future engine task places
 * in `state/opencode-<runId>/` and writes to disk itself. Four artefacts: the system-prompt file,
 * `opencode.json` (the `instructions` list), `agents/<name>.md` (OpenCode V2 markdown agents) and
 * `explicit.json` (the agent permissions, passed to the engine via `OPENCODE_CONFIG`; every run lists
 * the bot's plugin there in `plugins`, which runs the gate of a gated run and the guard of a run that
 * has no gate).
 */
final class OpencodeConfigRenderer
{
    /** Name of the assembled system prompt inside the run directory. */
    public const string SYSTEM_PROMPT_FILE = 'system-prompt.md';

    /**
     * @param string              $systemPrompt     the assembled system prompt (SystemPrompt::build +
     *                                              CLAUDE_APPEND_SYSTEM_PROMPT + the language line)
     * @param string              $systemPromptPath absolute path the runner writes the system prompt
     *                                              to; referenced from `opencode.json`'s `instructions`
     * @param list<OpencodeAgent> $builtinAgents    the built-in sub-agents
     * @param list<OpencodeAgent> $overrides        the agents the instance defines itself
     *                                              ({@see InstanceAgents}); an override shadows a
     *                                              built-in of the same name, one with a new name is
     *                                              added
     * @param string              $repoRoot         absolute root of the managed repository
     * @param bool                $hasClaudeMd      whether `<repo>/CLAUDE.md` exists
     * @param bool                $hasAgentsMd      whether `<repo>/AGENTS.md` exists
     * @param string              $pluginDir        directory of the bot's plugin (`opencode-plugin/`), listed
     *                                              in `plugins` of every run: gated (a `pm` or `review` mode
     *                                              run, which covers the epic runs) or not (`arch`, `/compact`)
     * @param bool                $disableWebTools  render `websearch: false` and a top-level `webfetch` deny
     *                                              into `explicit.json` (the coder works offline; the assistant
     *                                              keeps web search)
     */
    public function __construct(
        private readonly string $systemPrompt,
        private readonly string $systemPromptPath,
        private readonly array $builtinAgents,
        private readonly array $overrides,
        private readonly string $repoRoot,
        private readonly bool $hasClaudeMd,
        private readonly bool $hasAgentsMd,
        private readonly string $pluginDir,
        private readonly bool $disableWebTools = false,
    ) {
    }

    /**
     * The complete contents of the run directory, keyed by path relative to it.
     *
     * @return array<string, string>
     */
    public function render(): array
    {
        $files = [
            self::SYSTEM_PROMPT_FILE => $this->systemPrompt,
            'opencode.json' => $this->opencodeJson(),
            'explicit.json' => $this->explicitJson(),
        ];
        foreach ($this->agents() as $name => $agent) {
            $files['agents/'.$name.'.md'] = $this->agentMarkdown($agent);
        }

        return $files;
    }

    /**
     * Built-in agents merged with the overrides: an override wins over a built-in of the same
     * name, and an override with a new name is added. Sorted by name for a stable output.
     *
     * @return array<string, OpencodeAgent>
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
     * An agent name becomes a path segment (`agents/<name>.md`) and an `agents.<name>` key in
     * `explicit.json`, so it must be one safe segment: letters, digits, `_` and `-`, starting with
     * a letter. That rules out `..`, `/`, `.`, an empty name and a purely numeric name — a
     * numeric-string key would otherwise be cast by PHP to an int, turning the `agents` map in
     * `explicit.json` into a JSON list and dropping the name -> permissions binding.
     *
     * Every built-in name (critic, scope-check, ...) matches; an override name from the managed
     * repository that does not is skipped rather than rendered outside `agents/`.
     */
    private function isValidName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]*$/i', $name) === 1;
    }

    private function opencodeJson(): string
    {
        // OpenCode has no system-prompt flag; the system prompt reaches the model through
        // `instructions`. CLAUDE.md is added only when AGENTS.md is absent: OpenCode V2 reads
        // only AGENTS.md and never uses CLAUDE.md on its own.
        $instructions = [$this->systemPromptPath];
        if ($this->hasClaudeMd && !$this->hasAgentsMd) {
            $instructions[] = rtrim($this->repoRoot, '/').'/CLAUDE.md';
        }

        return $this->json(['instructions' => $instructions]);
    }

    private function explicitJson(): string
    {
        $agents = [];
        foreach ($this->agents() as $name => $agent) {
            if ($agent->tools === null) {
                // An agent without `tools:` is unrestricted, as it is on Claude: it gets no entry, so
                // no rule applies to it. Every rule list rendered here starts with a deny-all, so an
                // empty one would turn "no restriction" into "no permission".
                continue;
            }
            $agents[$name] = ['permissions' => ToolPermissions::rules($agent->tools)];
        }

        // Belt and braces on top of name validation: a stdClass always encodes as a JSON object,
        // so even a name that slipped through as a numeric string could not turn the agents map
        // into a JSON list and drop the name -> permissions binding.
        // OpenCode has no command hooks, so every run lists the plugin: it starts the same PHP hooks as
        // Claude Code (no logic in JS), running the secret guard on every run and the PM gate and the
        // review commit hook of a run with a gate kind.
        $data = ['agents' => (object) $agents, 'plugins' => [$this->pluginDir]];
        if ($this->disableWebTools) {
            // The coder works from local code and test output, never the web. `websearch: false` removes
            // the search tool so the model cannot trigger OpenCode's interactive "select a provider"
            // prompt (which a headless --standalone run cancels as a run-level error), and the top-level
            // deny removes `webfetch`. The deny is config-first: it beats OpenCode's built-in
            // {action:"webfetch",resource:"*",effect:"allow"} default (see permission-denied-explicit-config.ndjson).
            $data['websearch'] = false;
            $data['permissions'] = [['action' => 'webfetch', 'resource' => '*', 'effect' => 'deny']];
        }

        return $this->json($data);
    }

    private function agentMarkdown(OpencodeAgent $agent): string
    {
        return "---\nmode: subagent\ndescription: ".$this->yamlString($agent->description)."\n---\n\n".$agent->system."\n";
    }

    /** A YAML double-quoted string: backslashes, double quotes and newlines are escaped. */
    private static function yamlString(string $value): string
    {
        return '"'.str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value).'"';
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws \JsonException when a value cannot be encoded
     */
    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
