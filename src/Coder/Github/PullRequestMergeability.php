<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Github;

/**
 * Shared predicates over a pull request's merge state.
 *
 * The single source of truth for "is this pull request definitively conflicted", used by both the CI
 * controller (to escalate a conflict) and the lifecycle controller (to detect that a human resolved
 * it), so the predicate can never drift between the two call sites.
 */
final class PullRequestMergeability
{
    private function __construct()
    {
    }

    /**
     * A definitively conflicted pull request. `mergeable === null` / `mergeable_state === 'unknown'`
     * (GitHub has not computed it yet) and `blocked`/`unstable` are deliberately NOT conflicts, so a
     * fresh push or a PR waiting on required checks cannot be misread as one.
     *
     * @param array<string, mixed> $pr
     */
    public static function isConflicted(array $pr): bool
    {
        return ($pr['mergeable'] ?? null) === false
            || ($pr['mergeable_state'] ?? null) === 'dirty';
    }
}
