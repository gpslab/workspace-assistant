# AGENTS.md — Workspace Assistant

A Telegram bot: it takes messages, runs them through the engine CLI in the context of a git repository
(the **managed repository**) and (unless `AUTO_COMMIT=0`) commits/pushes the changes automatically. Usage and commands are in
[README.md](README.md), installation and configuration in [INSTALL.md](INSTALL.md), working out a task
in [TASKS.md](TASKS.md), the epic reference in [EPICS.md](EPICS.md).

## Agent docs (.claude-docs/)

Start with [index.md](.claude-docs/index.md), the routing table.

| File                                                       | When to read                                                                  |
|------------------------------------------------------------|-------------------------------------------------------------------------------|
| [PROMPTS.md](PROMPTS.md)                                   | The prompt files, how a run's prompt is assembled, how to override them      |
| [.claude-docs/index.md](.claude-docs/index.md)             | Not sure where to look: routing table and code map                            |
| [.claude-docs/internals.md](.claude-docs/internals.md)     | How the bot works: components, message flow, state, timeouts, configuration   |
| [.claude-docs/operations.md](.claude-docs/operations.md)   | Running the bot: one-instance rule (409), git auth, `gh`, "the bot hangs"     |
| [.claude-docs/gotchas.md](.claude-docs/gotchas.md)         | Editing code and afraid to break something that looks odd but is intentional  |
| [.claude-docs/glossary.md](.claude-docs/glossary.md)       | Unfamiliar term, or unsure about entity names (Bot, Orchestrator, epic)       |
| [.claude-docs/context.md](.claude-docs/context.md)         | Who calls the bot, the threat model, deliberate design decisions              |

## Commands

```bash
composer test       # phpunit
composer stan       # phpstan
composer cs:check   # php-cs-fixer (check); composer cs fixes
php bin/bot.php     # run the bot (daemonizing: bin/ctl.sh or a service manager)
```

## PHP version

**Minimum PHP 8.4, production reference 8.5**: `composer.json` requires `"php": ">=8.4"`, CI
(`.github/workflows/ci.yml`) runs a matrix of 8.4 and 8.5, and PHPStan checks against 8.4
(`phpVersion: 80400` in `phpstan.dist.neon`), so a function or class newer than 8.4 fails `composer stan`
even on 8.5. If the supported version changes, `composer.json`, `composer.lock`, CI, PHPStan, the
reviewer prompt in `claude-review.yml`, the landing page `docs/index.html` and this section move
together.

## Boundaries

### MUST
- Target PHP **>=8.4**: no API or syntax newer than 8.4.
- Before committing: green `composer cs:check` and `composer stan`, plus the tests that cover the
  changed code (`vendor/bin/phpunit tests/SomeTest.php` or a directory such as `tests/Coder`).
  Do not run the full `composer test` suite in an agent run: it takes ten minutes or more and CI
  runs it on every PR. Never re-run the full suite to tell your failures from pre-existing ones.
  Tests that fail only because of the runner environment (provider variables such as
  `ANTHROPIC_BASE_URL`, a relocated `TMPDIR`) are not yours: do not chase them, mention them in the
  PR summary instead.
- **Code, comments and documentation are written in English.** The project is published as the
  open-source package `gpslab/workspace-assistant` (MIT). New and changed text is English right away.
- Call the repository the bot manages the **managed repository** (not "workspace", "target repo");
  the project is **Workspace Assistant**.
- Use the glossary terms: `epic` (a series of tasks), `Orchestrator` (drives one epic), `Bot` (the main loop).
- A change of the prompt assembly, a new `prompts/**/*.md.dist` or a new, renamed or removed placeholder
  updates [PROMPTS.md](PROMPTS.md) in the same PR.
- `git pull` before starting any edits: this repository receives direct pushes from independent runs,
  so a stale checkout means editing outdated code and a rejected push (see
  [gotchas.md](.claude-docs/gotchas.md)).
- `docs/index.html` is the landing page (GitHub Pages, branch `master`, folder `/docs`). A PR that
  changes a fact the page states (features, requirements, pipeline, GitHub/GitLab support, the list of
  built-in locales) updates the page in the same PR. The page presents only the main path: it does not
  mention `AUTO_COMMIT=0` and carries no security warning; both stay in README on purpose. Images live
  in `docs/assets/`.
- Docs describe only current rules: no history, incidents or dates, no host, path or user names of any
  particular deployment.

### MUST NOT
- Build a shell command line from user input; pass argument arrays to `proc_open`.
- Weaken the `ALLOWED_USER_IDS` check or add a blocking external call without a timeout.
- Edit `.github/workflows/` or `composer.lock` as a side effect of another task.

## PR review

Every PR gets an automatic AI review via `.github/workflows/claude-review.yml` (repository secret
`CLAUDE_CODE_OAUTH_TOKEN`). Drafts are not reviewed: the run starts on `ready_for_review`, on `opened`
for a non-draft and on `reopened`; to re-review, reopen or mark ready instead of pushing a new commit.
