<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/** First preparation could not establish the pinned base. */
final class PinnedBaseUnavailable extends \RuntimeException
{
    public const int MISMATCH = 1;
}
