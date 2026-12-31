---
tags: [memory/repo, index]
---

# .claude-docs — routing table (Workspace Assistant)

Which file to read for which task. Start here when unsure.

| Task / question                                                          | Read                             |
|--------------------------------------------------------------------------|----------------------------------|
| How the bot works: components, message flow, state, configuration        | [internals.md](internals.md)     |
| Standalone coder jobs: durable storage, lifecycle and transactional leases | [coder.md](coder.md)             |
| The bot hangs / "Thinking…" is silent / 409 / starting and updating it   | [operations.md](operations.md)   |
| `gh`/`glab` is not authorized / the `check_forge_auth.sh` cron check     | [operations.md](operations.md)   |
| Editing code and unsure why something is done "oddly"                    | [gotchas.md](gotchas.md)         |
| Unfamiliar term, or unsure about entity names (Bot, Orchestrator, epic)  | [glossary.md](glossary.md)       |
| Who calls the bot, the threat model, deliberate design decisions         | [context.md](context.md)         |
| Epics: `/epic`, plan, journal, orchestrator, merge/release gates         | [../EPICS.md](../EPICS.md)       |
| PHP version, composer commands, MUST / MUST NOT                          | [../AGENTS.md](../AGENTS.md)     |
| User-facing description, bot commands                                    | [../README.md](../README.md)     |
| Installation, configuration (`.env` keys), running as a service          | [../INSTALL.md](../INSTALL.md)   |
| Working out a task: PM runbook, built-in agents, pipeline config, gate   | [../TASKS.md](../TASKS.md)       |
| How to label issues: type, `module:*` area, aspects                      | [conventions.md#labels](conventions.md#labels) |

## Code map

| File                                             | Role                                                                                                                             |
|--------------------------------------------------|----------------------------------------------------------------------------------------------------------------------------------|
| `bin/bot.php`                                    | Entry point: builds Config/Database/Telegram/Git, then `Bot::run`                                                                |
| `bin/ctl.sh`                                     | start/stop/restart/status/fg/logs (nohup, pid file)                                                                              |
| `bin/check_forge_auth.sh`                        | Cron: checks `gh`/`glab auth status` by `FORGE`, notifies in Telegram on failure; `bin/check_gh_auth.sh` only delegates to it    |
| `bin/env.sh`                                     | Bash `.env` parser (`load_env_file`) used by `check_forge_auth.sh`                                                                |
| `bin/install.php`, `src/Installer.php`           | Writes `.env` (options or prompts), checks env/network, prints unit and cron                                                     |
| `src/InstallerServices.php`                      | Injectable process runner, HTTP, extension and TTY probes of the installer                                                       |
| `bin/review-stop-hook.php`                       | Claude Stop hook of the `review` mode (`ReviewStatusHook`)                                                                       |
| `bin/review-commit-hook.php`                     | PreToolUse hook of the `review` mode and the epic review run: a review is published only with `commit_id` = the reviewed SHA, fail-closed (`ReviewCommitHook`) |
| `bin/pm-gate-hook.php`                           | PreToolUse hook gating issue creation in `pm`/`review` and the epic runs (`tick`, `final`, `review`), fail-closed (`PmGateHook`) |
| `bin/kimi-hook.php`                              | `SessionStart`/`PreToolUse` shim of a Kimi run (`KimiHooksRenderer` registers it), fail-CLOSED (`KimiHook`): the secret guard, the PM gate and the review commit hook, and one hook record per call in the run home |
| `bootstrap.php`                                  | PSR-4 autoloader + `date_default_timezone_set('UTC')`                                                                            |
| `src/Bot.php`                                    | Main loop: polling, the front controller, wiring and the routing of a `RunOutcome`; implements `LoopControl`; one-line delegates to `QueueScheduler` and `JobRunner`  |
| `src/JobRunner.php` / `RunOutcome.php`           | The Claude process lifecycle (`launchJob`, `poll`, `cancelTopic`, progress, early session save); owns `RunState`, implements `JobLauncher` and `RunControl`; `poll()` returns a `RunOutcome` that `Bot` routes |
| `src/Queue/QueueScheduler.php`                   | The request queue: enqueueing, `startQueueHead`, retries, pauses (Claude limit, dirty tree), `recoverQueueOnStart`; implements `QueueControl`, starts runs through `JobLauncher` |
| `src/RunState.php`                               | Holder of the run state (`activeJob`, `jobContext`, `repoSnapshot`, the tree snapshot and its error): one instance, shared by `Bot` and the classes built from it |
| `src/RunResult.php`                              | The reply to a finished run: `sendResult`, auto-commit message and link, prompt-files warning; implements `DecisionHost` |
| `src/CompactFlow.php` / `JobLauncher.php` / `RunKind.php` | `/compact` phases after their runs finish (`finishSummarize`, `finishReseed`); `JobLauncher` is the port that starts phase 2 (`JobRunner` implements it); `RunKind` holds the run kinds (`KIND_*`) |
| `src/Command/Router.php`                         | Parses `/cmd@bot argument`, resolves aliases, answers `command.unknown`; registration order is the menu order                    |
| `src/Command/Menu.php`                           | Builds and registers the per-locale and default command menus from the router (`setMyCommands`)                                  |
| `src/Command/*Command.php`                       | One class per moved command (`Help`, `Verbose`, `Mode`, `Model`, `Lang`, `Epic`, `New`, `Compact`, `Cancel`, `Queue`, `Stats`, `Restart`) |
| `src/Command/QueueControl.php` / `RunControl.php` / `LoopControl.php` / `LocaleResolver.php` | Ports: the queue (`QueueScheduler`), the current run and `cancelTopic` (`CancelResult`) (`JobRunner`), the stop request (`Bot`), locale lookup (`Command\Locales`) |
| `src/Callback/Handler.php`, `*Handler.php`       | Inline keyboard callbacks in an ordered list: `ModeHandler`, `ModelHandler`, `LangHandler`, `EpicHandler` (stateless), then `DirtyTreeDecision` |
| `src/Callback/DirtyTreeDecision.php` / `DecisionHost.php` | Commit/discard decision on a dirty tree (offer, buttons, AUTO_COMMIT=0 refusal, unknown tree state); `DecisionHost` is the port `RunResult` implements for the prompt-files warning and `commitUrl` |
| `src/Queue/QueueTexts.php`                       | `topicLabel`, `describeItem` and `thinkingText`: texts about queue items and topics, shared by `Bot`, `QueueScheduler` and the commands |
| `src/SubRepoSync.php`                            | Nested repositories: pull before a run, HEAD snapshot, commit links, sync profile                                                |
| `src/Delivery.php`                               | Sending replies (topic fallback), the outbox, summary truncation                                                                 |
| `src/Inbox.php`                                  | Incoming files: download into the inbox, file/queue prompts, inbox cleanup                                                       |
| `src/Epic/ChatSurface.php`                       | The `/epic` command, its menu and inline keyboard, and the `epic:` callbacks                                                     |
| `src/Keyboards.php` / `Keyboard.php`             | Pure builders of every inline keyboard (language, mode, epic menu/candidates/confirmation, decision, removal) and their result: markup plus a "button skipped by the 64-byte `callback_data` limit" flag; callers send it and keep their own reaction to a skip |
| `src/ModelChoice.php` / `ModelSwitcher.php`      | The model of a run: resolution (`MODEL_EPIC_<RUN>` → all topics → none for epic runs; topic → all topics → none otherwise), `CLAUDE_MODELS` check; the `/model` command, its keyboards and the `model:` callbacks |
| `src/ModeAndLang.php`                            | The `/role` and `/lang` commands, their keyboards and the `mode:`/`lang:` callbacks                                              |
| `src/SecretScanner.php` / `SecretSources.php` / `SecretFinding.php` | Masks secrets (`[REDACTED]`) in outgoing Telegram text: known values from `.env`, the environment and `SECRET_ENV_FILES`, then shape patterns; `SecretScanner::shared()` is set by `bin/bot.php`; used by `TelegramClient` (send methods and `call()`), the progress lines of `ClaudeRunner`, `OpencodeRunner` and `KimiStreamParser` (masked before the clip, so a cut secret leaves no tail) and `Delivery` text outbox files; the same detector decides in `src/SecretGuard.php` and `PatchSecrets.php` (block, never mask) |
| `src/SecretGuard.php`, `bin/secret-guard-hook.php` | The secret guard of every OpenCode run, started by `opencode-plugin/` first in a gated run and alone in a run with no gate kind (`arch`, `/compact`): denies a shell command that carries a secret (the reason names the types, never a value), lets every ordinary command through; the known values come from the bot's `.env` as in `bin/pre-push-scan.php` |
| `src/GitHooks.php` / `PrePushScan.php` / `PatchSecrets.php`, `hooks/git/*`, `bin/pre-push-scan.php` | The bot's git hooks directory for the agent process (`core.hooksPath` via `GIT_CONFIG_*`, set in `ClaudeRunner::processEnv` and `OpencodeRunner::processEnv`): `pre-push` secret scan, every other hook name dispatches to the repository's own hook; `PatchSecrets` is the patch scan shared with the commit gate |
| `src/ClaudeErrorText.php`                        | Engine error text for the chat; usage-limit parsing and reset moment (pause of the queue)                                        |
| `src/AgentRunner.php` / `RunnerFactory.php`       | Engine-neutral run contract (`AgentRunner`); builds the runner for `Config::$engine` (`claude`, `opencode`, `kimi` or `codex`)            |
| `src/ClaudeRunner.php` / `RunAnswer.php`          | Asynchronous `claude -p` via `proc_open`, timeouts; parsing of its output                                                        |
| `src/OpencodeRunner.php` / `src/Opencode/*`       | The OpenCode engine (`ENGINE=opencode`): `opencode run --format json` via `proc_open`, the per-run config directory (`opencode-<runId>/`: instructions, agents, permissions, the plugin every run lists), NDJSON parsing, limit recognition |
| `src/KimiRunner.php` / `src/Kimi/*`              | The Kimi engine (`ENGINE=kimi`): `kimi -p … --output-format stream-json` via `proc_open` in a per-run home (`kimi-<runId>/`: the rendered `config.toml`, `agent.md`, the agents and the gate shim's records, with the credentials of `KIMI_HOME` linked in), the `wire.jsonl` reader, the stream-json parser, the version guard of both formats, the classifier of a failed run, the PM-gate history reader and the audit of a run's hook records against the wire window |
| `src/Codex/CodexRunner.php` / `src/Codex/*`      | The Codex engine (`ENGINE=codex`): `codex exec --json` via `proc_open` in a per-run home (`codex-<runId>/home`: the rendered `config.toml` with the `model_instructions_file` pointer, `instructions.md`, `hooks.json` — the secret guard, the PM gate, the review `Stop` hook and the review commit hook — and the agents, with `auth.json` and `sessions/` of `CODEX_HOME` linked in), the JSONL parser, the limit/error classifiers and the PM-gate history reader (rollout + side file) |
| `opencode-plugin/`                                | OpenCode plugin every run lists in the `plugins` of its explicit config: on `evaluate` it starts `bin/secret-guard-hook.php` with the command alone (`src/SecretGuard.php`) first, then, with a gate kind, `bin/pm-gate-hook.php` and `bin/review-commit-hook.php` with the session history; fail-closed, no gate or guard logic in JS |
| `src/SystemPrompt.php` / `PromptFiles.php`       | Per-mode system prompts built from `prompts/*.md.dist`; loader and overrides                                                     |
| `src/PmRunbook.php`                              | PM runbook: pipeline config (json block) with layers, runbook line, run kind → skip key                                          |
| `src/BuiltinAgents.php` / `InstanceAgents.php` / `AgentFrontMatter.php` | Built-in sub-agents from `prompts/agents/*.md.dist`, passed via `--agents`; the agent files the instance defines (`.claude/agents`, `~/.claude/agents`, and `.agents/agents` on OpenCode only), which shadow a built-in per engine; the front matter reader of the agent format (block scalars, `tools` as a scalar or a sequence) |
| `src/GitManager.php`                             | git via `proc_open` (argument arrays), timeouts, parallel fetch                                                                  |
| `src/TelegramClient.php` / `src/Exception/*`     | Bot API over curl, md→HTML, long reply → `.md` file; failure types                                                               |
| `src/IncomingFile.php` / `AlbumBuffer.php`       | Incoming files of any type (pure functions); album buffer with debounce                                                          |
| `src/MarkdownConverter.php`                      | Markdown → Telegram HTML subset                                                                                                  |
| `src/Database.php`                               | SQLite: sessions `(chat_id, thread_id)`, queue, key-value state                                                                  |
| `src/Coder/Store.php`                            | Independent `coder-state/coder.sqlite` (group-writable `CODER_STATE_DIR`): standalone coder job/worker identities, migrations, atomic intake and retry, durable polling cursors, publication idempotency and transactional leases |
| `src/Coder/IntakeController.php`                 | Bounded read-only standalone issue intake in the Bot loop; explicit coder allowlist and trusted label-event approval; never starts a worker |
| `src/Coder/Worker.php` / `Worktree.php`           | Explicit local-only execution and commits in isolated worktrees; returns a leased publication request and has no forge write path |
| `src/Coder/Github/*`                             | Named reviewer/coder clients and credential providers, per-child identity environments, action routing and startup actor/read-access validation |
| `src/Coder/Publication/*`                        | Controller-only coder push/PR/labels/comments, pre-write lease/head/full-diff gates, GitHub reconciliation, terminal release and safe cleanup scheduling |
| `src/Coder/Review/*`                             | Immutable review findings and provenance, the authenticated review marker, reviewer/coder identity separation and trusted-author checks, coder fix/rebuttal responses and bounded disputes |
| `src/SessionFiles.php`                           | Deletes the session files of the engine (the Claude transcript, the Kimi session directory) on `/new` and `/compact`             |
| `src/Config.php` / `Env.php`                     | Configuration from `.env`, no vlucas/phpdotenv                                                                                   |
| `src/Locale.php` / `resources/locales/*.json`    | Text catalog: `en` is the reference and fallback, `{name}` placeholders                                                          |
| `src/Log.php` / `Timezone.php`                   | STDERR log with timestamp; time zone selection                                                                                   |
| `src/Epic/Plan.php` / `Signal.php` / `Run.php`   | Epic plan (JSON in markdown), run signal, run prompt/modes/paths                                                                 |
| `src/Epic/Orchestrator.php` / `src/GhClient.php` | Epic orchestrator: GitHub fingerprint, ticks, stall; `gh` wrapper                                                                |
| `src/Epic/RunPrompt.php` / `RunLifecycle.php` / `EpicNotifier.php` | Epic run prompt; finish and failure of an epic run; block/notify an epic topic |
| `src/Epic/Gates.php` / `MergeGate.php`           | Merge, post-merge actions, CHANGELOG release, review/tail ceilings                                                               |
| `src/Epic/ColdFindings.php`                      | Cold reviewer findings: file, coverage check, prompt lines                                                                       |
| `src/Epic/Card.php` / `src/EditStatus.php`       | Epic status card (one silent message, edited in place); `editMessageText` result                                                 |
| `prompts/*.md.dist`                              | All prompt texts; `epic_runbook.md.dist`: instructions for an epic run; reference: [PROMPTS.md](../PROMPTS.md)                   |

> When you find a new non-obvious trap, add it to [gotchas.md](gotchas.md); operational findings go to
> [operations.md](operations.md).
