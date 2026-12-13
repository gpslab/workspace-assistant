<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubClient;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Coder\Worker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(PublicationController::class)]
final class PublicationControllerTest extends PublicationTestCase
{
    public function testEveryCoderWriteIncludingPushUsesCoderAndReviewerStaysReviewer(): void
    {
        $request = $this->job();
        $this->transport->staleCreatedTitle = true;
        $controller = $this->controller();

        $published = $controller->publish($request, 'Implement fixture', 'Body');
        $controller->markReady($request);
        $controller->deleteBranch($request);
        $this->clients->forAction(IdentityRouter::REVIEW)->comment('acme/repo', 7, 'Reviewer operation');

        self::assertSame(70, $published['pull_request']['number']);
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state']);
        $coderWrites = array_slice($this->transport->writes(), 0, -1);
        self::assertNotEmpty($coderWrites);
        foreach ($coderWrites as $call) {
            self::assertSame('coder', $call['actor'], $call['action']);
        }
        self::assertSame('reviewer', $this->transport->writes('comment')[1]['actor']);
        self::assertTrue($this->transport->writes('push')[0]['push']);
        self::assertSame(
            ['push', 'create_pr', 'update_pr', 'add_label', 'remove_label', 'comment', 'ready', 'delete_branch'],
            array_column($coderWrites, 'action'),
        );
        self::assertStringContainsString('<!-- openronin:bot -->', $this->transport->comments['acme/repo#7'][0]['body']);
        self::assertSame([['name' => PublicationController::IN_PROGRESS]], $this->transport->issues['acme/repo#7']['labels']);
    }

    public function testPublishedJobKeepsControllerOwnershipInsteadOfRequeueing(): void
    {
        $request = $this->job();
        $this->controller()->publish($request, 'Implement fixture', 'Body');
        $token = $this->store->controllerLease($request->jobId, 1)['token'] ?? null;
        self::assertNotNull($token);

        self::assertSame([], $this->store->reconcileExpiredLeases(400), 'A published job is exempt from worker recovery.');
        self::assertFalse($this->store->requeue($request->jobId, 401), 'A controller-owned job cannot be requeued.');
        $job = $this->store->job($request->jobId);
        self::assertSame(Store::WAITING_CI_REVIEW, $job['state'] ?? null);
        self::assertSame($token, $this->store->controllerLease($request->jobId, 1)['token'] ?? null, 'The controller token is stable.');
    }

    public function testExistingBranchAndPullRequestAreReconciledWithoutDuplicates(): void
    {
        $request = $this->job();
        $this->transport->branches['acme/repo:'.$request->branch] = $request->head;
        $this->transport->pullRequests['acme/repo#91'] = $this->transport->newPr('acme/repo', 91, $request->branch, 'Stale title', 'Body');

        $result = $this->controller()->publish($request, 'Implement fixture', 'Body');

        self::assertSame(91, $result['pull_request']['number']);
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(91, $job['pull_request_number']);
        self::assertSame([], $this->transport->writes('push'));
        self::assertSame([], $this->transport->writes('create_pr'));
        self::assertCount(1, $this->transport->writes('update_pr'));
        self::assertSame('Implement fixture', $result['pull_request']['title']);
        self::assertCount(1, $this->transport->comments['acme/repo#7']);
    }

    public function testReadyRetryReconcilesRestDraftStateWithoutRepeatingTheWrite(): void
    {
        $request = $this->job();
        $controller = $this->controller();
        $controller->publish($request, 'Implement fixture', 'Body');
        $this->transport->crashAfter = 'ready';
        try {
            $controller->markReady($request);
            self::fail('The injected readiness crash must surface as an uncertain outcome.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('reconciliation', $e->getMessage());
        }

        $controller->markReady($request);

        self::assertCount(1, $this->transport->writes('ready'));
        self::assertFalse($this->transport->pullRequests['acme/repo#70']['draft']);
    }

    public function testPublicationRequiresControllerLeaseRenewalWellPastBothExpiries(): void
    {
        $request = $this->job();
        // Both the worker lease (assigned at 100 for 300 s) and the controller lease (established at 103
        // for 300 s) have long expired. The publication controller reads the token but never renews it,
        // so publish fails closed until the controller driver reclaims the lease.
        $this->now = 10_000;
        $lease = $this->store->controllerLease($request->jobId, 1);
        self::assertNotNull($lease);
        $token = $lease['token'];

        try {
            $this->controller()->publish($request, 'Title', 'Body');
            self::fail('An expired controller lease must fail closed without an explicit renewal.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('lease', $e->getMessage());
        }
        self::assertSame([], $this->transport->writes());

        // The controller driver reclaims its own lease, after which the gated writes succeed.
        self::assertTrue($this->store->renewControllerLease($request->jobId, 1, $token, 300, $this->now));
        $controller = $this->controller();

        $published = $controller->publish($request, 'Title', 'Body');
        $controller->markReady($request);
        $controller->respond($request, 'A controller response');
        $controller->setLifecycleLabel($request, PublicationController::DO_IT, true);

        self::assertSame(70, $published['pull_request']['number']);
        self::assertSame(Store::WAITING_CI_REVIEW, $this->store->job($request->jobId)['state'] ?? null);
        self::assertCount(1, $this->transport->writes('push'));
        self::assertCount(1, $this->transport->writes('ready'));
        self::assertCount(2, $this->transport->writes('comment'));
        self::assertSame(
            [PublicationController::IN_PROGRESS, PublicationController::DO_IT],
            array_map(static fn (array $call): string => (string) $call['parameters']['label'], $this->transport->writes('add_label')),
        );
        $reclaimed = $this->store->controllerLease($request->jobId, 1);
        self::assertNotNull($reclaimed);
        self::assertSame(10_300, $reclaimed['expires_at']);
        self::assertSame($token, $reclaimed['token'], 'The controller token never rotates.');
    }

    public function testCancellationAfterLocalCompletionRejectsAllWrites(): void
    {
        $request = $this->job();
        self::assertTrue($this->store->requestCancellation($request->jobId, 1, $this->store->controllerLease($request->jobId, 1)['token'] ?? '', 'author', 104));

        $this->expectException(\RuntimeException::class);
        try {
            $this->controller()->publish($request, 'Title', 'Body');
        } finally {
            self::assertSame([], $this->transport->writes());
        }
    }

    public function testHeadChangeBetweenReconciliationAndDeletionIsRejectedAtomically(): void
    {
        $request = $this->job();
        $this->transport->branches['acme/repo:'.$request->branch] = $request->head;
        $concurrentHead = str_repeat('b', 40);
        $this->transport->headBeforeDelete = $concurrentHead;

        try {
            $this->controller()->deleteBranch($request);
            self::fail('A concurrent remote head change must reject deletion.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('reconciliation', $e->getMessage());
        }

        self::assertSame($concurrentHead, $this->transport->branches['acme/repo:'.$request->branch]);
        self::assertCount(1, $this->transport->writes('delete_branch'));
        $key = 'coder-publication:'.$request->jobId.':'.$request->head.':delete-branch';
        self::assertSame('uncertain', $this->store->publication('acme/repo', $key)['state'] ?? null);
    }

    public function testStaleStoredHeadRejectsAllWrites(): void
    {
        $request = $this->job();
        $this->reacquireAndSetHead($request, str_repeat('a', 40));

        $this->expectException(\RuntimeException::class);
        try {
            $this->controller()->publish($request, 'Title', 'Body');
        } finally {
            self::assertSame([], $this->transport->writes());
        }
    }

    /** @return iterable<string, array{string,string,list<string>}> */
    public static function protectedDiffs(): iterable
    {
        yield 'workflow' => ['.github/workflows/ci.yml', "safe: true\n", []];
        yield 'secret file' => ['.env.production', "safe=true\n", []];
        yield 'secret content' => ['src/config.txt', "token=ghp_abcdefghijklmnopqrstuvwxyzABCDEFGHIJ1234\n", []];
        yield 'configured path' => ['config/private/policy.txt', "safe\n", ['config/private/*']];
    }

    /** @param list<string> $protected */
    #[DataProvider('protectedDiffs')]
    public function testProtectedOrSecretDiffRejectsBeforePush(string $path, string $content, array $protected): void
    {
        $request = $this->job($path, $content);

        $this->expectException(\RuntimeException::class);
        try {
            $this->controller($protected)->publish($request, 'Title', 'Body');
        } finally {
            self::assertSame([], $this->transport->writes());
        }
    }

    public function testFailedFullDiffValidationRejectsBeforePush(): void
    {
        $request = $this->job();
        rename($request->worktree.'/.git', $request->worktree.'/.git-unavailable');

        $this->expectException(\RuntimeException::class);
        try {
            $this->controller()->publish($request, 'Title', 'Body');
        } finally {
            self::assertSame([], $this->transport->writes());
        }
    }

    /** @return iterable<string, array{string,string,int}> */
    public static function crashPoints(): iterable
    {
        foreach (['push', 'create_pr', 'add_label', 'comment'] as $action) {
            yield $action.' before' => [$action, 'before', 2];
            yield $action.' after' => [$action, 'after', 1];
        }
    }

    #[DataProvider('crashPoints')]
    public function testCrashRecoveryReconcilesBeforeRetryWithoutDuplicateSideEffects(string $action, string $when, int $attempts): void
    {
        $request = $this->job();
        $this->transport->{'crash'.ucfirst($when)} = $action;
        $controller = $this->controller();
        try {
            $controller->publish($request, 'Title', 'Body');
            self::fail('The injected crash must surface as an uncertain outcome.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('reconciliation', $e->getMessage());
        }

        $controller->publish($request, 'Title', 'Body');

        self::assertCount($attempts, $this->transport->writes($action));
        self::assertCount(1, $this->transport->pullRequests);
        self::assertCount(1, $this->transport->comments['acme/repo#7']);
        self::assertSame([$request->head], array_values($this->transport->branches));
        self::assertSame([['name' => PublicationController::IN_PROGRESS]], $this->transport->issues['acme/repo#7']['labels']);
        foreach ($this->transport->writes() as $call) {
            self::assertSame('coder', $call['actor']);
        }
    }

    public function testCommentRetryFindsMarkerBehindOneHundredOlderComments(): void
    {
        $request = $this->job();
        $this->transport->crashAfter = 'comment';
        $controller = $this->controller();
        try {
            $controller->publish($request, 'Title', 'Body');
            self::fail('The injected comment crash must surface as an uncertain outcome.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('reconciliation', $e->getMessage());
        }
        $older = [];
        for ($id = 1; $id <= 100; ++$id) {
            $older[] = ['id' => $id, 'body' => 'Older comment '.$id];
        }
        $this->transport->comments['acme/repo#7'] = [...$older, ...$this->transport->comments['acme/repo#7']];

        $controller->publish($request, 'Title', 'Body');

        self::assertCount(101, $this->transport->comments['acme/repo#7']);
        self::assertCount(1, $this->transport->writes('comment'));
    }

    public function testStaleReviewCommentDoesNotRepeatOnAHeadShift(): void
    {
        $request = $this->job();
        $controller = $this->controller();
        $controller->publish($request, 'Title', 'Body');

        $controller->respondToStaleReview($request, '42', str_repeat('b', 40), $request->head);
        // A later head shift changes only the "new head" text; the idempotency key is the review id, so
        // the same review never produces a second comment.
        $controller->respondToStaleReview($request, '42', str_repeat('b', 40), str_repeat('c', 40));

        self::assertCount(1, $this->transport->comments['acme/repo#70']);
        $key = 'coder-publication:'.$request->jobId.':stale-review:42';
        self::assertSame('confirmed', $this->store->publication('acme/repo', $key)['state'] ?? null);
    }

    public function testStaleReviewCommentRejectsAMalformedReviewId(): void
    {
        $request = $this->job();
        $controller = $this->controller();
        $controller->publish($request, 'Title', 'Body');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('numeric review id');
        $controller->respondToStaleReview($request, 'not-a-number', str_repeat('b', 40), $request->head);
    }

    public function testWorkerHasNoGithubWriteClientOrPublicationMethod(): void
    {
        $constructor = new \ReflectionMethod(Worker::class, '__construct');
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertFalse($type instanceof \ReflectionNamedType && is_a($type->getName(), GithubClient::class, true));
        }
        $public = array_filter((new \ReflectionClass(Worker::class))->getMethods(\ReflectionMethod::IS_PUBLIC), static fn (\ReflectionMethod $method): bool => !$method->isConstructor());
        self::assertSame(['runNext', 'cancel'], array_column($public, 'name'));
    }
}
