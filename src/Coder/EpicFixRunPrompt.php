<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Builds the engine prompt of an epic fix run from the epic hot-review evidence recorded by the
 * orchestrator. Unlike a finding or CI fix run there are no immutable finding ids to load: the epic
 * review's findings live on the pull request itself, so the prompt directs the engine to re-read the
 * review there rather than assembling findings from stored rows.
 */
final class EpicFixRunPrompt
{
    /** The fix-run evidence kind recorded by {@see Store::requestEpicFixRun()}. */
    public const string KIND = 'epic';

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $evidence
     */
    public static function build(array $job, array $evidence): string
    {
        $issue = (int) ($job['issue_number'] ?? 0);
        if ($issue < 1) {
            throw new \RuntimeException('An epic fix run requires the job issue number for its commit subject.');
        }
        $head = is_string($evidence['head'] ?? null) && $evidence['head'] !== ''
            ? $evidence['head']
            : (string) ($job['fix_run_head'] ?? '');
        $slug = is_string($evidence['epic'] ?? null) ? $evidence['epic'] : null;

        $lines = [
            'An epic hot review requested changes on this pull request. Read the review and its inline comments on the pull request, address every finding, fix the implementation in this worktree and produce a new commit.',
            '',
            'Evidence (stored, immutable):',
            '- kind: epic hot review (request_changes)',
            '- head: '.$head,
        ];
        if ($slug !== null && $slug !== '') {
            $lines[] = '- epic: '.$slug;
        }
        $lines[] = '';
        $lines[] = 'Do not merge, rebase, squash or reset the branch: the epic merge gate merges the pull request once the review approves it.';
        $lines[] = '';
        $lines[] = 'Fix the implementation in this worktree, then invoke the targeted checks until every check passes. '
            .'Do not run the full final check set yourself; the worker runs it once after this run finishes.';
        $lines[] = '';
        $lines[] = 'Commit each change with the subject "#'.$issue.': <short description of what this commit does>" (the issue number is '.$issue.').';

        return implode("\n", $lines);
    }
}
