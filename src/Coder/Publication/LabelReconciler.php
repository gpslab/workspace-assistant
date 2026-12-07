<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubHttpException;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;

/**
 * Terminal `openronin:do-it` label reconciliation for standalone coder jobs without a PR.
 *
 * The worker is credential-free: a crash before publication (`Store::fail()`) or a worker cancellation
 * (`Store::cancel()`) leaves a terminal `failed`/`cancelled` job whose `openronin:do-it` label is still
 * on the issue. The successful path removes that label right after publishing the draft PR, and the
 * terminal cleanup path runs only for controller-owned jobs — neither visits these worker-terminal
 * states, so the label would otherwise stay forever. This reconciler is a separate, lease-free controller
 * pass over `Store::jobs(FAILED)`/`jobs(CANCELLED)` (never `done`): it removes the label only while the
 * job's own label event is still the latest one, then records a durable once-per-job marker.
 */
final readonly class LabelReconciler
{
    /** HTTP statuses that cannot resolve by retrying: the resource is gone or access was revoked. */
    private const array PERMANENT_STATUSES = [403, 404, 410];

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
     * Reconcile one terminal task's do-it label. Fail-closed: an error reading labels/events or
     * removing the label leaves the marker unset and the label untouched, so the next pass retries —
     * except for a permanent HTTP refusal (403/404/410), which resolves the job so a deleted or
     * transferred issue can never starve newer jobs across passes.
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
            if (!in_array(PublicationController::DO_IT, $labels, true)) {
                // The label is already gone: nothing to remove (idempotent after a crash post-removal).
                $this->markResolved($job);

                return;
            }
            $lastLabeledId = $this->lastLabeledId($this->clients->polling()->issueEvents($repository, $number));
            $labelEventId = $job['diagnostics']['label_event_id'] ?? null;
            if ($lastLabeledId === null || !is_string($labelEventId) || $labelEventId === '' || $labelEventId !== $lastLabeledId) {
                // Provenance unknown or superseded: a fresh retry label carries a newer event id and must
                // never be removed by this job. There is nothing more this job may do.
                $this->markResolved($job);

                return;
            }
            $this->clients->forAction(IdentityRouter::LABEL)->removeLabel($repository, $number, PublicationController::DO_IT);
        } catch (GithubHttpException $e) {
            if (!in_array($e->status, self::PERMANENT_STATUSES, true)) {
                throw $e;
            }
        }
        $this->markResolved($job);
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
