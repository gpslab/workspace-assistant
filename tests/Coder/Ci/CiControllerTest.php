<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Ci;

use GpsLab\WorkspaceAssistant\Coder\Ci\CheckClassifier;
use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Ci\Config as CiConfig;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\PublicationRequest;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Tests\Coder\Publication\PublicationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(CiController::class)]
final class CiControllerTest extends PublicationTestCase
{
    private function ci(?CiConfig $config = null, string $rerunCapability = CiController::RERUN_UNKNOWN): CiController
    {
        return new CiController(
            $this->store, $this->clients, $this->controller(), new CheckClassifier(), $config ?? new CiConfig(),
            fn (): int => $this->now, $rerunCapability,
        );
    }

    private function publishedJob(): PublicationRequest
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Title', 'Body');

        return $request;
    }

    private function baseSha(): string
    {
        return $this->transport->baseSha;
    }

    /** @param list<array<string, mixed>> $checkRuns
     * @param list<array<string, mixed>> $workflowRuns
     */
    private function setChecks(string $repository, string $head, array $checkRuns, array $workflowRuns): void
    {
        $this->transport->checkRuns[$repository.':'.$head] = $checkRuns;
        $this->transport->workflowRuns[$repository.':'.$head] = $workflowRuns;
        foreach ($workflowRuns as $run) {
            $this->transport->workflowRunById[$repository.'#'.$run['id']] = $run;
        }
    }

    /** @return array<string, mixed> */
    private static function checkRun(int $id, ?string $conclusion, string $status = 'completed', int $suite = 500, string $name = 'ci'): array
    {
        return [
            'id' => $id, 'name' => $name, 'app' => ['slug' => 'github-actions'],
            'conclusion' => $conclusion, 'status' => $status, 'check_suite' => ['id' => $suite],
            'completed_at' => '1970-01-01T00:00:00Z',
        ];
    }

    /** @return array<string, mixed> */
    private static function workflowRun(int $id, int $suite, ?string $conclusion = 'success', string $status = 'completed', int $attempt = 1): array
    {
        return ['id' => $id, 'name' => 'CI', 'status' => $status, 'conclusion' => $conclusion, 'check_suite_id' => $suite, 'run_attempt' => $attempt];
    }

    public function testChecksNoneIsNotReady(): void
    {
        $request = $this->publishedJob();

        self::assertNull($this->ci()->poll($request));
        self::assertTrue($this->transport->pullRequests['acme/repo#70']['draft']);
        self::assertSame([], $this->transport->writes('ready'));
    }

    public function testPendingCheckIsNotReady(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, null, 'in_progress')], [self::workflowRun(10, 500, null, 'in_progress')]);

        self::assertNull($this->ci()->poll($request));
        self::assertTrue($this->transport->pullRequests['acme/repo#70']['draft']);
    }

    public function testNonEmptyGreenSetRemovesDraftAsCoder(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'success')], [self::workflowRun(10, 500, 'success')]);

        self::assertSame(CiController::READY, $this->ci()->poll($request));
        self::assertFalse($this->transport->pullRequests['acme/repo#70']['draft']);
        $ready = $this->transport->writes('ready');
        self::assertCount(1, $ready);
        self::assertSame('coder', $ready[0]['actor']);
    }

    public function testPollMarksReadyWellPastWorkerAndControllerLeaseExpiry(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'success')], [self::workflowRun(10, 500, 'success')]);
        // Both the worker lease and the controller lease have long expired; the controller driver must
        // reclaim the controller lease before the readiness gate can advance the pull request.
        $this->now = 10_000;
        $token = $this->store->controllerLease($request->jobId, $request->workerId)['token'] ?? null;
        self::assertNotNull($token);
        self::assertTrue($this->store->renewControllerLease($request->jobId, $request->workerId, $token, 300, $this->now));

        self::assertSame(CiController::READY, $this->ci()->poll($request));
        self::assertFalse($this->transport->pullRequests['acme/repo#70']['draft']);
        self::assertCount(1, $this->transport->writes('ready'));
    }

    public function testNewHeadPreventsReuseOfOldGreenChecks(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'success')], [self::workflowRun(10, 500, 'success')]);
        $this->transport->pullRequests['acme/repo#70']['head']['sha'] = str_repeat('b', 40);

        self::assertNull($this->ci()->poll($request));
        self::assertTrue($this->transport->pullRequests['acme/repo#70']['draft']);
        self::assertSame([], $this->transport->writes('ready'));
    }

    public function testReadyRequiresStillGreenOnImmediateReread(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'success')], [self::workflowRun(10, 500, 'success')]);
        // First read is green, but the immediate re-read before ready_for_review sees a completed failure.
        $this->transport->checkRunReads['acme/repo:'.$request->head] = [
            [self::checkRun(100, 'success')],
            [self::checkRun(100, 'failure')],
        ];

        self::assertNull($this->ci()->poll($request));
        self::assertTrue($this->transport->pullRequests['acme/repo#70']['draft']);
        self::assertSame([], $this->transport->writes('ready'));
    }

    public function testRegressionTriggersOneFixRun(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);

        self::assertSame(Store::RUNNING, $this->ci()->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::RUNNING, $job['state']);
        self::assertSame('regression', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertTrue($job['fix_run_requested']);
        self::assertSame($request->head, $job['fix_run_head']);
        self::assertSame('ci', $job['fix_run_evidence']['kind'] ?? null);
        self::assertSame(100, $job['fix_run_evidence']['check_id'] ?? null);
        self::assertNull($this->ci()->poll($request));
    }

    public function testFailedTransitionDoesNotConsumeRegressionEvent(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        // A request whose worker identity no longer owns the job must be rejected before any transition.
        $stale = new PublicationRequest(
            $request->jobId, $request->runId, $request->branch, $request->worktree, $request->head,
            $request->sessionId, 99, 'stale-token', $request->leaseGeneration,
        );

        try {
            $this->ci()->poll($stale);
            self::fail('A request with a mismatched worker must be rejected.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('not owned by the controller', $e->getMessage());
        }
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($request->jobId)['state'] ?? null);
        self::assertSame([], $this->store->processedEventKeys($request->jobId));

        // The same head can still start the fix run with the owning worker.
        self::assertSame(Store::RUNNING, $this->ci()->poll($request));
        self::assertCount(1, $this->store->processedEventKeys($request->jobId));
    }

    public function testStaleLeaseOnAwaitingActionKeepsJobWaiting(): void
    {
        $request = $this->publishedJob();
        // Every check is neutral: no rerun can produce a `success`, so the path ends in awaitingAction.
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'neutral')], [self::workflowRun(10, 500, 'neutral')]);
        // A request whose worker identity no longer owns the job must be rejected before the
        // awaiting_action write, rather than reported as a success.
        $stale = new PublicationRequest(
            $request->jobId, $request->runId, $request->branch, $request->worktree, $request->head,
            $request->sessionId, 99, 'stale-token', $request->leaseGeneration,
        );

        try {
            $this->ci()->poll($stale);
            self::fail('A request with a mismatched worker must be rejected.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('not owned by the controller', $e->getMessage());
        }
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($request->jobId)['state'] ?? null);
        self::assertArrayNotHasKey('ci', $this->store->job($request->jobId)['diagnostics'] ?? []);
    }

    public function testAllNeutralChecksAwaitAction(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'neutral')], [self::workflowRun(10, 500, 'neutral')]);

        self::assertSame(Store::AWAITING_ACTION, $this->ci()->poll($request));
        self::assertSame('no_success', $this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);
        self::assertTrue($this->transport->pullRequests['acme/repo#70']['draft']);
        self::assertSame([], $this->transport->writes('ready'));
    }

    public function testMatchingBaseFailureAwaitsActionWithoutFixRun(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);
        $this->setChecks('acme/repo', $this->baseSha(), [self::checkRun(200, 'failure', suite: 600)], [self::workflowRun(20, 600, 'failure')]);

        self::assertSame(Store::AWAITING_ACTION, $this->ci()->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertSame('base_failure', $job['diagnostics']['ci']['classification'] ?? null);
    }

    public function testInfrastructureFailureIssuesBoundedRerun(): void
    {
        $request = $this->publishedJob();
        $this->now = 1000;
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'timed_out')], [self::workflowRun(10, 500, 'timed_out')]);

        self::assertNull($this->ci()->poll($request));
        self::assertSame([10], $this->transport->reruns);
        $rerun = $this->transport->writes('rerun_failed_jobs');
        self::assertCount(1, $rerun);
        self::assertSame('coder', $rerun[0]['actor']);
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($request->jobId)['state'] ?? null);
    }

    public function testRerunCapabilityMapsScopesToThreeStates(): void
    {
        self::assertSame(CiController::RERUN_CAN, CiController::resolveRerunCapability(['repo', 'workflow']));
        self::assertSame(CiController::RERUN_CANNOT, CiController::resolveRerunCapability(['repo']));
        self::assertSame(CiController::RERUN_CANNOT, CiController::resolveRerunCapability([]));
        self::assertSame(CiController::RERUN_UNKNOWN, CiController::resolveRerunCapability(null));
    }

    public function testCanRerunStillCallsRerunFailedJobs(): void
    {
        $request = $this->publishedJob();
        $this->now = 1000;
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'timed_out')], [self::workflowRun(10, 500, 'timed_out')]);

        self::assertNull($this->ci(rerunCapability: CiController::RERUN_CAN)->poll($request));
        self::assertSame([10], $this->transport->reruns);
        self::assertCount(1, $this->transport->writes('rerun_failed_jobs'));
        self::assertSame([], $this->transport->comments['acme/repo#70'] ?? []);
    }

    public function testCannotRerunPostsCommentAndAwaitsActionWithoutRerun(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'timed_out')], [self::workflowRun(10, 500, 'timed_out')]);

        self::assertSame(Store::AWAITING_ACTION, $this->ci(rerunCapability: CiController::RERUN_CANNOT)->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame('no_rerun_permission', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertSame([], $this->transport->reruns);
        self::assertSame([], $this->transport->writes('rerun_failed_jobs'));
        self::assertCount(1, $this->transport->comments['acme/repo#70']);
        self::assertStringContainsString(
            'CI tasks failed: infrastructure (ci). Cannot rerun — insufficient permissions.',
            $this->transport->comments['acme/repo#70'][0]['body'],
        );
    }

    public function testCannotRerunCommentIsNotReposted(): void
    {
        // The comment is posted before the sticky transition, so a comment-write crash leaves the job
        // waiting; the next poll re-enters the cannot-rerun path and must reconcile the marker rather
        // than post a duplicate (the same guarantee the merge-conflict escalation relies on).
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'timed_out')], [self::workflowRun(10, 500, 'timed_out')]);
        $this->transport->crashAfter = 'comment';
        try {
            $this->ci(rerunCapability: CiController::RERUN_CANNOT)->poll($request);
            self::fail('The injected comment crash must surface as an uncertain outcome.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('reconciliation', $e->getMessage());
        }
        self::assertCount(1, $this->transport->comments['acme/repo#70']);
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($request->jobId)['state'] ?? null);

        self::assertSame(Store::AWAITING_ACTION, $this->ci(rerunCapability: CiController::RERUN_CANNOT)->poll($request));
        self::assertSame('no_rerun_permission', $this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);
        self::assertCount(1, $this->transport->comments['acme/repo#70']);
    }

    public function testUnknownRerunAttemptsAndPostsNoFalseComment(): void
    {
        $request = $this->publishedJob();
        $this->now = 1000;
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'timed_out')], [self::workflowRun(10, 500, 'timed_out')]);
        $this->transport->httpErrors['rerun_failed_jobs'] = 403;

        self::assertSame(Store::AWAITING_ACTION, $this->ci(rerunCapability: CiController::RERUN_UNKNOWN)->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame('forbidden', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertSame([], $this->transport->comments['acme/repo#70'] ?? []);
        self::assertCount(1, $this->transport->writes('rerun_failed_jobs'));
        self::assertSame([], $this->transport->reruns);
    }

    public function testCancelledWithoutSuccessSiblingFailsClosedToAwaitingAction(): void
    {
        $request = $this->publishedJob();
        $this->now = 1000;
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'cancelled')], [self::workflowRun(10, 500, 'cancelled')]);

        self::assertSame(Store::AWAITING_ACTION, $this->ci()->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame('uncertain', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertSame('cancelled', $job['diagnostics']['ci']['check']['conclusion'] ?? null);
        // `cancelled` is not rerun-able: no rerun publication and no rerun-failed-jobs call.
        self::assertSame([], $this->transport->reruns);
        self::assertSame([], $this->transport->writes('rerun_failed_jobs'));
    }

    public function testCancelledWithSuccessSiblingIsDroppedAndReachesReady(): void
    {
        $request = $this->publishedJob();
        $cancelled = self::checkRun(100, 'cancelled');
        $green = self::checkRun(101, 'success', suite: 500);
        $this->setChecks('acme/repo', $request->head, [$cancelled, $green], [self::workflowRun(10, 500, 'success')]);

        self::assertSame(CiController::READY, $this->ci()->poll($request));
        self::assertFalse($this->transport->pullRequests['acme/repo#70']['draft']);
        self::assertCount(1, $this->transport->writes('ready'));
        self::assertSame([], $this->transport->reruns);
        self::assertSame([], $this->transport->writes('rerun_failed_jobs'));
    }

    public function testCancelledWithInFlightSiblingWaitsForTheSibling(): void
    {
        $request = $this->publishedJob();
        $cancelled = self::checkRun(100, 'cancelled');
        $inFlight = self::checkRun(101, null, 'in_progress');
        $this->setChecks('acme/repo', $request->head, [$cancelled, $inFlight], [self::workflowRun(10, 500, null, 'in_progress')]);

        // The stale `cancelled` check is dropped, leaving the in-flight sibling to drive a wait rather
        // than failing closed to `awaiting_action`.
        self::assertNull($this->ci()->poll($request));
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($request->jobId)['state'] ?? null);
        self::assertSame([], $this->transport->reruns);
        self::assertSame([], $this->transport->writes('rerun_failed_jobs'));
    }

    public function testSuspectedFlakyIssuesBoundedRerun(): void
    {
        $request = $this->publishedJob();
        $this->now = 1000;
        $failing = self::checkRun(100, 'failure');
        $green = self::checkRun(101, 'success', suite: 500);
        $this->setChecks('acme/repo', $request->head, [$failing, $green], [self::workflowRun(10, 500, 'failure')]);

        self::assertNull($this->ci()->poll($request));
        self::assertSame([10], $this->transport->reruns);
    }

    public function testUncertainAwaitsAction(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'action_required')], [self::workflowRun(10, 500, 'action_required')]);

        self::assertSame(Store::AWAITING_ACTION, $this->ci()->poll($request));
        self::assertSame('uncertain', $this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);
    }

    public function testForbiddenReadFailsClosedToAwaitingAction(): void
    {
        $request = $this->publishedJob();
        $this->transport->httpErrors['check_runs'] = 403;

        self::assertSame(Store::AWAITING_ACTION, $this->ci()->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame('forbidden', $job['diagnostics']['ci']['classification'] ?? null);
        $evidence = $job['diagnostics']['ci']['evidence'] ?? [];
        self::assertSame(403, $evidence['status'] ?? null);
        self::assertStringContainsString('check_runs', (string) ($evidence['endpoint'] ?? ''));
        self::assertSame([], $this->transport->writes('ready'));
        self::assertSame([], $this->transport->writes('rerun_failed_jobs'));
        self::assertSame([], $this->transport->reruns);
    }

    public function testStaleLeaseOnForbiddenKeepsJobWaiting(): void
    {
        $request = $this->publishedJob();
        $this->transport->httpErrors['check_runs'] = 403;
        // A request whose worker identity no longer owns the job must be rejected before the
        // fail-closed forbidden write, rather than reported as awaiting_action.
        $stale = new PublicationRequest(
            $request->jobId, $request->runId, $request->branch, $request->worktree, $request->head,
            $request->sessionId, 99, 'stale-token', $request->leaseGeneration,
        );

        try {
            $this->ci()->poll($stale);
            self::fail('A request with a mismatched worker must be rejected.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('not owned by the controller', $e->getMessage());
        }
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($request->jobId)['state'] ?? null);
        self::assertArrayNotHasKey('ci', $this->store->job($request->jobId)['diagnostics'] ?? []);
    }

    public function testForbiddenRerunFailsClosedToAwaitingAction(): void
    {
        $request = $this->publishedJob();
        $this->now = 1000;
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'timed_out')], [self::workflowRun(10, 500, 'timed_out')]);
        $this->transport->httpErrors['rerun_failed_jobs'] = 403;

        self::assertSame(Store::AWAITING_ACTION, $this->ci()->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame('forbidden', $job['diagnostics']['ci']['classification'] ?? null);
        $evidence = $job['diagnostics']['ci']['evidence'] ?? [];
        self::assertSame(403, $evidence['status'] ?? null);
        self::assertCount(1, $this->transport->writes('rerun_failed_jobs'));
        self::assertSame([], $this->transport->reruns);
    }

    public function testCancelledWithoutSuccessSiblingMakesNoRerunCall(): void
    {
        $request = $this->publishedJob();
        $this->now = 1000;
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'cancelled')], [self::workflowRun(10, 500, 'cancelled')]);
        // Arm a 403 on the rerun endpoint: without a rerun the forbidden path must never be taken.
        $this->transport->httpErrors['rerun_failed_jobs'] = 403;

        self::assertSame(Store::AWAITING_ACTION, $this->ci()->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame('uncertain', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertSame([], $this->transport->writes('rerun_failed_jobs'));
        self::assertSame([], $this->transport->reruns);
    }

    public function testRerunCeilingAwaitsAction(): void
    {
        $request = $this->publishedJob();
        $this->now = 1000;
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'timed_out')], [self::workflowRun(10, 500, 'timed_out')]);
        $config = new CiConfig(infrastructureReruns: 0, totalReruns: 0);

        self::assertSame(Store::AWAITING_ACTION, $this->ci($config)->poll($request));
        self::assertSame('rerun_ceiling', $this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);
        self::assertSame([], $this->transport->reruns);
    }

    public function testPendingWaitCeilingAwaitsAction(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, null, 'queued')], [self::workflowRun(10, 500, null, 'queued')]);
        $this->ci()->poll($request);
        self::assertNull($this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);

        $this->now = 105 + 7200;
        self::assertSame(Store::AWAITING_ACTION, $this->ci()->poll($request));
        self::assertSame('pending_timeout', $this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);
    }

    public function testConflictedDraftPullRequestRequestsMergeConflictFixRun(): void
    {
        $request = $this->publishedJob();
        // The coder opens the PR as a draft; a conflicted PR never gets CI, so it stays a draft. The
        // conflict check must fire during the draft phase, reading the REST mergeable fields, and
        // request a merge-conflict fix run instead of escalating to awaiting_action.
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'dirty';

        self::assertSame(Store::RUNNING, $this->ci()->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::RUNNING, $job['state']);
        $ci = $job['diagnostics']['ci'] ?? [];
        self::assertSame('merge_conflict', $ci['classification'] ?? null);
        self::assertSame(false, $ci['mergeable'] ?? null);
        self::assertSame('dirty', $ci['mergeable_state'] ?? null);
        self::assertSame($request->head, $ci['head'] ?? null);
        self::assertSame($this->baseSha(), $ci['base'] ?? null);
        self::assertTrue($job['fix_run_requested']);
        self::assertSame($request->head, $job['fix_run_head']);
        self::assertSame('merge_conflict', $job['fix_run_evidence']['kind'] ?? null);
        self::assertSame('master', $job['fix_run_evidence']['base_ref'] ?? null);
        self::assertSame($request->head, $job['fix_run_evidence']['head'] ?? null);
        self::assertSame($this->baseSha(), $job['fix_run_evidence']['base'] ?? null);
        // A never-green conflicted PR stays a draft and is never marked ready; the coder resolves it
        // itself, so no author-visible "does not resolve merge conflicts" comment is posted.
        self::assertTrue($this->transport->pullRequests['acme/repo#70']['draft']);
        self::assertSame([], $this->transport->writes('ready'));
        self::assertSame([], $this->transport->comments['acme/repo#70'] ?? []);
    }

    public function testMergeConflictPreFetchesTheBaseOverHttps(): void
    {
        $request = $this->publishedJob();
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'dirty';

        self::assertSame(Store::RUNNING, $this->ci()->poll($request));

        // The fake transport enforces the repository-scoped HTTPS credential for `fetch` (the same check
        // as `push`), so a base fetch attempted over SSH (or without the coder token) would throw here.
        $fetches = array_values(array_filter(
            $this->transport->calls,
            static fn (array $call): bool => $call['action'] === 'fetch',
        ));
        self::assertCount(1, $fetches, 'The controller pre-fetches the base before requesting the fix run.');
        self::assertSame('master', $fetches[0]['parameters']['base_ref'] ?? null);
        self::assertSame($request->worktree, $fetches[0]['parameters']['worktree'] ?? null);
        self::assertTrue($this->store->job($request->jobId)['fix_run_requested'] ?? false, 'The fix-run request follows the successful fetch.');
    }

    public function testMergeConflictFetchFailureIsBoundedAndEscalates(): void
    {
        $request = $this->publishedJob();
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'dirty';
        // A persistently throwing fetch: the controller must not loop forever below the ceiling.
        $this->transport->httpErrors['fetch'] = 500;
        $config = new CiConfig(conflictResolveAttempts: 2);

        // Below the ceiling the failed fetch consumes a durable attempt and no fix run is requested
        // (the fetch runs before the request, so a failed fetch must never request a fix run).
        self::assertNull($this->ci($config)->poll($request));
        self::assertFalse($this->store->job($request->jobId)['fix_run_requested'] ?? true, 'A failed fetch must not request a fix run.');

        self::assertNull($this->ci($config)->poll($request));

        // At the ceiling the failed fetch escalates instead of throwing again.
        self::assertSame(Store::AWAITING_ACTION, $this->ci($config)->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertSame('merge_conflict_fetch_failed', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertFalse($job['fix_run_requested']);
        self::assertCount(1, $this->transport->comments['acme/repo#70'] ?? [], 'The escalation posts one author-visible comment.');
    }

    public function testRegressionPreFetchesTheBase(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'failure')], [self::workflowRun(10, 500, 'failure')]);

        self::assertSame(Store::RUNNING, $this->ci()->poll($request));

        $fetches = array_values(array_filter(
            $this->transport->calls,
            static fn (array $call): bool => $call['action'] === 'fetch',
        ));
        self::assertCount(1, $fetches, 'A CI fix run pre-fetches the base so an optional base merge verifies against a fresh ref.');
        self::assertSame('master', $fetches[0]['parameters']['base_ref'] ?? null);
        self::assertTrue($this->store->job($request->jobId)['fix_run_requested'] ?? false);
    }

    public function testDirtyMergeableStateAloneRequestsMergeConflictFixRun(): void
    {
        // The `mergeable_state === 'dirty'` branch must trigger even when `mergeable` is not yet false.
        $request = $this->publishedJob();
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = null;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'dirty';

        self::assertSame(Store::RUNNING, $this->ci()->poll($request));
        self::assertSame('merge_conflict', $this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertTrue($job['fix_run_requested']);
    }

    public function testCleanPullRequestKeepsWaiting(): void
    {
        // A clean PR waiting on required checks (`blocked`) must keep the normal wait behaviour.
        $request = $this->publishedJob();
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = true;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'blocked';

        self::assertNull($this->ci()->poll($request));
        self::assertArrayNotHasKey('ci', $this->store->job($request->jobId)['diagnostics'] ?? []);
        self::assertTrue($this->transport->pullRequests['acme/repo#70']['draft']);
    }

    public function testUnknownMergeabilityKeepsWaiting(): void
    {
        // GitHub has not computed mergeability yet; it must not be misread as a conflict.
        $request = $this->publishedJob();
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = null;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'unknown';

        self::assertNull($this->ci()->poll($request));
        self::assertArrayNotHasKey('ci', $this->store->job($request->jobId)['diagnostics'] ?? []);
    }

    public function testUnstableMergeabilityIsNotTreatedAsConflict(): void
    {
        $request = $this->publishedJob();
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = true;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'unstable';

        self::assertNull($this->ci()->poll($request));
        self::assertArrayNotHasKey('ci', $this->store->job($request->jobId)['diagnostics'] ?? []);
    }

    public function testMergeConflictFixRunIsNotDuplicated(): void
    {
        $request = $this->publishedJob();
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'dirty';

        self::assertSame(Store::RUNNING, $this->ci()->poll($request));
        // The fix-run request moves the job to running, so a later poll does not re-enter the CI path
        // and records no duplicate attempt.
        self::assertNull($this->ci()->poll($request));
        self::assertSame(1, $this->store->publicationCount('acme/repo', 'ci-conflict-resolve:'.$request->jobId.':'));
        self::assertSame([], $this->transport->comments['acme/repo#70'] ?? []);
    }

    public function testMergeConflictCeilingFallsBackToAwaitingAction(): void
    {
        $request = $this->publishedJob();
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'dirty';
        $config = new CiConfig(conflictResolveAttempts: 0);

        self::assertSame(Store::AWAITING_ACTION, $this->ci($config)->poll($request));
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertSame('merge_conflict_ceiling', $job['diagnostics']['ci']['classification'] ?? null);
        self::assertFalse($job['fix_run_requested']);
        $comments = $this->transport->comments['acme/repo#70'] ?? [];
        self::assertCount(1, $comments, 'The ceiling fallback posts one author-visible comment.');
        self::assertStringContainsString('could not resolve this pull request\'s merge conflict within its attempt limit', $comments[0]['body'] ?? '');
    }

    public function testMergeConflictCeilingCountsAttemptsPerJobAcrossHeads(): void
    {
        $request = $this->publishedJob();
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'dirty';
        $config = new CiConfig(conflictResolveAttempts: 1);

        // A prior conflict-resolution attempt was already recorded for this job on an earlier head
        // (each attempt produces a new head, so the counter must be per job, not per head).
        $prior = str_repeat('a', 40);
        $this->store->beginPublication('acme/repo', 'ci-conflict-resolve:'.$request->jobId.':'.$prior, $request->jobId, 'conflict_resolve', ['head' => $prior], $this->now);
        $this->store->confirmPublication('acme/repo', 'ci-conflict-resolve:'.$request->jobId.':'.$prior, ['head' => $prior], $this->now);

        self::assertSame(Store::AWAITING_ACTION, $this->ci($config)->poll($request));
        self::assertSame('merge_conflict_ceiling', $this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertFalse($job['fix_run_requested']);
    }

    public function testRecoveryResetsTheConflictAttemptCountForANewConflict(): void
    {
        $request = $this->publishedJob();
        $config = new CiConfig(conflictResolveAttempts: 1);

        // A prior conflict-resolution attempt already exhausted the ceiling for this job, so the first
        // conflict escalates straight to awaiting_action with the "attempt limit" message.
        $prior = str_repeat('a', 40);
        $this->store->beginPublication('acme/repo', 'ci-conflict-resolve:'.$request->jobId.':'.$prior, $request->jobId, 'conflict_resolve', ['head' => $prior], $this->now);
        $this->store->confirmPublication('acme/repo', 'ci-conflict-resolve:'.$request->jobId.':'.$prior, ['head' => $prior], $this->now);
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::AWAITING_ACTION, $this->ci($config)->poll($request));
        self::assertSame('merge_conflict_ceiling', $this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);

        // A human resolves the conflict and pushes a new head; recovery resets the attempt counter.
        $newHead = str_repeat('c', 40);
        $this->transport->pullRequests['acme/repo#70']['head']['sha'] = $newHead;
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = true;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'blocked';
        $token = $this->store->controllerLease($request->jobId, $request->workerId)['token'] ?? null;
        self::assertNotNull($token);
        self::assertTrue($this->store->recoverConflictResolution($request->jobId, $request->workerId, $token, $newHead, $this->now));

        // A new conflict on the recovered head gets a fresh attempt instead of being pre-ceiling'd.
        $this->transport->pullRequests['acme/repo#70']['mergeable'] = false;
        $this->transport->pullRequests['acme/repo#70']['mergeable_state'] = 'dirty';
        self::assertSame(Store::RUNNING, $this->ci($config)->poll($request));
        self::assertSame('merge_conflict', $this->store->job($request->jobId)['diagnostics']['ci']['classification'] ?? null);
        self::assertTrue($this->store->job($request->jobId)['fix_run_requested'] ?? false);
    }

    public function testMarkReadyRechecksMergeabilityAgainstBaseMove(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'success')], [self::workflowRun(10, 500, 'success')]);
        // The first fetch is clean, but the immediate re-read before ready_for_review sees a conflict
        // (a base move between the two reads). The ready write must be aborted, not escalate here.
        $base = $this->baseSha();
        $this->transport->prReads['acme/repo#70'] = [
            ['number' => 70, 'head' => ['sha' => $request->head], 'base' => ['sha' => $base], 'mergeable' => true, 'mergeable_state' => 'blocked'],
            ['number' => 70, 'head' => ['sha' => $request->head], 'base' => ['sha' => $base], 'mergeable' => false, 'mergeable_state' => 'dirty'],
        ];

        self::assertNull($this->ci()->poll($request));
        self::assertTrue($this->transport->pullRequests['acme/repo#70']['draft']);
        self::assertSame([], $this->transport->writes('ready'));
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($request->jobId)['state'] ?? null);
    }

    public function testRerunCrashReconcilesWithoutDuplicatingTheWrite(): void
    {
        $request = $this->publishedJob();
        $this->now = 1000;
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'timed_out')], [self::workflowRun(10, 500, 'timed_out')]);
        $this->transport->crashAfter = 'rerun_failed_jobs';
        try {
            $this->ci()->poll($request);
            self::fail('The injected rerun crash must surface as an uncertain outcome.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('reconciliation', $e->getMessage());
        }

        // The rerun actually happened before the crash: the run now has a newer attempt.
        $this->transport->workflowRunById['acme/repo#10']['run_attempt'] = 2;
        self::assertNull($this->ci()->poll($request));

        self::assertCount(1, $this->transport->writes('rerun_failed_jobs'));
    }

    public function testReadyCrashReconcilesViaPublicationPath(): void
    {
        $request = $this->publishedJob();
        $this->setChecks('acme/repo', $request->head, [self::checkRun(100, 'success')], [self::workflowRun(10, 500, 'success')]);
        $this->transport->crashAfter = 'ready';
        try {
            $this->ci()->poll($request);
            self::fail('The injected readiness crash must surface as an uncertain outcome.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('reconciliation', $e->getMessage());
        }

        self::assertSame(CiController::READY, $this->ci()->poll($request));
        self::assertCount(1, $this->transport->writes('ready'));
        self::assertFalse($this->transport->pullRequests['acme/repo#70']['draft']);
    }

    public function testCiRerunRoutesOnlyToCoderAndNeverReviewer(): void
    {
        self::assertSame($this->clients->coder, $this->clients->forAction(IdentityRouter::CI_RERUN));
        self::assertSame($this->clients->coder, $this->clients->polling());
    }
}
