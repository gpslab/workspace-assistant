<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Github;

/**
 * A GitHub API call that was refused with an HTTP status.
 *
 * The fields are safe evidence only: no token, header or credential value is retained. A caller may
 * fail closed on {@see self::$status} without risking credential disclosure.
 */
final class GithubHttpException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $endpoint,
        public readonly ?int $runId,
        string $message,
    ) {
        parent::__construct($message);
    }
}
