<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\PublicationRequest;
use GpsLab\WorkspaceAssistant\Coder\Store;

/**
 * Trusted review feedback for one standalone coder pull request.
 *
 * It collects immutable findings, keeps head protection (an outdated finding cannot drive a new head),
 * publishes coder-actor responses that reference the immutable finding id with durable idempotency and
 * crash reconciliation, and bounds dispute rounds separately from reviewed commits. A rebuttal creates
 * no commit and does not advance the pull request automatically; re-review remains a manual author
 * action (reopen / mark ready / invoke the manual Assistant review).
 */
final readonly class ReviewController
{
    /** @var \Closure():int */
    private \Closure $clock;

    /** @param \Closure():int|null $clock */
    public function __construct(
        private Store $store,
        private PublicationController $publication,
        private ReviewTrust $trust,
        private Config $config,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /**
     * Persist trusted findings for a head and mark findings collected against any other head outdated.
     * The immutable ids are kept, so a later response still references the same finding.
     *
     * @param list<Finding> $findings
     */
    public function collect(int $jobId, string $collectedHead, array $findings): void
    {
        foreach ($findings as $finding) {
            $this->assertFindingTrusted($finding);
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
        if ($kind === 'fix' && !self::hasCommitEvidence($evidence)) {
            throw new \InvalidArgumentException('A fix response needs a commit reference and verification evidence.');
        }
        if ($kind === 'rebuttal') {
            unset($evidence['commit']);
        }
        $repository = (string) ($this->store->job($request->jobId)['repository'] ?? '');
        if ($repository === '') {
            throw new \RuntimeException('The coder finding-response job disappeared.');
        }
        $record = $this->store->beginFindingResponse($repository, $finding->id, $request->jobId, $kind, $evidence, ($this->clock)());
        if ($record['state'] === 'confirmed') {
            return $record['result'] ?? [];
        }
        $result = $this->publication->respondToFinding($request, $finding->id, $kind, $message);
        $this->store->confirmFindingResponse($repository, $finding->id, ['comment' => $result], ($this->clock)());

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
    private static function hasCommitEvidence(array $evidence): bool
    {
        foreach (['commit', 'commit_sha', 'head'] as $key) {
            $value = $evidence[$key] ?? null;
            if (is_string($value) && preg_match('/^[0-9a-f]{40}$/', strtolower($value)) === 1) {
                return true;
            }
        }

        return isset($evidence['verification']) && is_array($evidence['verification']) && $evidence['verification'] !== [];
    }
}
