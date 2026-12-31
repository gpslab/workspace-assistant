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
     * The fixed instruction that keeps a finding/CI fix run from updating the branch: a PR that is
     * merely behind its base (still mergeable) is left as-is, and GitHub merges it cleanly. The engine
     * must never merge/rebase/squash/reset on those runs.
     */
    private const string NO_BRANCH_UPDATE = 'Do not merge, rebase, squash, reset or otherwise update the branch: a pull request that is merely behind its base is left as-is and GitHub merges it cleanly.';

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
            // The worker owns the merge commit, so the merge-conflict prompt carries no engine commit
            // instruction: the engine resolves the markers and stages, never commits the merge itself.
            return self::mergeConflictPrompt($job, $evidence);
        } elseif ($kind === EpicFixRunPrompt::KIND) {
            // The epic fix run prompt already carries its own commit instruction.
            return EpicFixRunPrompt::build($job, $evidence);
        } else {
            throw new \RuntimeException('A fix run requires stored CI, finding, merge-conflict or epic evidence.');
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
            .self::NO_BRANCH_UPDATE."\n\n"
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
            .'The worker has already merged the base into this branch with `git merge --no-commit origin/'.$baseRef.'` (the controller pre-fetched `origin/'.$baseRef.'` over HTTPS). The worktree already holds the merge state: a staged clean merge, or conflict markers. Resolve it in place; do not re-merge.'
            ."\n\n"
            .'Evidence (stored, immutable):'."\n"
            .'- base branch: '.$baseRef."\n"
            .'- conflicted head: '.$head."\n\n"
            .'Steps:'."\n"
            .'1. Discover and resolve the existing conflict markers yourself: read both this job\'s own change and the conflicting base change, decide which side to keep, edit the files, then `git add` the resolved files.'
            ."\n"
            .'2. Do not run `git merge`, `git rebase`, `git squash` or `git reset`, and never rebase, amend or filter-branch — the merge is already done, and the worker commits it with the subject `#'.$issue.': resolve merge conflict with '.$baseRef.'`.'
            ."\n\n"
            .'After resolving, invoke the targeted checks until every check passes. '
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
        $lines[] = self::NO_BRANCH_UPDATE;
        $lines[] = '';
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
