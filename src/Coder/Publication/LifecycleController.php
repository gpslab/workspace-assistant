<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Github\PullRequestMergeability;
use GpsLab\WorkspaceAssistant\Coder\PublicationRequest;
use GpsLab\WorkspaceAssistant\Coder\Store;

/** Remote terminal reconciliation, conflict recovery and author cancellation for standalone coder jobs. */
final readonly class LifecycleController
{
    /**
     * The CI classifications that park a job in `awaiting_action` until a human resolves a merge
     * conflict and pushes a new head. Only these are auto-resumed; other `awaiting_action` causes
     * (e.g. `no_success`) need a human decision and are never resumed here.
     *
     * @var list<string>
     */
    private const array MERGE_CONFLICT_CLASSIFICATIONS = [
        'merge_conflict_fetch_failed',
        'merge_conflict_unresolvable',
        'merge_conflict_ceiling',
    ];

    /** @var \Closure():int */
    private \Closure $clock;

    /** @param \Closure():int|null $clock */
    public function __construct(
        private Store $store,
        private IdentityRouter $clients,
        private PublicationController $publication,
        private CleanupScheduler $cleanup,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /** Return done/cancelled only after labels, branch, lease, cursor and cleanup are all handled. */
    public function poll(PublicationRequest $request): ?string
    {
        $job = $this->store->job($request->jobId);
        if ($job === null) {
            throw new \RuntimeException('The coder lifecycle job disappeared.');
        }
        if (in_array($job['state'], [Store::DONE, Store::CANCELLED], true)) {
            if ($job['cleanup_scheduled_at'] === null) {
                // A crash after terminal release but before scheduling remains recoverable.
                $this->cleanup->schedule($request->jobId, $request->worktree);
            }

            return $job['state'];
        }
        if ($job['cancellation_requested']) {
            return $this->finish($request, Store::CANCELLED, 'author cancellation');
        }
        $repository = (string) $job['repository'];
        $issueNumber = $job['issue_number'];
        if (!is_int($issueNumber)) {
            throw new \RuntimeException('A standalone lifecycle job requires an issue.');
        }
        $issue = $this->clients->polling()->issue($repository, $issueNumber);
        $number = $job['pull_request_number'];
        $pr = is_int($number)
            ? $this->clients->polling()->pullRequest($repository, $number)
            : $this->clients->polling()->findPullRequest($repository, $request->branch);
        // A merge may close its linked issue; merge evidence takes precedence over issue closure.
        if ($pr !== null && ($pr['merged'] ?? false) === true) {
            return $this->finish($request, Store::DONE, 'pull request merged');
        }
        if ($pr !== null && ($pr['state'] ?? 'open') === 'closed') {
            return $this->finish($request, Store::CANCELLED, 'pull request closed without merge');
        }
        if (($issue['state'] ?? 'open') === 'closed') {
            return $this->finish($request, Store::CANCELLED, 'issue closed');
        }
        // A merge-conflict `awaiting_action` job whose pull request head advanced (a human resolved the
        // conflict and pushed a new head) and is no longer conflicted resumes the CI/review loop. This
        // runs after the terminal checks, so a resolved-then-merged/closed PR is never re-opened.
        if ($job['state'] === Store::AWAITING_ACTION && $pr !== null
            && $this->recoverConflictResolution($request, $job, $pr)) {
            return Store::WAITING_CI_REVIEW;
        }

        return null;
    }

    public function cancel(PublicationRequest $request, string $reason = 'author cancellation'): string
    {
        if (!$this->store->requestCancellation($request->jobId, $request->workerId, $this->controllerToken($request), $reason, ($this->clock)())) {
            throw new \RuntimeException('The controller lease expired before author cancellation.');
        }

        return $this->finish($request, Store::CANCELLED, $reason);
    }

    private function finish(PublicationRequest $request, string $state, string $reason): string
    {
        $this->publication->setLifecycleLabel($request, PublicationController::DO_IT, false, true);
        $this->publication->setLifecycleLabel($request, PublicationController::IN_PROGRESS, false, true);
        $this->publication->deleteBranch($request, true);
        if (!$this->store->terminate($request->jobId, $request->workerId, $this->controllerToken($request), $state, $reason, ($this->clock)())) {
            throw new \RuntimeException('The controller lease was lost before terminal release.');
        }
        $this->cleanup->schedule($request->jobId, $request->worktree, ($this->clock)());

        return $state;
    }

    /** The controller's own lease token, read directly from storage; the worker never receives it. */
    private function controllerToken(PublicationRequest $request): string
    {
        return $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
    }

    /**
     * Resume a merge-conflict `awaiting_action` job whose pull request head advanced past the stored
     * `current_head` (SHA inequality, not git ancestry — a force-push after a manual resolution is a
     * valid new head) and is no longer conflicted. The transition is a single atomic write of both the
     * state and the new head, so a subsequent fix run's stale-head guard sees a consistent base head.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $pr
     */
    private function recoverConflictResolution(PublicationRequest $request, array $job, array $pr): bool
    {
        if (!in_array((string) ($job['diagnostics']['ci']['classification'] ?? null), self::MERGE_CONFLICT_CLASSIFICATIONS, true)) {
            return false;
        }
        $head = self::sha($pr['head']['sha'] ?? null);
        $current = self::sha($job['current_head'] ?? null);
        if ($head === null || $current === null || hash_equals($current, $head)) {
            return false;
        }
        if (PullRequestMergeability::isConflicted($pr)) {
            return false;
        }
        // Fetch the human's pushed head into the shared object store before the transition, so the
        // worker's first fix run after recovery can reset the stale branch to it. A transient fetch
        // failure leaves the recovery incomplete and is retried on the next poll, never half-applied.
        try {
            $this->clients->forAction(IdentityRouter::FETCH)->fetch((string) $job['repository'], $request->branch, $request->worktree);
        } catch (\Throwable) {
            return false;
        }

        return $this->store->recoverConflictResolution($request->jobId, $request->workerId, $this->controllerToken($request), $head, ($this->clock)());
    }

    private static function sha(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? strtolower($value) : null;
    }
}
