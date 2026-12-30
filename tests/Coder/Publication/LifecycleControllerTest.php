<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Publication\CleanupScheduler;
use GpsLab\WorkspaceAssistant\Coder\Publication\LifecycleController;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\PublicationRequest;
use GpsLab\WorkspaceAssistant\Coder\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(LifecycleController::class)]
#[CoversClass(CleanupScheduler::class)]
final class LifecycleControllerTest extends PublicationTestCase
{
    /** @return iterable<string, array{string,string}> */
    public static function terminalStates(): iterable
    {
        yield 'merged pull request' => ['merged', Store::DONE];
        yield 'closed unmerged pull request' => ['pr_closed', Store::CANCELLED];
        yield 'closed issue' => ['issue_closed', Store::CANCELLED];
        yield 'author cancellation' => ['cancel', Store::CANCELLED];
    }

    #[DataProvider('terminalStates')]
    public function testTerminalHandlingReleasesEverythingAndSuppressesLaterWork(string $cause, string $expected): void
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        $lifecycle = $this->lifecycle();
        if ($cause === 'merged' || $cause === 'pr_closed') {
            $this->transport->pullRequests['acme/repo#70']['state'] = 'closed';
            $this->transport->pullRequests['acme/repo#70']['merged'] = $cause === 'merged';
            if ($cause === 'merged') {
                $this->transport->issues['acme/repo#7']['state'] = 'closed';
            }
        } elseif ($cause === 'issue_closed') {
            $this->transport->issues['acme/repo#7']['state'] = 'closed';
        }

        // Re-adding a lifecycle label after publication must not defeat terminal cleanup.
        $this->transport->issues['acme/repo#7']['labels'][] = ['name' => PublicationController::DO_IT];
        $state = $cause === 'cancel' ? $lifecycle->cancel($request) : $lifecycle->poll($request);

        self::assertSame($expected, $state);
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame($expected, $job['state']);
        self::assertSame([], $this->transport->issues['acme/repo#7']['labels']);
        self::assertArrayNotHasKey('acme/repo:'.$request->branch, $this->transport->branches);
        self::assertNull($job['worker_id']);
        self::assertNull($job['lease_expires_at']);
        $worker = $this->store->worker(1);
        self::assertNotNull($worker);
        self::assertNull($worker['active_job_id']);
        self::assertSame($this->now, $job['cursor_closed_at']);
        self::assertSame($this->now, $job['cleanup_scheduled_at']);
        self::assertSame($request->worktree, $job['cleanup_path']);
        self::assertSame([['argv' => ['composer', 'test'], 'exit' => 0]], $job['diagnostics']['checks']['full']);
        self::assertSame($expected, $job['diagnostics']['terminal']['state']);
        self::assertNull($this->store->assign(1, 300, 110));
        self::assertCount(1, $this->store->jobs());
        $calls = count($this->transport->calls);
        self::assertSame($expected, $lifecycle->poll($request));
        self::assertSame($calls, count($this->transport->calls), 'Terminal polling emits no new GitHub work.');
    }

    /** @return iterable<string, array{string,string,bool}> */
    public static function expiredTerminalStates(): iterable
    {
        foreach ([false, true] as $reconciled) {
            $suffix = $reconciled ? ' after expiry reconciliation' : ' after expiry';
            yield 'merged pull request'.$suffix => ['merged', Store::DONE, $reconciled];
            yield 'closed pull request'.$suffix => ['pr_closed', Store::CANCELLED, $reconciled];
            yield 'author cancellation'.$suffix => ['cancel', Store::CANCELLED, $reconciled];
        }
    }

    #[DataProvider('expiredTerminalStates')]
    public function testTerminalHandlingSurvivesWorkerLeaseExpiry(string $cause, string $expected, bool $reconciled): void
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        if ($cause !== 'cancel') {
            $this->transport->pullRequests['acme/repo#70']['state'] = 'closed';
            $this->transport->pullRequests['acme/repo#70']['merged'] = $cause === 'merged';
        }
        $this->now = 500;
        if ($reconciled) {
            self::assertSame([], $this->store->reconcileExpiredLeases($this->now), 'A published job is exempt from worker recovery.');
            self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($request->jobId)['state'] ?? null);
        }

        $lifecycle = $this->lifecycle();
        $state = $cause === 'cancel' ? $lifecycle->cancel($request) : $lifecycle->poll($request);

        self::assertSame($expected, $state);
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame($expected, $job['state']);
        self::assertNull($job['worker_id']);
        self::assertNull($job['lease_expires_at']);
        self::assertSame([], $this->transport->issues['acme/repo#7']['labels']);
        self::assertArrayNotHasKey('acme/repo:'.$request->branch, $this->transport->branches);
        self::assertNull($this->store->worker(1)['active_job_id'] ?? null);
    }

    public function testExplicitRetryAfterClosedPullRequestPublishesANewHeadAndPullRequest(): void
    {
        $first = $this->job();
        $controller = $this->controller();
        $controller->publish($first, 'First attempt', 'Body');
        $this->transport->pullRequests['acme/repo#70']['state'] = 'closed';
        self::assertSame(Store::CANCELLED, $this->lifecycle()->poll($first));

        $retry = $this->job(content: "retry change\n", retryOf: $first);
        self::assertSame($first->branch, $retry->branch);
        self::assertNotSame($first->head, $retry->head);
        $published = $controller->publish($retry, 'Retry', 'Body');

        self::assertSame(71, $published['pull_request']['number']);
        self::assertSame('open', $published['pull_request']['state']);
        self::assertSame('closed', $this->transport->pullRequests['acme/repo#70']['state']);
        self::assertSame($retry->head, $this->transport->branches['acme/repo:'.$retry->branch]);
        $job = $this->store->job($retry->jobId);
        self::assertNotNull($job);
        self::assertSame(71, $job['pull_request_number']);
    }

    public function testCancellationAfterRejectedDiffSkipsWorktreeValidationForTerminalCleanup(): void
    {
        $request = $this->job('.env.production', "secret=true\n");
        try {
            $this->controller()->publish($request, 'Title', 'Body');
            self::fail('The protected path must reject publication.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('protected', $e->getMessage());
        }
        rename($request->worktree.'/.git', $request->worktree.'/.git-unavailable');

        self::assertSame(Store::CANCELLED, $this->lifecycle()->cancel($request));

        self::assertSame([], $this->transport->issues['acme/repo#7']['labels']);
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertNotNull($job['cleanup_scheduled_at']);
        $worker = $this->store->worker(1);
        self::assertNotNull($worker);
        self::assertNull($worker['active_job_id']);
    }

    public function testUncertainTerminalLabelRemovalIsReconciledBeforeRelease(): void
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        $lifecycle = $this->lifecycle();
        $this->transport->crashAfter = 'remove_label';
        try {
            $lifecycle->cancel($request);
            self::fail('The injected terminal-label crash must stop release.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('reconciliation', $e->getMessage());
        }
        $pending = $this->store->job($request->jobId);
        $leasedWorker = $this->store->worker(1);
        self::assertNotNull($pending);
        self::assertNotNull($leasedWorker);
        self::assertSame(Store::WAITING_CI_REVIEW, $pending['state']);
        self::assertNull($leasedWorker['active_job_id'], 'The worker slot is released once the job is controller-owned.');

        self::assertSame(Store::CANCELLED, $lifecycle->cancel($request));
        $removals = array_filter($this->transport->writes('remove_label'), static fn (array $call): bool => $call['parameters']['label'] === PublicationController::IN_PROGRESS);
        self::assertCount(1, $removals);
        $terminal = $this->store->job($request->jobId);
        self::assertNotNull($terminal);
        self::assertSame(Store::CANCELLED, $terminal['state']);
        $worker = $this->store->worker(1);
        self::assertNotNull($worker);
        self::assertNull($worker['active_job_id']);
    }

    public function testConflictResolutionResumesTheJobWithAnUpdatedHead(): void
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        $this->escalateToMergeConflict($request, 'merge_conflict_ceiling');

        // A human merged the base, resolved the conflict and pushed a new head. The PR is no longer
        // conflicted, so the controller resumes the CI/review loop with the new head stored.
        $newHead = str_repeat('c', 40);
        $this->transport->pullRequests[$this->prKey($request)]['head']['sha'] = $newHead;

        self::assertSame(Store::WAITING_CI_REVIEW, $this->lifecycle()->poll($request));

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        self::assertSame($newHead, $job['current_head']);
    }

    public function testConflictResolutionRecoversOnAForcePushedHead(): void
    {
        // The predicate is SHA inequality, not git ancestry: a force-push (a new head that is not a
        // descendant of the stored head) is a valid manual resolution and must resume the job.
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        $this->escalateToMergeConflict($request, 'merge_conflict_unresolvable');

        $this->transport->pullRequests[$this->prKey($request)]['head']['sha'] = str_repeat('d', 40);

        self::assertSame(Store::WAITING_CI_REVIEW, $this->lifecycle()->poll($request));
        self::assertSame(str_repeat('d', 40), $this->store->job($request->jobId)['current_head'] ?? null);
    }

    public function testConflictResolutionDoesNotRecoverWhileThePrIsStillConflicted(): void
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        $this->escalateToMergeConflict($request, 'merge_conflict_ceiling');

        // The head advanced but the PR is still conflicted: recovery must wait for a real resolution.
        $key = $this->prKey($request);
        $this->transport->pullRequests[$key]['head']['sha'] = str_repeat('c', 40);
        $this->transport->pullRequests[$key]['mergeable'] = false;
        $this->transport->pullRequests[$key]['mergeable_state'] = 'dirty';

        self::assertNull($this->lifecycle()->poll($request));
        self::assertSame(Store::AWAITING_ACTION, $this->store->job($request->jobId)['state'] ?? null);
    }

    public function testConflictResolutionDoesNotRecoverWhileTheHeadIsUnchanged(): void
    {
        // A "self-clear" (the base moved back so the PR is no longer conflicted while the head is
        // unchanged) is deliberately NOT healed: recovery triggers only on a head change.
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        $this->escalateToMergeConflict($request, 'merge_conflict_ceiling');

        self::assertNull($this->lifecycle()->poll($request));
        self::assertSame(Store::AWAITING_ACTION, $this->store->job($request->jobId)['state'] ?? null);
    }

    public function testNonConflictAwaitingActionIsNotResumed(): void
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        $this->escalateToMergeConflict($request, 'no_success');

        $this->transport->pullRequests[$this->prKey($request)]['head']['sha'] = str_repeat('c', 40);

        self::assertNull($this->lifecycle()->poll($request));
        self::assertSame(Store::AWAITING_ACTION, $this->store->job($request->jobId)['state'] ?? null);
    }

    public function testResolvedThenMergedPrIsNotReopened(): void
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        $this->escalateToMergeConflict($request, 'merge_conflict_ceiling');

        // The human resolved the conflict, pushed, and the PR was merged: the terminal check must win
        // over the recovery, so the job is never re-opened.
        $key = $this->prKey($request);
        $this->transport->pullRequests[$key]['head']['sha'] = str_repeat('c', 40);
        $this->transport->pullRequests[$key]['merged'] = true;

        self::assertSame(Store::DONE, $this->lifecycle()->poll($request));
        self::assertSame(Store::DONE, $this->store->job($request->jobId)['state'] ?? null);
    }

    public function testConflictResolutionRecoveryRespectsCancellation(): void
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');
        $this->escalateToMergeConflict($request, 'merge_conflict_ceiling');

        $token = $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
        self::assertTrue($this->store->requestCancellation($request->jobId, $request->workerId, $token, 'author cancellation', $this->now));

        // Even with a new, non-conflicted head, a cancellation-requested job must never be resumed.
        self::assertFalse($this->store->recoverConflictResolution($request->jobId, $request->workerId, $token, str_repeat('c', 40), $this->now));
        self::assertSame(Store::AWAITING_ACTION, $this->store->job($request->jobId)['state'] ?? null);
    }

    private function prKey(PublicationRequest $request): string
    {
        $number = $this->store->job($request->jobId)['pull_request_number'] ?? null;
        self::assertIsInt($number);

        return 'acme/repo#'.$number;
    }

    private function escalateToMergeConflict(PublicationRequest $request, string $classification): void
    {
        $token = $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
        $diagnostics = $this->store->job($request->jobId)['diagnostics'] ?? [];
        $diagnostics['ci'] = ['classification' => $classification, 'head' => $request->head];
        self::assertTrue($this->store->transitionWaitingCi(
            $request->jobId, Store::AWAITING_ACTION, $request->workerId, $token, $diagnostics, 'Coder CI: '.$classification, $this->now,
        ));
    }

    private function lifecycle(): LifecycleController
    {
        return new LifecycleController(
            $this->store,
            $this->clients,
            $this->controller(),
            new CleanupScheduler($this->store, $this->root.'/managed', $this->worktreeRoot),
            fn (): int => $this->now,
        );
    }
}
