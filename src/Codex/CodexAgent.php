<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Codex;

/**
 * One sub-agent of a run, in the engine-neutral shape the Codex renderer consumes.
 *
 * `name` is the agent id Codex addresses the sub-agent by. `description` and
 * `developerInstructions` become the `description` and the `developer_instructions` of the rendered
 * TOML agent. `tools` are Claude Code tool names; Codex has no per-tool allowlist, so the renderer
 * drops them and reports an agent that declared any as a warning rather than an error. `tools` is
 * null when the agent declares none, which is the normal unrestricted form.
 */
final class CodexAgent
{
    /**
     * @param list<string>|null $tools Claude Code tool names; null = no restriction (dropped anyway:
     *                                 Codex has no per-tool allowlist)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly string $developerInstructions,
        public readonly ?array $tools,
    ) {
    }
}
