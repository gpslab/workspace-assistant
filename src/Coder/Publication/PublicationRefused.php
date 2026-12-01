<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Publication;

/**
 * A deterministic publication refusal: the committed diff cannot be published now or ever
 * (a protected path, secret content or a failed full-diff validation). Unlike a transient
 * GitHub or network failure, retrying it changes nothing, so the controller driver records the
 * reason, posts a safe comment and releases the slot immediately instead of looping.
 */
final class PublicationRefused extends \RuntimeException
{
}
