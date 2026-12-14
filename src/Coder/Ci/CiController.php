<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Ci;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubClient;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubHttpException;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\PublicationRequest;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Log;

/**
 * Current-head CI readiness for one standalone coder pull request.
 *
 * It collects every page of check runs and workflow runs for the current head and the base, requires
 * a non-empty set of completed green checks (at least one `success`) before it marks the pull request
 * ready, and classifies each non-green check into a bounded rerun, a single coder fix run or a
 * fail-closed `awaiting_action` with preserved evidence. All reads use the coder identity; the rerun
 * write uses the dedicated coder `CI_RERUN` action; readiness uses the C1d checked publication path.
 *
 * A bounded rerun is gated on a cached three-state `rerunCapability` resolved lazily on first use from
 * the coder token's `x-oauth-scopes` header: `can` reruns normally, `cannot` posts one explicit,
 * idempotent PR comment and moves to `awaiting_action` without calling `rerun-failed-jobs`, and
 * `unknown` (a fine-grained PAT or a failed probe) attempts the rerun with the existing
 * 403 -> `forbidden` backstop and never posts a false "insufficient permissions" comment.
 */
final class CiController
{
    private const string WAIT_ACTION = 'ci_wait';
    private const string RERUN_PREFIX = 'ci-rerun';
    private const string EVENT_REGRESSION = 'regression';
    private const string CONFLICT_RESOLVE_PREFIX = 'ci-conflict-resolve';
    private const string CONFLICT_RESOLVE_FETCH_PREFIX = 'ci-conflict-resolve-fetch';

    /**
     * Author-visible, idempotent comment posted on the pull request when automatic merge-conflict
     * resolution is exhausted (the attempt ceiling) and a human must merge the base instead.
     */
    private const string MERGE_CONFLICT_CEILING_MESSAGE = 'The coder could not resolve this pull request\'s merge conflict within its attempt limit. Merge the latest base branch into this branch, resolve the conflicts, and push the result; CI will then run on the new head.';

    /**
     * Author-visible, idempotent comment posted on the pull request when the controller could not fetch
     * the base branch for the merge-conflict resolution (the attempt ceiling) and a human must merge it.
     */
    private const string MERGE_CONFLICT_FETCH_FAILED_MESSAGE = 'The coder could not fetch the base branch for this pull request\'s merge conflict, so it could not attempt an automatic resolution. Merge the latest base branch into this branch, resolve the conflicts, and push the result; CI will then run on the new head.';

    /** The coder token's `x-oauth-scopes` header carried the literal `workflow` scope. */
    public const string RERUN_CAN = 'can';
    /** The `x-oauth-scopes` header was present but did not carry `workflow`. */
    public const string RERUN_CANNOT = 'cannot';
    /** The `x-oauth-scopes` header was absent (fine-grained PAT) or the startup probe errored. */
    public const string RERUN_UNKNOWN = 'unknown';

    /** Explicit outcome of a poll that confirmed current-head CI readiness (the review loop may run). */
    public const string READY = 'ci_ready';

    /** @var \Closure():int */
    private \Closure $clock;

    /** @var string|null resolved capability, or null until the first lazy probe */
    private ?string $resolvedRerunCapability = null;

    /** @param \Closure():int|null $clock
     *  @param string|null $rerunCapability fixed capability for tests; null resolves lazily from the token */
    public function __construct(
        private readonly Store $store,
        private readonly IdentityRouter $clients,
        private readonly PublicationController $publication,
        private readonly CheckClassifier $classifier,
        private readonly Config $config,
        ?\Closure $clock = null,
        ?string $rerunCapability = null,
    ) {
        $this->clock = $clock ?? time(...);
        $this->resolvedRerunCapability = $rerunCapability;
    }

    /**
     * The three-state rerun capability derived from the parsed `x-oauth-scopes` header: `can` when the
     * header carries the literal `workflow` scope, `cannot` when it is present without `workflow`, and
     * `unknown` when the header is absent (a fine-grained PAT carries no such header).
     *
     * @param list<string>|null $scopes
     */
    public static function resolveRerunCapability(?array $scopes): string
    {
        if ($scopes === null) {
            return self::RERUN_UNKNOWN;
        }
        foreach ($scopes as $scope) {
            if (strcasecmp(trim($scope), 'workflow') === 0) {
                return self::RERUN_CAN;
            }
        }

        return self::RERUN_CANNOT;
    }

    /**
     * The three-state rerun capability, resolved lazily from the coder token on first use and cached.
     * Composition therefore performs no network call; the probe runs only once the controller has
     * validated its identities and read access, so an outage at startup can no longer cache `unknown`.
     */
    public function rerunCapability(): string
    {
        return $this->resolvedRerunCapability ??= self::probeRerunCapability($this->clients->coder);
    }

    /** A non-fatal network probe: a failure yields `unknown` plus a warning, never disables the lane. */
    private static function probeRerunCapability(GithubClient $coder): string
    {
        try {
            return self::resolveRerunCapability($coder->selfScopes());
        } catch (\Throwable $e) {
            Log::line('Coder rerun capability probe failed; treating rerun capability as unknown: '.$e->getMessage());

            return self::RERUN_UNKNOWN;
        }
    }

    public function poll(PublicationRequest $request): ?string
    {
        try {
            return $this->doPoll($request);
        } catch (GithubHttpException $e) {
            if ($e->status !== 403) {
                throw $e;
            }

            return $this->forbidden($request, $e);
        }
    }

    private function doPoll(PublicationRequest $request): ?string
    {
        $job = $this->store->job($request->jobId);
        if ($job === null) {
            throw new \RuntimeException('The coder CI job disappeared.');
        }
        if (in_array($job['state'], [Store::DONE, Store::CANCELLED], true)) {
            return $job['state'];
        }
        if ($job['state'] !== Store::WAITING_CI_REVIEW) {
            return null;
        }
        $repository = (string) $job['repository'];
        $number = $job['pull_request_number'];
        if (!is_int($number)) {
            throw new \RuntimeException('A standalone CI job requires a pull request.');
        }

        $pr = $this->clients->polling()->pullRequest($repository, $number);
        if ($pr === null) {
            throw new \RuntimeException('The coder pull request disappeared before CI readiness.');
        }
        $head = self::sha($pr['head']['sha'] ?? null);
        $base = self::sha($pr['base']['sha'] ?? null);
        if ($head === null || $base === null) {
            throw new \RuntimeException('The coder pull request has no resolvable head or base SHA.');
        }
        // A definitively conflicted PR never gets CI for its head (GitHub creates no check runs for a
        // conflicting head), so it would otherwise wait out the full pending ceiling. Escalate now.
        if (self::isConflicted($pr)) {
            return $this->mergeConflict($request, $repository, $head, $base, $pr);
        }

        $headChecks = $this->checks($repository, $head);
        $baseChecks = $this->checks($repository, $base);

        return $this->evaluate($request, $repository, $head, $base, $headChecks, $baseChecks);
    }

    /**
     * @param list<Check> $headChecks
     * @param list<Check> $baseChecks
     */
    private function evaluate(
        PublicationRequest $request,
        string $repository,
        string $head,
        string $base,
        array $headChecks,
        array $baseChecks,
    ): ?string {
        $pending = [];
        $failing = [];
        foreach ($headChecks as $check) {
            if ($check->status !== 'completed') {
                $pending[] = $check;
            } elseif (!$this->classifier->isGreen($check->conclusion)) {
                $failing[] = $check;
            }
        }

        if ($failing !== []) {
            return $this->classifyAndAct($request, $repository, $head, $base, $failing, $baseChecks);
        }
        if ($headChecks === [] || $pending !== []) {
            return $this->waitFor($request, $repository, $head, $base, $headChecks === [] ? [] : $pending);
        }
        if (!$this->isReady($headChecks)) {
            // Every check completed green but none is `success` (all neutral/skipped): no rerun can
            // change that, so fail closed to a human instead of waiting forever.
            return $this->awaitingAction($request, $head, $base, 'no_success', null, null);
        }

        return $this->markReadyIfCurrent($request, $repository, $head);
    }

    /**
     * @param list<Check> $failing
     * @param list<Check> $baseChecks
     */
    private function classifyAndAct(
        PublicationRequest $request,
        string $repository,
        string $head,
        string $base,
        array $failing,
        array $baseChecks,
    ): ?string {
        $outcomes = [];
        foreach ($failing as $check) {
            $baseMatch = $this->matchBase($check, $baseChecks);
            if (is_string($baseMatch)) {
                $outcomes[] = ['check' => $check, 'class' => CheckClassifier::UNCERTAIN, 'base' => null];
                continue;
            }
            $annotations = $this->readAnnotations($repository, $check);
            $outcomes[] = [
                'check' => $check,
                'class' => $this->classifier->classify($check, $baseMatch, $annotations),
                'base' => $baseMatch,
            ];
        }

        foreach ($outcomes as $outcome) {
            if ($outcome['class'] === CheckClassifier::UNCERTAIN || $outcome['class'] === CheckClassifier::BASE_FAILURE) {
                return $this->awaitingAction($request, $head, $base, $outcome['class'], $outcome['check'], $outcome['base']);
            }
        }
        $basePending = array_values(array_filter($outcomes, static fn (array $o): bool => $o['class'] === CheckClassifier::BASE_PENDING));
        if ($basePending !== []) {
            return $this->waitFor($request, $repository, $head, $base, []);
        }
        $regressions = array_values(array_filter($outcomes, static fn (array $o): bool => $o['class'] === CheckClassifier::REGRESSION));
        if ($regressions !== []) {
            return $this->fixRun($request, $repository, $head, $base, $regressions);
        }

        $reruns = array_values(array_filter(
            $outcomes,
            static fn (array $o): bool => in_array($o['class'], [CheckClassifier::INFRASTRUCTURE, CheckClassifier::FLAKY], true),
        ));

        return $this->rerun($request, $repository, $head, $base, $reruns);
    }

    /**
     * Readiness predicate: a non-empty set of checks that are all completed and green, with at least one `success`.
     *
     * @param list<Check> $headChecks
     */
    private function isReady(array $headChecks): bool
    {
        $succeeded = 0;
        foreach ($headChecks as $check) {
            if ($check->status !== 'completed') {
                return false;
            }
            if (!$this->classifier->isGreen($check->conclusion)) {
                return false;
            }
            if ($check->conclusion !== null && strtolower($check->conclusion) === 'success') {
                ++$succeeded;
            }
        }

        return $headChecks !== [] && $succeeded >= 1;
    }

    private function markReadyIfCurrent(PublicationRequest $request, string $repository, string $head): ?string
    {
        $number = $this->store->job($request->jobId)['pull_request_number'] ?? null;
        if (!is_int($number)) {
            throw new \RuntimeException('A standalone CI job requires a pull request.');
        }
        // Immediately before the ready publication: re-read the head and the full check list and re-apply
        // the same green-set predicate as evaluate(), so a check that turned red in between (or a new red
        // check that appeared already completed) aborts the ready write.
        $pr = $this->clients->polling()->pullRequest($repository, $number);
        $current = $pr === null ? null : self::sha($pr['head']['sha'] ?? null);
        if ($current === null || !hash_equals($head, $current)) {
            return null;
        }
        if ($pr !== null && self::isConflicted($pr)) {
            // A base move between the first fetch and this ready write can turn the PR conflicted; do
            // not mark a now-conflicted PR ready. The next poll escalates it via doPoll().
            return null;
        }
        if (!$this->isReady($this->checks($repository, $head))) {
            return null;
        }
        $this->publication->markReady($request);

        return self::READY;
    }

    /**
     * @param list<array{check:Check, class:string, base:?BaseCheck}> $regressions
     */
    private function fixRun(PublicationRequest $request, string $repository, string $head, string $base, array $regressions): ?string
    {
        $check = $regressions[0]['check'];
        $eventKey = self::eventKey($request, $head, self::EVENT_REGRESSION, (string) $check->id);
        $diagnostics = $this->ciDiagnostics($request, $head, $base, 'regression', $check, null);
        // Pre-fetch the base over HTTPS so a fix run that merges it verifies against a fresh ref (the
        // merge is optional, so a failed pre-fetch is tolerated here — unlike the merge-conflict path).
        $this->prefetchBase($repository, $request->worktree);
        // Request first: when the row does not change (lease mismatch or cancellation) the
        // regression must not be consumed, so a later poll on this head can still start the fix run.
        if (!$this->store->requestFixRun(
            $request->jobId,
            $request->workerId,
            $this->controllerToken($request),
            $head,
            ['kind' => 'ci', 'event_key' => $eventKey, 'check_id' => $check->id],
            $diagnostics,
            'Coder CI: regression',
            ($this->clock)(),
        )) {
            return null;
        }
        $this->store->recordProcessedEvent($repository, $eventKey, $request->jobId, ($this->clock)());

        return Store::RUNNING;
    }

    /**
     * @param list<array{check:Check, class:string, base:?BaseCheck}> $reruns
     */
    private function rerun(PublicationRequest $request, string $repository, string $head, string $base, array $reruns): ?string
    {
        if ($reruns === []) {
            return null;
        }
        if ($this->rerunCapability() === self::RERUN_CANNOT) {
            return $this->noRerunPermission($request, $head, $base, $reruns);
        }
        $total = $this->store->publicationCount($repository, self::RERUN_PREFIX.":{$request->jobId}:{$head}:");
        foreach ($reruns as $outcome) {
            $check = $outcome['check'];
            if ($check->workflowRunId === null) {
                return $this->awaitingAction($request, $head, $base, 'rerun_unavailable', $check, $outcome['base']);
            }
            $identity = self::identityToken($check);
            $allowed = $outcome['class'] === CheckClassifier::FLAKY ? $this->config->flakyReruns : $this->config->infrastructureReruns;
            $used = $this->store->publicationCount($repository, self::RERUN_PREFIX.":{$request->jobId}:{$head}:{$identity}:");
            if ($used >= $allowed || $total >= $this->config->totalReruns) {
                return $this->awaitingAction($request, $head, $base, 'rerun_ceiling', $check, $outcome['base']);
            }
            if (!$this->backoffElapsed($check, $used)) {
                continue;
            }
            $this->rerunOnce($request, $repository, $check, $head, $identity, $used + 1);
            ++$total;
        }

        return null;
    }

    /**
     * The coder token is known to lack the `workflow` scope, so `rerun-failed-jobs` would 403. Instead
     * of parking silently, post one author-visible, idempotent comment (reusing `respondToPullRequest()`'s
     * marker) built only from fixed strings — the classification and check name, never raw engine text —
     * then fail closed to `awaiting_action`. The comment is posted before the sticky transition, exactly
     * like the merge-conflict escalation, so a comment-write failure is retried on the next poll.
     *
     * @param list<array{check:Check, class:string, base:?BaseCheck}> $reruns
     */
    private function noRerunPermission(PublicationRequest $request, string $head, string $base, array $reruns): ?string
    {
        $outcome = $reruns[0];
        $check = $outcome['check'];
        $message = 'CI tasks failed: '.$outcome['class'].' ('.$check->name.'). Cannot rerun — insufficient permissions.';
        $this->publication->respondToPullRequest($request, $message);

        return $this->awaitingAction($request, $head, $base, 'no_rerun_permission', $check, $outcome['base']);
    }

    private function rerunOnce(PublicationRequest $request, string $repository, Check $check, string $head, string $identity, int $attempt): void
    {
        $key = self::RERUN_PREFIX.":{$request->jobId}:{$head}:{$identity}:{$attempt}";
        $runId = $check->workflowRunId;
        if ($runId === null) {
            throw new \RuntimeException('A coder CI rerun requires a workflow run.');
        }
        $payload = ['head' => $head, 'check_id' => $check->id, 'run_id' => $runId, 'run_attempt' => $check->runAttempt];
        $record = $this->store->beginPublication($repository, $key, $request->jobId, IdentityRouter::CI_RERUN, $payload, ($this->clock)());
        if ($record['state'] === 'confirmed') {
            return;
        }
        // Reconcile an uncertain rerun by reading the run's run_attempt before repeating the write.
        $current = $this->clients->polling()->workflowRun($repository, $runId);
        $currentAttempt = $current['run_attempt'] ?? null;
        if (is_int($currentAttempt) && is_int($check->runAttempt) && $currentAttempt > $check->runAttempt) {
            $this->store->confirmPublication($repository, $key, ['run_id' => $runId, 'run_attempt' => $currentAttempt], ($this->clock)());

            return;
        }
        try {
            $this->clients->forAction(IdentityRouter::CI_RERUN)->rerunFailedJobs($repository, $runId);
        } catch (\Throwable $e) {
            $this->store->markPublicationUncertain($repository, $key, ($this->clock)());
            if ($e instanceof GithubHttpException) {
                // A refused rerun (in particular 403) must reach poll() -> forbidden(), not become a
                // plain uncertain RuntimeException without the HTTP evidence.
                throw $e;
            }
            throw new \RuntimeException('Coder CI rerun outcome is uncertain; GitHub reconciliation is required before retry.', 0, $e);
        }
        $this->store->confirmPublication($repository, $key, ['run_id' => $runId], ($this->clock)());
    }

    /** @param list<Check> $pending */
    private function waitFor(PublicationRequest $request, string $repository, string $head, string $base, array $pending): ?string
    {
        $key = self::WAIT_ACTION.":{$request->jobId}:{$head}";
        $record = $this->store->beginPublication($repository, $key, $request->jobId, self::WAIT_ACTION, ['head' => $head], ($this->clock)());
        $observedAt = (int) ($record['created_at'] ?? ($this->clock)());
        if (($this->clock)() - $observedAt >= $this->config->pendingWaitSeconds) {
            return $this->awaitingAction($request, $head, $base, 'pending_timeout', null, null, $pending);
        }

        return null;
    }

    private function forbidden(PublicationRequest $request, GithubHttpException $e): ?string
    {
        $job = $this->store->job($request->jobId);
        if ($job === null || $job['state'] !== Store::WAITING_CI_REVIEW) {
            return null;
        }
        $diagnostics = $job['diagnostics'];
        $diagnostics['ci'] = [
            'classification' => 'forbidden',
            'evidence' => ['status' => $e->status, 'endpoint' => $e->endpoint, 'run_id' => $e->runId],
            'at' => ($this->clock)(),
        ];
        if (!$this->store->transitionWaitingCi(
            $request->jobId, Store::AWAITING_ACTION, $request->workerId, $this->controllerToken($request), $diagnostics, $e->getMessage(), ($this->clock)(),
        )) {
            return null;
        }

        return Store::AWAITING_ACTION;
    }

    /**
     * A definitively conflicted pull request: GitHub never creates check runs for its head, so the
     * controller requests a coder fix run of the "resolve merge conflict" kind instead of parking the
     * job in `awaiting_action`. The job returns to `running`; the worker re-engages, merges the latest
     * base (never rebase), resolves the conflicts by reading both sides and commits with an explicit
     * `#<N>: resolve merge conflict with <base>` subject.
     *
     * The attempt is counted per job (each attempt produces a new head) through a durable publication
     * row, so a conflict the engine cannot resolve without dropping a side — or one still conflicted
     * after the ceiling — falls back to `awaiting_action` with a clear message, like the rerun ceilings.
     * The request is made before the attempt is recorded, so a rejected request (lease mismatch or
     * cancellation) consumes nothing.
     *
     * @param array<string, mixed> $pr
     */
    private function mergeConflict(PublicationRequest $request, string $repository, string $head, string $base, array $pr): ?string
    {
        $attempts = $this->store->publicationCount($repository, self::CONFLICT_RESOLVE_PREFIX.":{$request->jobId}:");
        if ($attempts >= $this->config->conflictResolveAttempts) {
            $diagnostics = $this->mergeConflictDiagnostics($request, $head, $base, $pr);
            $diagnostics['ci']['classification'] = 'merge_conflict_ceiling';
            $diagnostics['ci']['attempts'] = $attempts;
            // Post the author-visible comment before the sticky transition (idempotent, retried on the
            // next poll), so a human is told exactly once that manual base-merge work is required.
            $this->publication->respondToPullRequest($request, self::MERGE_CONFLICT_CEILING_MESSAGE);
            if (!$this->store->transitionWaitingCi(
                $request->jobId, Store::AWAITING_ACTION, $request->workerId, $this->controllerToken($request),
                $diagnostics, 'Coder CI: merge_conflict_ceiling', ($this->clock)(),
            )) {
                return null;
            }

            return Store::AWAITING_ACTION;
        }

        $diagnostics = $this->mergeConflictDiagnostics($request, $head, $base, $pr);
        $baseRef = is_string($pr['base']['ref'] ?? null) && $pr['base']['ref'] !== '' ? $pr['base']['ref'] : 'master';
        // Pre-fetch the base ref over HTTPS with the coder token before requesting the fix run, so the
        // worker's worktree sees a fresh `origin/<base_ref>` in the shared `.git` without any SSH
        // credential in the sanitized engine/worker environment (`IdentityFile=/dev/null`, `git@` origin).
        try {
            $this->clients->forAction(IdentityRouter::FETCH)->fetch($repository, $baseRef, $request->worktree);
        } catch (\Throwable $e) {
            return $this->mergeConflictFetchFailed($request, $repository, $head, $base, $pr, $e);
        }
        $key = self::CONFLICT_RESOLVE_PREFIX.":{$request->jobId}:{$head}";
        // Request the fix run and record the per-head attempt in one transaction, so a crash between the
        // two writes cannot give the engine an uncounted run.
        if (!$this->store->requestConflictResolveFixRun(
            $repository,
            $key,
            $request->jobId,
            $request->workerId,
            $this->controllerToken($request),
            $head,
            ['kind' => 'merge_conflict', 'base_ref' => $baseRef, 'head' => $head, 'base' => $base],
            $diagnostics,
            ['head' => $head, 'base' => $base],
            'Coder CI: merge_conflict',
            ($this->clock)(),
        )) {
            return null;
        }

        return Store::RUNNING;
    }

    /**
     * A base pre-fetch that failed must be bounded, not an exception that every poll re-throws before the
     * fix-run request: count the failure durably and, after the same ceiling as a resolution attempt,
     * escalate to `awaiting_action` with a diagnostic, so the conflicted pull request never loops silently.
     *
     * @param array<string, mixed> $pr
     */
    private function mergeConflictFetchFailed(PublicationRequest $request, string $repository, string $head, string $base, array $pr, \Throwable $e): ?string
    {
        $attempts = $this->store->publicationCount($repository, self::CONFLICT_RESOLVE_FETCH_PREFIX.":{$request->jobId}:");
        if ($attempts >= $this->config->conflictResolveAttempts) {
            $diagnostics = $this->mergeConflictDiagnostics($request, $head, $base, $pr);
            $diagnostics['ci']['classification'] = 'merge_conflict_fetch_failed';
            $diagnostics['ci']['attempts'] = $attempts;
            $diagnostics['ci']['fetch_error'] = $e->getMessage();
            $this->publication->respondToPullRequest($request, self::MERGE_CONFLICT_FETCH_FAILED_MESSAGE);
            if (!$this->store->transitionWaitingCi(
                $request->jobId, Store::AWAITING_ACTION, $request->workerId, $this->controllerToken($request),
                $diagnostics, 'Coder CI: merge_conflict_fetch_failed', ($this->clock)(),
            )) {
                return null;
            }

            return Store::AWAITING_ACTION;
        }

        // Record a durable fetch-failure attempt, so the next poll counts it and, after the ceiling, escalates.
        $key = self::CONFLICT_RESOLVE_FETCH_PREFIX.":{$request->jobId}:{$head}:".$attempts;
        $this->store->beginPublication($repository, $key, $request->jobId, 'conflict_resolve_fetch', ['head' => $head, 'error' => $e->getMessage()], ($this->clock)());
        $this->store->confirmPublication($repository, $key, ['head' => $head, 'error' => $e->getMessage()], ($this->clock)());

        return null;
    }

    /**
     * Best-effort base pre-fetch for the finding/CI fix runs whose engine may merge the base. Unlike the
     * merge-conflict path, the merge is optional, so a transient fetch failure is logged and the fix run
     * still starts; the topology guard then verifies against whatever `origin/<base>` is present.
     */
    private function prefetchBase(string $repository, string $worktree): void
    {
        try {
            $this->clients->forAction(IdentityRouter::FETCH)->fetch($repository, $this->publication->baseBranch(), $worktree);
        } catch (\Throwable $e) {
            Log::line("warning: coder fix-run base pre-fetch failed for {$repository}: ".$e->getMessage());
        }
    }

    /** @param list<Check> $pending */
    private function awaitingAction(
        PublicationRequest $request,
        ?string $head,
        ?string $base,
        string $classification,
        ?Check $check,
        ?BaseCheck $baseCheck,
        array $pending = [],
    ): ?string {
        $diagnostics = $this->ciDiagnostics($request, $head, $base, $classification, $check, $baseCheck, $pending);
        if (!$this->store->transitionWaitingCi(
            $request->jobId, Store::AWAITING_ACTION, $request->workerId, $this->controllerToken($request), $diagnostics, 'Coder CI: '.$classification, ($this->clock)(),
        )) {
            return null;
        }

        return Store::AWAITING_ACTION;
    }

    /** The controller's own lease token, read directly from storage; the worker never receives it. */
    private function controllerToken(PublicationRequest $request): string
    {
        return $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
    }

    /** @param list<Check> $pending
     * @return array<string, mixed>
     */
    private function ciDiagnostics(
        PublicationRequest $request,
        ?string $head,
        ?string $base,
        string $classification,
        ?Check $check,
        ?BaseCheck $baseCheck,
        array $pending = [],
    ): array {
        $job = $this->store->job($request->jobId) ?? throw new \RuntimeException('The coder CI job disappeared.');
        $diagnostics = $job['diagnostics'];
        $diagnostics['ci'] = [
            'classification' => $classification,
            'head' => $head,
            'base' => $base,
            'check' => $check === null ? null : self::checkEvidence($check),
            'base_check' => $baseCheck === null ? null : ['conclusion' => $baseCheck->conclusion, 'status' => $baseCheck->status],
            'pending' => array_map(self::checkEvidence(...), $pending),
            'at' => ($this->clock)(),
        ];

        return $diagnostics;
    }

    /** @param array<string, mixed> $pr
     * @return array<string, mixed>
     */
    private function mergeConflictDiagnostics(PublicationRequest $request, string $head, string $base, array $pr): array
    {
        $job = $this->store->job($request->jobId) ?? throw new \RuntimeException('The coder CI job disappeared.');
        $diagnostics = $job['diagnostics'];
        $diagnostics['ci'] = [
            'classification' => 'merge_conflict',
            'head' => $head,
            'base' => $base,
            'base_ref' => is_string($pr['base']['ref'] ?? null) && $pr['base']['ref'] !== '' ? $pr['base']['ref'] : 'master',
            'mergeable' => $pr['mergeable'] ?? null,
            'mergeable_state' => $pr['mergeable_state'] ?? null,
            'at' => ($this->clock)(),
        ];

        return $diagnostics;
    }

    /** @return list<Check> */
    private function checks(string $repository, string $head): array
    {
        $runs = $this->clients->polling()->checkRuns($repository, $head);
        $workflows = $this->clients->polling()->workflowRuns($repository, $head);

        return $this->buildChecks($runs, $workflows);
    }

    /**
     * @param list<array<string, mixed>> $checkRuns
     * @param list<array<string, mixed>> $workflowRuns
     *
     * @return list<Check>
     */
    private function buildChecks(array $checkRuns, array $workflowRuns): array
    {
        $bySuite = [];
        foreach ($workflowRuns as $run) {
            $suite = $run['check_suite_id'] ?? null;
            if (is_int($suite) || (is_string($suite) && ctype_digit($suite))) {
                $bySuite[(int) $suite] = $run;
            }
        }
        $checks = [];
        foreach ($checkRuns as $raw) {
            $id = $raw['id'] ?? null;
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                continue;
            }
            $appSlug = (string) ($raw['app']['slug'] ?? '');
            $suite = $raw['check_suite']['id'] ?? null;
            $run = null;
            if ($appSlug === CheckClassifier::ACTIONS_APP_SLUG && (is_int($suite) || (is_string($suite) && ctype_digit($suite)))) {
                $run = $bySuite[(int) $suite] ?? null;
            }
            $check = new Check(
                (int) $id,
                (string) ($raw['name'] ?? ''),
                $appSlug,
                is_string($raw['conclusion'] ?? null) ? $raw['conclusion'] : null,
                (string) ($raw['status'] ?? ''),
                self::nullableInt($run['id'] ?? null),
                is_string($run['name'] ?? null) ? $run['name'] : null,
                is_string($run['status'] ?? null) ? $run['status'] : null,
                self::nullableInt($run['run_attempt'] ?? null),
                [],
                is_string($raw['completed_at'] ?? null) ? $raw['completed_at'] : null,
            );
            $checks[] = $check;
        }
        // Drop a stale `cancelled` check whose identity is handled by a sibling — a green `success`
        // sibling (already passed) or a still queued/in-progress replacement run — from the single
        // check list built here, so evaluate(), isReady() and the re-check inside markReadyIfCurrent()
        // all consume the identical filtered list. Filtering here (not in evaluate()) is what lets the
        // `success`-sibling case reach `ready` and the in-flight-sibling case reach the pending wait
        // instead of failing closed.
        $kept = [];
        foreach ($checks as $check) {
            if ($this->isStaleCancelled($check, $checks)) {
                continue;
            }
            $kept[] = $check;
        }
        // Rebuild the identity map over the kept checks only, so the "exclude self" index below aligns
        // with the filtered list rather than the pre-filter order (a dropped `cancelled` check would
        // otherwise shift the indices and leak its own or a sibling conclusion into a neighbour).
        $identity = [];
        foreach ($kept as $check) {
            $identity[self::identityKey($check)][] = $check->conclusion;
        }
        // Fill same-identity conclusions (excluding self) over the kept checks only, for flaky
        // detection. The `cancelled`+`success` sibling case is deliberately asymmetric with the
        // `failure`+`success` sibling case: a `failure` is a real signal and stays `FLAKY` -> rerun,
        // while a `cancelled` is a cancel-in-progress artifact and is dropped -> ready.
        $result = [];
        $seen = [];
        foreach ($kept as $check) {
            $key = self::identityKey($check);
            $index = $seen[$key] ?? 0;
            $seen[$key] = $index + 1;
            $conclusions = $identity[$key];
            unset($conclusions[$index]);
            $result[] = new Check(
                $check->id, $check->name, $check->appSlug, $check->conclusion, $check->status,
                $check->workflowRunId, $check->workflowName, $check->workflowRunStatus, $check->runAttempt,
                array_values($conclusions), $check->completedAt,
            );
        }

        return $result;
    }

    /**
     * A `cancelled` check is a normal artifact of `concurrency: cancel-in-progress` (or of a re-run),
     * never a rerun-able failure. It is dropped when its identity is handled by a sibling: a green
     * `success` sibling means the check already passed (reach `ready`), and a still queued/in-progress
     * sibling means a replacement run is in flight (let it drive the wait). Without either there is no
     * proof the check ever passed, so it is kept and fails closed to `uncertain` in evaluate().
     *
     * @param list<Check> $checks every same-head check
     */
    private function isStaleCancelled(Check $check, array $checks): bool
    {
        if ($check->conclusion === null || strtolower($check->conclusion) !== 'cancelled') {
            return false;
        }
        $key = self::identityKey($check);
        foreach ($checks as $sibling) {
            if ($sibling->id === $check->id || self::identityKey($sibling) !== $key) {
                continue;
            }
            if ($sibling->status !== 'completed') {
                return true;
            }
            if ($sibling->conclusion !== null && strtolower($sibling->conclusion) === 'success') {
                return true;
            }
        }

        return false;
    }

    /** @param list<Check> $baseChecks */
    private function matchBase(Check $check, array $baseChecks): BaseCheck|string|null
    {
        $key = self::identityKey($check);
        $matches = [];
        foreach ($baseChecks as $base) {
            if (self::identityKey($base) === $key) {
                $matches[] = $base;
            }
        }
        if (count($matches) > 1) {
            return 'ambiguous';
        }
        if ($matches === []) {
            return null;
        }
        $base = $matches[0];

        return new BaseCheck($base->conclusion, $base->status);
    }

    /** @return list<string>|null annotation messages; null when unreadable */
    private function readAnnotations(string $repository, Check $check): ?array
    {
        try {
            return $this->clients->polling()->checkAnnotations($repository, $check->id);
        } catch (GithubHttpException $e) {
            if ($e->status === 403) {
                throw $e; // a 403 is handled by poll(): fail closed to awaiting_action
            }

            return null; // any other HTTP refusal makes the annotations unreadable -> uncertain
        } catch (\Throwable) {
            return null;
        }
    }

    private function backoffElapsed(Check $check, int $used): bool
    {
        $backoffs = $this->config->rerunBackoffSeconds;
        $backoff = $backoffs[$used] ?? ($backoffs === [] ? 0 : $backoffs[count($backoffs) - 1]);
        $parsed = $check->completedAt === null ? false : strtotime($check->completedAt);
        $completed = $parsed === false ? ($this->clock)() : $parsed;

        return ($this->clock)() >= $completed + $backoff;
    }

    private static function identityKey(Check $check): string
    {
        if ($check->appSlug === CheckClassifier::ACTIONS_APP_SLUG && $check->workflowName !== null && $check->workflowName !== '') {
            return $check->appSlug."\0".$check->workflowName."\0".$check->name;
        }

        return $check->appSlug."\0".$check->name;
    }

    private static function identityToken(Check $check): string
    {
        return substr(hash('sha256', self::identityKey($check)), 0, 16);
    }

    private static function eventKey(PublicationRequest $request, string $head, string $kind, string $id): string
    {
        return 'ci:'.$kind.':'.$request->jobId.':'.$head.':'.$id;
    }

    private static function sha(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? strtolower($value) : null;
    }

    /**
     * A definitively conflicted pull request. `mergeable === null` / `mergeable_state === 'unknown'`
     * (GitHub has not computed it yet) and `blocked`/`unstable` are deliberately NOT conflicts, so a
     * fresh push or a PR waiting on required checks cannot be misread as one.
     *
     * @param array<string, mixed> $pr
     */
    private static function isConflicted(array $pr): bool
    {
        return ($pr['mergeable'] ?? null) === false
            || ($pr['mergeable_state'] ?? null) === 'dirty';
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    /** @return array<string, mixed> */
    private static function checkEvidence(Check $check): array
    {
        return [
            'id' => $check->id,
            'name' => $check->name,
            'app' => $check->appSlug,
            'conclusion' => $check->conclusion,
            'status' => $check->status,
            'workflow_name' => $check->workflowName,
            'run_attempt' => $check->runAttempt,
        ];
    }
}
