<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Ci;

/**
 * One check run of the current head, shaped for pure classification.
 *
 * A null `workflowRunStatus` means a linked workflow run could not be read. Annotation messages are
 * resolved separately and passed to the classifier, because they require a per-failing-check read.
 */
final readonly class Check
{
    /**
     * @param list<string|null> $identityConclusions conclusions of the same check identity on the same head
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $appSlug,
        public ?string $conclusion,
        public string $status,
        public ?int $workflowRunId,
        public ?string $workflowName,
        public ?string $workflowRunStatus,
        public ?int $runAttempt,
        public array $identityConclusions,
        public ?string $completedAt,
    ) {
    }
}
