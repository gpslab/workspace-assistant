<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubPermanentException;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;

/**
 * Trust decisions for standalone review feedback.
 *
 * The reviewer and coder service users must be distinct (an account cannot request changes on its own
 * pull request); the human author may coincide with either, so full role separation is opt-in. A machine
 * finding is accepted only from the cold reviewer ({@see self::COLD_REVIEWER}) or the reviewer service
 * user; a manual Assistant review is accepted only from the reviewer service user and must carry the
 * authenticated marker. A coder comment is accepted only from the repository-assigned coder login and
 * must carry the compatibility `openronin:bot` marker; a global list of Openronin-compatible logins is
 * not sufficient for standalone routing. Arbitrary humans are never trusted, and a reviewer/coder
 * identity cannot substitute for the other.
 *
 * The reviewer and coder logins are resolved lazily from the clients on first use, so composing the
 * trust object performs no network call: the actor-distinctness and trusted-human checks run only once
 * the network has answered.
 */
final class ReviewTrust
{
    /**
     * The cold reviewer login, the single public source of truth for the machine-finding identity. The
     * epic flow reads the same value through its private `GpsLab\WorkspaceAssistant\GhClient::COLD_REVIEWER`;
     * keep both in sync. The standalone loop reads only the REST form `claude[bot]`, never the GraphQL
     * `claude`.
     */
    public const string COLD_REVIEWER = 'claude[bot]';

    private ?string $reviewerLogin = null;
    private ?string $coderLogin = null;

    /** @param list<string> $trustedHumans explicitly allowlisted human logins (empty by default) */
    public function __construct(
        public readonly string $humanLogin,
        private readonly IdentityRouter $clients,
        public readonly array $trustedHumans = [],
        public readonly string $coldReviewerLogin = self::COLD_REVIEWER,
    ) {
        if (trim($humanLogin) === '' || trim($coldReviewerLogin) === '') {
            throw new \InvalidArgumentException('The human, reviewer, coder and cold-reviewer logins are required.');
        }
        foreach ($trustedHumans as $login) {
            if (trim($login) === '') {
                throw new \InvalidArgumentException('A trusted human login cannot be empty.');
            }
        }
    }

    /** The reviewer service-user login, resolved from the reviewer client on first use. */
    public function reviewerLogin(): string
    {
        $this->resolveLogins();

        return $this->reviewerLogin ?? throw new \LogicException('The reviewer login was not resolved.');
    }

    /** The coder service-user login, resolved from the coder client on first use. */
    public function coderLogin(): string
    {
        $this->resolveLogins();

        return $this->coderLogin ?? throw new \LogicException('The coder login was not resolved.');
    }

    /** Resolve and cache both service-user logins, then enforce actor distinctness and the human checks. */
    private function resolveLogins(): void
    {
        if ($this->reviewerLogin !== null) {
            return;
        }
        $reviewer = $this->clients->reviewer->selfLogin();
        $coder = $this->clients->coder->selfLogin();
        if (strcasecmp($reviewer, $coder) === 0) {
            throw new GithubPermanentException('The reviewer and coder GitHub logins must be different actors: an account cannot request changes on its own pull request.');
        }
        foreach ($this->trustedHumans as $login) {
            if (strcasecmp($login, $reviewer) === 0 || strcasecmp($login, $coder) === 0) {
                throw new GithubPermanentException('A trusted human must not be the reviewer or coder service user.');
            }
        }
        $this->reviewerLogin = $reviewer;
        $this->coderLogin = $coder;
    }

    /** Validate a manual Assistant review published by `$author`: marker must match run and SHA. */
    public function reviewerMarkerError(string $author, string $body, string $runId, string $sha): ?string
    {
        $reviewer = $this->reviewerLogin();
        if (strcasecmp(trim($author), $reviewer) !== 0) {
            return "a review finding is not accepted from '{$author}': only the reviewer service user '{$reviewer}' publishes manual Assistant review";
        }

        return ReviewMarker::validate($body, $runId, $sha);
    }

    /**
     * A machine finding is accepted only from the cold reviewer (`claude[bot]` by default) or the
     * reviewer service user (a manual Assistant review carries the authenticated marker instead).
     */
    public function machineFindingError(string $author): ?string
    {
        $reviewer = $this->reviewerLogin();
        if (strcasecmp(trim($author), $this->coldReviewerLogin) !== 0 && strcasecmp(trim($author), $reviewer) !== 0) {
            return "a machine finding is not accepted from '{$author}': only the cold reviewer '{$this->coldReviewerLogin}' or the reviewer service user '{$reviewer}' may publish it";
        }

        return null;
    }

    /**
     * A coder comment is accepted only from the repository-assigned coder login and must carry the
     * compatibility `openronin:bot` marker. A login merely listed in OPENRONIN_LOGINS is not enough.
     */
    public function coderCommentError(string $author, string $body): ?string
    {
        return PublicationController::coderCommentError($this->coderLogin(), $author, $body);
    }

    /** A trusted human is explicitly allowlisted; every other human is untrusted. */
    public function isTrustedHuman(string $author): bool
    {
        foreach ($this->trustedHumans as $login) {
            if (strcasecmp(trim($author), $login) === 0) {
                return true;
            }
        }

        return false;
    }

    /** True when `$author` is the human author's own login. */
    public function isHumanAuthor(string $author): bool
    {
        return strcasecmp(trim($author), $this->humanLogin) === 0;
    }

    /**
     * A commenter whose issue-comment @mention the coder acknowledges with a 👀 reaction. This is the
     * 👀-trust set and is deliberately narrower than finding trust: it is the trusted humans plus the
     * human author, and never the machine identities (`claude[bot]` / the reviewer service user).
     */
    public function isTrustedCommenter(string $author): bool
    {
        return $this->isTrustedHuman($author) || $this->isHumanAuthor($author);
    }
}
