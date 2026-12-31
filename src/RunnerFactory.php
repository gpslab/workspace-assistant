<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Codex\CodexRunner;
use GpsLab\WorkspaceAssistant\Memory\MemoryContext;

/**
 * Builds the runner for the configured engine.
 *
 * The engine is a property of the instance (see {@see Config::$engine}), not of a
 * chat: it is set once in `.env` and never switched at runtime. The selection is delegated to
 * {@see EngineRunnerFactory}: this factory only resolves the instance's engine-specific settings
 * (binary, extra args, pinned model, and the Kimi/Codex login home) into a neutral
 * {@see EngineRunnerParams}, then hands the engine name and the params to the shared registry.
 * `claude` builds a {@see ClaudeRunner}, `opencode` an {@see OpencodeRunner}, `kimi` a
 * {@see KimiRunner} and `codex` a {@see CodexRunner}; every other value is rejected by
 * {@see Config::fromEnv()} at startup, and the factory fails loudly rather than falling back to an
 * engine the instance did not ask for.
 */
class RunnerFactory
{
    public function __construct(
        private readonly Config $config,
        private readonly Locale $locale,
    ) {
    }

    /**
     * @param array<string, string> $extraEnv
     */
    public function create(
        string $mode,
        string $settingsJson,
        array $extraEnv,
        string $localeCode,
        bool $withAgents,
        bool $updateOnResume,
        ?string $savedPromptHash,
        ?string $model,
    ): AgentRunner {
        return EngineRunnerFactory::create($this->config->engine, $this->params($this->config->engine, $mode, $settingsJson, $extraEnv, $localeCode, $withAgents, $updateOnResume, $savedPromptHash, $model));
    }

    /**
     * The Claude Code runner for the current configuration, extracted so that a test can still build
     * a ClaudeRunner for an engine name that has no runner implementation: the engine name is what the
     * stored-session fingerprint tracks (see {@see Config::engineFingerprint()}), so the runner
     * selection and the fingerprint are decoupled there.
     *
     * @param array<string, string> $extraEnv
     */
    protected function createClaudeRunner(
        string $mode,
        string $settingsJson,
        array $extraEnv,
        string $localeCode,
        bool $withAgents,
        bool $updateOnResume,
        ?string $savedPromptHash,
        ?string $model,
    ): ClaudeRunner {
        $runner = EngineRunnerFactory::create(
            Config::DEFAULT_ENGINE_FINGERPRINT,
            $this->params(Config::DEFAULT_ENGINE_FINGERPRINT, $mode, $settingsJson, $extraEnv, $localeCode, $withAgents, $updateOnResume, $savedPromptHash, $model),
        );
        \assert($runner instanceof ClaudeRunner);

        return $runner;
    }

    /**
     * The OpenCode runner for the current configuration.
     *
     * Three arguments of a Claude run are deliberately dropped. `$model` is a Claude Code alias
     * (`sonnet`, `opus[1m]`): the model of an OpenCode run is pinned by the instance in
     * `OPENCODE_MODEL`, so the topic's `/model` never reaches the engine. `$settingsJson` and
     * `$savedPromptHash` are Claude Code mechanics; OpenCode takes its system prompt from its own
     * config renderer and applies a changed instructions file itself, so `updateOnResume` is not
     * wired either. The timeouts and `CLAUDE_APPEND_SYSTEM_PROMPT` are shared by both engines.
     *
     * The memory of the instance is the one thing the Claude runner does NOT need: OpenCode reads no user
     * scope, so with `MEMORY_3LAYER_BIN` set the bot reads the memory files and injects their content
     * ({@see MemoryContext}). That runner is never built on Claude Code, which is why the setting cannot
     * reach a Claude run ({@see Config::memoryBin()}).
     *
     * @param array<string, string> $extraEnv
     */
    protected function createOpencodeRunner(string $mode, string $localeCode, array $extraEnv, bool $withAgents): OpencodeRunner
    {
        $runner = EngineRunnerFactory::create(
            Config::ENGINE_OPENCODE,
            $this->params(Config::ENGINE_OPENCODE, $mode, '', $extraEnv, $localeCode, $withAgents, false, null, null),
        );
        \assert($runner instanceof OpencodeRunner);

        return $runner;
    }

    /**
     * The Kimi Code runner for the current configuration.
     *
     * Two arguments of a Claude run are deliberately dropped, as on OpenCode. The topic's `$model` is
     * a Claude Code alias and is ignored — the model of a Kimi run is pinned by `KIMI_MODEL`
     * ({@see Config::$kimiModel}). `$settingsJson` is Claude Code mechanics; Kimi takes its hooks from
     * the rendered run home, so it is not wired either. `$savedPromptHash` and `$updateOnResume` are
     * wired: a resumed Kimi session is continued with `-S`, so the instructions-update block has to
     * reach the prompt like it does on Claude Code.
     *
     * Like OpenCode, Kimi reads no user scope, so the memory of the instance reaches it as the same
     * injected block ({@see memory()}): its run home renders no `~/.claude/CLAUDE.md` and no hooks to
     * read the memory from.
     *
     * @param array<string, string> $extraEnv
     */
    protected function createKimiRunner(
        string $mode,
        array $extraEnv,
        string $localeCode,
        bool $updateOnResume,
        ?string $savedPromptHash,
    ): KimiRunner {
        $runner = EngineRunnerFactory::create(
            Config::ENGINE_KIMI,
            $this->params(Config::ENGINE_KIMI, $mode, '', $extraEnv, $localeCode, false, $updateOnResume, $savedPromptHash, null),
        );
        \assert($runner instanceof KimiRunner);

        return $runner;
    }

    /**
     * The Codex runner for the current configuration.
     *
     * As on OpenCode, the topic's `$model` is a Claude Code alias and is ignored — the model of a
     * Codex run is pinned by `CODEX_MODEL` (`-m`). `$settingsJson`, `$savedPromptHash` and
     * `$updateOnResume` are not wired: Codex takes its system prompt from the rendered per-run home
     * (`model_instructions_file`), which it re-reads on every run, so a resumed session applies the
     * changed instructions itself.
     *
     * Like OpenCode and Kimi, Codex reads no user scope, so the memory of the instance reaches it as
     * the injected block in the run home's `instructions.md` ({@see memory()}).
     *
     * @param array<string, string> $extraEnv
     */
    protected function createCodexRunner(string $mode, array $extraEnv, string $localeCode, bool $withAgents): CodexRunner
    {
        $runner = EngineRunnerFactory::create(
            Config::ENGINE_CODEX,
            $this->params(Config::ENGINE_CODEX, $mode, '', $extraEnv, $localeCode, $withAgents, false, null, null),
        );
        \assert($runner instanceof CodexRunner);

        return $runner;
    }

    /**
     * The neutral params of a run of $engine, resolved from the instance configuration.
     *
     * @param array<string, string> $extraEnv
     */
    private function params(
        string $engine,
        string $mode,
        string $settingsJson,
        array $extraEnv,
        string $localeCode,
        bool $withAgents,
        bool $updateOnResume,
        ?string $savedPromptHash,
        ?string $model,
    ): EngineRunnerParams {
        return new EngineRunnerParams(
            bin: $this->bin($engine),
            repoPath: $this->config->repoPath,
            timeout: $this->config->claudeTimeout,
            extraArgs: $this->extraArgs($engine),
            stallTimeout: $this->config->claudeStallTimeout,
            appendSystemPrompt: $this->config->claudeAppendSystemPrompt,
            mode: $mode,
            settingsJson: $settingsJson,
            extraEnv: $extraEnv,
            promptsDir: $this->config->promptsDir,
            locale: $this->locale->with($localeCode),
            stateDir: $this->config->stateDir,
            withAgents: $withAgents,
            homeDir: (string) getenv('HOME'),
            updateOnResume: $updateOnResume,
            savedPromptHash: $savedPromptHash,
            forge: $this->config->forge,
            model: $this->model($engine),
            providerEnv: $this->config->providerEnv,
            failedRunEvidenceDays: $this->config->failedRunEvidenceDays,
            memory: $this->memory(),
            home: $this->home($engine),
            claudeModel: $model,
        );
    }

    private function bin(string $engine): string
    {
        return match ($engine) {
            Config::ENGINE_OPENCODE => $this->config->opencodeBin,
            Config::ENGINE_KIMI => $this->config->kimiBin,
            Config::ENGINE_CODEX => $this->config->codexBin,
            default => $this->config->claudeBin,
        };
    }

    /** @return list<string> */
    private function extraArgs(string $engine): array
    {
        return match ($engine) {
            Config::ENGINE_OPENCODE => $this->config->opencodeExtraArgs,
            Config::ENGINE_KIMI => $this->config->kimiExtraArgs,
            Config::ENGINE_CODEX => $this->config->codexExtraArgs,
            default => array_values($this->config->claudeExtraArgs),
        };
    }

    private function model(string $engine): string
    {
        return match ($engine) {
            Config::ENGINE_OPENCODE => $this->config->opencodeModel,
            Config::ENGINE_KIMI => $this->config->kimiModel,
            Config::ENGINE_CODEX => $this->config->codexModel,
            default => '',
        };
    }

    /** The login home of an engine that links its credentials from one (KIMI_HOME / CODEX_HOME). */
    private function home(string $engine): string
    {
        return match ($engine) {
            Config::ENGINE_KIMI => $this->config->kimiHome,
            Config::ENGINE_CODEX => $this->config->codexHome,
            default => '',
        };
    }

    /**
     * The memory of the instance for a run of an engine that reads no user scope (OpenCode, Kimi), or
     * null when `MEMORY_3LAYER_BIN` is not set ({@see Config::DEFAULT_MEMORY_CONTEXT_MAX_BYTES} caps the
     * injected part of one file; 0 turns the injection off as well).
     */
    private function memory(): ?MemoryContext
    {
        if ($this->config->memoryBin() === '') {
            return null;
        }

        return new MemoryContext(
            $this->config->memoryBin(),
            $this->config->repoPath,
            $this->config->memory3LayerContextMaxBytes,
        );
    }
}
