<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewMarker;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewTrust;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewTrust::class)]
final class ReviewTrustTest extends TestCase
{
    private const string SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @param list<string> $trustedHumans */
    private function trust(array $trustedHumans = []): ReviewTrust
    {
        return new ReviewTrust('human', 'reviewer', 'coder', $trustedHumans);
    }

    public function testRejectsReviewerEqualToCoder(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('different actors');
        new ReviewTrust('human', 'coder', 'coder');
    }

    public function testAllowsHumanToCoincideWithTheReviewer(): void
    {
        $trust = new ReviewTrust('alice', 'Alice', 'coder');

        self::assertTrue($trust->isHumanAuthor('Alice'));
    }

    public function testAllowsHumanToCoincideWithTheCoder(): void
    {
        $trust = new ReviewTrust('alice', 'reviewer', 'Alice');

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
        new ReviewTrust('', 'reviewer', 'coder');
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
        $trust = new ReviewTrust('human', 'svc-review', 'coder');

        $error = (string) $trust->machineFindingError('human');

        self::assertStringContainsString(ReviewTrust::COLD_REVIEWER, $error);
        self::assertStringContainsString('svc-review', $error);
        self::assertStringNotContainsString('configured cold reviewer', $error);
    }

    public function testMachineFindingAcceptsACustomColdReviewerLogin(): void
    {
        $trust = new ReviewTrust('human', 'reviewer', 'coder', [], 'cold-bot');

        self::assertNull($trust->machineFindingError('cold-bot'));
        self::assertNotNull($trust->machineFindingError(ReviewTrust::COLD_REVIEWER));
    }

    public function testColdReviewerLoginCannotBeEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('required');
        new ReviewTrust('human', 'reviewer', 'coder', [], '');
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
        $trust = $this->trust(['alice']);

        self::assertTrue($trust->isTrustedHuman('Alice'));
        self::assertFalse($trust->isTrustedHuman('bob'));
        self::assertFalse($trust->isTrustedHuman('reviewer'));
    }

    public function testTrustedHumanCannotBeAReviewerServiceUser(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('service user');
        new ReviewTrust('human', 'reviewer', 'coder', ['reviewer']);
    }

    public function testTrustedHumanCannotBeTheCoderServiceUser(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('service user');
        new ReviewTrust('human', 'reviewer', 'coder', ['coder']);
    }

    public function testTrustedCommenterIsTheHumanAuthorOrAnAllowlistedHumanOnly(): void
    {
        $trust = $this->trust(['alice']);

        self::assertTrue($trust->isTrustedCommenter('human'), 'The human author is a trusted commenter.');
        self::assertTrue($trust->isTrustedCommenter('Alice'), 'An allowlisted trusted human is a trusted commenter (case-insensitive).');
        self::assertFalse($trust->isTrustedCommenter('reviewer'), 'The reviewer service user is never a trusted commenter.');
        self::assertFalse($trust->isTrustedCommenter('coder'), 'The coder service user is never a trusted commenter.');
        self::assertFalse($trust->isTrustedCommenter('claude[bot]'), 'A machine finding identity is never a trusted commenter.');
        self::assertFalse($trust->isTrustedCommenter('stranger'), 'An arbitrary human is never a trusted commenter.');
    }
}
