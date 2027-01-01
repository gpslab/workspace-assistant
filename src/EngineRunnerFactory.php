<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Codex\CodexRunner;

/**
 * Builds the runner for an engine NAME.
 *
 * The engine is a parameter, not a {@see Config} property: the bot's {@see RunnerFactory} and the
 * coder's {@see Coder\Worker} resolve the engine name and hand it here with a neutral
 * {@see EngineRunnerParams}. The registry below is the single place that maps a name to its runner —
 * `claude` builds a {@see ClaudeRunner}, `opencode` an {@see OpencodeRunner}, `kimi` a
 * {@see KimiRunner} and `codex` a {@see CodexRunner}. Registering a new engine means adding one entry
 * here, never editing a selection `match`; an unknown name fails loudly instead of falling back to an
 * engine nobody asked for.
 */
final class EngineRunnerFactory
{
    /** @var array<string, \Closure(EngineRunnerParams): AgentRunner>|null */
    private static ?array $registry = null;

    /**
     * @return array<string, \Closure(EngineRunnerParams): AgentRunner>
     */
    private static function registry(): array
    {
        return self::$registry ??= [
            Config::DEFAULT_ENGINE_FINGERPRINT => self::claude(...),
            Config::ENGINE_OPENCODE => self::opencode(...),
            Config::ENGINE_KIMI => self::kimi(...),
            Config::ENGINE_CODEX => self::codex(...),
        ];
    }

    public static function create(string $engine, EngineRunnerParams $params): AgentRunner
    {
        $registry = self::registry();
        if (!isset($registry[$engine])) {
            throw new \RuntimeException("Unsupported ENGINE={$engine}.");
        }

        return $registry[$engine]($params);
    }

    private static function claude(EngineRunnerParams $p): ClaudeRunner
    {
        return new ClaudeRunner(
            $p->bin,
            $p->repoPath,
            $p->timeout,
            $p->extraArgs,
            $p->stallTimeout,
            $p->appendSystemPrompt,
            $p->mode,
            $p->resultGrace,
            settingsJson: $p->settingsJson,
            extraEnv: $p->extraEnv,
            promptsDir: $p->promptsDir,
            locale: $p->locale,
            stateDir: $p->stateDir,
            withAgents: $p->withAgents,
            homeDir: $p->homeDir,
            updateOnResume: $p->updateOnResume,
            savedPromptHash: $p->savedPromptHash,
            forge: $p->forge,
            model: $p->claudeModel,
            providerEnv: $p->providerEnv,
            failedRunEvidenceDays: $p->failedRunEvidenceDays,
        );
    }

    private static function opencode(EngineRunnerParams $p): OpencodeRunner
    {
        return new OpencodeRunner(
            opencodeBin: $p->bin,
            repoPath: $p->repoPath,
            timeout: $p->timeout,
            extraArgs: $p->extraArgs,
            stallTimeout: $p->stallTimeout,
            appendSystemPrompt: $p->appendSystemPrompt,
            mode: $p->mode,
            extraEnv: $p->extraEnv,
            promptsDir: $p->promptsDir,
            locale: $p->locale,
            stateDir: $p->stateDir,
            withAgents: $p->withAgents,
            homeDir: $p->homeDir,
            forge: $p->forge,
            opencodeModel: $p->model,
            failedRunEvidenceDays: $p->failedRunEvidenceDays,
            memory: $p->memory,
            disableWebTools: $p->disableWebTools,
        );
    }

    private static function kimi(EngineRunnerParams $p): KimiRunner
    {
        return new KimiRunner(
            kimiBin: $p->bin,
            repoPath: $p->repoPath,
            timeout: $p->timeout,
            extraArgs: $p->extraArgs,
            stallTimeout: $p->stallTimeout,
            appendSystemPrompt: $p->appendSystemPrompt,
            mode: $p->mode,
            extraEnv: $p->extraEnv,
            promptsDir: $p->promptsDir,
            locale: $p->locale,
            stateDir: $p->stateDir,
            withAgents: $p->withAgents,
            homeDir: $p->homeDir,
            updateOnResume: $p->updateOnResume,
            savedPromptHash: $p->savedPromptHash,
            forge: $p->forge,
            kimiModel: $p->model,
            kimiHome: $p->home,
            hookShimPath: $p->hookShimPath,
            memory: $p->memory,
        );
    }

    private static function codex(EngineRunnerParams $p): CodexRunner
    {
        return new CodexRunner(
            codexBin: $p->bin,
            repoPath: $p->repoPath,
            timeout: $p->timeout,
            extraArgs: $p->extraArgs,
            stallTimeout: $p->stallTimeout,
            appendSystemPrompt: $p->appendSystemPrompt,
            mode: $p->mode,
            extraEnv: $p->extraEnv,
            promptsDir: $p->promptsDir,
            locale: $p->locale,
            stateDir: $p->stateDir,
            withAgents: $p->withAgents,
            homeDir: $p->homeDir,
            forge: $p->forge,
            codexModel: $p->model,
            codexHome: $p->home,
            failedRunEvidenceDays: $p->failedRunEvidenceDays,
            memory: $p->memory,
            readOnly: $p->readOnly,
            disableWebTools: $p->disableWebTools,
        );
    }
}
