<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Github;

/**
 * A `self`/`probe` failure that will not resolve on retry: a definitive HTTP refusal (a bad token, a
 * lost repository) or an actor mismatch (the reviewer and coder resolve to the same login).
 */
final class GithubPermanentException extends \RuntimeException
{
}
