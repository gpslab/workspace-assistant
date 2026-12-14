<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Review\MentionReactor;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewTrust;
use GpsLab\WorkspaceAssistant\Tests\Coder\Publication\PublicationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(MentionReactor::class)]
#[CoversClass(ReviewTrust::class)]
final class MentionReactorTest extends PublicationTestCase
{
    private function reactor(?ReviewTrust $trust = null): MentionReactor
    {
        return new MentionReactor(
            $this->store,
            $this->clients,
            $trust ?? new ReviewTrust('human', $this->clients),
            fn (): int => $this->now,
        );
    }

    /** @return array<string, mixed> */
    private function prJob(int $prNumber = 70): array
    {
        $id = $this->store->enqueue('acme/repo', 'coder/job-'.$prNumber, issueNumber: 7, pullRequestNumber: $prNumber, now: 100);

        return $this->store->job($id) ?? throw new \RuntimeException('The enqueued job disappeared.');
    }

    /** @return list<array<string, mixed>> */
    private function reactions(): array
    {
        return $this->transport->writes('react_issue_comment');
    }

    public function testATrustedCommenterMentionIsReactedToExactlyOnce(): void
    {
        $this->transport->comments['acme/repo#70'] = [
            ['id' => 42, 'user' => ['login' => 'human'], 'body' => '@coder resolve the conflicts'],
        ];
        $reactor = $this->reactor();

        $reactor->react(self::prJob());
        $reactor->react(self::prJob());

        self::assertCount(1, $this->reactions(), 'A second poll must not POST a duplicate reaction.');
        self::assertSame('coder', $this->reactions()[0]['actor'], 'The reaction is posted under the coder identity.');
        self::assertSame(['id' => 42], $this->reactions()[0]['parameters']);
        self::assertTrue($this->store->commentReacted('acme/repo', 42));
    }

    public function testMentionMatchesCaseInsensitivelyAtAWordBoundaryOnly(): void
    {
        $this->transport->comments['acme/repo#70'] = [
            ['id' => 41, 'user' => ['login' => 'human'], 'body' => 'Please @CODER fix it'],
            ['id' => 42, 'user' => ['login' => 'human'], 'body' => 'please @coder, thanks'],
            ['id' => 43, 'user' => ['login' => 'human'], 'body' => 'do not mention @coderX'],
            ['id' => 44, 'user' => ['login' => 'human'], 'body' => 'that ping was for @coder-ops'],
        ];

        $this->reactor()->react(self::prJob());

        self::assertSame([41, 42], array_map(static fn (array $c): int => $c['parameters']['id'], $this->reactions()));
        self::assertTrue($this->store->commentReacted('acme/repo', 41));
        self::assertTrue($this->store->commentReacted('acme/repo', 42));
        self::assertFalse($this->store->commentReacted('acme/repo', 43), '`@coderX` has no word boundary and is not a mention.');
        self::assertFalse($this->store->commentReacted('acme/repo', 44), '`@coder-ops` is a different login and is not a mention of `@coder`.');
    }

    public function testANonTrustedAuthorMentionIsIgnored(): void
    {
        $this->transport->comments['acme/repo#70'] = [
            ['id' => 42, 'user' => ['login' => 'reviewer'], 'body' => '@coder please look'],
            ['id' => 43, 'user' => ['login' => 'coder'], 'body' => '@coder ping'],
            ['id' => 44, 'user' => ['login' => 'claude[bot]'], 'body' => '@coder ping'],
            ['id' => 45, 'user' => ['login' => 'stranger'], 'body' => '@coder ping'],
        ];

        $this->reactor()->react(self::prJob());

        self::assertSame([], $this->reactions(), 'Only a trusted commenter may trigger the 👀 acknowledgement.');
    }

    public function testATrustedCommenterWithoutAMentionIsIgnored(): void
    {
        $this->transport->comments['acme/repo#70'] = [
            ['id' => 42, 'user' => ['login' => 'human'], 'body' => 'Looks good, ship it'],
        ];

        $this->reactor()->react(self::prJob());

        self::assertSame([], $this->reactions());
    }

    public function testAnAllowlistedTrustedHumanIsAccepted(): void
    {
        $this->transport->comments['acme/repo#70'] = [
            ['id' => 42, 'user' => ['login' => 'trusted-human'], 'body' => '@coder please fix this'],
        ];

        $this->reactor(new ReviewTrust('human', $this->clients, ['trusted-human']))->react(self::prJob());

        self::assertCount(1, $this->reactions());
    }

    public function testAFailureBeforeThePostWritesNoMarkerAndRetries(): void
    {
        $this->transport->comments['acme/repo#70'] = [
            ['id' => 42, 'user' => ['login' => 'human'], 'body' => '@coder fix it'],
        ];
        $this->transport->crashBefore = 'react_issue_comment';
        $reactor = $this->reactor();
        $job = $this->prJob();

        try {
            $reactor->react($job);
            self::fail('The injected crash must surface.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('crash before', $e->getMessage());
        }

        self::assertFalse($this->store->commentReacted('acme/repo', 42), 'The marker is written only after a successful POST.');

        $reactor->react($job);

        self::assertTrue($this->store->commentReacted('acme/repo', 42), 'The next poll retries and completes the marker.');
    }

    public function testACrashAfterThePostCompletesTheMarkerOnTheNextPoll(): void
    {
        $this->transport->comments['acme/repo#70'] = [
            ['id' => 42, 'user' => ['login' => 'human'], 'body' => '@coder fix it'],
        ];
        $this->transport->crashAfter = 'react_issue_comment';
        $reactor = $this->reactor();
        $job = $this->prJob();

        try {
            $reactor->react($job);
            self::fail('The injected crash must surface.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('crash after', $e->getMessage());
        }

        self::assertFalse($this->store->commentReacted('acme/repo', 42), 'A crash between the POST and the marker leaves the marker unset.');

        // The next poll re-POSTs (GitHub returns the already-existing reaction) and completes the marker.
        $reactor->react($job);
        self::assertTrue($this->store->commentReacted('acme/repo', 42));

        // Once the marker is complete a further poll never POSTs again.
        $reactor->react($job);
        self::assertCount(2, $this->reactions());
    }

    public function testACommentOnTheAuthorsIssueWithoutAPrIsNeverRead(): void
    {
        // The reactor reads `comments(repo, pull_request_number)`; a job without a PR is never a
        // candidate (Store::reactionCandidates), and react() returns without reading anything.
        $this->transport->comments['acme/repo#7'] = [
            ['id' => 42, 'user' => ['login' => 'human'], 'body' => '@coder on the issue'],
        ];

        $this->reactor()->react(['id' => 1, 'repository' => 'acme/repo', 'pull_request_number' => null]);

        self::assertSame([], $this->reactions(), 'An issue comment without a PR must not be reacted to.');
    }
}
