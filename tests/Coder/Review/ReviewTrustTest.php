<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubPermanentException;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Github\NamedGithubClient;
use GpsLab\WorkspaceAssistant\Coder\Github\StaticCredentialProvider;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewMarker;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewTrust;
use GpsLab\WorkspaceAssistant\Tests\Coder\Publication\FakeGithubTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewTrust::class)]
final class ReviewTrustTest extends TestCase
{
    private const string SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @param list<string> $trustedHumans */
    private function trust(string $human = 'human', string $reviewer = 'reviewer', string $coder = 'coder', array $trustedHumans = [], string $cold = ReviewTrust::COLD_REVIEWER): ReviewTrust
    {
        $transport = new FakeGithubTransport();
        $transport->actors = ['reviewer-token' => $reviewer, 'coder-token' => $coder];
        $clients = new IdentityRouter(
            new NamedGithubClient($transport, new StaticCredentialProvider($reviewer, 'reviewer-token', '/reviewer-config')),
            new NamedGithubClient($transport, new StaticCredentialProvider($coder, 'coder-token', '/coder-config')),
        );

        return new ReviewTrust($human, $clients, $trustedHumans, $cold);
    }

    public function testRejectsReviewerEqualToCoder(): void
    {
        $this->expectException(GithubPermanentException::class);
        $this->expectExceptionMessage('different actors');
        $this->trust('human', 'coder', 'coder')->reviewerLogin();
    }

    public function testAllowsHumanToCoincideWithTheReviewer(): void
    {
        $trust = $this->trust('alice', 'Alice', 'coder');

        self::assertTrue($trust->isHumanAuthor('Alice'));
    }

    public function testAllowsHumanToCoincideWithTheCoder(): void
    {
        $trust = $this->trust('alice', 'reviewer', 'Alice');

        self::assertTrue($trust->isHumanAuthor('Alice'));
    }

    public function testAllowsThreeDistinctLogins(): void
    {
        $trust = $this->trust();

        self::assertTrue($trust->isHumanAuthor('human'));
        self::assertFalse($trust->isHumanAuthor('reviewer'));
        self::assertFalse($trust->isHumanAuthor('coder'));
    }

    public function testRejectsEmptyLogin(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('required');
        $this->trust('');
    }

    public function testReviewerMarkerIsValidatedAgainstTheReviewerLogin(): void
    {
        $trust = $this->trust();
        $marker = ReviewMarker::produce('run-1', self::SHA);

        self::assertNull($trust->reviewerMarkerError('reviewer', $marker, 'run-1', self::SHA));
        self::assertStringContainsString('not accepted from', (string) $trust->reviewerMarkerError('human', $marker, 'run-1', self::SHA));
        self::assertStringContainsString('not accepted from', (string) $trust->reviewerMarkerError('coder', $marker, 'run-1', self::SHA));
    }

    public function testReviewerMarkerValidationRejectsWrongRunShaAndMarkerOnlyForgeries(): void
    {
        $trust = $this->trust();

        self::assertNotNull($trust->reviewerMarkerError('reviewer', ReviewMarker::produce('other', self::SHA), 'run-1', self::SHA));
        self::assertNotNull($trust->reviewerMarkerError('reviewer', 'no marker', 'run-1', self::SHA));
    }

    public function testMachineFindingsOnlyFromTheConfiguredColdReviewer(): void
    {
        $trust = $this->trust();

        self::assertNull($trust->machineFindingError('reviewer'));
        self::assertNotNull($trust->machineFindingError('human'));
        self::assertNotNull($trust->machineFindingError('coder'));
    }

    public function testMachineFindingAcceptsTheColdReviewerLogin(): void
    {
        $trust = $this->trust();

        self::assertNull($trust->machineFindingError(ReviewTrust::COLD_REVIEWER));
        // GitHub logins are case-insensitive.
        self::assertNull($trust->machineFindingError('Claude[Bot]'));
    }

    public function testMachineFindingRejectsTheGraphQlFormOfTheColdReviewer(): void
    {
        $trust = $this->trust();

        // The standalone loop reads only the REST form `claude[bot]`, never the GraphQL `claude`.
        self::assertNotNull($trust->machineFindingError('claude'));
    }

    public function testMachineFindingErrorMessageNamesTheColdReviewerAndTheServiceUser(): void
    {
        // A distinctive service login proves the message names the service user, not just the word
        // "reviewer" already present in "cold reviewer".
        $trust = $this->trust('human', 'svc-review', 'coder');

        $error = (string) $trust->machineFindingError('human');

        self::assertStringContainsString(ReviewTrust::COLD_REVIEWER, $error);
        self::assertStringContainsString('svc-review', $error);
        self::assertStringNotContainsString('configured cold reviewer', $error);
    }

    public function testMachineFindingAcceptsACustomColdReviewerLogin(): void
    {
        $trust = $this->trust('human', 'reviewer', 'coder', [], 'cold-bot');

        self::assertNull($trust->machineFindingError('cold-bot'));
        self::assertNotNull($trust->machineFindingError(ReviewTrust::COLD_REVIEWER));
    }

    public function testColdReviewerLoginCannotBeEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('required');
        $this->trust('human', 'reviewer', 'coder', [], '');
    }

    public function testCoderCommentsRequireTheCoderLoginAndCompatibilityMarker(): void
    {
        $trust = $this->trust();

        self::assertNull($trust->coderCommentError('coder', PublicationController::BOT_MARKER.'\ncomment'));
        self::assertStringContainsString('coder login', (string) $trust->coderCommentError('reviewer', PublicationController::BOT_MARKER));
        self::assertStringContainsString('marker', (string) $trust->coderCommentError('coder', 'no marker'));
    }

    public function testReviewerAndCoderIdentitiesCannotSubstituteForEachOther(): void
    {
        $trust = $this->trust();
        $marker = ReviewMarker::produce('run-1', self::SHA);

        // The coder login cannot publish a review finding, and the reviewer cannot author a coder comment.
        self::assertNotNull($trust->reviewerMarkerError('coder', $marker, 'run-1', self::SHA));
        self::assertNotNull($trust->coderCommentError('reviewer', PublicationController::BOT_MARKER));
    }

    public function testTrustedHumansAreExplicitlyAllowlistedAndArbitraryHumansAreNot(): void
    {
        $trust = $this->trust('human', 'reviewer', 'coder', ['alice']);

        self::assertTrue($trust->isTrustedHuman('Alice'));
        self::assertFalse($trust->isTrustedHuman('bob'));
        self::assertFalse($trust->isTrustedHuman('reviewer'));
    }

    public function testTrustedHumanCannotBeAReviewerServiceUser(): void
    {
        $this->expectException(GithubPermanentException::class);
        $this->expectExceptionMessage('service user');
        $this->trust('human', 'reviewer', 'coder', ['reviewer'])->reviewerLogin();
    }

    public function testTrustedHumanCannotBeTheCoderServiceUser(): void
    {
        $this->expectException(GithubPermanentException::class);
        $this->expectExceptionMessage('service user');
        $this->trust('human', 'reviewer', 'coder', ['coder'])->reviewerLogin();
    }

    public function testTrustedCommenterIsTheHumanAuthorOrAnAllowlistedHumanOnly(): void
    {
        $trust = $this->trust('human', 'reviewer', 'coder', ['alice']);

        self::assertTrue($trust->isTrustedCommenter('human'), 'The human author is a trusted commenter.');
        self::assertTrue($trust->isTrustedCommenter('Alice'), 'An allowlisted trusted human is a trusted commenter (case-insensitive).');
        self::assertFalse($trust->isTrustedCommenter('reviewer'), 'The reviewer service user is never a trusted commenter.');
        self::assertFalse($trust->isTrustedCommenter('coder'), 'The coder service user is never a trusted commenter.');
        self::assertFalse($trust->isTrustedCommenter('claude[bot]'), 'A machine finding identity is never a trusted commenter.');
        self::assertFalse($trust->isTrustedCommenter('stranger'), 'An arbitrary human is never a trusted commenter.');
    }
}
