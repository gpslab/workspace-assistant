---
tags: [memory/repo, conventions]
---

# Conventions — Workspace Assistant

## Labels {#labels}

How to label issues in `gpslab/workspace-assistant`. History is not relabeled retroactively.

### Type (exactly one)

| Label          | Meaning                                                        |
|----------------|----------------------------------------------------------------|
| `bug`          | Behaviour diverges from the design or from the documentation   |
| `improvement`  | A new capability or an improvement to an existing one          |
| `refactoring`  | Restructuring code without changing behaviour                  |
| `documentation`| Documentation only: README, docblocks, docs/                   |

### Area (`module:*`) — by the code being changed

Pick the module by the file(s) the change touches, not by where the effect becomes visible.
One area is the minimum; several `module:*` are allowed when the change genuinely spans modules
(example: `opencode-plugin/` wires the secret guard and the PM gate — such a change carries
`module:engine-opencode` plus `module:secrets`/`module:gates`).

| Module                | Covers                                                                                                   |
|-----------------------|----------------------------------------------------------------------------------------------------------|
| `module:core`         | `Bot.php` (main loop, front controller), `Log.php`, `Timezone.php`, `FileSystem/Removal.php`             |
| `module:engine`       | Engine-neutral run layer: `AgentRunner.php`, `RunnerFactory.php`, `RunAnswer.php`, `RunnerState.php`, `SessionFiles.php`, `FailedRunEvidence.php`, `TurnRecord.php`, `UsageTotals.php` |
| `module:engine-claude`| Claude Code adapter: `ClaudeRunner.php`, `ClaudeCodeTranscriptReader.php`, `ClaudeErrorText.php`         |
| `module:engine-opencode` | OpenCode adapter: `OpencodeRunner.php`, `src/Opencode/*`, `opencode-plugin/`                          |
| `module:engine-kimi`  | Kimi adapter: `KimiRunner.php`, `src/Kimi/*`, `bin/kimi-hook.php`                                        |
| `module:coder`        | Standalone coder: `src/Coder/*`                                                                          |
| `module:epics`        | `src/Epic/*`, `EditStatus.php`                                                                           |
| `module:queue`        | `src/Queue/*`, `JobRunner.php`, `JobLauncher.php`, `RunState.php`, `RunResult.php`, `RunOutcome.php`, `CompactFlow.php`, `RunKind.php` |
| `module:commands`     | `src/Command/*`, `src/Callback/*`, `Keyboard.php`, `Keyboards.php`, `ModeAndLang.php`, `ModelChoice.php`, `ModelSwitcher.php` |
| `module:telegram`     | `TelegramClient.php`, `Delivery.php`, `Inbox.php`, `IncomingFile.php`, `AlbumBuffer.php`, `MarkdownConverter.php`, `TelegramMessage.php`, the four Telegram exceptions in `src/Exception/` |
| `module:secrets`      | `SecretScanner.php`, `SecretGuard.php`, `SecretBlocker.php`, `PatchSecrets.php`, `SecretFinding.php`, `SecretSources.php`, `PrePushScan.php`, `OutgoingSecret.php`, `SecretFoundException.php`, `bin/secret-guard-hook.php`, `bin/pre-push-scan.php` |
| `module:git`          | `GitManager.php`, `GitHooks.php`, `SubRepoSync.php`, `GhClient.php`, `ForgeOwners.php`, `Epic/Forge.php`, `GitStatusException.php`, `hooks/git/*` |
| `module:prompts`      | `SystemPrompt.php`, `PromptFiles.php`, `BuiltinAgents.php`, `InstanceAgents.php`, `AgentFrontMatter.php`, `prompts/*.md.dist` |
| `module:gates`        | `PmGateHook.php`, `ReviewCommitHook.php`, `ReviewStatusHook.php`, `PmRunbook.php`, `bin/pm-gate-hook.php`, `bin/review-commit-hook.php`, `bin/review-stop-hook.php` |
| `module:config`       | `Config.php`, `Env.php`, `Installer.php`, `InstallerServices.php`, `.env.dist`, `bin/install.php`, `resources/deploy/*` |
| `module:database`     | `Database.php`, the `state/` SQLite schema (sessions, queue, key-value state)                             |
| `module:memory`       | `src/Memory/*`                                                                                           |

### Aspect

| Label            | Meaning                                                              |
|------------------|----------------------------------------------------------------------|
| `i18n`           | Locale catalogs (`resources/locales/*.json`, `Locale.php`) and translation |
| `maintainer-only`| Only the maintainer does it (workflows, secrets, releases); not for `openronin:do-it` |

### Machine labels (do not set by hand)

`openronin:do-it`, `openronin:in-progress`, `openronin:awaiting-answer`, `openronin:awaiting-action`
are set by the pipeline.

### Boundaries

- `src/Exception/*` is split by exception: the four Telegram exceptions go with `module:telegram`;
  `GitStatusException` goes with `module:git`; `SecretFoundException` goes with `module:secrets`.
- `Epic/Forge.php` is a GitHub port, not epic logic — `module:git`, not `module:epics`.
- `opencode-plugin/` and `bin/kimi-hook.php` wire several hooks; label the engine and every other
  module whose code they change.
