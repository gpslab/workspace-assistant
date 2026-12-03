<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Github;

use GpsLab\WorkspaceAssistant\Log;

/** Fail-fast actor and read-access validation; it makes no universal future-write permission claim. */
final readonly class StartupValidation
{
    /** @var \Closure(string):void */
    private \Closure $logger;

    /** @param \Closure(string):void|null $logger */
    public function __construct(private IdentityRouter $clients, ?\Closure $logger = null)
    {
        $this->logger = $logger ?? static function (string $message): void {
            Log::line($message);
        };
    }

    /** @param list<string> $repositories */
    public function validate(string $humanLogin, array $repositories): void
    {
        $human = trim($humanLogin);
        if ($human === '') {
            throw new \RuntimeException('The trusted human GitHub login is required.');
        }
        $reviewer = $this->clients->reviewer->selfLogin();
        $coder = $this->clients->coder->selfLogin();
        if (strcasecmp($reviewer, $coder) === 0) {
            throw new \RuntimeException('The reviewer and coder GitHub logins must be different actors: an account cannot request changes on its own pull request.');
        }
        if (strcasecmp($human, $reviewer) === 0) {
            ($this->logger)('The human and reviewer GitHub logins coincide; the reviewer token is the human\'s own token, so the review engine keeps the bot\'s identity rather than letting a prompt-injected review run approve issue intake.');
        } elseif (strcasecmp($human, $coder) === 0) {
            ($this->logger)('The human and coder GitHub logins coincide; role separation is opt-in and only the reviewer and coder are required to differ.');
        }
        foreach (array_values(array_unique($repositories)) as $repository) {
            $this->clients->reviewer->probeRepository($repository);
            $this->clients->coder->probeRepository($repository);
        }
    }
}
