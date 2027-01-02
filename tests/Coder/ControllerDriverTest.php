<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Ci\CheckClassifier;
use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Ci\Config as CiConfig;
use GpsLab\WorkspaceAssistant\Coder\ControllerConfig;
use GpsLab\WorkspaceAssistant\Coder\ControllerDriver;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubPermanentException;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubTransientException;
use GpsLab\WorkspaceAssistant\Coder\Github\StartupValidation;
use GpsLab\WorkspaceAssistant\Coder\NotificationDispatcher;
use GpsLab\WorkspaceAssistant\Coder\Publication\CleanupScheduler;
use GpsLab\WorkspaceAssistant\Coder\Publication\LabelReconciler;
use GpsLab\WorkspaceAssistant\Coder\Publication\LifecycleController;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationRefused;
use GpsLab\WorkspaceAssistant\Coder\PublicationRequest;
use GpsLab\WorkspaceAssistant\Coder\Review\Config as ReviewConfig;
use GpsLab\WorkspaceAssistant\Coder\Review\MentionReactor;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewController;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewTrust;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Env;
use GpsLab\WorkspaceAssistant\Exception\TelegramApiException;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Tests\Coder\Publication\PublicationTestCase;
use GpsLab\WorkspaceAssistant\Tests\FakeTelegram;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ControllerDriver::class)]
#[CoversClass(ControllerConfig::class)]
#[CoversClass(NotificationDispatcher::class)]
final class ControllerDriverTest extends PublicationTestCase
{
    private function driver(?Routing $routing = null, int $maxJobs = 10, int $maxAttempts = 3, int $tickBudget = 100, ?NotificationDispatcher $notifications = null, ?StartupValidation $validation = null, ?\Closure $logger = null, ?Locale $locale = null): ControllerDriver
    {
        $routing ??= new Routing(['acme/repo' => 'coder']);
        $publication = $this->controller();

        return new ControllerDriver(
            $this->store,
            new ControllerConfig($routing, 5, $tickBudget, $maxJobs, $maxAttempts, 300),
            $this->clients,
            $publication,
            new LifecycleController($this->store, $this->clients, $publication, new CleanupScheduler($this->store, $this->root.'/managed', $this->worktreeRoot), fn (): int => $this->now),
            new CiController($this->store, $this->clients, $publication, new CheckClassifier(), new CiConfig(), fn (): int => $this->now),
            new ReviewController($this->store, $this->clients, $publication, new ReviewTrust('human', $this->clients), new ReviewConfig(), fn (): int => $this->now),
            new MentionReactor($this->store, $this->clients, new ReviewTrust('human', $this->clients), fn (): int => $this->now),
            new LabelReconciler($this->store, $this->clients, $routing, fn (): int => $this->now),
            notifications: $notifications,
            validation: $validation,
            clock: fn (): int => $this->now,
            logger: $logger,
            locale: $locale,
        );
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

    public function testPublishesPendingJobAndMovesToWaitingCiReview(): void
    {
        $request = $this->job();
        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        self::assertIsInt($job['pull_request_number']);
        self::assertCount(1, $this->transport->writes('create_pr'));
        $pr = $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']];
        self::assertStringContainsString('Closes #7', (string) $pr['body']);
        self::assertTrue($pr['draft']);
    }

    public function testEpicJobPublishesDraftPrWithoutLabelsCommentOrTransition(): void
    {
        $request = $this->job(extraDiagnostics: ['answer' => "Epic implementation.\n"], source: Store::SOURCE_EPIC);
        // The orchestrator owns the epic task's labels: it applied do-it + in-progress when it enqueued.
        $this->transport->issues['acme/repo#7'] = [
            'number' => 7, 'state' => 'open',
            'labels' => [['name' => PublicationController::DO_IT], ['name' => PublicationController::IN_PROGRESS]],
        ];

        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'An epic job stays in awaiting_action: no waiting_ci_review transition.');
        self::assertIsInt($job['pull_request_number'], 'The epic draft PR is published and associated.');
        self::assertCount(1, $this->transport->writes('create_pr'));
        self::assertSame([], $this->transport->writes('add_label'), 'An epic publication changes no labels.');
        self::assertSame([], $this->transport->writes('remove_label'), 'An epic publication changes no labels.');
        self::assertSame([], $this->transport->writes('comment'), 'An epic publication posts no comment.');
        $pr = $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']];
        self::assertTrue($pr['draft'], 'The epic PR stays a draft.');
        self::assertStringContainsString('Epic implementation.', (string) $pr['body']);
    }

    public function testEpicJobRefusalIsTerminalWithoutLabelsOrComment(): void
    {
        $request = $this->job('.env', "SECRET=1\n", source: Store::SOURCE_EPIC);
        $this->transport->issues['acme/repo#7'] = [
            'number' => 7, 'state' => 'open',
            'labels' => [['name' => PublicationController::DO_IT], ['name' => PublicationController::IN_PROGRESS]],
        ];

        $this->driver()->poll();

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state'], 'A permanent epic refusal is terminal, not retried on every pass.');
        self::assertSame([], $this->transport->writes('comment'), 'An epic refusal posts no comment.');
        self::assertSame([], $this->transport->writes('add_label'), 'An epic refusal changes no labels.');
        self::assertSame([], $this->transport->writes('remove_label'), 'An epic refusal changes no labels.');
    }

    public function testEpicJobRefusalDoesNotStarveStandaloneJobs(): void
    {
        $epic = $this->job('.env', "SECRET=1\n", source: Store::SOURCE_EPIC);
        $standalone = $this->job('src/change.txt', "safe change\n");
        $this->transport->issues['acme/repo#7'] = [
            'number' => 7, 'state' => 'open',
            'labels' => [['name' => PublicationController::DO_IT], ['name' => PublicationController::IN_PROGRESS]],
        ];

        $this->driver()->poll();

        $epicJob = $this->store->job($epic->jobId);
        self::assertNotNull($epicJob);
        self::assertSame(Store::CANCELLED, $epicJob['state'], 'A permanent epic refusal is terminal.');

        $standaloneJob = $this->store->job($standalone->jobId);
        self::assertNotNull($standaloneJob);
        self::assertSame(Store::WAITING_CI_REVIEW, $standaloneJob['state'], 'A refused epic job must not starve standalone work.');
        self::assertIsInt($standaloneJob['pull_request_number'], 'The standalone job is still published.');
    }

    public function testEpicJobTransientFailureIsBoundedByTheRetryCeiling(): void
    {
        $request = $this->job(source: Store::SOURCE_EPIC);
        $this->transport->httpErrors['push'] = 500;
        $driver = $this->driver(maxAttempts: 2);

        self::assertSame(1, $driver->poll());
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'A transient failure retries before the ceiling.');
        self::assertSame(1, $job['retry_count']);

        $this->now = 115;
        self::assertSame(2, $driver->poll());
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state'], 'The ceiling terminates the epic job without labels or a comment.');
        self::assertSame([], $this->transport->writes('comment'));
        self::assertSame([], $this->transport->writes('add_label'));
        self::assertSame([], $this->transport->writes('remove_label'));
    }

    public function testEpicFixRunPushesTheNewHeadToTheBoundPullRequest(): void
    {
        $request = $this->job(source: Store::SOURCE_EPIC);
        $driver = $this->driver();
        $driver->poll(); // publish -> awaiting_action with a bound pull request
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertIsInt($job['pull_request_number'], 'The epic draft PR is published and associated before the fix run.');
        $number = $job['pull_request_number'];
        $head = (string) $job['current_head'];

        // The orchestrator requests the epic fix run, the worker commits a second change and returns
        // the job to awaiting_action with a fresh publication request for the new head.
        $diagnostics = $job['diagnostics'];
        $diagnostics['epic_review'] = ['verdict' => 'request_changes', 'head' => $head, 'at' => $this->now];
        self::assertTrue($this->store->requestEpicFixRun(
            $request->jobId, $head, ['kind' => 'epic', 'head' => $head, 'epic' => 'epic'], $diagnostics, null, $this->now,
        ));
        $lease = $this->store->assignFixRun($request->workerId, 300, $this->now);
        self::assertNotNull($lease);
        $file = $request->worktree.'/src/second.txt';
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, "second change\n");
        $this->git($request->worktree, ['add', '-A']);
        $this->git($request->worktree, ['commit', '-q', '-m', 'Second change']);
        $newHead = $this->git($request->worktree, ['rev-parse', 'HEAD']);
        $diagnostics = $this->store->job($request->jobId)['diagnostics'] ?? [];
        $diagnostics['local_commit'] = ['head' => $newHead, 'committed' => true];
        $diagnostics['local_result'] = ['kind' => 'publication_request', 'lease_generation' => $lease['lease_generation']];
        self::assertTrue($this->store->updateContext(
            $request->jobId, $request->workerId, $lease['lease_token'], currentHead: $newHead, diagnostics: $diagnostics, now: $this->now, branch: $request->branch,
        ));
        self::assertTrue($this->store->transition($request->jobId, Store::AWAITING_ACTION, $request->workerId, $lease['lease_token'], $this->now));

        // The next controller pass pushes the new head to the already-bound draft pull request.
        $this->now = 120;
        $driver->poll();

        self::assertSame($newHead, $this->transport->branches['acme/repo:'.$request->branch] ?? null, 'The follow-up head is pushed to the deterministic branch.');
        $pr = $this->transport->pullRequests['acme/repo#'.$number] ?? null;
        self::assertNotNull($pr);
        self::assertSame($newHead, $pr['head']['sha'] ?? null, 'The bound pull request now points at the new head.');
    }

    public function testPublishesEngineSummaryInTheBody(): void
    {
        $request = $this->job(extraDiagnostics: ['answer' => "Refactored the controller pass.\n"]);
        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $pr = $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']];
        self::assertSame("Refactored the controller pass.\n\nCloses #7", (string) $pr['body']);
    }

    public function testReleasedJobIsPublishedThroughTheControllerWorkerId(): void
    {
        $request = $this->job();
        $released = $this->store->job($request->jobId);
        self::assertNotNull($released);
        self::assertNull($released['worker_id'], 'A controller-owned job holds no worker slot.');
        self::assertSame(1, $released['controller_worker_id']);

        // The freed worker leases a second queued job; the controller must still resolve the first
        // job's identity through controller_worker_id (not its now-null worker_id) to publish it.
        $this->store->enqueue('acme/repo', 'coder/job-2', 8, diagnostics: ['prompt' => 'Second'], now: 104);
        self::assertNotNull($this->store->assign(1, 300, 104));

        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'], 'The controller publishes a released job through its controller identity.');
        self::assertIsInt($job['pull_request_number']);
    }

    public function testKeepsTheBoilerplateWhenThereIsNoAnswer(): void
    {
        $request = $this->job();
        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $pr = $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']];
        self::assertSame("Implements acme/repo#7.\n\nCloses #7", (string) $pr['body']);
    }

    public function testOversizedAnswerIsTruncatedAndStillPublishes(): void
    {
        $request = $this->job(extraDiagnostics: ['answer' => str_repeat('x', 70 * 1024)]);
        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        $body = (string) $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']]['body'];
        self::assertStringContainsString('…[truncated]', $body);
        self::assertLessThanOrEqual(65536, strlen($body));
        self::assertStringEndsWith("…[truncated]\n\nCloses #7", $body, 'The summary is capped alone, so the trailer is never truncated away.');
    }

    public function testSecretInAnswerIsMaskedBeforePublication(): void
    {
        $token = 'ghp_'.str_repeat('A', 40);
        $request = $this->job(extraDiagnostics: ['answer' => "Leaked token: {$token}\n"]);
        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $body = (string) $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']]['body'];
        self::assertStringNotContainsString($token, $body);
        self::assertStringContainsString('[REDACTED]', $body);
    }

    public function testEngineClosingTrailerIsNotDuplicated(): void
    {
        $request = $this->job(extraDiagnostics: ['answer' => "Implemented the fixture.\n\nCloses #7\n"]);
        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $body = (string) $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']]['body'];
        self::assertSame("Implemented the fixture.\n\nCloses #7", $body);
        self::assertSame(1, substr_count($body, 'Closes #7'));
    }

    public function testEngineClosingKeywordsAndMentionsAreNeutralised(): void
    {
        $request = $this->job(extraDiagnostics: ['answer' => "Resolves #12 and fixes gpslab/other#45. @johndoe please review.\n"]);
        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $body = (string) $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']]['body'];
        self::assertStringNotContainsString('Resolves #12', $body);
        self::assertStringNotContainsString('fixes gpslab/other#45', $body);
        self::assertStringNotContainsString('@johndoe', $body);
        self::assertStringContainsString("Resolves #\u{200B}12", $body);
        self::assertStringContainsString("fixes gpslab/other#\u{200B}45", $body);
        self::assertStringContainsString("@\u{200B}johndoe", $body);
        self::assertSame(1, substr_count($body, 'Closes #7'));
        self::assertStringEndsWith('Closes #7', $body);
    }

    public function testFixRunUsesTheFirstRunSummaryNotTheFixRunAnswer(): void
    {
        $request = $this->job(extraDiagnostics: [
            'first_run_answer' => "Full original summary.\n",
            'answer' => "Scanty fix.\n",
        ]);
        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $body = (string) $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']]['body'];
        self::assertStringContainsString('Full original summary.', $body);
        self::assertStringNotContainsString('Scanty fix.', $body);
    }

    public function testDoesNothingWithoutCoderRepositories(): void
    {
        $driver = $this->driver(new Routing());
        self::assertNull($driver->pollDueAt());
        self::assertSame(0, $driver->poll());
    }

    public function testJobBudgetCapsThePass(): void
    {
        $this->minimalOwnedJob(11, 2);
        $this->minimalOwnedJob(12, 3);
        // Both jobs fail at the issue read, so they are merely counted, never published.
        self::assertSame(1, $this->driver(maxJobs: 1)->poll());
    }

    public function testPollProcessesControllerJobsRoundRobinNotStarvingTheNewest(): void
    {
        // Three controller-owned jobs with maxJobs=2. An `id ASC` order reprocesses the two lowest
        // ids on every pass and the newest (highest id) job is never reached: its PR is never
        // published and its lease expires unrenewed. Least-recently-renewed ordering must instead
        // give the newest job a turn on the second pass.
        $this->minimalOwnedJob(11, 2);
        $this->minimalOwnedJob(12, 3);
        $newest = $this->minimalOwnedJob(13, 4);
        $driver = $this->driver(maxJobs: 2, maxAttempts: 10);

        self::assertSame(2, $driver->poll(), 'The first pass renews and processes the two oldest jobs.');

        $this->now += 10;
        self::assertSame(2, $driver->poll(), 'The second pass must reach the newest job.');

        $job = $this->store->job($newest);
        self::assertNotNull($job);
        self::assertSame(1, $job['retry_count'], 'The newest job must be processed at least once, not starved.');
        self::assertSame($this->now + 300, $job['controller_lease_expires_at'], 'The newest job lease is renewed when it is processed.');
    }

    public function testOneFailingJobDoesNotBlockAnother(): void
    {
        // The failing job has the lower id, so it is processed first and must not stop the valid one.
        $failing = $this->minimalOwnedJob(11, 2);
        $valid = $this->job();

        $this->driver(maxJobs: 10)->poll();

        $validJob = $this->store->job($valid->jobId);
        $failingJob = $this->store->job($failing);
        self::assertNotNull($validJob);
        self::assertNotNull($failingJob);
        self::assertSame(Store::WAITING_CI_REVIEW, $validJob['state']);
        self::assertSame(1, $failingJob['retry_count']);
    }

    public function testDeterministicRefusalTerminatesWithCommentAndCleanup(): void
    {
        $request = $this->job('.env', "SECRET=1\n");
        // The publish candidate is refused, then the now-terminal job (no PR) is also visited by the
        // label reconciliation pass, which marks it resolved after the refusal already removed the label.
        self::assertSame(2, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertNotNull($job['cleanup_scheduled_at']);
        self::assertSame(0, $job['retry_count'], 'A deterministic refusal is never retried.');

        $comments = $this->transport->comments['acme/repo#7'] ?? [];
        self::assertCount(1, $comments);
        $body = (string) $comments[0]['body'];
        self::assertStringContainsString('The standalone coder publication was refused and the job was cancelled', $body);
        self::assertStringContainsString(PublicationRefused::PROTECTED_PATH, $body, 'The comment posts the fixed safe category.');
        self::assertStringNotContainsString('.env', $body, 'The comment must not leak the protected path.');
        self::assertStringNotContainsString('SECRET=1', $body, 'The comment must not leak the secret material.');
    }

    public function testTransientFailureIsBoundedByTheRetryCeiling(): void
    {
        $request = $this->job();
        $this->transport->httpErrors['push'] = 500;
        $driver = $this->driver(maxAttempts: 2);

        self::assertSame(1, $driver->poll());
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertSame(1, $job['retry_count']);

        $this->now = 115;
        // The exhausted publish is refused and cancelled, then the now-terminal job is also visited by
        // the label reconciliation pass (the refusal already removed the label, so it is only marked).
        self::assertSame(2, $driver->poll());
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state']);
    }

    public function testPollingFailureNeverCancelsPublishedJob(): void
    {
        $request = $this->job();
        $driver = $this->driver(maxAttempts: 2);
        $driver->poll(); // publish -> waiting_ci_review with an associated pull request
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        $branchKey = 'acme/repo:'.$request->branch;
        self::assertArrayHasKey($branchKey, $this->transport->branches);

        // The PR read keeps failing with a 500 for more passes than the publish retry ceiling.
        $this->transport->httpErrors['pr'] = 500;
        for ($i = 0; $i < 5; ++$i) {
            $this->now += 10;
            $driver->poll();
        }

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'], 'Polling failures must not cancel an already-published job.');
        self::assertSame(0, $job['retry_count'], 'Polling failures are never counted against the publish ceiling.');
        self::assertArrayHasKey($branchKey, $this->transport->branches, 'The PR branch must not be deleted.');
    }

    public function testExpiredControllerLeaseIsRenewedBeforePublish(): void
    {
        $request = $this->job();
        $this->now = 500; // past the controller lease established at now=103 (+300 s)
        $driver = $this->driver();

        self::assertSame(2, $driver->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'], 'The publish step must succeed after the lease is reclaimed.');
        $lease = $this->store->controllerLease($request->jobId, $request->workerId);
        self::assertNotNull($lease);
        self::assertSame(500 + 300, $lease['expires_at'], 'The expired controller lease must be extended to now + leaseSeconds.');
    }

    public function testExpiredControllerLeaseWithoutRenewalFailsClosed(): void
    {
        $request = $this->job();
        $this->now = 500; // expired and not renewed: the gate must reject the write before any side effect

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('lease, cancellation state or expected head is stale');
        try {
            $this->controller()->publish($request, 'Title', 'Body');
        } finally {
            self::assertSame([], $this->transport->writes(), 'An unrenewed expired lease must not reach any write.');
        }
    }

    public function testEscalatedJobObservesMergedPullRequest(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        $driver->poll(); // publish -> waiting_ci_review with an associated pull request
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        self::assertIsInt($job['pull_request_number']);

        // Escalate through the real CI path: a completed set with no `success` fails closed back to
        // awaiting_action, the awaited author-action state the driver must still drive to its terminal.
        $this->now = 110;
        $this->transport->checkRuns['acme/repo:'.$request->head] = [self::checkRun(100, 'neutral')];
        $this->transport->workflowRuns['acme/repo:'.$request->head] = [];
        $driver->poll();
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'CI must escalate the job back to awaiting_action.');
        $number = $job['pull_request_number'];
        self::assertIsInt($number);

        $this->transport->pullRequests['acme/repo#'.$number]['merged'] = true;
        $this->now = 120;
        $driver->poll();

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::DONE, $job['state'], 'An escalated job must observe a merged PR and reach done.');
    }

    public function testEscalatedUnresolvableMergeConflictPostsCommentAndReachesDone(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        $driver->poll(); // publish -> waiting_ci_review with an associated pull request
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $number = $job['pull_request_number'];
        self::assertIsInt($number);

        // Drive the job through the real fix-run escalation: request the merge-conflict fix run, re-acquire
        // the worker slot, then escalate it as unresolvable (the worker's path), so the diagnostics lose
        // the original publication `local_result`.
        $token = $this->store->controllerLease($request->jobId, $request->workerId)['token'] ?? null;
        self::assertNotNull($token);
        $diagnostics = $job['diagnostics'];
        $diagnostics['ci'] = ['classification' => 'merge_conflict', 'head' => $request->head];
        self::assertTrue($this->store->requestFixRun(
            $request->jobId, $request->workerId, $token, $request->head,
            ['kind' => 'merge_conflict', 'base' => 'base-sha', 'base_ref' => 'master'],
            $diagnostics, null, $this->now,
        ));
        $lease = $this->store->assignFixRun($request->workerId, 300, $this->now);
        self::assertNotNull($lease);
        self::assertTrue($this->store->escalateFixRunToAwaitingAction(
            $request->jobId, $request->workerId, $lease['lease_token'], $lease['lease_generation'],
            ['ci' => ['classification' => 'merge_conflict_unresolvable']],
            'Coder CI: merge_conflict_unresolvable', $this->now,
        ));

        $this->now = 110; // advance past the driver's poll throttle
        $driver->poll(); // posts the author comment and polls lifecycle (PR still open)

        $comments = $this->transport->comments['acme/repo#'.$number] ?? [];
        self::assertCount(1, $comments, 'The unresolvable escalation posts one author-visible comment.');
        self::assertStringContainsString('could not resolve this pull request\'s merge conflict without dropping a side', $comments[0]['body'] ?? '');

        // The PR is merged: the escalated job must still reach its terminal state.
        $this->transport->pullRequests['acme/repo#'.$number]['merged'] = true;
        $this->now = 120;
        $driver->poll();
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::DONE, $job['state'], 'The escalated job reaches done after the PR is merged.');
    }

    public function testPollDeliversLocalizedReviewReminder(): void
    {
        $request = $this->job();
        $telegram = new FakeTelegram();
        $driver = $this->driver(notifications: new NotificationDispatcher($this->store, $telegram, 100), locale: new Locale('de'));
        $driver->poll();
        $id = $request->jobId;
        $worker = $request->workerId;
        $controller = $this->store->controllerLease($id, $worker);
        self::assertNotNull($controller);
        $diagnostics = $this->store->job($id)['diagnostics'] ?? [];
        self::assertTrue($this->store->requestFixRun($id, $worker, $controller['token'], $request->head,
            ['kind' => 'finding', 'finding_ids' => ['a']], $diagnostics, now: $this->now));
        $lease = $this->store->assignFixRun($worker, 300, $this->now);
        self::assertNotNull($lease);
        $diagnostics['local_result'] = $request->toArray();
        $diagnostics['local_result']['lease_generation'] = $lease['lease_generation'];
        $diagnostics['local_commit'] = ['head' => $request->head, 'committed' => false];
        self::assertTrue($this->store->updateContext($id, $worker, $lease['lease_token'], diagnostics: $diagnostics, now: $this->now));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, $worker, $lease['lease_token'], $this->now));

        $this->now += 10;
        $driver->poll();
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($id)['state'] ?? null);
        $this->now += 10;
        $driver->poll();
        $messages = $telegram->textsTo(100, 0);
        self::assertCount(1, $messages);
        self::assertStringContainsString('Es wurde kein Commit erstellt.', $messages[0]);
        self::assertSame([], $this->store->unsentNotifications());
    }

    public function testNoCommitFixRunMovesToWaitingCiReview(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        $driver->poll(); // publish -> waiting_ci_review with an associated pull request
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertIsInt($job['pull_request_number'], 'The fixture job must publish a pull request before the fix run.');

        $this->now = 110;
        $this->noCommitFixRun($request);
        $driver->poll();

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'], 'A no-commit fix run must leave awaiting_action for the CI/review loop.');
    }

    public function testNoCommitFixRunReadsCommittedFromLocalCommitNotLocalResult(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        $driver->poll(); // publish -> waiting_ci_review with an associated pull request

        $this->now = 110;
        $token = $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
        $diagnostics = $this->store->job($request->jobId)['diagnostics'] ?? [];
        // A decoy `committed` on `local_result` must be ignored: the flag lives on `local_commit`.
        $diagnostics['local_commit'] = ['head' => $request->head, 'committed' => false];
        $diagnostics['local_result'] = ['kind' => 'publication_request', 'committed' => true];
        self::assertTrue($this->store->transitionWaitingCi(
            $request->jobId, Store::AWAITING_ACTION, $request->workerId, $token, $diagnostics, null, $this->now,
        ));

        $driver->poll();

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'], 'The transition must read `committed` from local_commit, not local_result.');
    }

    public function testNoCommitFixRunDoesNotUndoALaterCiEscalation(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        $driver->poll(); // publish -> waiting_ci_review with an associated pull request

        $this->now = 110;
        $this->noCommitFixRun($request);
        $driver->poll(); // the no-commit short-circuit moves the job to waiting_ci_review and consumes the marker

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        self::assertArrayNotHasKey('local_commit', $job['diagnostics'], 'The short-circuit must consume the no-commit marker.');

        // CI then escalates on the same head (e.g. a 403): it starts from the job's current diagnostics.
        $token = $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
        $diagnostics = $job['diagnostics'];
        $diagnostics['ci'] = ['classification' => 'forbidden', 'at' => $this->now];
        self::assertTrue($this->store->transitionWaitingCi(
            $request->jobId, Store::AWAITING_ACTION, $request->workerId, $token, $diagnostics, 'Coder CI: forbidden', $this->now,
        ));

        $this->now = 120;
        $driver->poll();

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'A later CI escalation must not be undone by the no-commit short-circuit.');
    }

    public function testFreshRunWithNoCommitIsNotShortCircuitedToWaitingCiReview(): void
    {
        // A controller-owned `awaiting_action` job with no pull request is a fresh run, never a fix run.
        // Build one that reaches the short-circuit branch — its `local_result` is not a publication
        // request, so it is not a publish candidate — and prove the fix-run scope keeps it out of
        // `waiting_ci_review`.
        $id = $this->store->enqueue('acme/repo', 'coder/job-9', 9, diagnostics: ['prompt' => 'Implement fixture'], now: 100);
        $this->store->registerWorker(1, 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->escalateFixRunToAwaitingAction(
            $id, 1, $lease['lease_token'], $lease['lease_generation'],
            ['local_commit' => ['head' => str_repeat('a', 40), 'committed' => false]],
            'fixture escalation', 103,
        ));
        $this->transport->issues['acme/repo#9'] = ['number' => 9, 'state' => 'open', 'labels' => []];

        $this->driver()->poll();

        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'A fresh run with no commit must not be short-circuited to waiting_ci_review.');
    }

    public function testMergeConflictRecoveryStartsTheFixRunForALaterReview(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        $driver->poll(); // publish -> waiting_ci_review with an associated pull request
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $number = $job['pull_request_number'];
        self::assertIsInt($number);

        // Escalate to awaiting_action with a merge-conflict classification (the ceiling path).
        $token = $this->store->controllerLease($request->jobId, $request->workerId)['token'] ?? null;
        self::assertNotNull($token);
        $diagnostics = $this->store->job($request->jobId)['diagnostics'] ?? [];
        $diagnostics['ci'] = ['classification' => 'merge_conflict_ceiling', 'head' => $request->head];
        self::assertTrue($this->store->transitionWaitingCi(
            $request->jobId, Store::AWAITING_ACTION, $request->workerId, $token, $diagnostics, 'Coder CI: merge_conflict_ceiling', $this->now,
        ));

        // A human resolved the conflict, pushed a new head and marked the PR ready for review; CI is
        // green and a trusted reviewer left a changes_requested review on that new head. (A review can
        // only land on a non-draft PR, so the PR is non-draft here.)
        $newHead = str_repeat('c', 40);
        $this->transport->pullRequests['acme/repo#'.$number]['head']['sha'] = $newHead;
        $this->transport->pullRequests['acme/repo#'.$number]['draft'] = false;
        $this->transport->checkRuns['acme/repo:'.$newHead] = [self::checkRun(100, 'success')];
        $this->transport->workflowRuns['acme/repo:'.$newHead] = [self::workflowRun(10, 500, 'success')];
        $this->transport->reviews['acme/repo#'.$number] = [[
            'id' => 42, 'user' => ['login' => 'reviewer'], 'body' => 'Fix this.', 'commit_id' => $newHead, 'state' => 'changes_requested',
        ]];

        // First pass recovers the job to waiting_ci_review with the new head stored.
        $this->now = 110;
        $driver->poll();
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'], 'Recovery must return the job to the CI/review loop.');
        self::assertSame($newHead, $job['current_head'], 'Recovery must store the new head so a later fix run is not dropped as stale.');

        // Second pass runs CI (ready) then review, which requests a fix run that must actually start —
        // not be silently dropped by assignFixRun's stale-head guard (which would loop request->drop).
        $this->now = 120;
        $driver->poll();
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::RUNNING, $job['state'], 'The fix run must start after recovery.');
        self::assertSame('finding', $job['fix_run_evidence']['kind'] ?? null);
        self::assertSame($newHead, $job['fix_run_head'] ?? null);
        self::assertSame($newHead, $job['fix_run_base_head'] ?? null);
        self::assertNotNull($this->store->assignFixRun($request->workerId, 300, $this->now), 'assignFixRun must lease the requested run, not consume it as stale.');
    }

    public function testPollsCiForAWaitingCiReviewJob(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        $driver->poll();
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);

        $this->now = 110;
        $this->transport->checkRuns['acme/repo:'.$request->head] = [self::checkRun(100, 'success')];
        $this->transport->workflowRuns['acme/repo:'.$request->head] = [self::workflowRun(10, 500, 'success')];
        $driver->poll();

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $pr = $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']];
        self::assertFalse($pr['draft'], 'The controller pass must poll CI and mark a green current head ready.');
    }

    public function testPollsReviewForAWaitingCiReviewJob(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        $driver->poll();
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        $number = $job['pull_request_number'];
        self::assertIsInt($number);

        // CI is green on the current head and a trusted finding exists: the combined poll must mark the
        // head ready, then run the review loop and request a fix run.
        $this->now = 110;
        $this->transport->checkRuns['acme/repo:'.$request->head] = [self::checkRun(100, 'success')];
        $this->transport->workflowRuns['acme/repo:'.$request->head] = [self::workflowRun(10, 500, 'success')];
        $this->transport->reviews['acme/repo#'.$number] = [[
            'id' => 42, 'user' => ['login' => 'reviewer'], 'body' => 'Fix this.', 'commit_id' => $request->head, 'state' => 'changes_requested',
        ]];

        $driver->poll();

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::RUNNING, $job['state'], 'The controller pass must poll review and request a fix run for a trusted finding.');
        self::assertSame('finding', $job['fix_run_evidence']['kind'] ?? null);
        self::assertFalse($this->transport->pullRequests['acme/repo#'.$number]['draft'], 'CI must mark the head ready before the review loop runs.');
    }

    public function testDoesNotPollReviewWhileCiIsPendingEvenForANonDraftPullRequest(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        $driver->poll();
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        $number = $job['pull_request_number'];
        self::assertIsInt($number);

        // The pull request is non-draft (e.g. a human undrafted it, or a previous head was already
        // ready) but the current head's CI is still pending. A trusted finding exists on this head, but
        // the review loop must not start a fix run before CI has resolved.
        $this->now = 110;
        $this->transport->pullRequests['acme/repo#'.$number]['draft'] = false;
        $this->transport->checkRuns['acme/repo:'.$request->head] = [self::checkRun(100, null, 'in_progress')];
        $this->transport->workflowRuns['acme/repo:'.$request->head] = [self::workflowRun(10, 500, null, 'in_progress')];
        $this->transport->reviews['acme/repo#'.$number] = [[
            'id' => 42, 'user' => ['login' => 'reviewer'], 'body' => 'Fix this.', 'commit_id' => $request->head, 'state' => 'changes_requested',
        ]];

        $driver->poll();

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'], 'Pending CI must not let a trusted finding start a fix run.');
        self::assertFalse($job['fix_run_requested']);
        self::assertSame([], $this->store->findings($request->jobId), 'The review loop must not collect findings while CI is pending.');
    }

    public function testControllerTokenNeverPersistsInDiagnostics(): void
    {
        $request = $this->job();
        $this->driver()->poll();
        $lease = $this->store->controllerLease($request->jobId, $request->workerId);
        self::assertNotNull($lease);
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $serialized = (string) json_encode($job, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($lease['token'], $serialized);
        self::assertArrayNotHasKey('controller_lease_token', $job);
        self::assertArrayNotHasKey('lease_token', $job);
    }

    public function testFromEnvForwardsConfiguredReminderLocale(): void
    {
        $envPath = $this->root.'/coder.env';
        file_put_contents($envPath, <<<'ENV'
            REPOSITORY_EXECUTORS=acme/repo:coder
            CODER_INTAKE_AUTHOR=peter
            CODER_REVIEWER_GITHUB_LOGIN=reviewer
            CODER_REVIEWER_GITHUB_TOKEN=reviewer-token
            CODER_GITHUB_LOGIN=coder
            CODER_GITHUB_TOKEN=coder-token
            ENV);
        $locale = new Locale('de');
        $driver = ControllerDriver::fromEnv(
            Env::load($envPath, true), $this->root.'/managed', $this->stateDir,
            $this->root.'/coder-state', $this->worktreeRoot, new FakeTelegram(), 100, $locale,
        );
        self::assertNotNull($driver);
        // Inspect composition before poll() would start real GitHub validation.
        self::assertSame($locale, (new \ReflectionProperty(ControllerDriver::class, 'locale'))->getValue($driver));
    }

    public function testFromEnvDisablesPassOnConfigurationFailure(): void
    {
        $dir = sys_get_temp_dir().'/coder-controller-fromenv-'.uniqid('', true);
        mkdir($dir.'/state', 0775, true);
        mkdir($dir.'/repo', 0775, true);
        $envPath = $dir.'/coder.env';
        file_put_contents($envPath, "REPOSITORY_EXECUTORS=acme/repo:coder\nCODER_INTAKE_AUTHOR=peter\n");
        try {
            // The coder/reviewer credentials are missing, so composition must disable the pass, not throw.
            self::assertNull(ControllerDriver::fromEnv(Env::load($envPath, true), $dir.'/repo', $dir.'/state', $dir.'/coder-state', $dir.'/worktrees'));
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    public function testMentionPassReactsToATrustedCommentOnThePublishedPr(): void
    {
        $request = $this->job();
        $driver = $this->driver();
        self::assertSame(2, $driver->poll()); // publish -> waiting_ci_review
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $number = $job['pull_request_number'];
        self::assertIsInt($number);

        $this->transport->comments['acme/repo#'.$number] = [
            ['id' => 42, 'user' => ['login' => 'human'], 'body' => '@coder resolve the conflicts'],
        ];
        $this->now += 10;
        $driver->poll();

        self::assertCount(1, $this->transport->writes('react_issue_comment'));
        self::assertSame('coder', $this->transport->writes('react_issue_comment')[0]['actor']);
    }

    public function testMentionPassIsNotStarvedByControllerJobs(): void
    {
        // Two controller-owned jobs exhaust the maxJobs budget on every pass; the mention pass must
        // still acknowledge a trusted @mention on a running PR it would otherwise never reach.
        $this->minimalOwnedJob(11, 2);
        $this->minimalOwnedJob(12, 3);

        $pr = $this->store->enqueue('acme/repo', 'coder/running-pr', 7, pullRequestNumber: 70, now: 100);
        $this->store->registerWorker(5, 100);
        $lease = $this->store->assign(5, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->transition($pr, Store::RUNNING, 5, $lease['lease_token'], 101));
        $this->transport->comments['acme/repo#70'] = [
            ['id' => 42, 'user' => ['login' => 'human'], 'body' => '@coder please look'],
        ];

        $this->driver(maxJobs: 2)->poll();

        self::assertCount(1, $this->transport->writes('react_issue_comment'));
        self::assertSame('coder', $this->transport->writes('react_issue_comment')[0]['actor']);
    }

    public function testFromEnvDisablesPassOnEmptyIntakeAuthor(): void
    {
        $dir = sys_get_temp_dir().'/coder-controller-fromenv-'.uniqid('', true);
        mkdir($dir.'/state', 0775, true);
        mkdir($dir.'/repo', 0775, true);
        $envPath = $dir.'/coder.env';
        file_put_contents($envPath, "REPOSITORY_EXECUTORS=acme/repo:coder\nCODER_INTAKE_AUTHOR=\nCODER_REVIEWER_GITHUB_LOGIN=reviewer\nCODER_REVIEWER_GITHUB_TOKEN=reviewer-token\nCODER_GITHUB_LOGIN=coder\nCODER_GITHUB_TOKEN=coder-token\n");
        try {
            // An empty intake author is a config error checkable without network: it still disables the
            // pass at startup, before the first poll, even though the credentials are present.
            self::assertNull(ControllerDriver::fromEnv(Env::load($envPath, true), $dir.'/repo', $dir.'/state', $dir.'/coder-state', $dir.'/worktrees'));
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    public function testTransientStartupFailureSkipsThenPublishesAfterRecovery(): void
    {
        // A transient self/probe failure must not disable the pass: it warns once, skips, and retries
        // after the backoff interval, so once GitHub answers a later poll publishes the waiting job.
        $request = $this->job();
        $this->transport->selfProbeErrors = [
            'self' => new GithubTransientException('GitHub self failed: connection reset by peer'),
            'probe' => new GithubTransientException('GitHub probe failed: connection reset by peer'),
        ];
        $logs = [];
        $driver = $this->driver(validation: new StartupValidation($this->clients, 'human', ['acme/repo']), logger: static function (string $message) use (&$logs): void {
            $logs[] = $message;
        });

        self::assertSame(0, $driver->poll(), 'A transient startup failure skips the pass.');
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertSame(1, count($logs), 'The transient failure is warned about once.');
        $loggedDuringOutage = $logs;
        $selfCalls = fn (): int => count(array_filter($this->transport->calls, static fn (array $call): bool => $call['action'] === 'self'));

        // The backoff has not elapsed: another poll must skip without re-attempting the network.
        $this->now += 10;
        $callsBefore = count($this->transport->calls);
        self::assertSame(0, $driver->poll());
        self::assertSame($loggedDuringOutage, $logs, 'The warning is not repeated while the outage persists.');
        self::assertSame($callsBefore, count($this->transport->calls), 'No self/probe re-attempt within the backoff window.');

        // After the backoff interval and once GitHub answers, the next poll re-attempts self and publishes.
        $selfCallsBefore = $selfCalls();
        unset($this->transport->selfProbeErrors['self'], $this->transport->selfProbeErrors['probe']);
        $this->now += 180;
        self::assertSame(2, $driver->poll());
        self::assertGreaterThan($selfCallsBefore, $selfCalls(), 'The retry re-attempts the self call once the backoff elapses.');
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
    }

    public function testPermanentStartupFailureHardDisablesThePass(): void
    {
        // A definitive refusal (a bad token / lost access) disables the pass stickily after the network
        // has answered: a single log, then poll() returns 0 forever, even after the failure clears.
        $request = $this->job();
        $this->transport->selfProbeErrors = [
            'self' => new GithubPermanentException('GitHub self failed with HTTP 401.'),
        ];
        $logs = [];
        $driver = $this->driver(validation: new StartupValidation($this->clients, 'human', ['acme/repo']), logger: static function (string $message) use (&$logs): void {
            $logs[] = $message;
        });

        self::assertSame(0, $driver->poll());
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state'], 'A permanent failure must not publish.');
        self::assertSame(1, count($logs));
        self::assertStringContainsString('disabled', $logs[0]);
        $loggedAtDisable = $logs;

        // The disable is sticky: clearing the failure and waiting must not resume the pass.
        $this->transport->selfProbeErrors = [];
        $this->now += 1000;
        self::assertNull($driver->pollDueAt(), 'A disabled pass is never scheduled again.');
        self::assertSame(0, $driver->poll());
        self::assertSame($loggedAtDisable, $logs, 'The permanent failure is logged exactly once.');
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
    }

    public function testTrustedHumanAliasedToAServiceUserDisablesThePassOnce(): void
    {
        // A trusted human must not be the reviewer or coder service user. The check runs in the lazy
        // startup validation, so the alias disables the whole pass (sticky) with a single log — it must
        // not leak into a per-job "job N failed" warning on every poll.
        $request = $this->job();
        $logs = [];
        $driver = $this->driver(
            validation: new StartupValidation($this->clients, 'human', ['acme/repo'], ['reviewer']),
            logger: static function (string $message) use (&$logs): void {
                $logs[] = $message;
            },
        );

        self::assertSame(0, $driver->poll());
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::AWAITING_ACTION, $job['state']);
        self::assertSame(1, count($logs), 'The alias disables the pass with a single log.');
        self::assertStringContainsString('disabled', $logs[0]);
        self::assertStringContainsString('service user', $logs[0]);
        $loggedAtDisable = $logs;

        // The disable is sticky: a later poll stays disabled with no further log.
        $this->now += 1000;
        self::assertNull($driver->pollDueAt(), 'A disabled pass is never scheduled again.');
        self::assertSame(0, $driver->poll());
        self::assertSame($loggedAtDisable, $logs, 'The alias failure is logged exactly once.');
    }

    public function testTerminalJobWithoutPrHasItsDoItLabelRemovedOnTheNextPass(): void
    {
        // A worker-terminal `failed` job without a PR: the controller's next pass must remove the
        // stale `coder:do-it` label. This is the positive control for the reconciliation pass.
        $id = $this->terminalJob(11, '9001');

        self::assertSame(1, $this->driver()->poll());

        $job = $this->store->job($id);
        self::assertNotNull($job);
        self::assertNotNull($job['do_it_label_resolved_at']);
        self::assertSame([], $this->transport->issues['acme/repo#11']['labels'], 'The stale do-it label is removed on the next controller pass.');
    }

    public function testStuckOldJobDoesNotStarveANewerJobAtLowMaxJobs(): void
    {
        // The oldest terminal job is permanently refused (a deleted issue). With maxJobs=1 the first
        // pass resolves it, so the second pass reaches the newer job instead of retrying the stuck one.
        $this->terminalJob(11, '9001');
        $new = $this->terminalJob(12, '9002');
        $this->transport->httpErrors['issue'] = 404;
        $driver = $this->driver(maxJobs: 1);

        self::assertSame(1, $driver->poll(), 'The first pass resolves the stuck old job.');

        unset($this->transport->httpErrors['issue']);
        $this->now += 10;
        self::assertSame(1, $driver->poll(), 'The second pass reaches the newer job.');

        $job = $this->store->job($new);
        self::assertNotNull($job);
        self::assertNotNull($job['do_it_label_resolved_at'], 'The newer job is reconciled once the stuck job resolves.');
        self::assertSame([], $this->transport->issues['acme/repo#12']['labels'], 'The newer job loses its stale do-it label.');
    }

    public function testNotificationPassSendsUnsentRequestsAndMarksSentOnlyAfterSuccess(): void
    {
        $telegram = new FakeTelegram();
        $dispatcher = new NotificationDispatcher($this->store, $telegram, 100, fn (): int => $this->now);
        $driver = $this->driver(notifications: $dispatcher);
        $this->store->enqueue('acme/repo', 'coder/issue-7', 7, diagnostics: ['prompt' => 'Implement fixture'], now: 100);
        $this->store->recordNotification(1, 'quota', 'Top up the balance.', 100);

        self::assertSame(1, $driver->poll());

        self::assertSame([], $this->store->unsentNotifications(), 'A successful send marks the request sent.');
        self::assertSame(['Top up the balance.'], $telegram->textsTo(100, 0));
    }

    public function testNotificationSendFailureLeavesTheRequestUnsentForTheNextPass(): void
    {
        $telegram = new FakeTelegram();
        $telegram->sendFailures[] = new TelegramApiException('sendMessage', 'boom');
        $dispatcher = new NotificationDispatcher($this->store, $telegram, 100, fn (): int => $this->now);
        $driver = $this->driver(notifications: $dispatcher);
        $this->store->enqueue('acme/repo', 'coder/issue-7', 7, diagnostics: ['prompt' => 'Implement fixture'], now: 100);
        $this->store->recordNotification(1, 'quota', 'Top up the balance.', 100);

        $driver->poll();

        self::assertCount(1, $this->store->unsentNotifications(), 'A failed send is never marked sent.');

        // A later, successful pass retries and marks it sent exactly once.
        $this->now += 10;
        $driver->poll();
        self::assertSame([], $this->store->unsentNotifications());
        self::assertSame(['Top up the balance.'], $telegram->textsTo(100, 0));
    }

    public function testNotificationsAreNotStarvedByAControllerJobBacklog(): void
    {
        $telegram = new FakeTelegram();
        $dispatcher = new NotificationDispatcher($this->store, $telegram, 100, fn (): int => $this->now);
        $driver = $this->driver(maxJobs: 1, notifications: $dispatcher);
        // A backlog of controller-owned jobs that would exhaust `maxJobs` on its own.
        $this->minimalOwnedJob(11, 2);
        $this->minimalOwnedJob(12, 3);
        $id = $this->store->enqueue('acme/repo', 'coder/issue-7', 7, diagnostics: ['prompt' => 'Implement fixture'], now: 100);
        $this->store->recordNotification($id, 'quota', 'Top up the balance.', 100);

        $driver->poll();

        self::assertSame([], $this->store->unsentNotifications(), 'The notification is dispatched before the job loop.');
        self::assertSame(['Top up the balance.'], $telegram->textsTo(100, 0));
    }

    private function terminalJob(int $issue, string $labelEventId): int
    {
        $id = $this->store->enqueue('acme/repo', 'coder/issue-'.$issue, $issue, diagnostics: [
            'prompt' => 'Implement fixture',
            'label_event_id' => $labelEventId,
        ], now: 100);
        $this->store->registerWorker(2, 100);
        $lease = $this->store->assign(2, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 2, $lease['lease_token'], 'crash', null, 101));
        $this->transport->issues['acme/repo#'.$issue] = [
            'number' => $issue, 'state' => 'open', 'labels' => [['name' => PublicationController::DO_IT]],
        ];
        $this->transport->issueEvents['acme/repo#'.$issue] = [[
            'id' => (int) $labelEventId, 'event' => 'labeled', 'actor' => ['login' => 'peter'], 'label' => ['name' => PublicationController::DO_IT],
        ]];

        return $id;
    }

    private function minimalOwnedJob(int $issue, int $workerId): int
    {
        $id = $this->store->enqueue('acme/repo', 'coder/issue-'.$issue, $issue, diagnostics: ['prompt' => 'Implement fixture'], now: 100);
        $this->store->registerWorker($workerId, 100);
        $lease = $this->store->assign($workerId, 300, 100);
        self::assertNotNull($lease);
        $diagnostics = [
            'prompt' => 'Implement fixture',
            'local_result' => ['kind' => 'publication_request', 'lease_generation' => $lease['lease_generation'], 'run_id' => 'run-'.$id],
        ];
        self::assertTrue($this->store->updateContext(
            $id, $workerId, $lease['lease_token'], str_repeat('a', 40), 'session-'.$id, $this->worktreeRoot.'/job-'.$id, $diagnostics, now: 101, branch: 'coder/issue-'.$issue,
        ));
        self::assertTrue($this->store->transition($id, Store::RUNNING, $workerId, $lease['lease_token'], 102));
        self::assertTrue($this->store->transition($id, Store::AWAITING_ACTION, $workerId, $lease['lease_token'], 103));

        return $id;
    }

    /**
     * Move a published, controller-owned job back into `awaiting_action` with a stored no-commit marker,
     * the state a fix run leaves behind when the engine found nothing to act on (the head is unchanged).
     */
    private function noCommitFixRun(PublicationRequest $request): void
    {
        $token = $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        $diagnostics = $job['diagnostics'] ?? [];
        $diagnostics['local_commit'] = ['head' => $request->head, 'committed' => false];
        self::assertTrue($this->store->transitionWaitingCi(
            $request->jobId, Store::AWAITING_ACTION, $request->workerId, $token, $diagnostics, null, $this->now,
        ));
    }
}
