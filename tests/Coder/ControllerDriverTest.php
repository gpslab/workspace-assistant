<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Ci\CheckClassifier;
use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Ci\Config as CiConfig;
use GpsLab\WorkspaceAssistant\Coder\ControllerConfig;
use GpsLab\WorkspaceAssistant\Coder\ControllerDriver;
use GpsLab\WorkspaceAssistant\Coder\Publication\CleanupScheduler;
use GpsLab\WorkspaceAssistant\Coder\Publication\LifecycleController;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Env;
use GpsLab\WorkspaceAssistant\Tests\Coder\Publication\PublicationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ControllerDriver::class)]
#[CoversClass(ControllerConfig::class)]
final class ControllerDriverTest extends PublicationTestCase
{
    private function driver(?Routing $routing = null, int $maxJobs = 10, int $maxAttempts = 3, int $tickBudget = 100): ControllerDriver
    {
        $publication = $this->controller();

        return new ControllerDriver(
            $this->store,
            new ControllerConfig($routing ?? new Routing(['acme/repo' => 'coder']), 5, $tickBudget, $maxJobs, $maxAttempts, 300),
            $this->clients,
            $publication,
            new LifecycleController($this->store, $this->clients, $publication, new CleanupScheduler($this->store, $this->root.'/managed', $this->worktreeRoot), fn (): int => $this->now),
            new CiController($this->store, $this->clients, $publication, new CheckClassifier(), new CiConfig(), fn (): int => $this->now),
            fn (): int => $this->now,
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
        self::assertSame(1, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        self::assertIsInt($job['pull_request_number']);
        self::assertCount(1, $this->transport->writes('create_pr'));
        $pr = $this->transport->pullRequests['acme/repo#'.$job['pull_request_number']];
        self::assertStringContainsString('Closes #7', (string) $pr['body']);
        self::assertTrue($pr['draft']);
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
        self::assertSame(1, $this->driver()->poll());

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state']);
        self::assertNotNull($job['cleanup_scheduled_at']);
        self::assertSame(0, $job['retry_count'], 'A deterministic refusal is never retried.');
        self::assertNotEmpty($this->transport->comments['acme/repo#7'] ?? []);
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
        self::assertSame(1, $driver->poll());
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::CANCELLED, $job['state']);
    }

    public function testEscalatedJobObservesMergedPullRequest(): void
    {
        $request = $this->job();
        $lease = $this->store->controllerLease($request->jobId, $request->workerId);
        self::assertNotNull($lease);
        $this->transport->pullRequests['acme/repo#70'] = $this->transport->newPr('acme/repo', 70, $request->branch, 'T', 'B');
        self::assertTrue($this->store->bindPullRequest($request->jobId, $request->workerId, $lease['token'], $request->head, 70, $this->now));
        $this->transport->pullRequests['acme/repo#70']['merged'] = true;

        self::assertSame(1, $this->driver()->poll());
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::DONE, $job['state']);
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

    public function testFromEnvDisablesPassOnConfigurationFailure(): void
    {
        $dir = sys_get_temp_dir().'/coder-controller-fromenv-'.uniqid('', true);
        mkdir($dir.'/state', 0775, true);
        mkdir($dir.'/repo', 0775, true);
        $envPath = $dir.'/coder.env';
        file_put_contents($envPath, "REPOSITORY_EXECUTORS=acme/repo:coder\nCODER_INTAKE_AUTHOR=peter\n");
        try {
            // The coder/reviewer credentials are missing, so composition must disable the pass, not throw.
            self::assertNull(ControllerDriver::fromEnv(Env::load($envPath, true), $dir.'/repo', $dir.'/state', $dir.'/worktrees'));
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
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
}
