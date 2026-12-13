<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubPermanentException;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Github\NamedGithubClient;
use GpsLab\WorkspaceAssistant\Coder\Github\StartupValidation;
use GpsLab\WorkspaceAssistant\Coder\Github\StaticCredentialProvider;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(NamedGithubClient::class)]
#[CoversClass(IdentityRouter::class)]
#[CoversClass(StartupValidation::class)]
#[CoversClass(StaticCredentialProvider::class)]
final class IdentityTest extends PublicationTestCase
{
    public function testNamedClientsHaveIndependentCachesAndNeverMutateGlobalAuthorization(): void
    {
        putenv('GH_TOKEN=inherited-global');
        putenv('GH_CONFIG_DIR=/inherited/global-config');
        try {
            self::assertSame('reviewer', $this->clients->reviewer->selfLogin());
            self::assertSame('coder', $this->clients->coder->selfLogin());
            $this->transport->actors = ['reviewer-token' => 'changed-reviewer', 'coder-token' => 'changed-coder'];
            self::assertSame('reviewer', $this->clients->reviewer->selfLogin());
            self::assertSame('coder', $this->clients->coder->selfLogin());
            self::assertSame(['self', 'self'], array_column($this->transport->calls, 'action'));
            self::assertSame('inherited-global', getenv('GH_TOKEN'));
            self::assertSame('/inherited/global-config', getenv('GH_CONFIG_DIR'));
        } finally {
            putenv('GH_TOKEN');
            putenv('GH_CONFIG_DIR');
        }
    }

    public function testStartupValidatesDistinctActorsAndReadOnlyRepositoryProbes(): void
    {
        (new StartupValidation($this->clients, 'human', ['acme/repo']))->validate();

        self::assertSame(['reviewer', 'coder', 'reviewer', 'coder'], array_column($this->transport->calls, 'actor'));
        self::assertSame(['self', 'self', 'probe', 'probe'], array_column($this->transport->calls, 'action'));
    }

    public function testStartupRejectsSharedReviewerAndCoderLogins(): void
    {
        $this->transport->actors = ['one' => 'shared', 'two' => 'shared'];
        $clients = new IdentityRouter(
            new NamedGithubClient($this->transport, new StaticCredentialProvider('shared', 'one', $this->stateDir.'/one')),
            new NamedGithubClient($this->transport, new StaticCredentialProvider('shared', 'two', $this->stateDir.'/two')),
        );

        $this->expectException(GithubPermanentException::class);
        $this->expectExceptionMessage('different actors');
        (new StartupValidation($clients, 'human', []))->validate();
    }

    public function testStartupRejectsATrustedHumanAliasedToAServiceUser(): void
    {
        $this->expectException(GithubPermanentException::class);
        $this->expectExceptionMessage('service user');
        (new StartupValidation($this->clients, 'human', [], ['reviewer']))->validate();
    }

    public function testStartupAllowsHumanToCoincideWithTheReviewer(): void
    {
        (new StartupValidation($this->clientsWithLogins('human', 'coder'), 'human', ['acme/repo']))->validate();

        self::assertSame(['human', 'coder', 'human', 'coder'], array_column($this->transport->calls, 'actor'));
        self::assertSame(['self', 'self', 'probe', 'probe'], array_column($this->transport->calls, 'action'));
    }

    public function testStartupAllowsHumanToCoincideWithTheCoder(): void
    {
        (new StartupValidation($this->clientsWithLogins('reviewer', 'human'), 'human', ['acme/repo']))->validate();

        self::assertSame(['reviewer', 'human', 'reviewer', 'human'], array_column($this->transport->calls, 'actor'));
        self::assertSame(['self', 'self', 'probe', 'probe'], array_column($this->transport->calls, 'action'));
    }

    public function testStartupLogsTheCoincidingHumanReviewerPair(): void
    {
        $messages = [];
        (new StartupValidation($this->clientsWithLogins('human', 'coder'), 'human', [], logger: static function (string $message) use (&$messages): void {
            $messages[] = $message;
        }))->validate();

        self::assertCount(1, $messages);
        self::assertStringContainsString('human and reviewer', $messages[0]);
    }

    public function testStartupLogsTheCoincidingHumanCoderPair(): void
    {
        $messages = [];
        (new StartupValidation($this->clientsWithLogins('reviewer', 'human'), 'human', [], logger: static function (string $message) use (&$messages): void {
            $messages[] = $message;
        }))->validate();

        self::assertCount(1, $messages);
        self::assertStringContainsString('human and coder', $messages[0]);
    }

    public function testStartupLogsNothingForThreeDistinctLogins(): void
    {
        $messages = [];
        (new StartupValidation($this->clientsWithLogins('reviewer', 'coder'), 'human', [], logger: static function (string $message) use (&$messages): void {
            $messages[] = $message;
        }))->validate();

        self::assertSame([], $messages);
    }

    public function testStartupRejectsFailedNonMutatingProbe(): void
    {
        $this->transport->failedProbes['acme/repo'] = true;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('probe');
        (new StartupValidation($this->clients, 'human', ['acme/repo']))->validate();
    }

    public function testSelfScopesReturnsTheParsedScopes(): void
    {
        $this->transport->selfScopes = ['coder' => ['repo', 'workflow']];

        self::assertSame(['repo', 'workflow'], $this->clients->coder->selfScopes());
        self::assertSame(['self_scopes'], array_column($this->transport->calls, 'action'));
        self::assertSame(['coder'], array_column($this->transport->calls, 'actor'));
    }

    public function testSelfScopesDistinguishesAnEmptyHeaderFromAnAbsentOne(): void
    {
        // A present-but-empty header is an empty scope list, not an absent header (a fine-grained PAT),
        // which `selfScopes()` reports as null so the probe can tell `cannot` from `unknown`.
        $this->transport->selfScopes = ['coder' => []];
        self::assertSame([], $this->clients->coder->selfScopes());

        unset($this->transport->selfScopes['coder']);
        self::assertNull($this->clients->coder->selfScopes());
    }

    public function testUnknownActionHasNoImplicitIdentity(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->clients->forAction('unspecified');
    }

    public function testReactActionSelectsTheCoderNeverTheReviewer(): void
    {
        self::assertSame($this->clients->coder, $this->clients->forAction(IdentityRouter::REACT));
        self::assertNotSame($this->clients->reviewer, $this->clients->forAction(IdentityRouter::REACT));
    }

    public function testReactionsArePlacedThroughTheCoderCredentialEnvironment(): void
    {
        $this->clients->coder->reactToIssue('acme/repo', 7);
        $this->clients->coder->reactToReviewComment('acme/repo', 9);

        self::assertSame(['react_issue', 'react_review_comment'], array_column($this->transport->calls, 'action'));
        self::assertSame(['coder', 'coder'], array_column($this->transport->calls, 'actor'));
        self::assertSame([['number' => 7], ['id' => 9]], array_column($this->transport->calls, 'parameters'));
    }

    private function clientsWithLogins(string $reviewerLogin, string $coderLogin): IdentityRouter
    {
        $this->transport->actors = ['reviewer-token' => $reviewerLogin, 'coder-token' => $coderLogin];

        return new IdentityRouter(
            new NamedGithubClient($this->transport, new StaticCredentialProvider($reviewerLogin, 'reviewer-token', $this->stateDir.'/reviewer-config')),
            new NamedGithubClient($this->transport, new StaticCredentialProvider($coderLogin, 'coder-token', $this->stateDir.'/coder-config')),
        );
    }
}
