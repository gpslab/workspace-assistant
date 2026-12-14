<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Epic;

/**
 * The maintainer reset refused: a pre-flight check failed, or the git phase could not be completed.
 * Nothing is changed on refusal (a failed git phase leaves at most the committed journal rotation, as
 * documented in {@see EpicReset}).
 */
final class EpicResetRefusal extends \RuntimeException
{
}
