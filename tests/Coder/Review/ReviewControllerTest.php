<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\Review\Config;
use GpsLab\WorkspaceAssistant\Coder\Review\Finding;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewController;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewTrust;
use GpsLab\WorkspaceAssistant\Tests\Coder\Publication\PublicationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ReviewController::class)]
final class ReviewControllerTest extends PublicationTestCase
{
    private const string A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function reviewController(int $maxDisputes = 3): ReviewController
    {
        return new ReviewController(
            $this->store,
            new PublicationController(
                $this->store, $this->clients, new \GpsLab\WorkspaceAssistant\Coder\Publication\DiffGuard([]),
                new \GpsLab\WorkspaceAssistant\Coder\Publication\Config('master'), fn (): int => $this->now,
            ),
            new ReviewTrust('human', 'reviewer', 'coder'),
            new Config($maxDisputes),
            fn (): int => $this->now,
        );
    }

    private function finding(string $sourceId = '42', string $head = self::A): Finding
    {
        return Finding::fromGitHub(Finding::SOURCE_REVIEW, $sourceId, 'reviewer', 'body', null, null, self::A, $head, $head);
    }

    public function testFixResponsePublishesACoderActorImmutableIdComment(): void
    {
        $request = $this->job();
        $finding = $this->finding();
        $this->reviewController()->respond($request, $finding, 'fix', 'Fixed in commit '.self::A, ['commit' => self::A, 'verification' => ['exit' => 0]]);

        $comments = $this->transport->comments['acme/repo#7'] ?? [];
        self::assertCount(1, $comments);
        self::assertSame('coder', $comments[0]['user']['login']);
        self::assertStringContainsString('review:42', $comments[0]['body']);
        self::assertStringContainsString(PublicationController::BOT_MARKER, $comments[0]['body']);
    }

    public function testRebuttalCreatesNoCommitAndDoesNotAdvanceThePr(): void
    {
        $request = $this->job();
        $finding = $this->finding();
        $this->reviewController()->respond($request, $finding, 'rebuttal', 'Refuted: the check already passes.', ['check' => 'composer test']);

        // Only a comment was written; no push, no readiness change, no label write.
        $writes = $this->transport->writes();
        self::assertSame(['comment'], array_column($writes, 'action'));
        self::assertSame('coder', $writes[0]['actor']);
        // No coder commit or state advance happened: the job stays where it was.
        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(\GpsLab\WorkspaceAssistant\Coder\Store::AWAITING_ACTION, $job['state']);
    }

    public function testResponseIsReconciledAfterACrashWithoutDuplication(): void
    {
        $request = $this->job();
        $finding = $this->finding();
        $this->transport->crashAfter = 'comment';
        try {
            $this->reviewController()->respond($request, $finding, 'fix', 'Fixed.', ['commit' => self::A]);
            self::fail('The injected crash must surface as an uncertain outcome.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('uncertain', $e->getMessage());
        }

        $this->reviewController()->respond($request, $finding, 'fix', 'Fixed.', ['commit' => self::A]);

        self::assertCount(1, $this->transport->comments['acme/repo#7'] ?? []);
        self::assertSame('coder', $this->transport->comments['acme/repo#7'][0]['user']['login'] ?? null);
        self::assertSame(1, $this->store->publicationCount('acme/repo', 'coder-publication:'.$request->jobId.':'));
    }

    public function testDisputesAreBoundedAndEscalateAtTheCeiling(): void
    {
        $request = $this->job();
        $finding = $this->finding();
        $controller = $this->reviewController(2);

        self::assertNull($controller->dispute($request, $finding, 'disagree', ['evidence' => 'contract says otherwise']));
        self::assertNull($controller->dispute($request, $finding, 'disagree again', ['evidence' => 'reproduced']));

        $escalated = $controller->dispute($request, $finding, 'still disagree', ['evidence' => 'no new evidence']);
        self::assertNotNull($escalated);
        self::assertTrue($escalated['escalated']);
        self::assertSame(2, $escalated['dispute_rounds']);
        self::assertSame('review:42', $escalated['finding']);
    }

    public function testDisputeRoundsAreSeparateFromReviewedCommitsAndRetries(): void
    {
        $request = $this->job();
        $finding = $this->finding();
        $this->reviewController(3)->dispute($request, $finding, 'disagree');

        $job = $this->store->job($request->jobId);
        self::assertNotNull($job);
        self::assertSame(1, $job['dispute_count']);
        self::assertSame(0, $job['retry_count']);
        self::assertNotNull($job['current_head']);
    }

    public function testHeadProtectionFiltersOutdatedFindings(): void
    {
        $request = $this->job();
        $current = $this->finding('1', self::A);
        $this->reviewController()->collect($request->jobId, self::A, [$current]);

        self::assertCount(1, $this->reviewController()->activeForHead($request->jobId, self::A));

        // A later collection against a new head marks the old finding outdated.
        $this->reviewController()->collect($request->jobId, self::B, [$this->finding('2', self::B)]);

        self::assertCount(0, $this->reviewController()->activeForHead($request->jobId, self::A));
        self::assertCount(1, $this->reviewController()->activeForHead($request->jobId, self::B));
        $all = $this->store->findings($request->jobId);
        self::assertCount(2, $all);
        self::assertSame(['review:1', 'review:2'], array_map(static fn (Finding $f): string => $f->id, $all));
    }

    public function testARejectedOutdatedFindingCannotDriveANewHead(): void
    {
        $request = $this->job();
        $this->reviewController()->collect($request->jobId, self::A, [$this->finding('1', self::A)]);
        $this->reviewController()->collect($request->jobId, self::B, [$this->finding('2', self::B)]);

        // The review:1 finding is outdated: it must not appear among the findings that may drive head B.
        self::assertSame(['review:2'], array_map(
            static fn (Finding $f): string => $f->id,
            $this->reviewController()->activeForHead($request->jobId, self::B),
        ));
    }
}
