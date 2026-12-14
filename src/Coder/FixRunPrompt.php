<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Coder\Review\Finding;

/**
 * Builds the engine prompt of a controller-requested fix run strictly from stored, immutable evidence
 * ids. The prompt is never assembled from arbitrary comments: a CI fix run reads the persisted CI
 * classification, and a finding fix run loads only the findings named by their immutable ids.
 */
final class FixRunPrompt
{
    public const string KIND_CI = 'ci';
    public const string KIND_FINDING = 'finding';
    public const string KIND_MERGE_CONFLICT = 'merge_conflict';

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $diagnostics
     */
    public static function build(Store $store, array $job, array $diagnostics): string
    {
        $evidence = $job['fix_run_evidence'] ?? [];
        $kind = $evidence['kind'] ?? null;
        if ($kind === self::KIND_CI) {
            $prompt = self::ciPrompt($job, $diagnostics);
        } elseif ($kind === self::KIND_FINDING) {
            $prompt = self::findingPrompt($store, $job, $evidence);
        } elseif ($kind === self::KIND_MERGE_CONFLICT) {
            $prompt = self::mergeConflictPrompt($job, $evidence);
        } else {
            throw new \RuntimeException('A fix run requires stored CI or finding evidence.');
        }

        return $prompt."\n\n".self::commitSubjectInstruction($job);
    }

    /** @param array<string, mixed> $job */
    private static function commitSubjectInstruction(array $job): string
    {
        $issue = (int) ($job['issue_number'] ?? 0);
        if ($issue < 1) {
            throw new \RuntimeException('A fix run requires the job issue number for its commit subject.');
        }

        return 'Commit each change with the subject "#'.$issue.': <short description of what this commit does>" (the issue number is '.$issue.').';
    }

    /** @param array<string, mixed> $job
     * @param array<string, mixed> $diagnostics */
    private static function ciPrompt(array $job, array $diagnostics): string
    {
        $ci = $diagnostics['ci'] ?? [];
        $classification = is_string($ci['classification'] ?? null) ? $ci['classification'] : 'regression';
        $head = is_string($ci['head'] ?? null) ? $ci['head'] : (string) ($job['fix_run_head'] ?? '');
        $check = is_array($ci['check'] ?? null) ? $ci['check'] : [];
        $name = is_string($check['name'] ?? null) && $check['name'] !== '' ? $check['name'] : 'unknown';
        $conclusion = is_string($check['conclusion'] ?? null) ? $check['conclusion'] : 'failure';

        return 'A CI check on the published pull request failed. Fix the regression and produce a new commit.'
            ."\n\n"
            .'Evidence (stored, immutable):'."\n"
            .'- classification: '.$classification."\n"
            .'- head: '.$head."\n"
            .'- check: '.$name.' (conclusion '.$conclusion.')'."\n\n"
            .'Fix the implementation in this worktree, then invoke the targeted checks until every check passes. '
            .'Do not run the full final check set yourself; the worker runs it once after this run finishes.';
    }

    /** @param array<string, mixed> $job
     * @param array<string, mixed> $evidence */
    private static function mergeConflictPrompt(array $job, array $evidence): string
    {
        $issue = (int) ($job['issue_number'] ?? 0);
        if ($issue < 1) {
            throw new \RuntimeException('A merge-conflict fix run requires the job issue number for its commit subject.');
        }
        $baseRef = is_string($evidence['base_ref'] ?? null) && $evidence['base_ref'] !== '' ? $evidence['base_ref'] : 'master';
        $head = is_string($evidence['head'] ?? null) ? $evidence['head'] : (string) ($job['fix_run_head'] ?? '');

        return 'A pull request for issue #'.$issue.' has a merge conflict with its base branch ('.$baseRef.'), so GitHub cannot run CI for its head.'
            ."\n\n"
            .'Resolve the merge conflict in this worktree and produce a merge commit.'
            ."\n\n"
            .'Evidence (stored, immutable):'."\n"
            .'- base branch: '.$baseRef."\n"
            .'- conflicted head: '.$head."\n\n"
            .'Steps:'."\n"
            .'1. `origin/'.$baseRef.'` is already fetched and current (the controller fetched it over HTTPS); merge against it. Never rebase, amend or filter-branch.'
            ."\n"
            .'2. Discover the conflicting files yourself with a dry-run merge (`git merge --no-commit origin/'.$baseRef.'` or `git merge-tree`); the controller does not precompute the file list.'
            ."\n"
            .'3. Merge the base into this branch (`git merge origin/'.$baseRef.'`), reading both this job\'s own change and the conflicting base change to resolve each conflict without dropping either side.'
            ."\n"
            .'4. Commit the merge, preferably with the explicit subject `#'.$issue.': resolve merge conflict with '.$baseRef.'` (the default "Merge branch …" subject is also accepted: a merge commit is exempt from the commit-subject gate).'
            ."\n\n"
            .'Both the pre-merge head and the merged base must remain ancestors of the merge commit; a side may never be silently dropped.'
            ."\n\n"
            .'After the merge, invoke the targeted checks until every check passes. '
            .'Do not run the full final check set yourself; the worker runs it once after this run finishes.';
    }

    /** @param array<string, mixed> $job
     * @param array<string, mixed> $evidence */
    private static function findingPrompt(Store $store, array $job, array $evidence): string
    {
        $ids = $evidence['finding_ids'] ?? [];
        if (!is_array($ids) || $ids === []) {
            throw new \RuntimeException('A finding fix run needs at least one immutable finding id.');
        }
        $findings = $store->findings((int) ($job['id'] ?? 0));
        $byId = [];
        foreach ($findings as $finding) {
            $byId[$finding->id] = $finding;
        }
        $lines = ['A code review finding must be fixed. Produce a new commit.', '', 'Findings:'];
        foreach ($ids as $id) {
            if (!is_string($id)) {
                throw new \RuntimeException('A finding fix run evidence id must be a string.');
            }
            $finding = $byId[$id] ?? null;
            if ($finding === null) {
                throw new \RuntimeException("The finding '{$id}' of a fix run is not recorded for the job.");
            }
            $lines[] = self::findingBlock($finding);
        }
        $lines[] = 'Fix the implementation in this worktree, then invoke the targeted checks until every check passes. '
            .'Do not run the full final check set yourself; the worker runs it once after this run finishes.';

        return implode("\n", $lines);
    }

    private static function findingBlock(Finding $finding): string
    {
        $location = $finding->path === null ? '' : ' ('.$finding->path.($finding->line === null ? '' : ':'.$finding->line).')';

        return '- '.$finding->id.$location.' reviewed against '.$finding->commitId.":\n".$finding->body;
    }
}
