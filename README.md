# Workspace Assistant

[![CI](https://github.com/gpslab/workspace-assistant/actions/workflows/ci.yml/badge.svg)](https://github.com/gpslab/workspace-assistant/actions/workflows/ci.yml)

**Website:** [gpslab.github.io/workspace-assistant](https://gpslab.github.io/workspace-assistant/)

<p align="center">
  <img src="docs/assets/hero.jpg" width="100%"
       alt="An illustrated team at a long table passing documents along: the path of a task from design to final check">
  <br>
  <em>An <a href="EPICS.md">epic</a> from start to finish: design → issues → pull requests → review → merge → final check.</em>
</p>

A Telegram bot that turns chat messages into runs of the engine CLI (Claude Code by default, OpenCode,
Kimi Code or Codex when `ENGINE` selects them) inside a git repository, the *managed repository*. It is meant to
be a knowledge base: a repository of documents that you edit through chat, not a code base. You write to
the bot from your phone; the message goes to the engine CLI in the context of the managed repository, the
changes are committed and pushed automatically (unless `AUTO_COMMIT=0`), and the reply contains a link to
the commit. See [How it works](#how-it-works) for what exactly is committed and pushed.

```
Telegram <-> bot (long polling) <-> the engine CLI <-> git push
```

<p align="center">
  <img src="docs/assets/screenshot-topics.jpg" width="320"
       alt="A Telegram forum group with Workspace Assistant: one topic per task, the bot is replying in the i18n topic">
  <br>
  <em>Each forum topic is a separate session; the bot is replying in <code>i18n</code> right now.</em>
</p>

> ## ⚠️ Security warning
>
> **By default the bot starts Claude with `--dangerously-skip-permissions`.** Claude then runs
> without any permission prompts and executes whatever a Telegram message asks it to: shell
> commands, file edits, network access, `git push` and `gh` calls. Everything runs **with the rights
> of the system user that runs the bot and with that user's `gh` token**.
>
> Anyone who gets into `ALLOWED_USER_IDS` (or takes over such a Telegram account), and anyone who can
> influence the text Claude reads (managed repository files, issues, pull requests), can make the bot act as
> that user. Read [Security](#security) and isolate the process **before** you start the bot.

## Features

- Per-chat sessions that continue between messages.
- Before each run: clean-tree check and `git pull --rebase`; after a successful run: commit and push of the managed repository. With `AUTO_COMMIT=0` the bot does none of this in the managed repository.
- A request that arrives while the bot is busy is queued, not rejected.
- Live progress: the "Thinking..." message is updated with what Claude says and which tools it calls.
- 13 interface languages; each user picks the language of Claude's replies with `/lang`. See
  [Languages](#languages).
- Files in both directions: files sent to the bot are handed to the assistant (inbox); files the
  assistant puts into the outbox are sent back to the chat.
- Modes (`arch`, `review`, `pm`) with replaceable personas, interface locales, and *epics*: sets of
  GitHub tasks with dependencies that the bot's `Orchestrator` drives to completion — independent
  tasks run in parallel, dependent ones start once everything they depend on is merged. Epics work on
  every engine whose gates can run their own way: Claude Code and [OpenCode](#opencode) through their
  command hooks and the plugin, and a Kimi instance through its gate shim while the preconditions of that
  gate hold ([Kimi](#kimi)).

## How it works

### The managed repository: commit and push

The managed repository is a **knowledge base**: a repository of documents that you edit through chat,
not the code base of a project. After every successful run that changed files the bot commits all
changes (`git add -A`) with the message `tg: <first line of the request, up to 60 chars>` (epic runs:
`tg: epic <slug>`) and pushes the current branch with a plain `git push`. A run that changed nothing
produces no commit and no push. Changes left by an interrupted run, a failed regular request, or by
someone else are not committed automatically. With `AUTO_COMMIT=1` (the default) the bot asks whether to
commit or discard them. A failed epic run asks nothing: with `AUTO_COMMIT=1` its changes are saved as
`dirty-<timestamp>.patch` next to `failures.log` in `<STATE_DIR>/epics/<slug>/`, and the tree is rolled back. Nothing else is reviewed before a push, so do
not point the bot at a code project.

With `AUTO_COMMIT=0` the bot neither commits, pushes nor pulls the managed repository: there is no
clean-tree check, no commit/discard buttons and no commit link for the managed repository (links to
sub-repository commits can still appear), and the changes of every run stay in
the working tree for you to commit. All topics share one working tree, so the changes of one topic are
visible in the next run of another. Sub-repositories under `SUBREPOS_DIR` are still pulled.

- If the push fails, the reply reports the error and has no link to the managed repository commit
  (links to sub-repository commits can still be there). The commit stays local and goes out with the
  next run that changes files, or push it by hand. On a protected branch every push fails, so local
  commits pile up.
- Code lives in separate repositories, and changes there go through pull requests:
  - sub-repositories under `SUBREPOS_DIR`: the bot pulls them before a run and links their new commits
    in the reply. Whether they are committed and pushed is up to Claude, following the managed
    repository's own instructions. The bot does not commit them.
  - epics: their tasks are implemented as pull requests.

### Epics and the pipeline

Besides chatting with a repository, the bot can carry work from an idea to a merged pull request. Claude
handles the steps that need judgement, the `Orchestrator` (the bot's own code) handles the
deterministic ones, the built-in coder ([coder](.claude-docs/coder.md)) writes
the code, and the author keeps the decisions that must stay human.

```
architect (Claude, pm/arch mode) → [author: /epic start]
→ implementer (coder) → cold review (CI, optional) → hot review (epic run)
→ merge (Orchestrator) → final check (epic run) → report [author]
```

- **Architect**: Claude in the `pm` or `arch` mode (default personas in `prompts/role_pm.md.dist` and
  `prompts/role_arch.md.dist`). It designs, pressure-tests the design, checks the findings against the
  facts, writes the task text with a list of load-bearing decisions, checks the scope and the order of
  the series, and opens the issues. The epic plan is a separate artefact: the file
  `<EPICS_DIR>/<slug>.md` that the author approves (see [EPICS.md](EPICS.md)).
- **Implementer**: coder writes the code for an issue and opens a pull request. The integration
  with its labels and marker is built into the bot.
- **Cold review**: an optional CI reviewer that comments on the pull request. The hot review gives a
  verdict on each of its findings.
- **Hot review and final check**: epic runs of Claude that follow `prompts/epic_runbook.md.dist`. The
  hot review judges a pull request against the intent of the task and the epic plan and publishes
  the formal verdict; the final check verifies the whole epic and produces the report.
- **Merge and every other deterministic step**: the `Orchestrator`: labels, taking a pull request out
  of draft, merging, releases and the ceilings that stop a stuck epic.

The author decides three things: whether the tasks are right to run (re-read them, then send
`/epic start`), the forks the epic cannot resolve on its own, and, after reading the report, whether
to close the epic.

The design stage runs a pipeline of read-only sub-agents shipped with the bot (`critic`, `verifier`,
`editor`, `scope-check`, `acceptor`), and a gate refuses to create issues until the required stages ran:
see [Working out a task](TASKS.md). Any of them can be replaced by your own sub-agent with the same name,
from `.claude/agents/` on either engine and, with `ENGINE=opencode`, also from the engine-neutral
`.agents/agents/` (see [OpenCode](#opencode)); the persona files and additions in `PROMPTS_DIR` change how
the modes and epic runs behave, see [PROMPTS.md](PROMPTS.md). Details are in [EPICS.md](EPICS.md).

The `security` agent also works on demand, without a new mode or command. To check the security of a
PR or task, ask the bot to call the `security` agent on that PR; to audit the project before a release, ask
it to call the agent on the whole repository (it also runs `composer audit --locked` and `npm audit`).
In an epic it runs as a step of the final check, on the merged PR diffs.

## Requirements

- PHP 8.4+ with the extensions `curl`, `pdo_sqlite`, `pcntl` (and `posix`).
- Claude Code CLI, authenticated for the account you want to use. With `ENGINE=opencode` the
  [OpenCode CLI](https://opencode.ai) is used instead, see [OpenCode](#opencode); with `ENGINE=kimi` the
  Kimi Code CLI (`kimi`) is used instead, see [Kimi](#kimi); with `ENGINE=codex` the
  [Codex CLI](https://github.com/openai/codex) (`codex`) is used instead, see [Codex](#codex).
- git with access to the workspace's remote (for example an SSH key).
- [GitHub CLI](https://cli.github.com/) (`gh`), authenticated with `gh auth login` as the user that
  runs the bot. Both Claude (issues, pull requests) and the bot itself (epic polling) call it.
  With `FORGE=gitlab` the [GitLab CLI](https://gitlab.com/gitlab-org/cli) (`glab`) is used instead,
  see [GitLab](#gitlab).
- Composer, for development tooling only. The runtime has no Composer dependencies.

### OpenCode

`ENGINE=opencode` runs every request through the [OpenCode CLI](https://opencode.ai) instead of Claude
Code. The engine is chosen in `.env` and needs a bot restart; with the default `ENGINE=claude` the
OpenCode keys are ignored. Verified against OpenCode **2.3.0**.

- `OPENCODE_MODEL` (`provider/model`) is the model of every run, epics included. `/model` is read-only and
  `MODEL_EPIC_*` does not apply: the bot logs one line at startup when such a key is set.
- All three modes and epics work. OpenCode has no command hooks, so every run carries a plugin listed in the
  run's own configuration. Every run starts the bot's secret guard: a shell command that carries a secret is
  denied with the type of the finding, never a value, and every ordinary command passes. A gated run (`pm`,
  `review`, and the epic runs, which are `pm` or `review` with their own gate kind) then gets the PM gate
  and the review commit hook through the same plugin. The logic itself stays in the bot: the plugin starts
  the same PHP hooks Claude Code would, so a `pm` run still needs the issue created and a `review` run still
  publishes only the reviewed commits. OpenCode sees neither the user nor the project scope, because the bot
  passes its own per-run configuration with `OPENCODE_DISABLE_PROJECT_CONFIG=1`, so the guard comes from the
  bot. The guard runs before the gate and its deny is final, so a denied command is never counted as a gate
  skip. It inspects shell calls only: in a gated run a command that carries a token-shaped string or a known
  value of the bot's `.env` or of `SECRET_ENV_FILES` is denied with no skip. The guard does not read a body
  passed through a file (`gh issue create --body-file …`) — that path is not covered, so a body that trips
  the guard must have the secret removed, not be moved into a file.
- Your own sub-agents reach the run: OpenCode loads no agent directory on its own, so the bot passes the
  agents of `.claude/agents/`, `.agents/agents/` and `~/.claude/agents/` into the run's configuration. An
  agent of the same `name:` replaces the built-in one, exactly as on Claude, and its `tools:` decide what
  it may do (an agent without `tools:` is unrestricted).
- Every run is approved automatically (OpenCode's `--auto`), with no equivalent of a stricter
  `CLAUDE_EXTRA_ARGS`. See [Security](#security).
- Memory of the instance: an OpenCode or Kimi run reads no user scope, so the hooks and the
  `~/.claude/CLAUDE.md` that give a Claude Code run its memory are out of reach. With `MEMORY_3LAYER_BIN`
  set to the absolute path of the `memory-3layer` client, the bot reads the memory files that client names
  (L0, the project's `SESSION.md` and `project.md`) and injects their content into the system prompt of
  a run — an OpenCode run or a new Kimi session (a resumed Kimi session keeps the snapshot it was
  created with) — and it pulls the memory before a run and pushes it after one, in the background — at
  most one sync at a time, and never at the cost of a run. Empty (the default) keeps the feature off; with
  `ENGINE=claude` the setting changes nothing. See [INSTALL.md](INSTALL.md#memory) and
  [PROMPTS.md](PROMPTS.md#memory).
- Changing `OPENCODE_MODEL` starts a new session, like changing `ENGINE`.

The keys, the installer questions and the checks are in [INSTALL.md](INSTALL.md#opencode); how the prompt
is assembled on OpenCode is in [PROMPTS.md](PROMPTS.md).

### Kimi

`ENGINE=kimi` runs chat through the Kimi Code CLI (`kimi`) instead of Claude Code. The engine is chosen in
`.env` and needs a bot restart; with the default `ENGINE=claude` the `KIMI_*` keys are ignored. Verified
against Kimi Code **2.7.2** (its `wire.jsonl` protocol version `1.5`).

- `KIMI_MODEL` is the model of every run, named as the alias your own Kimi `config.toml` defines (empty =
  the `default_model` of that file). `/model` is read-only, and `CLAUDE_MODELS` and `MODEL_EPIC_*` do not
  apply: the bot logs one line at startup naming each of those keys that is set.
- Chat, `/compact` and the file exchange work, and so do the gated modes (`pm`, `review`) and the epics:
  a Kimi run carries its gate through the gate shim of the bot, which Kimi runs as a hook. A gated run
  starts only while three preconditions hold — no `$HOME/.agents` directory (every Kimi run reads agents,
  skills and `AGENTS.md` from it), a `wire.jsonl` protocol version the bot was verified against, and a
  gate shim that passes its own self-test. While one of them fails, the mode and the epic are refused with
  the failing condition named, and nothing is queued; `/role arch` is the mode to chat in until then. See
  [INSTALL.md](INSTALL.md#kimi) for the gate, the after-the-fact audit and what it can and cannot stop.
- The bot gives every run its own Kimi home with the assembled prompt and the agents of the instance, and
  links the credentials, sessions and OAuth state of `KIMI_HOME` (default `~/.kimi-code`) into it. It never
  copies the credentials: the server rotates the refresh token, and a copy would be invalidated by the next
  refresh. The home is shared with any other Kimi client of that user, so run Kimi there and nothing else.
- A Kimi run reads no user scope, so the memory of the instance reaches it only through `MEMORY_3LAYER_BIN`
  — the same injected block as on OpenCode, into the agent file of a new session (a resumed session keeps
  the snapshot it was created with). See [INSTALL.md](INSTALL.md#memory) and
  [PROMPTS.md](PROMPTS.md#memory).
- Changing `KIMI_MODEL` starts a new session, like changing `ENGINE`.
- Every run is approved automatically: `kimi -p` runs under `auto` permission, with no equivalent of a
  stricter `CLAUDE_EXTRA_ARGS`. The `[[permission.rules]]` of your Kimi configuration keep their effect in
  a run and are the only thing that can deny a call. See [Security](#security).
- The `KIMI_*` keys, the installer questions and the checks are in [INSTALL.md](INSTALL.md#kimi); how the
  prompt is assembled on Kimi is in [PROMPTS.md](PROMPTS.md).

### Codex

`ENGINE=codex` runs every request through the [Codex CLI](https://github.com/openai/codex) (`codex`)
instead of Claude Code. The engine is chosen in `.env` and needs a bot restart; with the default
`ENGINE=claude` the `CODEX_*` keys are ignored. Verified against Codex **0.180.0** (its
`codex exec --json` event stream is undocumented upstream, so a newer version works only once it has
been verified against that format).

- `CODEX_MODEL` is the model of every run, passed as `-m`; with it empty the model of the engine's own
  configuration applies. `/model` is read-only, and `CLAUDE_MODELS` and `MODEL_EPIC_*` do not apply: the
  bot logs one line at startup naming each of those keys that is set.
- Chat and `/compact` work. The secret guard and the issue-creation gate are wired through Codex's
  native hooks rendered in the per-run home; the review gate and the epics are not wired yet.
- Every run is approved automatically (Codex's `--dangerously-bypass-approvals-and-sandbox`), with no
  equivalent of a stricter `CODEX_EXTRA_ARGS`. See [Security](#security).
- Every run gets its own home under the state directory (`state/codex-<runId>/home/`), never under the
  system temp dir: Codex refuses its helper binaries when `CODEX_HOME` resolves there. The `auth.json`
  and `sessions/` of the login home (`CODEX_HOME`, default `~/.codex`) are linked into the run home,
  never copied.
- Memory of the instance: a Codex run reads no user scope, so the hooks and the `~/.claude/CLAUDE.md`
  that give a Claude Code run its memory are out of reach. With `MEMORY_3LAYER_BIN` set the bot injects
  the same memory block as on OpenCode and Kimi, into the run home's `instructions.md`. See
  [INSTALL.md](INSTALL.md#memory) and [PROMPTS.md](PROMPTS.md#memory).
- Changing `CODEX_MODEL` starts a new session, like changing `ENGINE`.

The keys, the installer questions and the checks are in [INSTALL.md](INSTALL.md#codex); how the prompt
is assembled on Codex is in [PROMPTS.md](PROMPTS.md).

### Recommended

- [coder](.claude-docs/coder.md) — the implementer that [epics](EPICS.md) hand tasks to:
  it picks up issues labelled `coder:do-it`, asks clarifying questions, opens pull requests and
  answers review comments. Epics rely on it; regular chat with the bot does not.
- [claude-memory-3layer](https://github.com/openronin/claude-memory-3layer) — in-repo memory for Claude
  Code. Installed for the managed repository, it gives every run the project's conventions and known
  pitfalls (`CLAUDE.md` plus on-demand docs) and keeps working state across `/compact` and new sessions.
  The bot does not require it.

## GitLab

`FORGE=gitlab` (with `FORGE_HOST` for a self-hosted instance) makes the bot use GitLab instead of GitHub.
Minimum versions: **GitLab 16.0** and **glab 1.40**.

1. Install [glab](https://gitlab.com/gitlab-org/cli) on the server and make sure `glab --version` works
   for the user that runs the bot.
2. Authenticate as that user: `glab auth login --hostname gitlab.com` (for a self-hosted instance,
   `glab auth login --hostname gitlab.example.com`). The access token needs the scopes `api` and
   `write_repository`.
3. Set `FORGE=gitlab` in `.env`, plus `FORGE_HOST=gitlab.example.com` for a self-hosted instance (the
   default is `gitlab.com`). The installer asks for both (`--forge`, `--forge-host`) and checks `glab`.

With `FORGE=gitlab` the bot builds commit and file links (`…/-/commit/<sha>`, `…/-/blob/<branch>/<path>`)
for `origin` remotes in the forms `git@<host>:<namespace>/<project>.git`,
`https://<host>[:port]/<namespace>/<project>.git` (the port is kept in the link) and
`ssh://git@<host>[:port]/<namespace>/<project>.git` (the port is dropped), when `<host>` equals
`FORGE_HOST`; for any other remote it shows a bare hash or a plain path. Commit links of
sub-repositories from `SUBREPOS_DIR` are built from their own `origin`: first `FORGE`/`FORGE_HOST`, then
github.com and gitlab.com, otherwise a bare hash. The cron check
[`bin/check_forge_auth.sh`](INSTALL.md#monitoring-forge-authentication) runs
`glab auth status --hostname <host>`.

In review mode on GitLab the verdict is a `glab mr note` whose body carries a
`<!-- verdict:approve|changes sha=<SHA> -->` marker. The sha (also in `glab mr approve -s|--sha <SHA>` and in
a `glab api` approve) is a literal lowercase 40-hex value, checked only for its form; it is not compared with the MR head, because the bot has no GitLab client yet.

| Feature                 | GitHub    | GitLab                                  |
|-------------------------|-----------|-----------------------------------------|
| Chat mode               | supported | supported                               |
| PM mode                 | supported | supported                               |
| Review mode             | supported | supported (verdict note with a marker; cold reviewer findings are not collected) |
| Epics (`/epic`)         | supported | not supported                           |

## Installation

```bash
git clone https://github.com/gpslab/workspace-assistant.git
cd workspace-assistant
php bin/install.php --bot-token-file=/path/to/token-file --allowed-user-ids=1001 --repo-path=/path/to/repo
php bin/bot.php
```

1. Create a bot with [@BotFather](https://t.me/BotFather) and keep the token.
2. Find your Telegram user id with [@userinfobot](https://t.me/userinfobot).
3. Clone the workspace repository, make sure `git pull` and `git push` work there without prompts,
   and note its absolute path.

The installer options and checks, running as a service, every `.env` key, the interface language and
the mode personas and prompt files are in [INSTALL.md](INSTALL.md) and [PROMPTS.md](PROMPTS.md). The list of changes between versions is on the
[GitHub Releases](https://github.com/gpslab/workspace-assistant/releases) page; read it before updating.

## Commands

| Command | Action |
|---------|--------|
| _text_ | Send a request to Claude in the context of the repository |
| `/new` | Start a new session (reset the context) |
| `/compact` | Compress the session into a summary instead of a full reset |
| `/cancel` | Abort the topic's process and drop its queued requests |
| `/queue` | Show the request queue |
| `/stats` | Session statistics: messages and Claude's totals for the whole session (input, cache read, cache write, output tokens, estimated cost) |
| `/verbose` | Show the token usage and cost of this run under every reply, plus the sync profile sent before "Thinking…" |
| `/role` | Switch the mode: `arch`, `review` or `pm` (alias: `/mode`) |
| `/model` | Choose the Claude model (`--model`) from `CLAUDE_MODELS`: `/model <name>` for this topic, `/model <name> all` for all topics, `default` clears a level; without an argument — buttons. The topic choice is sticky like `/role`; `/stats` shows the model. A `--model` in `CLAUDE_EXTRA_ARGS` pins it and `/model` becomes read-only. With `ENGINE=opencode` or `ENGINE=kimi` it is read-only too: the model comes from `OPENCODE_MODEL` or `KIMI_MODEL` |
| `/lang` | Language of Claude's replies in the chat |
| `/epic` | Epics: `start <slug>`, `pause`, `resume`, `status`; without an argument — buttons for the actions that apply to the topic's epic now (start goes through a plan list and a confirmation). Works on both engines that can run the epics; on Kimi while the preconditions of its gate hold |
| `/restart` | Restart the bot to pick up new code |
| `/help` | Help |

The token figures and the cost are exactly what Claude Code reports for the session (all models, subagents
included); the bot never multiplies tokens by a price. `/stats` shows the session's running totals,
`/verbose` the difference this run added. The cost is marked `≈` because Claude computes it at API list
prices: on a subscription it is an estimate, not a charge. Only runs that reached Claude's final result are
counted; when Claude returns no totals for a run (a cancelled or timed-out run, an answer recovered from the
last assistant message), the `/verbose` footer says so and `/stats` keeps the previous totals.

### Request queue

The bot runs at most one Claude process at a time in the working tree. Requests that arrive meanwhile
go into a single FIFO queue stored in SQLite, keyed by `(chat_id, thread_id)`, so private chats and
forum topics are independent. Consecutive pending messages of one topic in the same mode are merged
into one request. With `AUTO_COMMIT=1` (the default) the queue pauses when the working tree is dirty (commit/discard
buttons appear); with `AUTO_COMMIT=0` there is no such pause. The queue also pauses when Claude reports a usage limit.

One run at a time is a supported property, not a temporary limitation, and it covers the bot's own
Claude runs of every kind: chat requests and the isolated runs of epics alike. The managed repository
has a single working tree (with `AUTO_COMMIT=1`, a dirty tree also has a single pending commit/discard
decision). This does not
contradict "independent tasks run in parallel" in epics: there the parallel work is done by the
implementer (coder), not by the bot's Claude runs.

### Files

- **Outbox.** Files Claude puts into `<STATE_DIR>/outbox` during a run are sent to the chat before the
  text reply (images as photos, the rest as documents; Bot API limits apply, at most 10 files per run),
  then the directory is cleared.
- **Inbox.** Any file sent to the bot (photo, document, audio, video, voice, ...) is downloaded to
  `<STATE_DIR>/inbox` and passed to Claude by path; the caption becomes the request text. Albums are
  combined into one request. Files are deleted after the run.
- **Failed-run evidence.** A run that ends with an engine error keeps its raw event stream and the
  tail of stderr in `<STATE_DIR>/failed-runs/` (masked with the same secret scanner as outgoing
  messages; files `0600`, directory `0700`), and the reason (exit code and last error) goes to the
  bot log. This directory survives a bot restart. Evidence older than `FAILED_RUN_EVIDENCE_DAYS`
  (default `14`, `0` = no age limit) is pruned, and at most the newest 20 failed runs are kept.

<p align="center">
  <img src="docs/assets/screenshot-files.jpg" width="320"
       alt="A forum topic: the user asks for a pipeline diagram, the bot replies with a PNG image, its Mermaid source file and an explanation">
  <br>
  <em>Files Claude puts into the outbox arrive in the chat: here a diagram and its Mermaid source.</em>
</p>

## Working out a task

Before an epic exists, the author and Claude in the `pm` mode work out the task: a design draft, a
cold critique, verification of the findings, editing and a scope check of the series, and only then
the issues. A gate refuses to create issues until the required stages ran. The stages, the built-in
agents, the pipeline config and the gate are in [TASKS.md](TASKS.md).

## Epics

An epic is an author-approved set of GitHub tasks with an execution order; the `Orchestrator` drives
the tasks to completion, independent ones in parallel. The stages of a run, the dependency graph, the
plan format, the `/epic` commands, the status card and the merge and release gates are in
[EPICS.md](EPICS.md).

<p align="center">
  <img src="docs/assets/screenshot-epic.jpg" width="320"
       alt="The epic card in a forum topic: eight tasks with their state — merged, in review, CI is running, waiting for other tasks — and the last journal entry">
  <br>
  <em>The epic card is one message the bot keeps up to date: each task's state, what it waits for, and the last journal entry.</em>
</p>

## Standalone coder

Besides epics, the Bot can implement a single GitHub issue on its own: a standalone coder lane that
picks up issues labelled `coder:do-it` in the repositories you allowlist, implements them in an
isolated worktree and publishes the result as a pull request. It needs no org, branch protection,
ruleset, team or separate OS user. The minimal setup splits the knobs into three tiers:

- **Required to start the processes** — `BOT_TOKEN` and `REPO_PATH`; for the worker,
  `CODER_GIT_USER_NAME` + `CODER_GIT_USER_EMAIL`; and `CODER_INTAKE_AUTHOR` when `REPOSITORY_EXECUTORS`
  routes a repository to `:coder` — without it the Bot exits at startup with `fatal error:
  CODER_INTAKE_AUTHOR is required when a repository is routed to coder.` The Bot's `gh` login is a lazy
  dependency: the Bot starts without it and fails only on its first GitHub call.
- **Required to enable the controller pass** — `REPOSITORY_EXECUTORS` (at least one `:coder` entry),
  `CODER_GITHUB_LOGIN` + `CODER_GITHUB_TOKEN`, and `CODER_REVIEWER_GITHUB_LOGIN` +
  `CODER_REVIEWER_GITHUB_TOKEN` (may be your own account; only coder and reviewer must differ). Missing
  credentials or an empty `CODER_INTAKE_AUTHOR` log `warning: coder controller pass disabled` and keep
  the Bot running — only the controller pass (publication, CI, review) is off; intake still starts.
  The GitHub identity and read-access checks (distinct actor logins, repository probes) run lazily on
  the first pass, not at startup: a transient GitHub outage makes the pass skip with a single warning
  and retry with backoff until GitHub answers, while a definitive refusal (a bad token, a lost
  repository, or equal coder/reviewer logins) hard-disables the pass with a single log.
- **Optional** — a separate reviewer account, the blocking review gate (branch protection / ruleset /
  team), a separate coder OS user, resource limits, `CODER_BASE_BRANCH` (default `master`) and
  `CODER_STATE_DIR`.

The coder client also exposes three `eyes` reaction methods — `reactToIssue` (an issue),
`reactToReviewComment` (an inline review comment) and `reactToIssueComment` (an issue comment) — routed
to the coder identity only. When intake admits an issue it reacts 👀 on the issue (best-effort; skipped
when the coder credential is absent), so the author can see the pickup before any commit or pull request
lands. A trusted `@coder` mention in an issue comment on a coder pull request is acknowledged with a
single 👀 reaction, never a text reply.

**Restarting.** `/restart` (and `bin/ctl.sh restart`) restarts the Bot only. The coder worker
(`bin/coder-worker.php`) runs as a separate unit, copied from the disabled-by-default
`workspace-assistant-coder.service.dist` template. The worker process reads its settings once at
startup, so restart it to pick up new code or a change to `coder.env` (or the unit's `Environment=`).
The secret-guard and pre-push hooks re-read `coder.env` on every engine run, so `SECRET_ENV_FILES`
and `SECRET_SCAN_EXCLUDE` take effect without a restart. `php bin/coder-status.php [--state-dir=<dir>]`
prints a read-only report of the coder store (workers, per-job state/progress/lease, counts, terminal
jobs) without writing to it or leaving `-wal`/`-shm` side files — it never creates a missing store or
applies a pending migration, and an idle worker's process liveness is not decidable from the store.
The same report is available in the chat as `/coder_status`.

**Permission model.** The worker runs under a dedicated OS identity — a dedicated worker user, a member
of a shared group — with the coder worktrees and the shared `.git` setgid to that group, so the worker
can read/write the repository metadata without owning the repository. A stray `chown`/`chmod`/`chgrp`
on `.git` would corrupt that metadata and block your own pull, so `GitMetadataGuard` denies any engine
shell command that names `.git` (or a path under it) as the target of one of those commands, on every
engine run (the assistant's runs and the coder worker's alike). Repairing an already-broken
`.git/objects` ownership is the author's job, and after a manual re-init you must re-grant the worker's
access (the shared group with group read/write and the setgid bit on `.git` and its contents) before
the next job — see [INSTALL.md](INSTALL.md#standalone-coder-worker).

The full `.env` keys, the controller-pass disable behaviour and the GitHub gotchas of the optional
review gate (fine-grained PAT limits, a ruleset's "Required reviewers" accepting only teams, and what
makes a review blocking) are in [INSTALL.md](INSTALL.md#minimal-coder-setup-quick-start) and
[.claude-docs/coder.md](.claude-docs/coder.md).

## Languages

The bot interface comes in 13 languages:

| Code | Language              | Support    |
|------|-----------------------|------------|
| `en` | English               | maintained |
| `ru` | Russian               | maintained |
| `de` | German                | machine    |
| `es` | Spanish               | machine    |
| `fr` | French                | machine    |
| `hi` | Hindi                 | machine    |
| `ja` | Japanese              | machine    |
| `kk` | Kazakh (Cyrillic)     | machine    |
| `ko` | Korean                | machine    |
| `pt` | Portuguese (Brazil)   | machine    |
| `uk` | Ukrainian             | machine    |
| `uz` | Uzbek (Latin)         | machine    |
| `zh` | Chinese (Simplified)  | machine    |

Only English and Russian are actively maintained by the project. The other locales are automatic
(machine) translations, provided as is: they can contain wrong or awkward strings. If you meet one, open
an issue or send a PR that changes one `resources/locales/<code>.json` and nothing else.

We are ready to extend the list of maintained languages, or add new ones, if there is demand: open an
issue and tell us which language you need.

`BOT_LOCALE` sets the interface language of the bot; `/lang` sets, per user, the language of Claude's
replies in the chat. Own locale files and the locale file format are in
[INSTALL.md](INSTALL.md#interface-language).

## Security

The bot is built for a **trusted managed repository and a trusted, short whitelist of users**. Treat it like a
remote shell for everyone in `ALLOWED_USER_IDS`.

- The whitelist `ALLOWED_USER_IDS` is the only authentication; protect those Telegram accounts.
- Arguments to the CLI and git are passed as arrays through `proc_open`, so there is no shell injection.
- `.env` and `state/` are in `.gitignore`.
- **`--dangerously-skip-permissions` is the default** of `CLAUDE_EXTRA_ARGS`. Claude can run any command
  as the bot's system user and use that user's `gh` token and git credentials. Content Claude reads
  (files, issues, PR text) can steer it too (prompt injection).
- **With `ENGINE=opencode` the same holds by construction**: OpenCode runs with `--auto` unconditionally,
  so every run is approved automatically and no `OPENCODE_EXTRA_ARGS` value makes it stricter.
- **With `ENGINE=kimi` the same holds by construction as well**: `kimi -p` runs under `auto` permission, so
  every run is approved automatically except for what the `[[permission.rules]]` of your Kimi
  configuration deny, and no `KIMI_EXTRA_ARGS` value makes it stricter.
- **With `ENGINE=codex` the same holds by construction as well**: `codex exec` runs under
  `--dangerously-bypass-approvals-and-sandbox`, so every run is approved automatically and no
  `CODEX_EXTRA_ARGS` value makes it stricter.
- With the default `AUTO_COMMIT=1` every successful run is committed and pushed to the current branch
  automatically with no review (see [How it works](#how-it-works)), including edits to persona and
  locale files. With `AUTO_COMMIT=0` nothing is committed or pushed by the bot.

### Secret masking

Everything the bot sends to Telegram is scanned for secrets, and a match is replaced with `[REDACTED]`; the
message is masked and sent, never blocked. The log records that a match was found and its type, never any
part of the value.

- **Known values**, in all their forms (raw, per line, urlencoded, JSON-escaped, base64, base64url,
  HTML-escaped): the values of `.env` and of the process environment whose key name contains `TOKEN`,
  `SECRET`, `PASSWORD`, `PASSWD` or `CREDENTIAL`, or ends with `_KEY` or `_PAT` (`BOT_TOKEN` always), and
  **all** values of every file listed in `SECRET_ENV_FILES`. A value shorter than 12 characters or made of
  one repeated character is not masked. The set is rebuilt when one of these files changes.
- **Shapes**: GitHub (`ghp_`, `github_pat_`), GitLab (`glpat-`), Anthropic and OpenAI-style (`sk-ant-`, `sk-`),
  Slack, AWS access key, Google API key, Telegram bot token, JWT, PEM private key, and the password in
  `scheme://user:password@host`. Obvious placeholders in the password part are not reported: `<word>`, `${word}`,
  `{word}` (letters, spaces, `_`, `-`; no digits), `$NAME`, `%NAME%` (uppercase letters and `_`), only asterisks, and the words `password`, `pass`, `passwd`, `pwd`, `secret`, `token`
  (any case); a placeholder with other characters around it is still reported.
- **Where**: replies, `/verbose` progress lines, captions, `.md` replies and text outbox files (any non-image file
  without a NUL byte in its first 8 KB, whatever its extension); a masked copy is sent, the original file is not changed.

Not masked: incoming messages, binary and image outbox files, logs in `state/`, generic `password=…` strings
and high-entropy strings without a known shape. A secret in a format that is neither in a listed file nor in
the shapes above reaches the chat as it is: list the files that hold your secrets in `SECRET_ENV_FILES`.

To report a vulnerability privately, see [SECURITY.md](SECURITY.md).

### Commit gate

With `AUTO_COMMIT=1` the bot commits and pushes at the end of a run by itself. Before that it scans the added
lines of the staged diff **and** of every commit no remote has yet (`git log -p HEAD --not --remotes`: without a
matching remote branch that is the whole history) with the same detector as the masking above. Binary files are
not scanned. On a finding the gate **blocks, never masks**: the index is reset (the working tree is not touched),
nothing is committed or pushed, and the chat gets the places as `file:line` (or `commit:file:line`) and the type,
never a value, with the "Discard" button.

The bot then stays in a "blocked by secret" state. A dirty tree does not pause the queue in it: reply with what to
do, and that run's prompt carries the findings and the instruction to remove the secret and, if it sits in an
unpushed commit, to rewrite that commit. The gate runs again at the end of the run. The state ends with the next
successful commit or with "Discard".

`SECRET_SCAN_EXCLUDE` lists path globs where shape patterns do not fire (fixtures); known values always do. Not
covered: history that is already pushed and token revocation (manual work for the owner).

Pushes the agent makes itself during a run get a second check: the bot starts the agent process with
`core.hooksPath` pointing at its own `hooks/git/` directory (through
`GIT_CONFIG_COUNT`/`GIT_CONFIG_KEY_*`/`GIT_CONFIG_VALUE_*`), in every run mode, on both engines and in epic runs.
Its `pre-push` hook scans the commits about to be pushed with the same detector and `SECRET_SCAN_EXCLUDE`, fails the
push on a finding (the places and types on stderr, never a value) and then runs the repository's own `pre-push`;
every other hook name there hands over to the repository's own hook. This is a safety net, not a guarantee:
`git push --no-verify` and pushes not made through git bypass it.

### Isolation recipe

1. **Dedicated user without sudo.** Run the bot as its own account that is not in `sudo`/`wheel` and owns
   nothing but the bot, the workspace and the state directory:

   ```bash
   sudo useradd --system --create-home --shell /bin/bash workspace-assistant
   sudo -u workspace-assistant -i   # install the bot, Claude CLI, clone the workspace here
   ```

   Keep SSH keys and credentials of other services out of its home directory.
2. **Narrow `gh` token.** Authenticate `gh` as that user with a fine-grained personal access token (or a
   machine account) limited to the repositories the bot needs and to the minimum permissions: contents
   and pull requests read/write, issues read/write, and nothing about administration, secrets or workflows.
   Use a deploy key or a similarly scoped credential for git.
3. **Contain the process.** Prefer a VM or container, or systemd hardening (`ProtectSystem=strict`,
   `ReadWritePaths=` for the workspace and state, `NoNewPrivileges=true`, `PrivateTmp=true`), and restrict
   outbound network access where possible.
4. **Disable the flag if you can.** Set `CLAUDE_EXTRA_ARGS` to something stricter, for example
   `CLAUDE_EXTRA_ARGS=--permission-mode,acceptEdits` (or an empty value for no extra arguments). Note that in
   non-interactive `-p` mode Claude cannot answer permission prompts, so tools that need approval
   will simply be refused.
5. **Keep the whitelist minimal** and review the commits the bot pushes.

## Development

```bash
composer install      # dev tooling: php-cs-fixer, phpstan, phpunit
composer cs           # fix the code style (@Symfony)
composer cs:check     # check the style without changes
composer stan         # static analysis (phpstan level 8)
composer test         # unit tests (phpunit)
composer test:coverage  # unit tests with a coverage summary and coverage.xml
```

`composer test:coverage` needs a coverage driver enabled in `php.ini` (`pcov.enabled=1`, or Xdebug with
`XDEBUG_MODE=coverage`): `php -d …` passed to `composer` does not reach the PHPUnit process. Where pcov is
installed but disabled, run `php -d pcov.enabled=1 vendor/bin/phpunit --coverage-text --coverage-clover=coverage.xml`.

CI runs `cs:check`, `stan` and `test` on PHP 8.4 and 8.5 on every push to `master` and on every pull
request; the 8.5 job runs the tests with coverage, shows the
summary (lines, methods) on the run page and keeps `coverage.xml` as the `coverage` artifact for 14 days.

## Contributing

Pull requests are welcome; the rules are in [CONTRIBUTING.md](CONTRIBUTING.md).

## License

Released under the [MIT License](LICENSE).

Third-party interfaces, marks and content (including chat avatars) shown in the screenshots in `docs/assets/` belong to their respective owners and are not covered by the MIT License. `docs/assets/hero.jpg` was generated with Midjourney and is not covered by the MIT License. Claude is a trademark of Anthropic, PBC; Telegram, GitHub and other names mentioned are trademarks of their respective owners. This project is not affiliated with or endorsed by them.
