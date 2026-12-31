<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\FixRunPrompt;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\PublicationRequest;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Log;

/**
 * Trusted review feedback for one standalone coder pull request.
 *
 * It collects immutable findings, keeps head protection (an outdated finding cannot drive a new head),
 * publishes coder-actor responses that reference the immutable finding id with durable idempotency and
 * crash reconciliation, and bounds dispute rounds separately from reviewed commits. A rebuttal creates
 * no commit and does not advance the pull request automatically; re-review remains a manual author
 * action (reopen / mark ready / invoke the manual Assistant review).
 *
 * The polling pass collects trusted findings from a ready pull request, skips non-blocking findings
 * (those whose body opens with a non-blocking severity label) at collection, and drives a bounded,
 * idempotent coder fix run for the remaining blocking findings, mirroring the CI pass. A trusted
 * top-level `changes_requested` review that landed on an already-outdated commit is additionally
 * flagged with one idempotent coder comment on the pull request, so the stale-review state is never
 * invisible to a human. A rebuttal requires engine judgement and stays on the engine-mediated path
 * (`respond()` / `dispute()`), never an autonomous controller verdict.
 */
final readonly class ReviewController
{
    /** @var \Closure():int */
    private \Closure $clock;

    /** @var \Closure(string):void */
    private \Closure $logger;

    /** @param \Closure():int|null $clock
     *  @param \Closure(string):void|null $logger */
    public function __construct(
        private Store $store,
        private IdentityRouter $clients,
        private PublicationController $publication,
        private ReviewTrust $trust,
        private Config $config,
        ?\Closure $clock = null,
        ?\Closure $logger = null,
    ) {
        $this->clock = $clock ?? time(...);
        $this->logger = $logger ?? static function (string $message): void {
            Log::line($message);
        };
    }

    /**
     * Persist trusted findings for a head and mark findings collected against any other head outdated.
     * The immutable ids are kept, so a later response still references the same finding.
     *
     * A manual Assistant review additionally proves its authenticated marker: `$reviewBody` carries
     * `<!-- coder:review run=… sha=… -->`, validated against `$runId` and the reviewed SHA (the
     * collected head). Machine findings from the cold reviewer or the reviewer service user carry no
     * marker and pass `$reviewBody` as null.
     *
     * @param list<Finding> $findings
     */
    public function collect(int $jobId, string $collectedHead, array $findings, ?string $reviewBody = null, ?string $runId = null): void
    {
        $job = $this->store->job($jobId);
        if ($job !== null && ($job['source'] ?? Store::SOURCE_STANDALONE) === Store::SOURCE_EPIC) {
            // Epic jobs are handed off to the epic orchestrator after their draft pull request is
            // published: the standalone trusted review loop never collects findings on them.
            throw new \RuntimeException('The standalone review loop never collects findings on an epic job.');
        }
        foreach ($findings as $finding) {
            $this->assertFindingTrusted($finding);
        }
        if ($reviewBody !== null) {
            $error = $this->trust->reviewerMarkerError($this->trust->reviewerLogin(), $reviewBody, $runId ?? '', $collectedHead);
            if ($error !== null) {
                throw new \InvalidArgumentException($error);
            }
        }
        $this->store->markFindingsOutdated($jobId, $collectedHead, ($this->clock)());
        $this->store->recordFindings($jobId, $findings, ($this->clock)());
    }

    private function assertFindingTrusted(Finding $finding): void
    {
        if ($this->trust->isTrustedHuman($finding->author)) {
            return;
        }
        $error = $this->trust->machineFindingError($finding->author);
        if ($error !== null) {
            throw new \InvalidArgumentException($error);
        }
    }

    /**
     * Poll the trusted review loop for one `waiting_ci_review` job. A ready (non-draft) pull request is
     * read for its reviews and inline review comments, trusted authors are mapped into immutable
     * findings, non-blocking findings are skipped at collection, and the active, not-yet-processed
     * blocking findings drive a single bounded coder fix run exactly like the CI regression path.
     * Already-processed findings are skipped and the processed-event keys survive restarts, so a
     * repeated poll cannot duplicate a fix run.
     */
    public function poll(PublicationRequest $request): ?string
    {
        $job = $this->store->job($request->jobId);
        if ($job === null) {
            throw new \RuntimeException('The coder review job disappeared.');
        }
        if (($job['source'] ?? Store::SOURCE_STANDALONE) === Store::SOURCE_EPIC) {
            // The epic orchestrator owns the epic task's review lifecycle; the standalone trusted loop
            // never touches an epic job (its own REQUEST_CHANGES drives an epic fix run instead).
            throw new \RuntimeException('The standalone review loop never touches an epic job.');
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
            throw new \RuntimeException('A standalone review job requires a pull request.');
        }
        $pr = $this->clients->polling()->pullRequest($repository, $number);
        if ($pr === null) {
            throw new \RuntimeException('The coder pull request disappeared before trusted review.');
        }
        if (($pr['draft'] ?? true) === true) {
            return null; // A draft pull request cannot have been reviewed yet.
        }
        $head = self::sha($pr['head']['sha'] ?? null);
        if ($head === null) {
            throw new \RuntimeException('The coder pull request has no resolvable head SHA.');
        }

        $collected = $this->collectFindings($request->jobId, $repository, $number, $head);
        if ($collected['findings'] !== []) {
            $this->collect($request->jobId, $head, $collected['findings']);
        }
        // Start the fix run for the active blocking findings first, so a failure to flag a stale
        // review (a supplementary coder comment) can never prevent the fix run from starting.
        $state = $this->requestFixes($request, $repository, $head);
        foreach ($collected['stale_reviews'] as $stale) {
            $this->publication->respondToStaleReview($request, $stale['review_id'], $stale['old_sha'], $head);
        }

        return $state;
    }

    /**
     * Collect the trusted findings of the ready pull request in source order, plus the trusted
     * top-level `changes_requested` reviews whose `commit_id` no longer equals the current head and
     * that were never acted on.
     *
     * @return array{findings: list<Finding>, stale_reviews: list<array{review_id:string, old_sha:string}>}
     */
    private function collectFindings(int $jobId, string $repository, int $number, string $head): array
    {
        $processed = array_fill_keys($this->store->processedEventKeys($jobId), true);
        $findings = [];
        $staleReviews = [];
        foreach ($this->clients->polling()->reviews($repository, $number) as $review) {
            $finding = $this->findingFromReview($review, $head);
            if ($finding !== null && !self::isNonBlocking($finding->body)) {
                $findings[] = $finding;
            }
            // A trusted top-level `changes_requested` review bound to a non-head commit is stale: its
            // finding is still collected as outdated below, but the PR must also carry one coder comment
            // so the stale-review state is not invisible to a human. A review that already drove a fix
            // run against its own commit is deliberately skipped — the coder has acted on it, so it is
            // not the "landed after the head moved" race #375 describes.
            if ($finding !== null && $finding->outdated
                && !isset($processed['review:finding:'.$jobId.':'.$finding->commitId.':'.$finding->id])) {
                $staleReviews[] = ['review_id' => $finding->sourceId, 'old_sha' => $finding->commitId];
            }
        }
        foreach ($this->clients->polling()->reviewComments($repository, $number) as $comment) {
            $finding = $this->findingFromReviewComment($comment, $head);
            if ($finding !== null && !self::isNonBlocking($finding->body)) {
                $findings[] = $finding;
            }
        }

        return ['findings' => $findings, 'stale_reviews' => $staleReviews];
    }

    /** @param array<string, mixed> $review */
    private function findingFromReview(array $review, string $head): ?Finding
    {
        // Only a review that requests changes is an actionable finding; an approval or a generic
        // commented review carries no fix demand (its specifics live in the inline review comments).
        $state = $review['state'] ?? null;
        if (!is_string($state) || strtolower($state) !== 'changes_requested') {
            return null;
        }
        $id = self::numericId($review['id'] ?? null);
        $author = self::login($review['user']['login'] ?? null);
        $commitId = self::sha($review['commit_id'] ?? null);
        $body = self::text($review['body'] ?? null);
        if ($id === null || $author === null || $commitId === null || $body === null || !$this->isTrustedAuthor($author)) {
            return null;
        }

        return Finding::fromGitHub(Finding::SOURCE_REVIEW, $id, $author, $body, null, null, $commitId, $commitId, $head);
    }

    /** @param array<string, mixed> $comment */
    private function findingFromReviewComment(array $comment, string $head): ?Finding
    {
        $id = self::numericId($comment['id'] ?? null);
        $author = self::login($comment['user']['login'] ?? null);
        $commitId = self::sha($comment['commit_id'] ?? null);
        $body = self::text($comment['body'] ?? null);
        if ($id === null || $author === null || $commitId === null || $body === null || !$this->isTrustedAuthor($author)) {
            return null;
        }
        $originalCommitId = self::sha($comment['original_commit_id'] ?? null) ?? $commitId;
        $path = self::text($comment['path'] ?? null);
        $line = self::line($comment);

        return Finding::fromGitHub(Finding::SOURCE_REVIEW_COMMENT, $id, $author, $body, $path, $line, $commitId, $originalCommitId, $head);
    }

    /** A trusted finding comes from the cold reviewer, the reviewer service user or an allowlisted trusted human. */
    private function isTrustedAuthor(string $author): bool
    {
        if ($this->trust->isTrustedHuman($author)) {
            return true;
        }

        return $this->trust->machineFindingError($author) === null;
    }

    /**
     * A trusted finding is blocking unless its body opens with a non-blocking severity label. An
     * explicit blocking marker (`must-fix`/`must fix`/`blocker`) always wins, and a negated label
     * ("not a nit", "not minor", "not optional") is blocking. The filter fails closed to blocking: an
     * unrecognized body or no leading label at all stays blocking. Matching is case-insensitive and
     * word-bounded, so `nit` never fires on a word like "initialization".
     */
    private static function isNonBlocking(string $body): bool
    {
        // An explicit blocking severity label always wins over any non-blocking wording elsewhere.
        if (preg_match('/^\s*(?:\*\*)?(?:must[- ]fix|blocker)\b/i', $body) === 1) {
            return false;
        }

        // A negated non-blocking label is blocking: "not a nit", "not minor", "not optional".
        if (preg_match('/^\s*(?:\*\*)?not(?:\s+a)?\s+(?:nit|minor|should[- ]fix|optional)\b/i', $body) === 1) {
            return false;
        }

        // Only a leading non-blocking severity label ("nit", "minor", "should fix", "optional") or its
        // negation "not a blocker" marks a finding non-blocking.
        return preg_match('/^\s*(?:\*\*)?(?:not(?:\s+a)?\s+blocker|nit|minor|should[- ]fix|optional)\b/i', $body) === 1;
    }

    /** Request one fix run for the active, not-yet-processed findings, mirroring the CI regression path. */
    private function requestFixes(PublicationRequest $request, string $repository, string $head): ?string
    {
        $processed = array_fill_keys($this->store->processedEventKeys($request->jobId), true);
        $findings = [];
        foreach ($this->store->activeFindings($request->jobId, $head) as $finding) {
            if (!isset($processed[self::eventKey($request, $head, $finding->id)])) {
                $findings[] = $finding;
            }
        }
        if ($findings === []) {
            return null;
        }
        $ids = array_map(static fn (Finding $finding): string => $finding->id, $findings);
        // Pre-fetch the base over HTTPS so a fix run that merges it verifies against a fresh ref (the
        // merge is optional, so a failed pre-fetch is tolerated here — unlike the merge-conflict path).
        try {
            $this->clients->forAction(IdentityRouter::FETCH)->fetch($repository, $this->publication->baseBranch(), $request->worktree);
        } catch (\Throwable $e) {
            ($this->logger)("warning: coder review fix-run base pre-fetch failed for {$repository}: ".$e->getMessage());
        }
        // Request first: when the row does not change (lease mismatch or cancellation) the findings
        // must not be consumed, so a later poll on this head can still start the fix run.
        if (!$this->store->requestFixRun(
            $request->jobId,
            $request->workerId,
            $this->controllerToken($request),
            $head,
            ['kind' => FixRunPrompt::KIND_FINDING, 'finding_ids' => $ids],
            $this->reviewDiagnostics($request, $head, $ids),
            'Coder review: accepted findings',
            ($this->clock)(),
        )) {
            return null;
        }
        foreach ($ids as $id) {
            $this->store->recordProcessedEvent($repository, self::eventKey($request, $head, $id), $request->jobId, ($this->clock)());
        }
        // Acknowledge each accepted inline review comment only after the fix run really started.
        foreach ($findings as $finding) {
            if ($finding->sourceType === Finding::SOURCE_REVIEW_COMMENT) {
                $this->reactToFinding($repository, $finding);
            }
        }

        return Store::RUNNING;
    }

    /** Best-effort 👀 on one accepted inline review comment; a failure is logged, never thrown. */
    private function reactToFinding(string $repository, Finding $finding): void
    {
        try {
            $this->clients->forAction(IdentityRouter::REACT)->reactToReviewComment($repository, (int) $finding->sourceId);
        } catch (\Throwable $e) {
            ($this->logger)("warning: coder review could not react 👀 on the inline review comment '{$finding->id}': ".$e->getMessage());
        }
    }

    /** The controller's own lease token, read directly from storage; the worker never receives it. */
    private function controllerToken(PublicationRequest $request): string
    {
        return $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
    }

    /** @param list<string> $findingIds
     * @return array<string, mixed>
     */
    private function reviewDiagnostics(PublicationRequest $request, string $head, array $findingIds): array
    {
        $job = $this->store->job($request->jobId) ?? throw new \RuntimeException('The coder review job disappeared.');
        $diagnostics = $job['diagnostics'];
        $diagnostics['review'] = [
            'classification' => 'accepted_findings',
            'head' => $head,
            'finding_ids' => $findingIds,
            'at' => ($this->clock)(),
        ];

        return $diagnostics;
    }

    private static function eventKey(PublicationRequest $request, string $head, string $findingId): string
    {
        return 'review:finding:'.$request->jobId.':'.$head.':'.$findingId;
    }

    private static function numericId(mixed $value): ?string
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) ? (string) $value : null;
    }

    private static function login(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function sha(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f]{40}$/', strtolower($value)) === 1 ? strtolower($value) : null;
    }

    /** @param array<string, mixed> $comment */
    private static function line(array $comment): ?int
    {
        foreach (['line', 'original_line', 'position'] as $key) {
            $value = $comment[$key] ?? null;
            if (is_int($value) && $value > 0) {
                return $value;
            }
            if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return null;
    }

    /** A response may only answer a trusted finding that is still active for the request head. */
    private function assertActiveForHead(PublicationRequest $request, Finding $finding): void
    {
        foreach ($this->store->activeFindings($request->jobId, $request->head) as $active) {
            if (hash_equals($active->id, $finding->id)) {
                return;
            }
        }
        throw new \RuntimeException("The finding '{$finding->id}' is not active for head '{$request->head}'; a stale, outdated or untrusted finding cannot drive a new head.");
    }

    /** @return list<Finding> findings that may drive `$head` (current and not outdated) */
    public function activeForHead(int $jobId, string $head): array
    {
        return $this->store->activeFindings($jobId, $head);
    }

    /**
     * Publish one coder response to a finding through the controller's coder identity.
     *
     * A fix must name its commit and verification evidence; a rebuttal is an argued disagreement
     * grounded in code, contract or a reproducible check and creates no commit, so it never advances the
     * pull request. The response is idempotent and reconciled by its immutable finding id.
     *
     * @param array<string, mixed> $evidence
     *
     * @return array<string, mixed>
     */
    public function respond(PublicationRequest $request, Finding $finding, string $kind, string $message, array $evidence = []): array
    {
        if (!in_array($kind, ['fix', 'rebuttal'], true)) {
            throw new \InvalidArgumentException("A finding response kind must be fix or rebuttal, not '{$kind}'.");
        }
        $this->assertFindingTrusted($finding);
        $this->assertActiveForHead($request, $finding);
        if ($kind === 'fix' && !self::hasCommitEvidence($request->head, $evidence)) {
            throw new \InvalidArgumentException('A fix response needs a commit reference and verification evidence.');
        }
        if ($kind === 'rebuttal') {
            unset($evidence['commit']);
        }
        $repository = (string) ($this->store->job($request->jobId)['repository'] ?? '');
        if ($repository === '') {
            throw new \RuntimeException('The coder finding-response job disappeared.');
        }
        $record = $this->store->beginFindingResponse($repository, $finding->id, $request->jobId, $kind, $request->head, $evidence, ($this->clock)());
        if ($record['state'] === 'confirmed') {
            return $record['result'] ?? [];
        }
        try {
            $result = $this->publication->respondToFinding($request, $finding->id, $kind, $message);
        } catch (\Throwable $e) {
            $this->store->markFindingResponseUncertain($repository, $finding->id, $kind, $request->head, ($this->clock)());
            throw $e;
        }
        $this->store->confirmFindingResponse($repository, $finding->id, $kind, $request->head, ['comment' => $result], ($this->clock)());

        return $result;
    }

    /**
     * Record one dispute round and bound it. Dispute rounds are counted on the job's `dispute_count`,
     * separate from reviewed commits and from retry intake. At the configured ceiling the method stops
     * and returns an escalation with evidence instead of recording another round; the caller must not
     * keep disputing.
     *
     * @param array<string, mixed> $evidence technical grounding for the dispute
     *
     * @return array<string, mixed>|null null — a round was recorded; non-null — escalated at the ceiling
     */
    public function dispute(PublicationRequest $request, Finding $finding, string $reason, array $evidence = []): ?array
    {
        $job = $this->store->job($request->jobId);
        $count = (int) ($job['dispute_count'] ?? 0);
        if ($count >= $this->config->maxDisputeRounds) {
            return [
                'escalated' => true,
                'finding' => $finding->id,
                'dispute_rounds' => $count,
                'ceiling' => $this->config->maxDisputeRounds,
                'evidence' => $evidence,
                'at' => ($this->clock)(),
            ];
        }
        $this->store->recordDispute($request->jobId, $reason, ['finding' => $finding->id, ...$evidence], ($this->clock)());

        return null;
    }

    /** @param array<string, mixed> $evidence */
    private static function hasCommitEvidence(string $head, array $evidence): bool
    {
        $commit = null;
        foreach (['commit', 'commit_sha', 'head'] as $key) {
            $value = $evidence[$key] ?? null;
            if (is_string($value) && preg_match('/^[0-9a-f]{40}$/', strtolower($value)) === 1) {
                $commit = strtolower($value);
                break;
            }
        }

        // The commit must be the job's actual head, not just any well-formed SHA.
        if ($commit === null || !hash_equals(strtolower($head), $commit)) {
            return false;
        }

        return isset($evidence['verification']) && is_array($evidence['verification']) && $evidence['verification'] !== [];
    }
}
