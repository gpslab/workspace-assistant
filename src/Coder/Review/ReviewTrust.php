<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;

/**
 * Trust decisions for standalone review feedback.
 *
 * Three distinct actors are required: the human author, the reviewer service user and the coder service
 * user. A review finding is accepted only from the reviewer service user (machine findings from the
 * configured cold reviewer, or a manual Assistant review carrying the authenticated marker). A coder
 * comment is accepted only from the repository-assigned coder login and must carry the compatibility
 * `openronin:bot` marker; a global list of Openronin-compatible logins is not sufficient for standalone
 * routing. Arbitrary humans are never trusted, and a reviewer/coder identity cannot substitute for the
 * other.
 */
final readonly class ReviewTrust
{
    /** @param list<string> $trustedHumans explicitly allowlisted human logins (empty by default) */
    public function __construct(
        public string $humanLogin,
        public string $reviewerLogin,
        public string $coderLogin,
        public array $trustedHumans = [],
    ) {
        if (trim($humanLogin) === '' || trim($reviewerLogin) === '' || trim($coderLogin) === '') {
            throw new \InvalidArgumentException('The human, reviewer and coder logins are required.');
        }
        if (strcasecmp($humanLogin, $reviewerLogin) === 0) {
            throw new \InvalidArgumentException('The reviewer service user must not be the human author\'s personal login.');
        }
        $logins = [strtolower($humanLogin), strtolower($reviewerLogin), strtolower($coderLogin)];
        if (count(array_unique($logins)) !== 3) {
            throw new \InvalidArgumentException('The human, reviewer and coder GitHub logins must be three different actors.');
        }
        foreach ($trustedHumans as $login) {
            if (trim($login) === '') {
                throw new \InvalidArgumentException('A trusted human login cannot be empty.');
            }
            if (strcasecmp($login, $reviewerLogin) === 0 || strcasecmp($login, $coderLogin) === 0) {
                throw new \InvalidArgumentException('A trusted human must not be the reviewer or coder service user.');
            }
        }
    }

    /** Validate a manual Assistant review published by `$author`: marker must match run and SHA. */
    public function reviewerMarkerError(string $author, string $body, string $runId, string $sha): ?string
    {
        if (strcasecmp(trim($author), $this->reviewerLogin) !== 0) {
            return "a review finding is not accepted from '{$author}': only the reviewer service user '{$this->reviewerLogin}' publishes manual Assistant review";
        }

        return ReviewMarker::validate($body, $runId, $sha);
    }

    /** A machine finding is accepted only from the configured cold reviewer (the reviewer service user). */
    public function machineFindingError(string $author): ?string
    {
        if (strcasecmp(trim($author), $this->reviewerLogin) !== 0) {
            return "a machine finding is not accepted from '{$author}': only the configured cold reviewer '{$this->reviewerLogin}' may publish it";
        }

        return null;
    }

    /**
     * A coder comment is accepted only from the repository-assigned coder login and must carry the
     * compatibility `openronin:bot` marker. A login merely listed in OPENRONIN_LOGINS is not enough.
     */
    public function coderCommentError(string $author, string $body): ?string
    {
        if (strcasecmp(trim($author), $this->coderLogin) !== 0) {
            return "a coder comment is not accepted from '{$author}': the repository executor's coder login is '{$this->coderLogin}'";
        }
        if (!str_contains($body, PublicationController::BOT_MARKER)) {
            return 'a coder comment must carry the compatibility '.PublicationController::BOT_MARKER.' marker';
        }

        return null;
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

    /** True when `$author` is the human author's own login (never the reviewer or coder service user). */
    public function isHumanAuthor(string $author): bool
    {
        return strcasecmp(trim($author), $this->humanLogin) === 0;
    }
}
