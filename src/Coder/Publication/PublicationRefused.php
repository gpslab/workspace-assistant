<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Publication;

/**
 * A deterministic publication refusal: the committed diff cannot be published now or ever
 * (a protected path, secret content or a malformed head SHA). Unlike a transient
 * GitHub or network failure, retrying it changes nothing, so the controller driver records the
 * reason, posts a safe comment and releases the slot immediately instead of looping.
 *
 * The exception carries a fixed, safe reason category in {@see $reason}: the driver posts only that
 * category on the issue, never the raw message, which may contain git/gh output, paths or secret
 * material.
 */
final class PublicationRefused extends \RuntimeException
{
    public const string MALFORMED_SHA = 'incomplete base or expected head SHAs';
    public const string PROTECTED_PATH = 'a protected path changed';
    public const string SECRET = 'the complete diff contains a secret';

    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
