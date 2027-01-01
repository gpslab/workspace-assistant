<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Memory\MemoryContext;

/**
 * Engine-agnostic inputs of a single agent run, shared by the bot and the coder.
 *
 * The engine-specific settings of a run are neutral here: `bin`, `model` and `home` hold the values
 * the CALLER resolved for the engine it wants, so the {@see EngineRunnerFactory} builders never read
 * a {@see Config} property. The remaining fields are the shared mechanics every runner needs; the
 * Claude-only and Kimi-only ones default to "not wired" and are ignored by the engines they do not
 * belong to.
 */
final readonly class EngineRunnerParams
{
    /**
     * @param list<string>          $extraArgs    extra argv for the run (CLAUDE_/OPENCODE_/KIMI_EXTRA_ARGS)
     * @param int                   $timeout      overall ceiling for a run (sec); 0 disables it
     * @param int                   $stallTimeout if the process emits no byte for longer than this (sec) it is hung
     * @param array<string, string> $extraEnv     extra process environment variables on top of the bot's
     * @param string                $model        engine-pinned model (OPENCODE_MODEL / KIMI_MODEL); '' = the engine's own
     * @param string                $home         Kimi source home (KIMI_HOME); '' for the other engines
     * @param string                $homeDir      home of the user the bot runs as, for `~/.claude/agents`
     * @param string|null           $claudeModel  the topic `--model` of a Claude run; null passes none
     * @param MemoryContext|null    $memory       memory of the instance (`MEMORY_3LAYER_BIN`); null = off
     */
    public function __construct(
        public string $bin,
        public string $repoPath,
        public int $timeout,
        public array $extraArgs = [],
        public int $stallTimeout = 0,
        public string $appendSystemPrompt = '',
        public string $mode = SystemPrompt::MODE_ARCH,
        public int $resultGrace = 15,
        public string $settingsJson = '',
        public array $extraEnv = [],
        public string $promptsDir = '',
        public Locale $locale = new Locale(),
        public string $stateDir = '',
        public bool $withAgents = true,
        /** Disable the engine's built-in web tools (websearch/webfetch) for this run; coder-only. */
        public bool $disableWebTools = false,
        public string $homeDir = '',
        public bool $updateOnResume = false,
        public ?string $savedPromptHash = null,
        public string $forge = Config::FORGE_GITHUB,
        public string $model = '',
        /** @var array<string, string> `.env` keys prefixed ANTHROPIC_/CLAUDE_CODE_ (real env wins over them) */
        public array $providerEnv = [],
        public int $failedRunEvidenceDays = 14,
        public ?MemoryContext $memory = null,
        public string $home = '',
        public string $hookShimPath = '',
        public ?string $claudeModel = null,
        /** Run the engine's isolated one-shot read-only diagnosis profile (Codex only). */
        public bool $readOnly = false,
    ) {
    }
}
