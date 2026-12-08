<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubHttpException;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\SecretScanner;

/**
 * Terminal `openronin:do-it` label reconciliation for standalone coder jobs without a PR.
 *
 * The worker is credential-free: a crash before publication (`Store::fail()`) or a worker cancellation
 * (`Store::cancel()`) leaves a terminal `failed`/`cancelled` job whose `openronin:do-it` label is still
 * on the issue. The successful path removes that label right after publishing the draft PR, and the
 * terminal cleanup path runs only for controller-owned jobs — neither visits these worker-terminal
 * states, so the label would otherwise stay forever. This reconciler is a separate, lease-free controller
 * pass over `Store::jobs(FAILED)`/`jobs(CANCELLED)` (never `done`): it removes the label only while the
 * job's own label event is still the latest one, first posts a masked, idempotent comment telling the
 * author why the task was dropped, then records a durable once-per-job marker.
 */
final readonly class LabelReconciler
{
    /** HTTP statuses that cannot resolve by retrying: the resource is gone or access was revoked. */
    private const array PERMANENT_STATUSES = [403, 404, 410];

    /** Byte budget for the drop reason: GitHub rejects a comment body over 65536 bytes, so the reason is
     * capped well below that, leaving room for the markers, the sentence and the fenced code block. */
    private const int REASON_MAX_BYTES = 65000;

    /** Sentinel appended when the reason is truncated to fit within {@see self::REASON_MAX_BYTES}. */
    private const string REASON_TRUNCATED = '…[truncated]';

    /** @var \Closure():int */
    private \Closure $clock;

    /** @param \Closure():int|null $clock */
    public function __construct(
        private Store $store,
        private IdentityRouter $clients,
        private Routing $routing,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /**
     * Terminal coder-routed tasks without a PR whose do-it label reconciliation is not yet resolved,
     * oldest first. Repositories no longer routed to the coder are skipped entirely, so a removed
     * allowlist entry can never starve or mutate an issue the controller no longer owns.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(): array
    {
        $jobs = [];
        foreach ([Store::FAILED, Store::CANCELLED] as $state) {
            foreach ($this->store->jobs($state) as $job) {
                if ($job['do_it_label_resolved_at'] === null && $job['pull_request_number'] === null && $job['issue_number'] !== null
                    && $this->routing->isCoderRouted((string) $job['repository'])) {
                    $jobs[] = $job;
                }
            }
        }
        usort($jobs, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $jobs;
    }

    /**
     * Reconcile one terminal task's do-it label. Before removing the label or marking the job resolved it
     * posts one masked, idempotent drop-reason comment through the coder identity, so the author can still
     * see why the task was dropped after the label is gone. Fail-closed: an error reading labels/events,
     * posting the comment or removing the label leaves the marker unset and the label untouched, so the
     * next pass retries — except for a permanent HTTP refusal (403/404/410), which resolves the job so a
     * deleted or transferred issue can never starve newer jobs across passes. A fresh retry label (a newer
     * labeled event) stays silent and removes nothing; a controller-terminated job already explained itself
     * to the author, so the reconciler only marks it resolved.
     *
     * @param array<string, mixed> $job
     */
    public function reconcile(array $job): void
    {
        $repository = (string) $job['repository'];
        $number = $job['issue_number'];
        if (!is_int($number)) {
            throw new \RuntimeException('A standalone label reconciliation requires an issue.');
        }
        try {
            $issue = $this->clients->polling()->issue($repository, $number);
            $labels = $issue['_labels'] ?? [];
            if (!is_array($labels)) {
                throw new \RuntimeException('GitHub returned no issue label list.');
            }
            $lastLabeledId = $this->lastLabeledId($this->clients->polling()->issueEvents($repository, $number));
            $labelEventId = $job['diagnostics']['label_event_id'] ?? null;
            if ($lastLabeledId === null || !is_string($labelEventId) || $labelEventId === '' || $labelEventId !== $lastLabeledId) {
                // Provenance unknown or superseded: a fresh retry label carries a newer event id and must
                // never be removed by this job, and the reconciler stays silent (the human is retrying).
                $this->markResolved($job);

                return;
            }
            // Only a worker-terminal job needs the reconciler to surface the drop reason. A controller-
            // terminated job (refusal, author cancellation, merge or close) already told the author, so the
            // reconciler must not duplicate that explanation.
            if (($job['diagnostics']['terminal'] ?? null) === null) {
                $this->postDropReason($job, $repository, $number);
            }
            if (in_array(PublicationController::DO_IT, $labels, true)) {
                $this->clients->forAction(IdentityRouter::LABEL)->removeLabel($repository, $number, PublicationController::DO_IT);
            }
        } catch (GithubHttpException $e) {
            if (!in_array($e->status, self::PERMANENT_STATUSES, true)) {
                throw $e;
            }
        }
        $this->markResolved($job);
    }

    /**
     * Post one idempotent comment explaining why the task was dropped, through the coder identity.
     *
     * The comment carries a deterministic per-job marker, so a crash between the comment and the label
     * removal never duplicates it. Dedup is a marker scan with the same coder-author check as
     * `respondToFinding`: a forged marker from another author is ignored, never treated as our publication.
     * The reason is masked, capped and fenced by {@see self::dropReason()} so a long raw engine error can
     * never overflow GitHub's body limit or render markdown / fire @mentions.
     *
     * @param array<string, mixed> $job
     */
    private function postDropReason(array $job, string $repository, int $number): void
    {
        $marker = '<!-- openronin:do-it-reconcile:'.$job['id'].' -->';
        $coderLogin = $this->clients->coder->selfLogin();
        foreach ($this->clients->polling()->comments($repository, $number) as $comment) {
            if (!str_contains((string) ($comment['body'] ?? ''), $marker)) {
                continue;
            }
            // Reconcile only a coder-authored comment carrying the compatibility marker; a forged
            // marker from any other author is ignored, never treated as our publication.
            if (PublicationController::coderCommentError($coderLogin, (string) ($comment['user']['login'] ?? ''), (string) ($comment['body'] ?? '')) === null) {
                return;
            }
        }
        $body = PublicationController::BOT_MARKER."\n".$marker."\n".$this->dropReason($job);
        $this->clients->forAction(IdentityRouter::COMMENT)->comment($repository, $number, $body);
    }

    /**
     * The human-readable drop reason: `last_error` for a failed job, or the cancellation reason for a
     * cancelled job, falling back to the process cleanup error when no cancellation reason was recorded.
     * The reason is masked first and capped second, then wrapped in a fenced code block, so raw engine
     * text cannot render markdown or fire @mentions and can never overflow the comment body limit.
     *
     * @param array<string, mixed> $job
     */
    private function dropReason(array $job): string
    {
        if ($job['state'] === Store::FAILED) {
            $reason = $job['last_error'] ?? null;
            $outcome = 'failed';
        } else {
            $cancellation = $job['diagnostics']['cancellation'] ?? [];
            $reason = $cancellation['reason'] ?? null;
            if (!is_string($reason) || $reason === '') {
                $reason = $cancellation['reconciliation_error'] ?? null;
            }
            $outcome = 'was cancelled';
        }
        $reason = is_string($reason) && $reason !== '' ? $reason : '(no reason recorded)';
        $reason = self::capReason(SecretScanner::shared()->mask($reason));

        return "The `openronin:do-it` task {$outcome}:\n\n```\n{$reason}\n```";
    }

    /** Mask-then-truncate the raw reason so it stays under the GitHub body ceiling with a sentinel. */
    private static function capReason(string $reason): string
    {
        if (strlen($reason) <= self::REASON_MAX_BYTES) {
            return $reason;
        }

        return mb_strcut($reason, 0, self::REASON_MAX_BYTES - strlen(self::REASON_TRUNCATED)).self::REASON_TRUNCATED;
    }

    /** @param array<string, mixed> $job */
    private function markResolved(array $job): void
    {
        $this->store->markDoItLabelResolved($job['id'], ($this->clock)());
    }

    /**
     * The id of the latest `labeled` event for the do-it label, or null when none is present.
     *
     * @param list<array<string, mixed>> $events
     */
    private function lastLabeledId(array $events): ?string
    {
        $latest = null;
        foreach ($events as $event) {
            if (($event['event'] ?? null) !== 'labeled' || ($event['label']['name'] ?? null) !== PublicationController::DO_IT) {
                continue;
            }
            $id = $event['id'] ?? null;
            if (is_int($id) || (is_string($id) && $id !== '')) {
                $latest = (string) $id;
            }
        }

        return $latest;
    }
}
