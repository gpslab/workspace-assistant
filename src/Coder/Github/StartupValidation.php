<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Github;

use GpsLab\WorkspaceAssistant\Log;

/**
 * Lazy, retryable actor and read-access validation.
 *
 * The self/probe network checks are deferred to the first {@see self::validate()} call so a transient
 * GitHub outage at startup never disables the controller pass permanently. A timeout or a dropped
 * connection surfaces as a {@see GithubTransientException} (the caller retries with backoff); a
 * definitive HTTP refusal or a reviewer/coder actor mismatch surfaces as a {@see GithubPermanentException}
 * (the caller hard-disables the pass). It makes no universal future-write permission claim.
 */
final class StartupValidation
{
    /** @var \Closure(string):void */
    private \Closure $logger;

    /** @param list<string> $repositories
     *  @param list<string> $trustedHumans explicitly allowlisted human logins (empty by default)
     *  @param \Closure(string):void|null $logger */
    public function __construct(
        private readonly IdentityRouter $clients,
        private readonly string $humanLogin,
        private readonly array $repositories,
        private readonly array $trustedHumans = [],
        ?\Closure $logger = null,
    ) {
        $this->logger = $logger ?? static function (string $message): void {
            Log::line($message);
        };
    }

    /**
     * Resolve both actor logins, enforce the actor/trusted-human distinctions and probe every routed
     * repository for read access.
     *
     * @throws GithubTransientException when a self/probe call timed out or the connection dropped
     * @throws GithubPermanentException when the reviewer and coder resolve to the same actor, or a
     *                                  trusted human aliases a service user
     */
    public function validate(): void
    {
        $reviewer = $this->clients->reviewer->selfLogin();
        $coder = $this->clients->coder->selfLogin();
        if (strcasecmp($reviewer, $coder) === 0) {
            throw new GithubPermanentException('The reviewer and coder GitHub logins must be different actors: an account cannot request changes on its own pull request.');
        }
        foreach ($this->trustedHumans as $login) {
            if (strcasecmp(trim($login), $reviewer) === 0 || strcasecmp(trim($login), $coder) === 0) {
                throw new GithubPermanentException('A trusted human must not be the reviewer or coder service user.');
            }
        }
        if (strcasecmp(trim($this->humanLogin), $reviewer) === 0) {
            ($this->logger)('The human and reviewer GitHub logins coincide; the reviewer token is the human\'s own token, so the review engine keeps the bot\'s identity rather than letting a prompt-injected review run approve issue intake.');
        } elseif (strcasecmp(trim($this->humanLogin), $coder) === 0) {
            ($this->logger)('The human and coder GitHub logins coincide; role separation is opt-in and only the reviewer and coder are required to differ.');
        }
        foreach (array_values(array_unique($this->repositories)) as $repository) {
            $this->clients->reviewer->probeRepository($repository);
            $this->clients->coder->probeRepository($repository);
        }
    }
}
