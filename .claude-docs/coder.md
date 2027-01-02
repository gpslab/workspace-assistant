# Standalone coder intake and storage

`GpsLab\WorkspaceAssistant\Coder\Store` is the durable storage and lease dispatcher for standalone
coder jobs. Its default file is `coder-state/coder.sqlite` in a dedicated, group-writable `02770`
`CODER_STATE_DIR` outside `STATE_DIR` (so SQLite's WAL `-wal`/`-shm` sidecars can be created by any
member of the coder group without traversing into the bot state); the Bot's `Database` continues to
use `state/state.sqlite` in the owner-only (`0700`) `STATE_DIR`. Each `Store` instance owns a PDO
connection, enables WAL, foreign keys and a busy timeout, and can reconnect after `disconnect()`.
There is no shared or static connection.

## Minimal setup (quick start)

The standalone coder's knobs split into three tiers; everything else is optional hardening.

**Required to start the processes.** The Bot needs `BOT_TOKEN` and `REPO_PATH`; the worker needs
`CODER_GIT_USER_NAME` + `CODER_GIT_USER_EMAIL` (`Coder\Config::fromEnv()` requires both). The Bot's
`gh` authorised login is a lazy dependency, not a startup check: the Bot starts without it and fails
only on its first GitHub call. `CODER_INTAKE_AUTHOR` is also a startup requirement when
`REPOSITORY_EXECUTORS` routes a repository to `:coder`: `Config::fromEnv()` builds `IntakeConfig`, whose
constructor throws when a coder route has no author, so the Bot exits with `fatal error:
CODER_INTAKE_AUTHOR is required when a repository is routed to coder.`

**Required to enable the controller pass.** These wire the publication, lifecycle, CI and trusted-review
controllers. Missing `CODER_GITHUB_*`/`CODER_REVIEWER_GITHUB_*` credentials or an empty
`CODER_INTAKE_AUTHOR` log `warning: coder controller pass disabled` and keep the Bot running — only the
controller pass is off; intake still starts and keeps creating jobs. The GitHub identity and read-access
checks (distinct coder/reviewer logins, repository probes) run lazily on the first pass rather than at
startup, so a transient GitHub outage makes the pass skip with a single warning and retry with backoff
until GitHub answers, while a definitive refusal (a bad token, a lost repository, or equal
coder/reviewer logins) hard-disables the pass with a single log:

- `REPOSITORY_EXECUTORS` — at least one `owner/repository:coder` entry; empty (the default) disables
  the controller pass (`Coder\ControllerDriver::fromEnv()` returns `null`).
- `CODER_GITHUB_LOGIN` + `CODER_GITHUB_TOKEN` — the coder identity.
- `CODER_REVIEWER_GITHUB_LOGIN` + `CODER_REVIEWER_GITHUB_TOKEN` — the reviewer identity. It may be your
  own account; only the coder and reviewer logins must differ from each other. When the reviewer login
  equals `CODER_INTAKE_AUTHOR`, the review engine keeps the Bot's identity instead of the reviewer
  credential, so a prompt-injected review cannot approve issue intake (see Explicit intake).

No GitHub org, no branch protection, no ruleset, no team and no separate OS user is required.

**Optional.** A separate reviewer account (role separation); the blocking review gate (branch
protection / ruleset / team); a separate coder OS user; resource limits (`CODER_RESOURCE_*`);
`CODER_BASE_BRANCH` (default `master` — override for a `main`-default repository); and
`CODER_STATE_DIR` (default `dirname(<stateDir>)/coder-state`).

**Restarting.** `/restart` (and `bin/ctl.sh restart`) restarts the Bot only. The coder worker
(`bin/coder-worker.php`) runs as a separate unit, copied from the disabled-by-default
`workspace-assistant-coder.service.dist` template. The worker process reads its settings once at
startup, so restart it to pick up new code or a change to `coder.env` (or the unit's `Environment=`).
The secret-guard and pre-push hooks re-read `coder.env` on every engine run, so `SECRET_ENV_FILES`
and `SECRET_SCAN_EXCLUDE` take effect without a restart. Because the controller pass (`ControllerDriver`)
runs in the Bot while the worker-slot release runs in `Store::transition()` inside the worker, an
upgrade must restart both processes with the Bot first (or together with the worker): an older Bot
still reads the worker slot (`worker_id`) and, once the new worker has released it to `NULL`, resolves
the controller lease against id `0`, so the publish gate fails and the job is refused after the retry
ceiling. The new Bot reads `controller_worker_id` and is safe against an older worker that still holds
the slot.

GitHub gotchas, relevant only to the optional hardening above:

- A fine-grained PAT cannot write to an organisation repository unless the organisation opts in, and a
  fine-grained PAT is bound to one owner while a classic PAT works across the Bot's organisations — for
  organisation repositories use a classic PAT with the `repo` scope.
- A ruleset's "Required reviewers" accepts only **teams**, not individual users, which is why
  searching for a user finds nothing.
- "Restrict who can dismiss" accepts users and teams and is a different control from "Required
  reviewers".
- A review is blocking (green) only when the reviewer is required (a team in the ruleset or a
  CODEOWNERS entry); otherwise it is non-blocking (grey) and `Request changes` does not gate the merge.

## Explicit intake

`Coder\IntakeController`, composed into `Bot`, is the only standalone polling component. With the
default empty `REPOSITORY_EXECUTORS` map it is not wired, performs no request and starts no worker.
The map assigns each listed repository exactly one executor, `coder`; the
`coder` entries form the intake allowlist. Duplicate assignments and unknown executors fail
configuration validation. This map is the standalone-intake allowlist only: it is not used to route
epics (an epic task in a coder-routed repository is dispatched through a `source=epic` coder job,
gated by `CODER_MULTI_REPO_READY`).

A scheduled `poll()` examines only open issues in coder-routed repositories through read-only issue,
issue-event and GraphQL content-metadata APIs. An issue is admitted only when its current
`coder:do-it` label is proven by a latest `labeled` event from `CODER_INTAKE_AUTHOR`, a separately
configured trusted human login. GitHub also touches the issue's generic `updated_at` when applying
that label, so intake instead compares the event's `created_at` with the content-specific
`lastEditedAt`. Original content has no edit timestamp and is admissible; otherwise the content edit
must be strictly earlier than approval. Equal content-edit and approval timestamps fail closed
because GitHub's one-second resolution cannot order a same-second edit and approval. This binds
approval to the title and body current at the trusted label event. A later edit, missing or malformed
approval or content-edit metadata, a label by itself, comments, arbitrary issues and unlisted
repositories create no instruction: a fresh trusted label at an unambiguously later time is required
after such an edit. The immutable label-event id is part of the
`(repository, event_key)` intake identity. `Store::enqueueIntake()` records that identity and creates
the queued job in one immediate transaction, so a repeated or concurrent event returns without
another job. The same transaction also checks for an active `(repository, issue_number)` job before
inserting, so distinct re-label events cannot create concurrent jobs for one issue.

The controller owns both durable cursors in `coder-state/coder.sqlite`: the last examined issue number in
each repository's server-filtered, creation-ordered scan and the repository starting the next
round-robin pass. Passes normally resume from page one and skip only issue identities at or before
the issue cursor, so closing an earlier issue cannot shift a numeric offset past new work. When the
page cap contains only already-cursored records, the next page is retained for the following pass;
examining new work returns the durable scan to page one. This bounds each pass without permanently
starving candidates beyond the cap. Reaching the end resets the cursor to consider older re-labelled
issues. `Coder\Worker` only consumes leased jobs and never polls GitHub.
`CODER_INTAKE_POLL_SECONDS`, `CODER_INTAKE_TICK_BUDGET`, `CODER_INTAKE_WORK_BUDGET` and
`CODER_INTAKE_REQUEST_TIMEOUT` bound the pass. A repository failure is logged as a warning with its
cursor retained and isolated; a slow or full event page fails closed. Intake adds no GitHub write and
no production worker start.

When a task in a coder-routed repository becomes ready and `CODER_MULTI_REPO_READY` is on,
`Epic\Orchestrator` first enqueues a durable `source=epic` `coder_jobs` row (branch
`coder/issue-{N}`, diagnostics carrying the epic slug and task) and only then applies `coder:do-it` and
`coder:in-progress` itself. The enqueue is idempotent on the active epic job, and the order is
load-bearing: by the time intake polls the labelled issue, the epic job already exists, so intake
enqueues no duplicate `standalone` job. Intake skips any issue whose latest job is `source=epic` — a
source invariant, not an author gate — because the orchestrator applies the labels under the bot's own
`gh` identity, which coincides with `CODER_INTAKE_AUTHOR`; the exclusion holds even after the epic job
has ended, so a terminal epic job is never turned into a standalone retry. The controller publishes the
epic job's draft pull request with the same push + draft-PR primitive as standalone, but with no
`coder:*` label change, no comment and no `waiting_ci_review` transition — `ControllerDriver::controllerJobs()`
excludes `source=epic` jobs, so the standalone CI/review/terminal lifecycle never runs on them, and the
job stays in `awaiting_action` until the orchestrator terminates it. The orchestrator is the only actor
that adds/removes `coder:*` labels on the epic issue: it set `coder:do-it` + `coder:in-progress` at
enqueue, and it removes `coder:in-progress` when it sees the PR (`prState != NO_PR`), which is what lets
the merge gate pass. While
`CODER_MULTI_REPO_READY` is off (the default), the orchestrator keeps the loud stop: it blocks the
task with a clear reason and applies no labels, so a partial deploy neither spawns jobs the
single-repository worker cannot yet run nor labels an issue into duplicate ownership.

**Label migration.** The four `openronin:*` machine labels were renamed to `coder:*` (`do-it`,
`in-progress`, `awaiting-answer`, `awaiting-action`). When deploying this change, rename those labels
on GitHub and re-attach them to every open issue and pull request — including active coder jobs still
`running`/`queued` in `coder-state` — in the same window as the bot restart: otherwise intake queries
`labels=coder%3Ado-it` and silently drops every in-flight `openronin:do-it` issue. Upgrading from a version
that used the `openronin:*` names: comments and reviews posted with the old `openronin:*` markers are no
longer recognized (let in-flight jobs finish first); `REPOSITORY_EXECUTORS` accepts only `coder`, so
replace any `:Openronin` entry before restarting or startup fails; `OPENRONIN_LOGINS` is read as a
deprecated alias of `CODER_LOGINS`.

## Migrations and identities

Numbered migrations run in ascending order inside an immediate transaction and are recorded in
`coder_schema_migrations`. Opening an up-to-date store is safe. Jobs and workers are collections with
stable integer ids. Job rows retain repository, issue and pull-request numbers, branch, worktree,
session id, current head, diagnostics, progress, errors, retry/dispute counters, cancellation and
lease history. The generic `job()`/`jobs()` read model omits worker and controller lease tokens; only
`assign()` returns a newly issued worker token to its owner. Processed intake keys are unique per
repository; retry and dispute records are separate rows and never implicitly change job state. A
`retry_after` column records the moment a limit-parked job may next be assigned; `assign()` skips it
until then. Durable Telegram notification requests live in the separate `coder_notifications` table
(never a `coder_job_events` kind, whose CHECK stays `('retry','dispute')`).
Failure notifications are unique per job and kind. A standalone finding fix that returns without a
commit on its requested head queues a localized reminder in the same transaction that consumes
`local_commit`. Its key is repository, PR, head and sorted distinct finding IDs from that run,
not retained review diagnostics. Delivery retries reuse the record. An operator resume drops pending reminders but keeps delivered keys.

## Lifecycle and leases

The durable states are `queued`, `starting`, `running`, `reconciling`, `waiting_ci_review`,
`awaiting_action`, `cancelled`, `failed` and `done`.

- `assign()` alone moves `queued` to `starting`, selecting one job and one free worker in one
  immediate transaction. A worker can own only one active job, and a job has only one current lease.
- A current worker can move `starting` to `running`, `reconciling`, `waiting_ci_review` or
  `awaiting_action`.
- `running` can move to `reconciling`, `waiting_ci_review` or `awaiting_action`.
- `reconciling` can move to `running`, `waiting_ci_review` or `awaiting_action` while its lease is
  valid. After lease expiry it has no owner and only `requeue()` can return it to `queued`.
- `waiting_ci_review` can move to `running`, `reconciling` or `awaiting_action`.
- `awaiting_action` can move to `starting`, `running`, `reconciling` or `waiting_ci_review`.
- Any non-terminal job can become `cancelled`. The current lease holder can record `done` or `failed`.

Heartbeats, context updates, transitions and completion require the matching worker id and lease
token and reject an expired lease. Expiry is handled by `reconcileExpiredLeases()`, which releases
worker capacity and leaves the job in `reconciling`; only explicit `requeue()` permits a new
assignment with a new token and an incremented lease generation. When the worker records a local
publication request and moves to `awaiting_action`, it also establishes durable controller ownership:
a fresh controller token and expiry, distinct from the worker lease, that the worker never receives.
The controller reads its own token through a dedicated storage path; the general `job()`/`jobs()` read
model never exposes it. Worker recovery never releases or requeues a controller-owned job —
`waiting_ci_review` and `awaiting_action` holding a local publication request keep their controller
token, so the token does not rotate. The same establish boundary releases the worker slot: `worker_id`
and the worker lease are cleared and the worker's `active_job_id` is dropped, so the worker is free to
lease the next queued job while the controller drives publication, CI, review and the terminal
transition through the preserved controller identity. A released job has `worker_id = NULL` and
`lease_expires_at = NULL`, so worker recovery cannot pick it up. The controller can renew its lease, and after
expiry reclaim it; only the controller can do so, never worker recovery. Renewing the controller
lease is the responsibility of the controller driver, which calls `Store::renewControllerLease()`
before a gated write once the lease has expired; the publication controller reads the token but does
not renew it, so an expired controller lease still fails closed until the driver reclaims it.
Publication, pull-request
binding, the final `waiting_ci_review` transition, readiness, response and label operations are
authorized by the controller lease; terminal label cleanup, branch deletion, author cancellation and
terminal release accept the same controller identity. A job with neither a publication request nor a
PR keeps the original crash reconciliation and requeue. Terminal states never return to assignment,
except via the `resumeJob()` maintainer override (`Store::resumeJob()`, invoked by `bin/coder-resume.php`).

A worker's local commit is not `done`. The worker persists a `PublicationRequest`, moves to
`awaiting_action` and returns the worker id, lease generation and lease token only in the in-memory
hand-off. The token is excluded from the diagnostic array. `done` is reserved for a merged pull
request; local execution alone never reaches it.

## Worker pool and concurrency limits

The standalone worker command (`bin/coder-worker.php`) is a configurable pool. `CODER_WORKERS`
(default `1`) is the number of worker processes the command forks; each worker owns a distinct,
slot-scoped instance lock and persisted identity (slot 1 keeps the historical `coder-worker.lock` /
`coder-worker.id` files; further slots use `coder-worker-<slot>` files) and runs its own
`WorkerRunner` loop against the shared durable store. Each worker keeps the one-active-job and
one-active-PR invariants: the unique indexes on `coder_jobs(worker_id)` and
`coder_jobs(worker_id, pull_request_number)` still hold, so no worker ever runs two engines or two
pull requests at once. After forking, every child reconnects its own PDO connection (a fork inherits
the parent's connection, which must never be shared); the parent only forwards `SIGTERM`/`SIGINT` to
its children and aggregates their exit codes. Only slot 1 runs the cleanup janitor, keeping the
tmpDir age/size sweeps single-threaded while sibling workers may hold live engine processes.

`Store::assign()` enforces two optional, transactional concurrency limits inside the same immediate
transaction that leases the job, so simultaneous dispatch from independent workers can never
oversubscribe either limit. `CODER_MAX_CONCURRENT_JOBS` caps the number of concurrently running
engine jobs — only the resource-holding `starting` and `running` states, where a worker holds the
slot and an engine is executing — across all repositories; `CODER_MAX_CONCURRENT_JOBS_PER_REPOSITORY`
caps them per repository. `reconciling` (no worker), `waiting_ci_review` and `awaiting_action`
(controller-owned, no worker and no engine) are deliberately excluded, so a PR waiting for review or
a human decision never blocks dispatch. Both limits are empty (unlimited) by default — with one
worker the per-worker capacity is the effective limit — and a non-empty value must be a positive
integer (a typo fails fast, never reads as unlimited). Fix runs re-lease already-active jobs, so they
never change the active count and are not gated by these limits. The limits are a capacity bound,
never a substitute for the resource admission budgets: a worker slot can be free while the global or
per-repository limit still blocks the next assignment.

Waiting CI/review, `awaiting_action`, reconciliation, or a stuck pull request consumes only its own
slot: the publication-request boundary releases the worker slot (`worker_id` cleared, the worker's
`active_job_id` dropped), so a controller-owned job never blocks sibling workers from dispatching.
The per-run worktree, branch, session, cursor, PID/PGID, lease, diagnostics and credential scope stay
job-local; parallel jobs use the named reviewer/coder clients and their independent `selfLogin`
caches, never mutable global `GH_TOKEN`/`GH_CONFIG_DIR` (see "Controller-only GitHub publication").

The repository default remains one worker, an empty intake allowlist, and no worker auto-start.
Production enablement up to three workers belongs only to M3 (a maintainer operation), and this PR
claims no measured production limits.

## Worker check gates

The worker runs two check sets. The targeted implementation checks run inside the engine session
through the worker-owned broker (see "Standalone coder implementation" in
[PROMPTS.md](../PROMPTS.md)): their default is `composer cs:check`, and a job may pin `cs:check`,
`stan` or a targeted `composer test -- --filter=…` through `targeted_checks`. Every targeted check is
a blocking gate — a non-zero exit fails the job.

After the engine finishes, the worker runs the diff-scoped full set itself
(`CheckContract::scopedFull`): `composer cs:check` and `composer stan` for any code change, plus a
diff-scoped `composer test -- --filter=<changed-tests>` when a changed file maps to an existing test.
`cs:check` and `stan` stay blocking in the full set too, but the diff-scoped `composer test` is
**advisory**: it still runs and its result is recorded in `diagnostics.checks.full`, and a non-zero
exit logs a warning, but it does not fail the job. The classification is keyed on the check *source*
(the full set's test record), never on a global `composer test` argv predicate, so a targeted
`composer test` stays blocking. The full CI run on the published PR is the authoritative test gate, and
a red CI already drives a fix run via `CiController` (`regression`).

## Coder engine and web tools

The standalone coder picks its engine from `CODER_ENGINE`, else `ENGINE` in the coder env file, else
claude (see `Coder\Config`). When it runs `ENGINE=opencode`, the coder run disables the two built-in
web tools — `websearch` and `webfetch` — so a headless `--standalone` run can never trigger OpenCode's
interactive "select a web search provider" prompt (which a `--standalone` run cancels as a run-level
`error` and lands the job in `failed` despite the work being done) and so the model cannot call
`webfetch`/`fetch` directly. `disableWebTools` is set only on the opencode params the coder builds
(`Coder\Worker::runner()`), so this is **opencode-only** — the assistant's (bot) chat path keeps
`websearch`/`webfetch`, and a Kimi or Claude coder run is unaffected (their web-search tools are not
disabled). The flag is threaded `EngineRunnerParams` → `EngineRunnerFactory` → `OpencodeRunner` →
`OpencodeConfigRenderer`, and only touches `explicit.json`: it adds `websearch: false` plus a top-level
`permissions` deny `{"action":"webfetch","resource":"*","effect":"deny"}`; `opencode.json` still renders
only `instructions`. Both keys are accepted by OpenCode 2.3.0, and the deny turns a `webfetch`/`fetch`
attempt into a tool-level `Permission denied: webfetch` that does not drop the run (verified in
`tests/fixtures/opencode/run/web-tools-disabled.ndjson`, see internals.md "OpenCode (verified facts)").
The `shell` tool stays available, so this disables the web *tools*, not all outbound network access.

**Codex (opt-in).** The coder worker reads `CODEX_BIN`/`CODEX_MODEL`/`CODEX_HOME` from the coder env;
`CODER_ENGINE=codex` (or `ENGINE=codex`) is honored with no new flag, and the default stays `claude`.
The wired Codex branch has two execution profiles through `EngineRunnerFactory`: the normal worktree run
(secret guard via the native `hooks.json`, web tools disabled, custom agents off, no PM/review hooks) and
the isolated one-shot diagnosis. The diagnosis profile is a fresh `codex exec` in a new empty scratch
directory with no bypass — `--sandbox read-only` plus a generated `config.toml` whose top-level strings
`sandbox_mode = "read-only"` and `approval_policy = "never"` (never `[sandbox]`/`[approval_policy]`
tables), plus the `[features]` toggles `shell_tool = false` and `apps = false`, and nothing is inherited
from the user (no `hooks.json`, no `agents/`, no `sessions/` link). The read-only sandbox blocks
**writes** only; `shell_tool = false` and `apps = false` disable shell and apps (an authenticated smoke
saw no shell or app call with them off). Web search, MCP and collaboration are **accepted and kept
visible**: Codex 0.180.0 has no supported config that removes `web_search`, `mcp_tool_call` or
`collab_tool_call` spawn/wait, so the profile treats them as visible rather than claiming an isolation it
cannot provide. The prompt instructions and `DIAGNOSIS_ENV` do **not** enforce read-only in Codex, and
`CodexRunner` refuses an unverified CLI build identity (the full `x.y.z[-prerelease]` string matched
against `VERIFIED_READONLY_VERSIONS`, which pins `0.180.0`) before any `exec` starts — a failed diagnosis
then stops without retrying through the privileged (bypass) runner. Session ids are marked `codex:` at
the worker/store boundary (`Coder\EngineSession`), passed native to the CLI, never resumed across the
Codex/non-Codex boundary, and cleared on `session_not_found` (`Store::resetSession`). Orphaned per-run
homes are reclaimed by the worker janitor (`CodexRunner::purgeRunHomes`) after the live-owner check, never
following the `auth.json`/`sessions` symlinks into the login home.

## Controller-only GitHub publication

`Coder\Publication\PublicationController` is the only standalone coder GitHub write path. The worker
and engine receive no forge client or write credential. Manual Assistant review remains
engine-mediated with its own per-run reviewer credential; this controller does not take over that
path. Existing epic operations likewise retain their reviewer identity.

`Coder\Github\IdentityRouter` names two clients: reviewer and coder. Branch push/delete, draft pull
request find/create/update, `ready_for_review`, `coder:do-it` / `coder:in-progress` changes
and coder comments always select the coder. Reviewer actions always select the reviewer. Git push and
branch deletion use an explicit HTTPS URL built from the validated repository, never the worktree
`origin`. The coder's git credential is scoped to that exact URL and stored credential helpers are
disabled. Branch deletion uses `git push --force-with-lease` with the expected remote head. Coder
comments begin with the compatibility marker `<!-- coder:bot -->`.

Each `NamedGithubClient` has its own expected login, credential provider and `selfLogin` cache.
`GhCliTransport` supplies `GH_TOKEN` and `GH_CONFIG_DIR` only in the child-process environment; no
identity selection calls `putenv()` or mutates process-global authorization. The coder token's rerun
capability is read from the token itself, never declared in `.env`:
`NamedGithubClient::selfScopes()` calls the `self_scopes` action (`gh api user -i`) and parses the
`x-oauth-scopes` header. `ControllerFactory::fromEnv()` composes the clients and controllers without
performing the identity and read-access validation: the reviewer and coder logins must be distinct (an
account cannot request changes on its own pull request), the human may coincide with either (full role
separation is opt-in, and a warning names the coinciding pair), and both clients must complete
non-mutating repository probes. These checks live in a lazy `StartupValidation` that `ControllerDriver`
runs on the first pass, so composing the lane never touches the network; only an empty
`CODER_INTAKE_AUTHOR` still fails fast at composition. On the first pass a transient self/probe failure
skips the pass with a single warning and retries with backoff (`GithubTransientException`), while a
definitive refusal — a 4xx status or equal reviewer/coder logins — hard-disables the pass with a single
log (`GithubPermanentException`). The probes establish current read access only; they do not claim to
prove every future write permission. Read-only polling explicitly selects the coder client. A
non-fatal probe, resolved lazily by `CiController::rerunCapability()` on first use (after the startup
validation has answered), reads `selfScopes()` and caches a three-state rerun capability — `can` (the
header carries `workflow`), `cannot` (the header is present without `workflow`) or `unknown` (the header
is absent, i.e. a fine-grained PAT, or the probe errored, which is only logged); a failure never disables
the lane. The capability is read once on first use and cached for the process, so a change to the coder
token's scopes is picked up only after a bot restart.

`Coder\Github\IdentityRouter` also names a `REACT` action that, like every other coder write, always
selects the coder client and can never select the reviewer. It backs three coder-only reaction methods on
the coder client: `reactToIssue`, which POSTs `content=eyes` to
`repos/{owner}/{repo}/issues/{n}/reactions`, `reactToReviewComment`, which POSTs `content=eyes` to
`repos/{owner}/{repo}/pulls/comments/{id}/reactions`, and `reactToIssueComment`, which POSTs `content=eyes` to
`repos/{owner}/{repo}/issues/comments/{id}/reactions`. The coder client is built in exactly one place —
`CredentialProviders::coderClient()` — which `ControllerFactory::fromEnv()` and the intake reactor in
`bin/bot.php` reuse; it never builds the reviewer pair. Standalone intake calls `reactToIssue` exactly
when it creates a job, fire-and-forget (a failure is logged, never thrown, and intake proceeds). A
lease-free mention-reaction pass (`Coder\Review\MentionReactor`, next to the `LabelReconciler` pass)
reads each active job's PR issue comments and posts `reactToIssueComment` exactly once per trusted
`@coder` mention, gated by a durable comment-reacted marker written only after the POST succeeds. The
trusted review loop calls `reactToReviewComment`: after `requestFixRun` succeeds for freshly accepted
findings, `ReviewController` reacts 👀 on each new inline review comment
(`sourceType === SOURCE_REVIEW_COMMENT`). The reaction is fire-and-forget and best-effort — a failure is
logged as a warning and never fails the loop — with no durable retry or dedup table, so a comment whose
reaction failed is not retried later. A `changes_requested` review object (`SOURCE_REVIEW`) is never
reacted, and an already-processed comment is never re-reacted. The 👀 is the coder account's own
reaction, so it is a meaningful "took it into work" signal only when the coder account differs from the
comment's author; `human == coder` makes it the author reacting on their own comment, harmless but
meaningless.

Immediately before every push, pull-request operation, readiness change, label operation and coder
comment, the controller rechecks the exact controller lease token and worker, cancellation state, stored and
worktree head SHA and request generation. `DiffGuard` also revalidates a clean worktree and the full
base-to-head patch, including deleted/renamed paths, workflow files, secret content and every
`CODER_PROTECTED_PATHS` glob. A failure emits no write. Terminal label removal and branch deletion
recheck only the lease and request identity locally; branch deletion still requires the expected
remote head. They do not revalidate a worktree or diff that may already have been rejected. The C1b
non-secret git author configuration stays in `Worktree` (worktree-scoped via `extensions.worktreeConfig`,
never the shared `.git/config`) and is not duplicated by publication.

Every action and response has a durable row in `coder_publications`, keyed by repository and an
idempotency key containing job and head, stable across lease generations. A pending or uncertain operation is
reconciled with a GitHub read before any retry. Push and deletion reconcile the branch head; pull
request creation finds the deterministic branch's existing open PR and restores its local association;
labels read current labels; comments carry a hidden response key and reconcile every result page. An
exception after a write marks its outcome uncertain rather than authorizing a blind repeat.

## Controller-side git neutralization

The controller runs `git status`, `diff`, `rev-parse` and `push` in the coder worktree (and remote
branch deletion in the shared managed checkout), and push carries the coder credential in its
environment. The coder engine writes into the shared `.git` and the worktree as the worker's OS user,
so repository configuration there is engine-controlled. `Coder\GitNeutralizer` appends per-invocation
`GIT_CONFIG_KEY_n`/`GIT_CONFIG_VALUE_n` overrides to the child environment (continuing the indexes the
credential entries already occupy) that the diff guard, the push head check, push and remote branch
deletion apply to every such git call; it never changes the shared `ExecutionEnvironment` sanitizer,
which also feeds the engine environment. Key and value stay separate, so a subsection name containing
`=` cannot redirect an override to an unrelated key the way `git -c key=value` (which splits at the
first `=`) would.

Neutralized keys, and why:

- `core.hooksPath` — pointed at a guaranteed-empty directory, disabling repository-local hooks
  (`pre-push`, `pre-commit`, `post-checkout`, …) for the invocation.
- `core.fsmonitor` and `core.fsmonitorHookPath` — disabled so `git status`/`diff` cannot run a planted
  filesystem-monitor command.
- `filter.<driver>.clean`, `filter.<driver>.smudge`, `filter.<driver>.process` — for every configured
  driver (driver names are read with `git config --get-regexp`, which executes nothing) the three
  commands are overridden to empty, so a planted clean filter with a matching `.gitattributes` entry
  cannot run.
- `core.pager` — disabled so a pager command cannot run.
- `core.sshCommand` — disabled so a custom ssh command cannot run (push uses an explicit HTTPS URL).
- `core.askPass` and `credential.helper` — disabled (command-shaped credential helpers); these are also
  already set by the environment sanitizer, this is defense in depth.
- `diff.external` — disabled; external diff/textconv drivers are additionally disabled by the
  `--no-ext-diff`/`--no-textconv` flags the diff guard and commit already pass.
- `url.<name>.insteadOf` and `url.<name>.pushInsteadOf` — for every configured subsection, overridden
  to empty so a planted URL rewrite cannot redirect the credential-bearing push.
- `http.proxy` and `http.sslVerify` — the generic keys are overridden (proxy disabled, TLS verification
  forced on) so an operator's global/system proxy or TLS setting cannot weaken the push.

For the network-bearing subcommands (push and remote branch deletion) the neutralizer also fails
closed when the repository's own configuration holds any `http.*` key. A URL-scoped
`http.<url>.<key>` wins over the generic `http.proxy`/`http.sslVerify` overrides, and some `http.*`
keys (the multivalued `http.curloptResolve`) cannot be reliably disabled with a single empty value, so
the only safe response is to refuse the push. The `--local` and `--worktree` scopes together cover the
two engine-controlled files (the shared `.git/config` and the linked worktree's `config.worktree`);
global and system http configuration is the operator's own and is not refused.

Each invocation also passes `safe.directory` for the exact directory the command runs in, because the
push path ignores the global git configuration (`GIT_CONFIG_GLOBAL=/dev/null`), so a per-user
`safe.directory` setting would not reach it. Aliases (`alias.*`) do not apply to the built-in
subcommands used.

The coder git identity is worktree-scoped: `Worktree` sets `extensions.worktreeConfig` once in the
shared `.git/config` (a persistent change to the managed repository configuration that takes effect
for the whole repository) and writes `user.name`/`user.email` with `git config --worktree`, which lands
in the linked worktree's own `config.worktree`, never the shared config. The identity is set before the
first local commit and commits are never rewritten; the local-commit author check reads `--worktree`
and the C1b author guarantee for first and resumed local commits is unchanged. To upgrade deployments
that ran an older version, `prepare()` removes a coder identity left in the shared `.git/config` by
the pre-`extensions.worktreeConfig` `git config --local` writes, but only when the stored name or email
exactly matches the coder identity, so an operator's own shared identity is never touched.

Every standalone coder commit subject uses one fixed grammar, `#<N>: <description>`, where `<N>` is the
job's issue number. The intake prompt (`Coder\IntakeController`) and the fix-run prompt
(`Coder\FixRunPrompt`) both instruct the engine to commit each change with the subject
`#<N>: <short description of what this commit does>`, injecting the issue number into the prompt, so the
prompt text and the worker-side gate share the exact same grammar with no "equivalent convention".
`Worktree::commit()` no longer writes the opaque `Coder job <N>` subject. When the engine left its
changes uncommitted, the worker commits them with a deterministic subject built from the run goal, never
from a diff summary: `#<N>: implement` for an intake run, `#<N>: fix <check>` for a fix run targeting a
CI check, or `#<N>: address findings <ids>` for a fix run targeting review findings. `Worktree::reconcile()`
extends the per-commit author check with a fail-closed subject gate: every commit in `baseHead..HEAD`
must start with `#<N>:` for the job's issue number, and a missing prefix or a wrong number fails the job
with no amend, rebase or filter-branch. A job created before this grammar shipped carries the worker's
legacy `Coder job <jobId>` subject on its branch, and a fix run or recovery keeps that commit in
`baseHead..HEAD`, so `reconcile()` also accepts the exact legacy `Coder job <jobId>` subject (author
still gated); new commits always use the `#<N>: <description>` grammar. A merge commit (more than one
parent, read from `%P`) is exempt from the subject gate — the engine's `git merge` carries the default
"Merge …" subject — but its author and `Co-authored-by` trailers are still gated; the foreign base
commits the merge brought in are excluded by the base-head advancement, never by this check. Only the
issue-number prefix is gated; description quality is instructed through the prompt and never checked, and
the worker never generates a description from the diff.

Commit co-authorship is configured the same worktree-scoped way. `Coder\Config` reads the
comma-separated `CODER_COMMIT_TRAILERS` list of `Name <email>` entries (default empty, disabled) and
passes it to `Worktree`. When non-empty, `Worktree::prepare()` creates a coder hooks directory outside
the managed repository containing a `prepare-commit-msg` hook plus a trailer data file (one full
`Co-authored-by: <entry>` line per entry — the key is prefixed by the hook, never typed by the
operator), and sets worktree-scoped `core.hooksPath` to that directory, so the main checkout's commits
are unaffected. The hook appends the trailers to every commit made in the worktree — the worker's own
`#<N>: <description>` commit and the engine's commits alike — reading each data-file line verbatim and
passing it as a single `--trailer` argument to `git interpret-trailers --if-exists addIfDifferent
--if-missing add`, never eval'd, so shell metacharacters land verbatim and are not executed.
Enforcement is fail-closed with no history rewrite: `Worktree::reconcile()` extends the per-commit
author check to require every commit in `baseHead..HEAD` to carry each configured `Co-authored-by`
trailer, and `commit()` re-installs the hook immediately before committing (the full-check phase runs
repository scripts that can unset `core.hooksPath` or rewrite the hook directory), asserts that the
worktree-scoped `core.hooksPath` stuck, and verifies the worker's own `#<N>: <description>` commit carries
the trailers too. A commit missing one fails the job instead of publishing an unattributed commit.

A worktree-scoped `core.hooksPath` *replaces* hook lookup for that worktree, so while trailers are
configured the coder worktree runs only this hook: repository-local hooks (`.git/hooks/*`) and a
shared `core.hooksPath` (for example Git LFS `pre-push`) are not run for coder commits. This matches
the controller-side neutralization of engine-controlled repository hooks (see
"Controller-side git neutralization"). When the trailer list is empty, `prepare()` unsets the
worktree-scoped `core.hooksPath` and removes the hook directory, so a worktree prepared while the
feature was enabled stops appending trailers once the operator turns it off.

These measures reduce but do not replace OS-user separation and file-permission boundaries, which M1
verifies.

## `.git` ownership guard and the worker permission model

The coder worker runs under a dedicated OS permission model, never the author's account: a dedicated
worker OS user, a member of a shared group, with the coder worktrees and the shared `.git` directory
the linked worktrees point into setgid to that shared group. Every file and directory the worker
creates inside them is group-owned by the shared group and stays readable and writable by both the
author and the worker. The author owns the repository working tree; the shared group is what grants the
worker read/write access to the shared `.git` metadata without making the worker the repository's
owner. The concrete user and group names are an operator choice (an M1 deployment operation), never a
package default.

A stray `chown`, `chmod` or `chgrp` on the shared `.git` (or any path under it) corrupts that metadata
and blocks the author's own pull, and a manual `git init` re-run then "fixes" it by dropping the
worker's group access again, repeating the cycle. `Coder\GitMetadataGuard` prevents the command instead
of repairing its damage: it runs after the secret guard on every engine shell call, on every engine —
the OpenCode plugin and the Claude PreToolUse hook both start `bin/secret-guard-hook.php`, the Kimi
shim starts `bin/kimi-hook.php` — so it applies to the assistant's own runs and the coder worker's runs
alike, not only to coder jobs. It denies a command that names `.git` (or a path under it) as the target
of `chown`, `chmod` or `chgrp`, and only when the forbidden word is in command position with `.git` in
that command's arguments, so a commit message, a grep pattern or a chmod/chown/chgrp whose target lies
outside `.git` (restore mode, `composer install`) is never blocked. It is a text inspection, exactly
like the secret guard: a command the guard can read is denied fail-closed, and a command that hides its
`.git` target through a file, an indirection or an unspelled `-R .` walk is the accepted cost. Only the
literal `.git` path component is matched, so a chmod of a directory named `fixture.git` or of a
`.gitignore` file is allowed.

The sibling `Coder\CoderLabelGuard` runs at the same two hook points, after the secret guard and
the `.git` guard, and denies a `gh`/`glab` command (in command position) that writes the `coder:`
label from the engine's shell — the `--add-label`/`--add-labels`/`--remove-label`/`--remove-labels`
flags, a `label create`, or a `gh api`/`glab api` POST/DELETE on a `…/labels` endpoint. The label starts
coding work and may be set only by the human and the epic orchestrator, so the PM/chat mode must not set
it with a shell command. Read forms (`gh issue list --label coder:do-it`, a `labels=` query) are
never blocked; like the `.git` guard it is a fail-closed text inspection. As with `GitMetadataGuard`,
this wiring does not cover the default `ENGINE=claude` run, which has no PreToolUse guard hook at all —
a pre-existing, broader gap tracked separately.

The guard is prevention, not repair, and it never chowns or chmods the shared `.git` itself (the worker
has no sudo). Repairing an already-broken shared `.git/objects` ownership stays with the author: after
a manual re-init or any ownership/mode repair of the shared `.git`, re-grant the worker's access before
the next job — re-apply the shared group with group read/write and the setgid bit on `.git` and its
contents (for example `chgrp -R <shared-group> .git`, `chmod -R g+rwX .git` and `chmod g+s` on the
directories) — otherwise the next job fails with `.git/config: Permission denied` and self-heals
without touching the shared `.git`. The guard and the permission model are OS-user boundaries the same
M1 deployment operation verifies.

## Current-head CI readiness and classification

`Coder\Ci\CiController` owns the `waiting_ci_review` job and decides when the standalone coder PR may
leave draft. In one poll it reads the PR's current `head.sha` and `base.sha`, then every page of check
runs and workflow runs for both heads (never only the first page). Readiness requires a non-empty set
of completed green checks on the exact current head, none failing, and at least one `success`.
`checks-none` and any pending check mean not ready, and every new head resets readiness and check
events. Immediately before the `ready_for_review` publication the controller re-reads the head and the
full check list and aborts if the head changed or any check is pending, while the C1d publication path
keeps its lease, cancel, head and full-diff gates. Draft removal uses the coder actor, so the existing
cold reviewer receives `ready_for_review`.

Before it reads any checks the controller reads the PR's REST `mergeable`/`mergeable_state` from the
already-fetched PR object and, when the PR is *definitively* conflicted (`mergeable === false` or
`mergeable_state === 'dirty'`), requests a coder fix run of the "resolve merge conflict" kind instead
of parking the job in `awaiting_action` — a conflicting head never gets check runs, so the pending
ceiling would otherwise be waited out in full. `mergeable === null` / `mergeable_state === 'unknown'`
(not computed yet) and `blocked`/`unstable` are not conflicts, so a fresh push or a PR waiting on
required checks keeps waiting. The conflict check fires during the draft phase (a never-green
conflicted PR stays a draft) and records `mergeable`, `mergeable_state`, head, base and `base_ref` in
`diagnostics.ci`. The same re-check runs immediately before the ready write, so a base move between
the first fetch and the ready publication cannot mark a now-conflicted PR ready.

The conflict-resolution fix run reuses the existing fix-run slot and idempotency
(`fix_run_requested` / `fix_run_head` / `fix_run_base_head` / `fix_run_base_generation` /
`fix_run_evidence`), so a crash mid-merge resumes without a duplicate. The merge is split between the
worker (mechanics) and the engine (semantics). The worker deterministically runs
`git merge origin/<base_ref> --no-commit` before the engine (the controller pre-fetched
`origin/<base_ref>` over HTTPS with the coder token; the sanitized worker has no SSH key), so a clean
merge is left staged and a conflict leaves conflict markers; the worker never resolves anything. On
`execute()` entry the worker also detects an unfinished merge (`git rev-parse --verify MERGE_HEAD`) and,
when present, aborts it (`git merge --abort`) and re-runs the deterministic merge, so a crash between the
merge and the commit cannot wedge the run in a `fatal: You have not concluded your merge` retry loop.
The engine receives the already-merged worktree and only resolves the conflict markers (read both the
job's own change and the conflicting base change, decide which side to keep, edit the files, `git add`);
it must not run `git merge`/`rebase`/`squash`/`reset`. The worker then commits the merge with the coder
identity and Co-authored-by trailers, subject `#<N>: resolve merge conflict with <base>`, skipping the
secret scan (the merge's staged diff is the whole base delta, already scanned when the base's commits
were published), and runs the topology guard. The run advances the stored
`base_head` to the merged base head before the next `reconcile()`, so the author/subject gate and the
`changedFiles()` / `DiffGuard` diff scope apply to the coder's own commits plus the merge commit, never
the foreign base commits the merge brought in. A finding/CI fix run never updates the branch: its prompt
forbids merging/rebase/squash/reset, so a behind-but-mergeable PR is left as-is and GitHub merges it.
The same base-head advancement and topology guard stay as a backstop for any fix run whose engine still
merged the base (a finding or CI fix run that merges `origin/master` to reference a tool or resolve a
conflict, despite the prompt): the controller pre-fetches `origin/<base>` before those fix runs
too (best-effort, since the merge is optional), the merge is found by a first-parent walk over
`base_head..HEAD`, its second parent is verified against the fetched base lineage
(`CODER_BASE_BRANCH`, default `master`),
and the stored base head must remain an ancestor of it (the merge did not go backwards). A deterministic
topology guard runs after the merge: the head the fix run started from (`fix_run_head`) and the merged
base must both remain ancestors of the merge commit (`git merge-base --is-ancestor`), so neither the
coder's side nor the base side can be silently dropped (for a merge-conflict fix run the same role is
played by the recorded conflicted head); semantic preservation is then verified by the full test suite.
The attempt is counted per job (each attempt produces a new head) through a durable publication row and
bounded by `CODER_CI_CONFLICT_RESOLVE_ATTEMPTS` (default 3); after the ceiling — or when the topology
guard fails, or the full suite stays red after a resolution — the job falls back to `awaiting_action`
with a `merge_conflict_ceiling` classification, and only there does a human decide.

`Coder\Ci\CheckClassifier` is a pure, I/O-free classifier with fixed constant tables. Green means
`success`, `neutral` or `skipped`. Each non-green check of the current head is classified first-match:

1. `uncertain` — `action_required`/`stale`/`cancelled`, an unmapped conclusion, no resolvable
   identity, or unreadable annotations/workflow run;
2. `infrastructure` — `timed_out`/`startup_failure`, or a `failure` whose annotations match the fixed
   runner-loss signatures (runner lost communication, runner received a shutdown signal, hosted
   compute agent lost — no generic disk/network messages);
3. `base_failure` — the matched base check failed; no coder run and no rerun;
4. `flaky` — `failure` with a different conclusion for the same check identity on the same head;
5. `regression` — `failure` with the base check green or absent.

A `cancelled` check is a normal `concurrency: cancel-in-progress` (or re-run) artifact, not a
rerun-able failure. `CiController::buildChecks()` drops a `cancelled` check whose identity is handled
by a sibling — a green `success` sibling (so the pull request becomes ready) or a still
queued/in-progress replacement run (so the in-flight sibling drives the wait); a `cancelled` check
without either is `uncertain` and fails closed to `awaiting_action` with no rerun and no wait. This is
deliberately asymmetric with the `failure`+`success` sibling case, which stays `flaky` and reruns.

A regression produces a single coder fix run (deduplicated by a processed head-bound event).
Infrastructure and flaky produce bounded reruns (`rerun-failed-jobs`) with no code edit, counted per
(job, head, check identity) from `coder_publications` rows so ceilings survive restart, and gated by
backoff measured from the failed check's `completed_at`. A bounded rerun consults the cached rerun
capability: with `can` it calls `rerun-failed-jobs`; with `cannot` it posts one idempotent,
coder-authored PR comment — `CI tasks failed: <classification> (<check>). Cannot rerun — insufficient
permissions.`, built from fixed strings (the classification and check name, never raw engine text) —
and moves to `awaiting_action` with `no_rerun_permission` without calling `rerun-failed-jobs`; with
`unknown` it attempts the rerun and relies on the 403 -> `forbidden` backstop, never posting a false
"insufficient permissions" comment. Base failure, uncertain, an exhausted
rerun/wait ceiling, and any 403 all move the job to `awaiting_action` with evidence in `last_error`
and `diagnostics` — a 403 keeps only the status, endpoint and run id (no token or header) and never
retries or escalates. A pending check or a pending base check is capped at two hours per head; expiry
records the pending set as evidence and moves to `awaiting_action`. An `uncertain` rerun is reconciled
by reading the run's `run_attempt`, and an `uncertain` ready by reading the PR `draft` flag, before
either side effect repeats.

All CI reads (check runs, workflow runs, annotations, PR and base reads) use `IdentityRouter::polling()`
(the coder client). `ready_for_review` uses `IdentityRouter::READY` and bounded reruns use the new
`IdentityRouter::CI_RERUN`, both routing to the coder client only; the reviewer client is never
selected for a CI operation and no global `GH_TOKEN`/`GH_CONFIG_DIR` is switched. The rerun ceilings
are initial, unmeasured defaults configured through `CODER_CI_*` and clamped in `Coder\Ci\Config`.
Red default-branch CI remains outside the standalone worker.

## Follow-up fix runs

A controller-requested fix run (a red CI classification from `CiController`, a merge conflict, or an
accepted finding) is executable by the worker. `Store::requestFixRun()` records the request in one
transaction: the durable `fix_run_requested` flag (no new job state), the target head (`fix_run_head`),
the head the job had when the run was requested (`fix_run_base_head`), the lease generation the job had
then (`fix_run_base_generation`) and the immutable evidence ids (the CI event key, the finding ids, or
the merge-conflict `kind`/`base_ref`/`base`), and moves the job to `running`. The job's worker slot was released when it became controller-owned
(`worker_id IS NULL`), so a free worker re-acquires it through `Store::assignFixRun()`, which calls
`freeWorker()`, captures the worker slot itself, issues a fresh lease generation and moves it to
`starting`; after a crash the lease expires and any free worker takes the run over, moving the worker
slot with it. A live fix-run lease is never re-leased, so a second activation cannot kill a running engine: the first activation is
told apart from a live lease by `fix_run_base_generation` — while `lease_generation` still equals that
value no fix-run lease has been issued, and afterwards only an expired lease (`lease_expires_at <= now`)
permits re-lease. Worker recovery never reconciles a `fix_run_requested` job, so a crash resumes the fix
run rather than the original prompt or the old commit. On the first activation of a request the worker
clears the completed-engine, local-commit, local-result, process-group and check-report markers and
rebuilds the engine prompt from the stored evidence ids (`Coder\FixRunPrompt`) — never from an arbitrary
comment — so the engine and the targeted and full checks really run on the new head; the reset records
the request generation and is skipped on later activations, so a resumed fix run honours `engine_complete`,
`checks` and `local_commit` of its own interrupted attempt instead of re-running the engine. The same
worktree and session are reused, and the run ends with a new local commit and a new publication request
for the new head, after which the job returns to controller ownership and the fix-run request is cleared.
A fix run recorded against an older head than the head the job had when it was requested (`fix_run_head`
differs from `fix_run_base_head`) is consumed without a lease: its evidence stays recorded, but no run
starts. The fix run's own commit advances `current_head` but not `fix_run_base_head`, so a crash after
the fix commit resumes rather than discards its own progress. Existing rerun and dispute ceilings still
bound repeated fix runs, and the one-worker, one-active-PR, one-engine-run limits are unchanged.

## Trusted review findings, fixes and bounded rebuttals

`Coder\Review\Finding` is the immutable standalone finding. Its identity is the immutable id
`source_type:source_id` (`review`, `review_comment` or `comment` plus the GitHub object id), which is
used for deduplication and coder responses. The positional `C1…CN` aliases stay in the epic
cold-review flow (`Epic\ColdFindings`) and are never standalone identity. Every finding persists its
source type/id, author, body, path/line, `commit_id` (the reviewed SHA), `original_commit_id` (the SHA
it was first published against), the `outdated` flag and the `collected_head` (the PR head read when it
was collected) in the `coder_findings` table. `Store::activeFindings()` returns only findings that are
not outdated and collected against the requested head, so an old or outdated finding cannot drive a
change to a new head without explicit re-evaluation; `markFindingsOutdated()` re-binds older findings
when a new head is collected.

`Coder\Review\ReviewTrust` requires the reviewer and coder service users to be distinct (an account
cannot request changes on its own pull request); the human author may coincide with either. When the
human author coincides with the reviewer, the review engine is not handed the reviewer token (see
[manual Assistant review](#trusted-review-findings-fixes-and-bounded-rebuttals)), so a review run cannot
act as the trusted intake author. A machine finding is accepted from either of two identities: the cold
reviewer `claude[bot]` (`ReviewTrust::COLD_REVIEWER`, the single public source of truth, posted by the
`claude-review.yml` `anthropics/claude-code-action` workflow) or the reviewer service user. A manual
Assistant review is accepted only when published by the reviewer service user with the authenticated
marker `Coder\Review\ReviewMarker` (`<!-- coder:review run=<run-id> sha=<sha> -->`), validated
against the actual reviewer login and bound to the actual review run id and reviewed SHA; a copied or
marker-only body is rejected. This marker binding is checked only when the intake passes the review body
(the manual-review path in `ReviewController::collect()`); a `Finding` records no which-intake-path
provenance, so a finding collected without the review body carries no marker proof and is trusted on its
author alone. A coder comment is accepted only from the repository-assigned coder login
and must carry the compatibility `coder:bot` marker; a login merely listed in `CODER_LOGINS` is
not sufficient for standalone routing, and reviewer/coder identities cannot substitute for each other.
Trusted humans, if enabled, are explicitly allowlisted (`CODER_REVIEW_TRUSTED_HUMANS`, empty by
default); arbitrary comments remain untrusted.

`Coder\Review\ReviewController` applies coder feedback to trusted findings. A fix response references
the immutable finding id and carries a commit plus verification evidence; a rebuttal is an argued
disagreement grounded in code, contract or a reproducible check, creates no commit and does not advance
the pull request. Responses are published through the controller's coder identity
(`PublicationController::respondToFinding`) with the immutable id in the idempotency key and marker, and
are reconciled after a crash before any retry. Dispute rounds are recorded on the job's `dispute_count`
(separate from `retry_count` and from reviewed commits) and stop and escalate with evidence at the
configured `CODER_REVIEW_MAX_DISPUTE_ROUNDS` ceiling. Re-review stays manual: the human author reopens
or marks the pull request ready for cold review, or invokes the existing manual Assistant review; no
automatic same-SHA review request is added.

Manual Assistant review remains engine-mediated: the review engine's per-run environment receives only
the per-run reviewer credential. `JobRunner` injects `Config::reviewerEngineEnv()` — the reviewer
`GH_TOKEN` in an isolated `GH_CONFIG_DIR`, replacing the bot's own login — when
`CODER_REVIEWER_GITHUB_TOKEN` is configured, and the existing SHA hooks keep binding publication to the
reviewed SHA. When the reviewer login coincides with the trusted intake author (`CODER_INTAKE_AUTHOR`),
`reviewerEngineEnv()` returns empty so the engine keeps the bot's own identity: the reviewer token
would otherwise be the human's own token, and a prompt-injected review run could add the
`coder:do-it` label as the trusted author and approve issue intake. The engine-mediated path also
emits the authenticated marker: `JobRunner` injects
`ReviewMarker::produce()` — the actual run id and reviewed SHA — into the review prompt, and
`ReviewStatusHook` requires the published review body to carry that exact marker (an epic review run
keeps its own identity model and no marker). The coder engine remains credential-free.
`ControllerFactory` composes the `ReviewController` at startup, so the reviewer/coder separation
validation and the
`CODER_REVIEW_MAX_DISPUTE_ROUNDS` / `CODER_REVIEW_TRUSTED_HUMANS` settings take effect as soon as the
controller pass is wired. `ControllerDriver` polls lifecycle, CI and review for every `waiting_ci_review`
job, so after CI marks the pull request ready the review loop collects trusted findings and answers
them.

`ReviewController::poll()` is the trusted review loop. It reads the pull request's head and, once the
pull request is no longer draft, reads every page of reviews (`repos/{owner}/{repo}/pulls/{n}/reviews`)
and inline review comments (`repos/{owner}/{repo}/pulls/{n}/comments`) through the coder client. Only
trusted authors — the cold reviewer `claude[bot]` (machine findings), the reviewer service user (a manual
Assistant review) or an explicitly allowlisted trusted human — are mapped into immutable `Finding`s; the
human author, the coder and arbitrary humans are ignored, never rejected as an error. A top-level review
body is a finding only when the review requests changes (`state = changes_requested`); an approval or a
generic commented review carries no fix demand, and its specifics arrive through the inline review
comments. Each trusted finding is classified by the severity label that opens its body and skipped at
collection when that label is non-blocking (`nit`, `minor`, `should-fix`/`should fix`, `optional`, or
`not a blocker`); an explicit blocking marker (`must-fix`/`must fix`/`blocker`) always wins, and a
negated label ("not a nit", "not minor", "not optional") is blocking. Everything else — an unrecognized
body or no leading label at all — is blocking, so the filter fails closed to blocking. Matching is
case-insensitive and word-bounded, so `nit` never fires on a word like "initialization". Non-blocking
findings are not recorded and never drive a fix run. The
blocking findings are persisted through `collect()`, which binds them to the collected head and marks
older findings outdated. The active, not-yet-processed findings of that head then drive a single bounded
coder fix run (`Store::requestFixRun()` with `kind = finding` and the finding ids), exactly like the CI
regression path; a processed-event key per finding (`review:finding:<job>:<head>:<id>`) survives restarts
so a repeated poll cannot duplicate a fix run. The fix run returns the job to `running`, the worker
produces the fix commit, and the ordinary publication/CI cycle runs again on the new head. A rebuttal
requires engine judgement and stays on the engine-mediated path (`respond()` / `dispute()`); the
controller never autonomously posts a rebuttal verdict, so automatic merge, automatic hot review and
controller-mediated manual review remain out of scope.

## Terminal reconciliation and explicit retry

`LifecycleController` maps a merged PR to `done`; a closed-unmerged PR, closed issue or author
cancellation maps to `cancelled`. Before terminal release it removes both lifecycle labels through
the coder client and deletes the deterministic remote branch after reconciling its expected head. It
then releases the lease and worker slot, closes the job cursor, retains all
execution diagnostics and records a deterministic worktree cleanup target. `CleanupScheduler` only
schedules the validated `worktree-root/job-ID` path outside the managed repository; it performs no
inline deletion. An already terminal job produces no GitHub operation and cannot be assigned again.
Closed issues are ignored by intake.

A fresh trusted `coder:do-it` label event on a terminal issue is an explicit author retry.
`Store::retryIntake()` creates a new event identity and job while retaining the old terminal job and
its processed keys. Reusing an older event key creates nothing. Polling itself never revives a
processed key or starts a worker. The default repository allowlist remains empty.

Worker-terminal jobs never pass through `LifecycleController`: a pre-publication crash (`Store::fail()`)
and a worker cancellation (`Store::cancel()`) leave a `failed`/`cancelled` job with no PR whose
`coder:do-it` label is still on the issue. `LabelReconciler` is a separate, lease-free controller
pass over `Store::jobs(FAILED)`/`jobs(CANCELLED)` (never `done`) that removes the label only while the
latest `labeled` event still equals the job's `label_event_id` and the read labels still contain it,
then records a durable once-per-job marker (`coder_jobs.do_it_label_resolved_at`, migration v11). Before
removing the label or marking the job resolved it posts one masked, idempotent comment through the coder
identity (`<!-- coder:do-it-reconcile:<jobId> -->`, deduplicated by marker and coder author, never a
message hash) stating `last_error` for a failed job or `diagnostics.cancellation.reason` (falling back to
the process cleanup `reconciliation_error`) for a cancelled job, so the author can still see why the task
was dropped. The reason is masked, capped to a byte budget below GitHub's body limit with a truncation
sentinel, and wrapped in a fenced code block, so a long raw engine error can neither overflow the body nor
render markdown or fire @mentions. A fresh retry label — a newer event id — is never removed and posts no comment; a
controller-terminated job (refusal, author cancellation, merge or close) already explained itself, so the
reconciler only marks it resolved. A transient read, comment or removal error leaves the marker unset so
the next pass retries. A permanent HTTP refusal (403/404/410 — a deleted or transferred issue, or revoked
repository access) resolves the job instead of retrying forever, and a repository no longer routed to the
coder is skipped entirely, so a stuck job can never starve newer terminal jobs across passes.

## Engine failure classification and Telegram notifications

A failed engine run is classified before any further engine (LLM) work. `Coder\Failure` maps the
engine's structured limit signals — `limit_class`/`error_class`/`error_text`, persisted by
`ProcessSupervisor` from `RunAnswer` — into a closed class set: `quota`, `window`, `long_limit`,
`rate`, `environmental`, `code` and `unknown`. The classifier is engine-aware: opencode reads
`limit_class` (rate/quota) plus the error text; claude is text-only through `ClaudeErrorText`
(`parseLimit`/`foreignLimit`); kimi reads `limit_class` + `error_class` + `error_text`. The window-phrase
check runs strictly before the quota-word check, because the verbatim Kimi window message carries both
"window ends" and the word "quota".

`Coder\FailureHandler` is the rule layer, which never invokes an LLM for the limit/environmental
classes:

- `quota` → terminal `failed` with reason `budget_exhausted`, no retry, no LLM, and a Telegram
  request "top up the balance".
- `long_limit` (Claude weekly, Kimi monthly) → terminal stop, no wait, no retry, and a Telegram
  request ("no point waiting for the reset").
- `window` (Claude session limit, Kimi "N-hour usage limit … window ends") → park the job back on the
  queue: Claude until the reset moment from the error text, Kimi for 30 minutes. A Kimi window that
  persists past `window_sec` (5 hours, parsed from "N-hour") is not a transient rolling window, so it
  escalates to a terminal stop.
- `rate` (429) → park for the surfaced `Retry-After` (or a cooldown) and resume; after 3 consecutive
  `rate` results a Telegram request is recorded, and after the park ceiling (10 consecutive results)
  the job escalates to a terminal stop. Rate waits never count against the retry ceiling.
- `environmental` (`.git/config: Permission denied`) → self-heal once by restoring the worker-owned
  worktree and re-installing dependencies; the shared `.git` is never chowned or chmodded. A failed
  self-heal is fail-closed: terminal plus a Telegram request.
- `code`/`unknown` → a single-shot LLM diagnosis (`Coder\FailureDiagnosis`) over the persisted
  `last_error` + `diagnostics`, producing a one-line reason, a `retryable`/`not_retryable` verdict and
  a fix hint, then a bounded resume-retry (`Coder\FailureRetry`). The prompt pins the verdict
  semantics (`retryable` = a concrete code change can fix it; `not_retryable` = no code change can
  fix it) and the rule "if you name a concrete code change in `Fix`, the verdict must be
  `retryable`". `FailureDiagnosis::parse()` enforces that rule as a deterministic safety net: a
  `not_retryable` verdict whose `Fix` is non-empty and not a refusal is re-classified to `retryable`,
  and the raw LLM verdict is preserved in `Diagnosis::$originalVerdict` (persisted into
  `diagnostics.failure.diagnosis.original_verdict`) so the repaired contradiction stays visible. A
  refusal is a `Fix` that equals — or starts with — a "no code change" token (`none`, `n/a`, `not
  applicable`, `not needed`, `not possible`, `no code change`, `no change`, `no fix`) or a human/upstream
  handoff (`escalate`, `ask`, `wait`, `rotate`), after stripping surrounding backticks/quotes and
  trailing punctuation; `-` and `—` match exactly. Re-classification is therefore reserved for a named
  *code* change: a `Fix` like "escalate to the author" stays `not_retryable` (stop and ask the human),
  where the retry engine cannot act. A
  `not_retryable` verdict stops
  immediately with a Telegram request; a `retryable` verdict compares the attempt's normalized,
  deterministic signature (`Coder\FailureSignature` — the failing check name + exit code, e.g.
  `composer stan exit 1`, or the failure class plus the first line of the error text, never the
  6-class taxonomy and never the LLM's paraphrase) against the previous attempt's durable signature.
  The same signature twice in a row is a plateau: terminal with a Telegram request carrying both
  reasons (the second sentence states that a retry was attempted and failed for the same reason). A
  different signature keeps retrying up to `CODER_MAX_RETRIES` (default 3), then terminal with a
  Telegram request. A limit hit during the diagnosis itself is re-classified
  (`quota`/`window`/`rate`) and handled by the rule layer — fail-closed, never a `code` retry. Each
  attempt's signature, class, reason and attempt number are stored per job in `coder_job_attempts`, so
  the comparison reads durable state and survives a process restart.

Every classified terminal stop stores two distinct fields: `diagnostics.failure.reason` stays the
machine token (`budget_exhausted`, `not_retryable`, `diagnosis_failed`, `plateau`, `ceiling`,
`environmental`, `self_heal_failed`, …) as the stable identifier written centrally by
`Worker::terminalFailure()`, while `last_error` carries the human-readable sentence shown to the author.
A diagnosed stop stores the LLM's one-line `Reason` for a `not_retryable` / plateau / ceiling stop, or
the failure the diagnosis could not make sense of for a `diagnosis_failed` stop; the rule layer
(`budget_exhausted`, `long_term_limit`, `window_exhausted`, `rate_limit_exhausted`,
`forge_failure_exhausted`) and the self-heal terminals (`environmental`, `self_heal_failed`) store a
fixed `FailureAction::$humanReason` sentence. `last_error` is what `LabelReconciler::dropReason()` posts
and `Coder\Status` reports; nothing keys on its value. When no sentence is set (or it is empty), the
machine token is used, so `last_error` is never empty. The Telegram notification (`notificationText()`)
is a separate, fuller proactive sentence and is deliberately not reconciled with `last_error`.

The diagnosis runs in an empty scratch directory (never the job worktree) and read-only: Claude runs
under `--permission-mode plan`, and OpenCode and Kimi carry the `WORKSPACE_ASSISTANT_DIAGNOSIS` marker,
which makes the OpenCode plugin and the Kimi gate shim deny every tool call. Codex does not read that
marker: its diagnosis profile is the Codex runner's read-only argv and config (read-only sandbox,
approval policy `never`, `shell_tool = false` and `apps = false`) plus the verified-version gate; web
search, MCP and collaboration stay available and visible, so a Codex diagnosis is best-effort isolation,
not full isolation. A prompt-injected tool call can therefore change neither the files nor the commits
the retry would then resume over. The diagnosis-guided retry reuses the existing requeue path, never a
transcript replay: the job returns to `queued` with its completion markers cleared (so the engine and
every gate really re-run — it never publishes code that failed a blocking check) and the next run
continues the same `session_id` and worktree with the diagnosis reason and fix hint appended to its
prompt.

Parking releases the worker slot and records `retry_after`; the worker never increments `retry_count`
for a park, so a limit wait is a cooldown, not a fix attempt.

The worker is credential-free and never writes Telegram itself: it only records a request in
`coder_notifications` (idempotent per job and kind). The controller poll — a lease-free pass in
`ControllerDriver`, mirroring `LabelReconciler` — reads unsent requests, sends them through the
credential-bearing `TelegramClient` to the first `ALLOWED_USER_IDS` chat (not the task's author),
and marks each `sent` only after the send succeeds, so a failed send retries on the next pass and a
re-run never duplicates it.

## Resource admission and disk-backed TMPDIR

`Coder\ResourceAdmission` is a preflight that runs before a new job is leased or started. It reads
free RAM, the one-minute CPU load and free disk on the scratch directory through `SystemResources`
(`LinuxSystemResources` reads `/proc/meminfo`, `sys_getloadavg()` and `disk_free_space()`), compares
them against a `ResourceBudget` and returns an explicit, operator-visible refusal reason instead of
starting the job when a rule is exhausted. The checks are: free RAM below the configured budget, free
RAM below the OS-headroom floor, CPU load above the budget, free disk below the configured budget,
free disk below the OS-headroom floor, and scratch-disk usage above the high-watermark. A refused job
stays `queued`, and the worker records the refusal on its slot (`Store::recordWorkerRefusal()`) so the
status report shows `refused (<reason>)` instead of a healthy `free`. The checks are aggregate host
budgets plus OS headroom — absolute free RAM/disk and load, never a per-worker allowance multiplied by
the worker count — and the worker-count / global / per-repository limits are capacity bounds that
never substitute for these budgets. `ResourceBudget::fromEnv()` reads `CODER_RESOURCE_*` (see
`.env.dist`).

`Coder\Config` carries a disk-backed `tmpDir` (`CODER_TMPDIR`, default next to the managed repository,
never the possibly tmpfs `/tmp`). The worker creates it and exports it as `TMPDIR` before forking, so
engine temp files and dependency caches land on the disk whose free space the admission preflight
protects. `CODER_DIAGNOSTIC_RETENTION_SECONDS` bounds how long run diagnostics are kept.

These components are wired by the standalone worker entry point `bin/coder-worker.php`, which
constructs the worker pool (`Coder\WorkerPool`, one process per `CODER_WORKERS` slot), builds each
`Worker` with a `ResourceAdmission` from `ResourceBudget::fromEnv()`, runs `CleanupJanitor`
periodically (on slot 1 only) and reads `Config::$retentionSeconds` for diagnostic retention. The
`CODER_RESOURCE_*`, `CODER_TMPDIR`, `CODER_DIAGNOSTIC_RETENTION_SECONDS`, `CODER_TMP_RETENTION_SECONDS`
and `CODER_TMP_PHPSTAN_MAX_BYTES` settings therefore apply
to the standalone worker lane. The worker is never started automatically and the intake allowlist
stays empty by default; it is an explicitly invoked process that reads only a named, credential-free
coder env file (see [coder.md](#deployment-templates)).

## Cleanup and diagnostic retention

`Coder\CleanupJanitor` performs the safe terminal cleanup that `CleanupScheduler` only schedules. It
deletes only the deterministic `worktree-root/job-ID` path of a terminal (`failed`, `cancelled` or
`done`/merged) job after verifying that path is outside the managed repository, and never touches the
managed repository or the retained execution diagnostics under `coder-state/coder-runs`. The janitor
computes that canonical path itself (`realpath(worktree-root)/job-ID`) rather than trusting the stored
`cleanup_path`: a second worker may have scheduled the cleanup under its own non-canonical temp
transient root, and the janitor still completes the cleanup by removing the canonical worktree (or
seeing it already absent), while the stored path is kept only as a logging hint. After removing the
canonical path the janitor prunes stale registrations and defers the completion (leaving the row
pending) while the job's `coder/job-ID` branch is still checked out in any other worktree, so a
resume is never reported complete until `git worktree add` of the canonical path could actually
succeed. The worker
schedules cleanup for failed and locally cancelled jobs; `LifecycleController` schedules it for merged
and controller-cancelled jobs. `Store::scheduleCleanup()` accepts the three terminal states,
`pendingCleanups()` lists scheduled-but-unfinished cleanups and `completeCleanup()` records a finished
one without touching the job's diagnostics. `removeExpiredDiagnostics()` removes only run directories
older than the retention period, so required recent diagnostics are preserved.

The janitor also bounds the coder's own scratch in `Config::$tmpDir` (`CODER_TMPDIR`, default next to
the managed repository). `removeExpiredTmpDir()` removes stale direct children of the tmpDir — regular
and dot entries alike — whose `mtime` is older than `CODER_TMP_RETENTION_SECONDS` (default 86400, one
day), but never the `phpstan` entry and never anything outside the tmpDir. `removeOversizedPhpstanCache()`
removes the whole `phpstan/` cache once its total size exceeds `CODER_TMP_PHPSTAN_MAX_BYTES` (default
536870912, 512 MiB): a size cap rather than an age rule, because `resultCache.php` is rewritten on every
analysis and so would always look fresh under an age rule while the compiled-container blobs grow without
bound. In a pool only slot 1 runs the janitor, but the sweep is still pool-aware: `removeExpiredTmpDir()`
skips the live credential-free config and empty git hooks directories of *every* worker by their shared
filename prefixes (`workspace-assistant-coder-config-` / `workspace-assistant-empty-hooks-`), not only
this process's own paths (which are per-process statics), and `removeOversizedPhpstanCache()` evicts the
shared phpstan cache only while no job holds the `starting`/`running` states, so it never pulls the cache
out from under a sibling worker's in-flight phpstan run. The worker process keeps two tmpDir directories
for its whole lifetime — the credential-free config directory (`ExecutionEnvironment::configDirectory()`,
backing `GH_CONFIG_DIR`/`GLAB_CONFIG_DIR`/`XDG_CONFIG_HOME`) and the guaranteed-empty git hooks directory
(`GitNeutralizer::emptyHooksDirectory()`, backing `core.hooksPath`) — and `removeExpiredTmpDir()` skips
them, so it never deletes a directory any worker still points at. Cleanup is best-effort: a failure is
logged and never fatal to the worker.

## Read-only status report

`Coder\Status` and the `bin/coder-status.php` CLI are the read-only surface over the durable coder
store. `Store::readOnly()` opens `coder.sqlite` through a read-only URI and skips `mkdir`/`chmod`/
WAL/`migrate`, so a status peek never creates a missing store and never applies a pending migration.
It also leaves no `-wal`/`-shm` side file behind and never changes ownership or permissions: when no
`-wal` exists the main database is fully checkpointed and is opened with `immutable=1`, and when a
`-wal` does exist it is opened `mode=ro` so its committed transactions remain visible. An absent store
reports `no coder state`; an unreadable one (permission, locked or not-a-database) reports
`coder state unreadable: <reason>` and exits non-zero. The report shows
workers with their slot state — `active (job N)` while the worker owns a job, `refused (<reason>)`
while the resource-admission preflight last refused the worker (the reason is recorded durably by
`Store::recordWorkerRefusal()`), or `free` — and per non-terminal job the repository, issue/PR number,
`state`, a wait/reconciliation reason (`wait: awaiting controller publication`,
`wait: awaiting human decision`, `wait: waiting for CI/review`, `wait: reconciliation required`),
`progress`, `diagnostics.phase`, `diagnostics.engine_pid`/`pgid`, the shortened `current_head`,
`last_error` and a liveness verdict based on the governing lease, the counts across all
nine states, and the last few terminal jobs. It never renders a lease token. The CLI reads only
`coder.sqlite` — no GitHub credential, no `.env`, no engine — and takes the state directory from
`--state-dir` or `CODER_STATE_DIR`.

For requested fix runs in `starting` or `running`, a retained controller ID does not imply ownership.
The report shows waiting until the lease generation advances and both worker ID and worker expiry
are present. A retry clears the assignment but keeps the advanced generation. Once claimed, the
worker heartbeat and expiry govern; at expiry the lease is stale and another worker can claim it
via `assignFixRun()`, not reconciliation. Outside this case a controller ID selects the controller
lease, including after handoff.

The same report is reachable from Telegram as `/coder_status` (`CoderStatusCommand`, registered in
`Bot::buildCommandRouter()`). It holds only the coder state directory path and opens
`Store::readOnly()` lazily in `execute()`, sends `Coder\Status::report()` as one Telegram message, and
fails closed with the same `no coder state` / `coder state unreadable: <reason>` texts without throwing
into the Bot loop. It adds no authorization gate: `/coder_status` is gated by the same
`Config::isAllowed` allowlist as every other command.

Liveness is decidable from the store only for a job that holds a lease. An idle worker has no lease,
so the store cannot prove its process is alive: the report marks it `idle` with an explicit
"liveness unknown" note and points at `systemctl status workspace-assistant-coder.service`.

## Deployment templates

`resources/deploy/` holds secret-free, disabled-by-default templates for the standalone coder lane.
They describe template behavior only: the package never installs, enables, starts or measures a
production service, and the templates contain no concrete host, OS user or credential — every value
is a `__PLACEHOLDER__` a maintainer fills as an M1 operation.

- `systemd/workspace-assistant-bot.service.dist` and
  `systemd/workspace-assistant-coder.service.dist` are the Bot and coder execution service units.
  They carry no `[Install]`/`WantedBy` section, so they are disabled by default. Enforceable
  `CPUQuota=` and `MemoryMax=` limits live in the matching `*.service.d/10-resources.conf.dist`
  drop-ins, never inline.
- `env/reviewer.env.dist` is the manual review engine's per-run environment. It injects only the
  `CODER_REVIEWER_GITHUB_TOKEN` credential and never the coder write credential.
- `env/coder.env.dist` is the coder engine/worker environment. It names the C1d `CODER_GITHUB_LOGIN`
  and the git author, but deliberately carries no GitHub write credential: local execution and local
  commits only. Every GitHub write is owned by the controller through the named coder identity,
  injected per child process, never via a mutable global `GH_TOKEN`/`GH_CONFIG_DIR`.

`Coder\DeploymentTemplates` loads these templates and validates their invariants (no real secret, no
global credential switching, reviewer/coder credential scope, disabled-by-default units, enforceable
CPU/Memory drop-ins) without adding another provider, cache or startup-validation implementation. The
three actors stay separate: the coder engine/worker (no write credential), the manual review engine
(per-run reviewer credential only) and the controller (routes each action to the named reviewer or
coder identity).

### Initial epic checkout

Before deploying pin-aware workers, pause dispatch and drain all queued and in-flight
initial epic jobs without a pin. Never backfill from local HEAD. The Bot and worker must
agree on CODER_BASE_BRANCH, which must match the repository default branch. Each poll
reads branch heads after dependency states. The initial job stores initial_base_head;
once prepared, base_head is authoritative for recovery and fixes. Provision checkout
refreshes within 180 seconds (or CODER_RUN_TIMEOUT if shorter). Workers only probe
local objects and park for 60 seconds without running an engine if the commit does not arrive.
