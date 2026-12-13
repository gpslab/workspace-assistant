<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Github;

/**
 * A `self`/`probe` failure that may resolve on retry: a timed-out process or a dropped connection.
 *
 * A caller distinguishes a transient outage (retry with backoff) from a permanent refusal by catching
 * this subclass; every other failure from {@see GithubClient::selfLogin()} /
 * {@see GithubClient::probeRepository()} is permanent.
 */
final class GithubTransientException extends \RuntimeException
{
}
