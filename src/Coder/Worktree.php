<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Exception\SecretFoundException;
use GpsLab\WorkspaceAssistant\PatchSecrets;

/** Deterministic isolated worktrees and local-only, secret-scanned commits. */
final class Worktree
{
    /** @var array<string, string> */
    private readonly array $environment;

    /**
     * Appends the configured Co-authored-by trailers (read from the adjacent ``trailers`` data file)
     * to every commit made in this worktree. Each trailer line is read verbatim and passed as a
     * single ``--trailer`` argument to ``git interpret-trailers``; values are never eval'd or
     * interpolated into a shell command, so shell metacharacters land verbatim and are not executed.
     */
    private const string HOOK_SCRIPT = <<<'SHELL'
#!/bin/sh
set -eu

data="$(dirname "$0")/trailers"
[ -f "$data" ] || exit 0

msg="$1"
while IFS= read -r line || [ -n "$line" ]; do
    [ -z "$line" ] && continue
    git interpret-trailers --in-place --if-exists addIfDifferent --if-missing add --trailer "$line" "$msg"
done < "$data"
SHELL;

    /**
     * @param list<string> $commitTrailers
     */
    public function __construct(
        private readonly string $repository,
        private readonly string $root,
        private readonly string $authorName,
        private readonly string $authorEmail,
        private readonly array $commitTrailers = [],
    ) {
        $this->environment = ExecutionEnvironment::sanitize();
    }

    /**
     * @param \Closure():void|null $onTick
     *
     * @return array{path:string, branch:string, base_head:string, created:bool}
     */
    public function prepare(int $jobId, int $issueNumber, ?string $storedBaseHead = null, ?\Closure $onTick = null, ?string $targetHead = null, ?string $initialPin = null): array
    {
        $path = $this->root.'/job-'.$jobId;
        $branch = self::branch($jobId);
        $repository = realpath($this->repository);
        if ($repository === false || !is_file($repository.'/.git/HEAD')) {
            throw new \RuntimeException('The managed repository is not a local git checkout.');
        }
        if (!is_dir($this->root) && !mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new \RuntimeException('Unable to create the coder worktree directory.');
        }
        $root = realpath($this->root);
        if ($root === false || self::inside($root, $repository) || self::inside($repository, $root)) {
            throw new \RuntimeException('Coder worktrees must be outside the managed repository checkout.');
        }
        $this->enableWorktreeConfig($repository, $onTick);
        $this->migrateSharedAuthor($repository, $onTick);

        $created = !is_dir($path);
        if ($created) {
            $baseHead = $storedBaseHead ?? $this->git($repository, ['rev-parse', 'HEAD'], $onTick);
            if ($storedBaseHead !== null) {
                $this->git($repository, ['cat-file', '-e', $storedBaseHead.'^{commit}'], $onTick);
            }
            $this->git($repository, ['worktree', 'prune'], $onTick);
            $branchExists = Process::run(['git', 'show-ref', '--verify', '--quiet', 'refs/heads/'.$branch], $repository, 30, $this->environment, $onTick)['exit'] === 0;
            $args = $branchExists
                ? ['worktree', 'add', $path, $branch]
                : ['worktree', 'add', '-b', $branch, $path, $baseHead];
            $this->git($repository, $args, $onTick);
        } else {
            if ($storedBaseHead === null) {
                throw new \RuntimeException('An existing coder worktree cannot resume without its base head.');
            }
            $baseHead = $storedBaseHead;
        }
        if ($initialPin !== null && $this->git($path, ['rev-parse', 'HEAD'], $onTick) !== $initialPin) {
            throw new PinnedBaseUnavailable("Worktree HEAD does not match pinned base {$initialPin}.", PinnedBaseUnavailable::MISMATCH);
        }
        if ($targetHead !== null) {
            // Adopt a foreign (human-pushed) head: reset the deterministic branch to it and re-scope the
            // diff base to it, so the human's foreign commits — their resolution commit and the base
            // commits it merged — stay below the author/subject gate and the DiffGuard, and the next fix
            // run starts from the resolved head instead of the stale or rejected local head.
            $this->adoptHead($path, $targetHead, $onTick);
            $baseHead = strtolower($targetHead);
        }

        $this->makeGitDirGroupWritable($path, $onTick);
        $this->configureAuthor($path, $onTick);
        $this->configureCommitTrailers($path, $onTick);
        $this->reconcile($path, $branch, $baseHead, $issueNumber, $jobId, $onTick);
        $this->installDependencies($path, $onTick);

        return ['path' => $path, 'branch' => $branch, 'base_head' => $baseHead, 'created' => $created];
    }

    public static function branch(int $jobId): string
    {
        return 'coder/job-'.$jobId;
    }

    /** The shared repository's deterministic-branch head, lowercased, or null when the branch is absent. */
    public function branchHead(string $branch, ?\Closure $onTick = null): ?string
    {
        $result = Process::run(['git', 'rev-parse', '--verify', '--quiet', 'refs/heads/'.$branch], $this->repository, 30, $this->environment, $onTick);
        if ($result['exit'] !== 0) {
            return null;
        }
        $head = trim($result['stdout']);

        return $head === '' ? null : strtolower($head);
    }

    /** Whether `$ancestor` is an ancestor of `$descendant` in the shared repository. */
    public function isAncestor(string $ancestor, string $descendant, ?\Closure $onTick = null): bool
    {
        return Process::run(['git', 'merge-base', '--is-ancestor', $ancestor, $descendant], $this->repository, 30, $this->environment, $onTick)['exit'] === 0;
    }

    /**
     * Whether a commit is present in the checkout's object store, without resolving any ref. The worker
     * polls this while waiting for the deployment's checkout refresh to import a pinned base commit.
     *
     * @param \Closure():void|null $onTick
     */
    public function hasCommit(string $commit, ?\Closure $onTick = null): bool
    {
        return Process::run(['git', 'cat-file', '-e', $commit.'^{commit}'], $this->repository, 30, $this->environment, $onTick)['exit'] === 0;
    }

    /**
     * Reset the checked-out deterministic branch to a foreign head that the controller already fetched
     * into the shared object store. The commit must be resolvable by its SHA; the caller re-scopes the
     * diff base to the same head, so the foreign commits are never re-validated by reconcile().
     *
     * @param \Closure():void|null $onTick
     */
    private function adoptHead(string $path, string $targetHead, ?\Closure $onTick = null): void
    {
        $this->git($path, ['cat-file', '-e', $targetHead.'^{commit}'], $onTick);
        $this->git($path, ['reset', '--hard', $targetHead], $onTick);
    }

    /**
     * @param \Closure():void|null $onTick
     *
     * @return array{head:string, status:string, commits:list<string>}
     */
    public function reconcile(string $path, string $branch, string $baseHead, int $issueNumber, int $jobId, ?\Closure $onTick = null): array
    {
        if (!is_file($path.'/.git')) {
            throw new \RuntimeException('The isolated coder worktree is missing or is not a linked worktree.');
        }
        if ($this->git($path, ['branch', '--show-current'], $onTick) !== $branch) {
            throw new \RuntimeException('The coder worktree is not on its deterministic branch.');
        }
        $this->git($path, ['cat-file', '-e', $baseHead.'^{commit}'], $onTick);
        $this->configureAuthor($path, $onTick);
        $commits = [];
        $log = $this->git($path, ['log', '--format=%H%x09%an%x09%ae%x09%P%x09%s', $baseHead.'..HEAD'], $onTick);
        if ($log !== '') {
            foreach (explode("\n", $log) as $line) {
                [$hash, $name, $email, $parents, $subject] = array_pad(explode("\t", $line, 5), 5, '');
                if ($name !== $this->authorName || $email !== $this->authorEmail) {
                    throw new \RuntimeException("Coder commit {$hash} has an unexpected author; history will not be rewritten.");
                }
                // A merge commit (more than one parent) is exempt from the subject gate: the engine's
                // ``git merge`` carries the default "Merge …" subject, and the foreign base commits the
                // merge brought in are excluded by the base-head advancement, never by this check. The
                // author check above and the trailer check below still apply to the merge commit itself.
                $isMerge = str_contains($parents, ' ');
                // Jobs created before the descriptive-subject change already carry the worker's legacy
                // ``Coder job <jobId>`` subject on their branch, and a fix run or recovery keeps that
                // commit in ``baseHead..HEAD``. Accept it (author still gated above) so those jobs do not
                // fail after the upgrade; new commits always use the ``#<N>: <description>`` grammar.
                if (!$isMerge && !str_starts_with($subject, '#'.$issueNumber.':') && $subject !== 'Coder job '.$jobId) {
                    throw new \RuntimeException("Coder commit {$hash} has an unexpected subject; the '#{$issueNumber}:' prefix is required; history will not be rewritten.");
                }
                $this->assertCommitTrailers($path, $hash, $onTick);
                $commits[] = $hash;
            }
        }

        return [
            'head' => $this->git($path, ['rev-parse', 'HEAD'], $onTick),
            'status' => $this->git($path, ['status', '--porcelain'], $onTick),
            'commits' => $commits,
        ];
    }

    /**
     * Deterministically bring the branch up to `origin/<baseRef>` with a no-commit merge, so the merge
     * state (a staged clean merge, or conflict markers) is already in the worktree before the engine
     * runs. The worker never resolves anything. A stale in-progress merge (a crash between the merge and
     * the commit) is aborted first, so a retry re-runs the deterministic merge instead of dying with a
     * `fatal: You have not concluded your merge` loop. Returns whether the merge produced conflicts.
     *
     * @param \Closure():void|null $onTick
     */
    public function mergeBaseNoCommit(string $path, string $baseRef, ?\Closure $onTick = null): bool
    {
        // A crash between `git merge --no-commit` and the commit leaves `MERGE_HEAD` set; abort it so a
        // retry re-runs the deterministic merge rather than wedging on the in-progress merge.
        if (Process::run(['git', 'rev-parse', '--verify', '--quiet', 'MERGE_HEAD'], $path, 30, $this->environment, $onTick)['exit'] === 0) {
            $this->git($path, ['merge', '--abort'], $onTick);
        }
        // `git merge --no-commit` exits 1 when it leaves conflict markers for the engine, 0 on a clean
        // staged merge; any other exit is a plain git failure and propagates as such.
        $result = Process::run(['git', 'merge', 'origin/'.$baseRef, '--no-commit'], $path, 30, $this->environment, $onTick);
        if ($result['exit'] !== 0 && $result['exit'] !== 1) {
            throw new \RuntimeException('Local git operation failed: '.trim($result['stderr']."\n".$result['stdout']));
        }

        return $result['exit'] === 1;
    }

    /**
     * Fail closed when the merge the engine was supposed to resolve is not fully resolved. The topology
     * guard ({@see verifyMergeConflictResolution()}) checks only parents, never content, so without this
     * the worker would commit the `<<<<<<<`/`=======`/`>>>>>>>` markers verbatim when the engine exits
     * `done` without resolving a file (or `git add`s an unresolved file). An unmerged path — or a staged
     * leftover conflict marker — is a deterministic violation, escalated to `awaiting_action`, never a
     * transient git failure.
     *
     * @param \Closure():void|null $onTick
     */
    public function assertMergeResolved(string $path, ?\Closure $onTick = null): void
    {
        // A conflicted file the engine never `git add`ed stays unmerged in the index.
        $unmerged = Process::run(['git', 'diff', '--name-only', '--diff-filter=U'], $path, 30, $this->environment, $onTick);
        if ($unmerged['exit'] !== 0 || trim($unmerged['stdout']) !== '') {
            throw new MergeConflictUnresolvable('The merge conflict was not resolved: unmerged paths remain; history will not be committed with conflict markers.');
        }
        // A conflicted file the engine `git add`ed without editing keeps its markers; `git diff --check`
        // reports them as "leftover conflict marker" (exit 2, not a git fatal).
        $check = Process::run(['git', 'diff', '--cached', '--check'], $path, 30, $this->environment, $onTick);
        if (str_contains($check['stdout'], 'leftover conflict marker')) {
            throw new MergeConflictUnresolvable('The merge conflict was not resolved: a leftover conflict marker remains in the staged merge; history will not be committed with conflict markers.');
        }
    }

    /**
     * Verify a base merge after the engine merged the base. The controller (not the engine, not the
     * worker) fetched the base ref from origin over HTTPS into the shared `.git`, and this requires the
     * merged base to lie on that already-fetched lineage, so an engine-authored commit smuggled in as the
     * merge's second parent can never skip the author/subject gate and the DiffGuard. The merge commit is
     * found by a first-parent walk — the engine may commit a follow-up fix on top of the merge — and both
     * the pre-merge branch head and the recorded base must remain ancestors of the merged base, so a side
     * can never be silently dropped. This is the topology guard behind a merge-conflict fix run and behind
     * any other fix run that merged the base.
     *
     * @param string $preMergeHead the branch head before the engine merged the base
     * @param string $base         the base head the run recorded (the "did not go backwards" anchor)
     * @param string $baseRef      the base branch ref (e.g. `master`) the controller already fetched
     * @param string $headRef      the ref to walk from (the worktree `HEAD`, or the branch ref on a resume)
     *
     * @return array{base_head:string, merge_commit:string} the merged base head (the new diff-scope base head) and the merge commit
     */
    public function verifyMergeConflictResolution(string $path, string $preMergeHead, string $base, string $baseRef, string $headRef = 'HEAD', ?\Closure $onTick = null): array
    {
        // The controller already fetched `origin/<baseRef>` over HTTPS, so this verifies against what the
        // forge actually has — never a commit the untrusted engine picked, and never a fetch the sanitized
        // worker (`IdentityFile=/dev/null`, `git@` origin) cannot perform.
        $remoteBase = $this->git($path, ['rev-parse', 'origin/'.$baseRef], $onTick);

        $merge = $this->git($path, ['rev-list', '--first-parent', '--merges', '--max-count=1', $preMergeHead.'..'.$headRef], $onTick);
        if ($merge === '') {
            throw new MergeConflictUnresolvable('The merge conflict was not resolved by a plain merge commit (no merge commit on the branch); a rebase, squash or reset is not a resolution.');
        }
        $secondParent = $this->git($path, ['rev-parse', $merge.'^2'], $onTick);

        $this->assertAncestor($path, $preMergeHead, $merge, 'the pre-merge head', $onTick);
        // The recorded base must still be an ancestor of the merged base (the resolution did not go backwards).
        $this->assertAncestor($path, $base, $secondParent, 'the recorded base', $onTick);
        // The merged base must lie on the fetched base lineage (it is not an engine-authored side commit).
        $this->assertAncestor($path, $secondParent, $remoteBase, 'the fetched base', $onTick);

        return ['base_head' => strtolower($secondParent), 'merge_commit' => $merge];
    }

    /**
     * Resume helper for a merge-conflict fix run: if the branch already contains the merge commit (a
     * previous run was interrupted after the engine committed it, and its worktree may already be cleaned
     * up), verify it against the branch ref in the shared `.git` and return the advanced base head;
     * otherwise return null, so the caller keeps the stored base head. The cheap `rev-list` probe avoids
     * resolving `origin` on a fresh run that has not merged yet.
     *
     * @param string $branch       the deterministic branch (e.g. `coder/job-61`)
     * @param string $preMergeHead the stored conflicted head
     * @param string $base         the recorded base head
     * @param string $baseRef      the base branch ref (e.g. `master`)
     *
     * @return array{base_head:string, merge_commit:string}|null
     */
    public function advancedMergeConflictBase(string $branch, string $preMergeHead, string $base, string $baseRef, ?\Closure $onTick = null): ?array
    {
        $head = 'refs/heads/'.$branch;
        // A missing branch ref (a manual `git branch -D`, or a re-cloned repository) means there is
        // nothing to resume: fall back to the stored base head instead of a raw git fatal from the walk.
        if (Process::run(['git', 'show-ref', '--verify', '--quiet', $head], $this->repository, 30, $this->environment, $onTick)['exit'] !== 0) {
            return null;
        }
        $merge = $this->git($this->repository, ['rev-list', '--first-parent', '--merges', '--max-count=1', $preMergeHead.'..'.$head], $onTick);
        if ($merge === '') {
            return null;
        }

        return $this->verifyMergeConflictResolution($this->repository, $preMergeHead, $base, $baseRef, $head, $onTick);
    }

    /**
     * Advance the diff-scope base past a merge for any fix run whose engine merged the base into the
     * branch: if `base..HEAD` contains a merge commit (a 2-parent merge — the engine does no octopus
     * merges), verify it with {@see verifyMergeConflictResolution()} using the head the fix run started
     * from as the pre-merge head (so the coder's own side is verified to have survived the merge, not
     * dropped by a reset), the stored base head as the "did not go backwards" anchor, and the base branch
     * ref to verify against, then return the advanced base head. When there is no merge commit the base
     * is unchanged and `null` is returned, so a fix run that never merged pays no `rev-parse`.
     *
     * @param string $branch       the deterministic branch (e.g. `coder/job-61`)
     * @param string $preMergeHead the head the fix run started from (the coder's side must survive the merge)
     * @param string $base         the stored base head the run started from
     * @param string $baseRef      the base branch ref (e.g. `master`) the controller already fetched
     *
     * @return array{base_head:string, merge_commit:string}|null
     */
    public function advancedMergeBase(string $branch, string $preMergeHead, string $base, string $baseRef, ?\Closure $onTick = null): ?array
    {
        $head = 'refs/heads/'.$branch;
        // A missing branch ref (a manual `git branch -D`, or a re-cloned repository) means there is
        // nothing to resume: fall back to the stored base head instead of a raw git fatal from the walk.
        if (Process::run(['git', 'show-ref', '--verify', '--quiet', $head], $this->repository, 30, $this->environment, $onTick)['exit'] !== 0) {
            return null;
        }
        $merge = $this->git($this->repository, ['rev-list', '--first-parent', '--merges', '--max-count=1', $base.'..'.$head], $onTick);
        if ($merge === '') {
            return null;
        }
        // Skip an already-incorporated merge: when the base is the merge's second parent (the base was
        // advanced past this merge on an earlier fix run), the first-parent walk still reaches it because
        // it never traverses the second parent, but there is nothing new to advance to or verify. A later
        // fix run, resume or recovery must not re-fetch and re-verify the old merge.
        if ($this->git($this->repository, ['rev-parse', $merge.'^2'], $onTick) === $base) {
            return null;
        }

        return $this->verifyMergeConflictResolution($this->repository, $preMergeHead, $base, $baseRef, $head, $onTick);
    }

    /**
     * Advance the diff-scope base past a continuous foreign prefix at the base of `baseHead..HEAD`, for
     * the plain fast-forward case: when the engine brought the branch up to a newer base without merging
     * (a fast-forward), the foreign base commits — including operator-authored "Merge pull request …"
     * commits — land ahead of the coder's own commits and would otherwise fail the author gate.
     *
     * The prefix is walked oldest-first; only a *continuous* foreign prefix is skipped, so a coder commit
     * is never skipped and an interleaved foreign/coder range is refused (fail-closed, exactly as
     * {@see reconcile()} rejects it). The advance is gated on the same two anchors
     * {@see verifyMergeConflictResolution()} asserts for a merge's second parent: the recorded base head
     * must remain an ancestor of the skipped prefix's tip (the "did not go backwards" anchor, so a reset
     * onto a side-line commit that dropped the base is refused), and the tip must be an ancestor of the
     * controller-fetched `origin/<baseRef>` (so an engine-forged foreign commit — which is not on the base
     * lineage — is never skipped). Either check failing refuses the advance and the caller's reconcile
     * rejects the foreign commit as an unexpected author. Without a fresh `origin/<baseRef>` the ancestry
     * check can only be false, so the advance refuses and the job fails as it does today, never silently.
     * A range of only coder commits has no foreign prefix and does not move the base.
     *
     * @param string $branch   the deterministic branch (e.g. `coder/job-61`)
     * @param string $baseHead the stored base head the run started from
     * @param string $baseRef  the base branch ref (e.g. `master`) the controller already fetched
     *
     * @return string|null the advanced base head (lowercased), or null when there is nothing to advance
     */
    public function advancedFastForwardBase(string $branch, string $baseHead, string $baseRef, ?\Closure $onTick = null): ?string
    {
        $head = 'refs/heads/'.$branch;
        // A missing branch ref (a manual `git branch -D`, or a re-cloned repository) means there is
        // nothing to advance: fall back to the stored base head instead of a raw git fatal from the walk.
        if (Process::run(['git', 'show-ref', '--verify', '--quiet', $head], $this->repository, 30, $this->environment, $onTick)['exit'] !== 0) {
            return null;
        }
        $log = $this->git($this->repository, ['log', '--reverse', '--topo-order', '--format=%H%x09%an%x09%ae', $baseHead.'..'.$head], $onTick);
        if ($log === '') {
            return null;
        }
        $prefixTip = null;
        $seenCoder = false;
        foreach (explode("\n", $log) as $line) {
            [$hash, $name, $email] = array_pad(explode("\t", $line, 3), 3, '');
            if ($name === $this->authorName && $email === $this->authorEmail) {
                $seenCoder = true;
                continue;
            }
            // A foreign commit after a coder commit is an interleaved range, not a continuous foreign
            // prefix at the base: refuse the advance and let reconcile() reject it.
            if ($seenCoder) {
                return null;
            }
            $prefixTip = $hash;
        }
        if ($prefixTip === null) {
            // No foreign prefix (a range of only coder commits, or empty): never move the base.
            return null;
        }
        // Provenance: the recorded base must remain an ancestor of the skipped prefix's tip (a reset onto
        // a side-line commit that dropped the base is a backwards/sideways move), and the tip must lie on
        // the fetched base lineage (an engine-forged commit is not an ancestor of `origin/<baseRef>`).
        if (!$this->isAncestor($baseHead, $prefixTip, $onTick) || !$this->isAncestor($prefixTip, 'origin/'.$baseRef, $onTick)) {
            return null;
        }

        return strtolower($prefixTip);
    }

    /**
     * @param \Closure():void|null $onTick
     */
    private function assertAncestor(string $path, string $ancestor, string $descendant, string $label, ?\Closure $onTick = null): void
    {
        $result = Process::run(['git', 'merge-base', '--is-ancestor', $ancestor, $descendant], $path, 30, $this->environment, $onTick);
        if ($result['exit'] !== 0) {
            throw new MergeConflictUnresolvable("The merge conflict resolution dropped {$label}; history will not be rewritten.");
        }
    }

    /**
     * The controller's merge-conflict pre-fetch runs with cwd = worktree and writes the transient
     * `FETCH_HEAD` into the worktree gitdir (`.git/worktrees/<id>`). `git worktree add` creates that
     * directory under the worker's umask (022), so it is owner-write-only (mode 2755); the controller
     * (a different OS user in the shared group, not the owner) then cannot write `FETCH_HEAD` there.
     * Add the group-write bit so the fetch can create it, matching the already-group-writable
     * `.git/worktrees` parent (2775). Symbolic `g+w` (not an absolute octal) preserves the setgid and
     * sticky bits. The chmod is skipped when the bit is already set: only the owner (or root) may call
     * `chmod(2)`, so a gitdir the worker does not own must not fail `prepare()` when there is nothing to
     * change, while a worktree created before this fix is still healed on resume. The gitdir is resolved
     * via `git rev-parse --absolute-git-dir`, not a hardcoded `.git/worktrees/<id>` path.
     *
     * @param \Closure():void|null $onTick
     */
    private function makeGitDirGroupWritable(string $path, ?\Closure $onTick = null): void
    {
        $gitDir = $this->git($path, ['rev-parse', '--absolute-git-dir'], $onTick);
        $mode = fileperms($gitDir);
        // Only the owner (or root) may chmod(2); a gitdir whose group-write bit is already set must not
        // fail prepare() when the worker is not its owner (e.g. a worktree created under an earlier
        // service user or by hand). Skip the chmod when there is nothing to change.
        if ($mode === false || (($mode & 0020) === 0 && !@chmod($gitDir, $mode | 0020))) {
            $error = error_get_last();
            throw new \RuntimeException('Unable to make the worktree gitdir group-writable: '.$gitDir.($error !== null ? ' ('.$error['message'].')' : ''));
        }
    }

    /**
     * @param \Closure():void|null $onTick
     *
     * @return array{head:string, committed:bool}
     */
    public function commit(string $path, string $subject, ?\Closure $onTick = null, bool $skipSecretScan = false): array
    {
        // This is deliberately repeated on resume and immediately before committing. No amend,
        // rebase, filter-branch or other history rewrite exists in this component.
        $this->configureAuthor($path, $onTick);
        if ($this->git($path, ['config', '--worktree', 'user.name'], $onTick) !== $this->authorName
            || $this->git($path, ['config', '--worktree', 'user.email'], $onTick) !== $this->authorEmail) {
            throw new \RuntimeException('Coder git author configuration did not stick.');
        }
        // The full-check phase runs repository scripts that can unset core.hooksPath or rewrite the
        // hook directory, so re-install the trailer hook right before committing and confirm it stuck.
        $this->configureCommitTrailers($path, $onTick);
        if ($this->commitTrailers !== [] && $this->git($path, ['config', '--worktree', 'core.hooksPath'], $onTick) !== $this->commitTrailerHooksDir()) {
            throw new \RuntimeException('Coder commit-trailer hook configuration did not stick.');
        }
        $this->git($path, ['add', '-A'], $onTick);
        // A merge commit's staged diff is the whole base delta against the first parent. That delta was
        // already secret-scanned when the base's commits were published, and the conflict resolution
        // recombines existing lines rather than introducing new content, so scanning it again would
        // false-positive a token-like string already in a base commit and `git reset -q` would destroy
        // the merge. The worker's merge commit skips the scan for exactly that reason.
        if (!$skipSecretScan) {
            $patch = $this->git($path, ['diff', '--cached', '-p', '-U0', '--no-color', '--no-ext-diff', '--no-textconv'], $onTick);
            $findings = (new PatchSecrets())->scan($patch, false);
            if ($findings !== []) {
                $this->git($path, ['reset', '-q'], $onTick);
                throw new SecretFoundException($findings);
            }
        }
        $committed = Process::run(['git', 'diff', '--cached', '--quiet'], $path, 30, $this->environment, $onTick)['exit'] !== 0;
        if ($committed) {
            $this->git($path, ['commit', '-m', $subject], $onTick);
        }
        $head = $this->git($path, ['rev-parse', 'HEAD'], $onTick);
        if ($committed) {
            $this->assertCommitTrailers($path, $head, $onTick);
        }

        return ['head' => $head, 'committed' => $committed];
    }

    /** Install the locked tools before either the engine or the worker tries to run repository checks. */
    private function installDependencies(string $path, ?\Closure $onTick): void
    {
        if (!is_file($path.'/composer.json')) {
            return;
        }
        if (!is_file($path.'/composer.lock')) {
            throw new \RuntimeException('The isolated coder worktree requires composer.lock for reproducible checks.');
        }
        $result = Process::run([
            'composer', 'install', '--no-interaction', '--prefer-dist', '--no-progress', '--no-plugins', '--no-scripts',
        ], $path, 300, $this->environment, $onTick);
        if ($result['exit'] !== 0) {
            throw new \RuntimeException('Unable to install isolated coder dependencies: '.trim($result['stderr']."\n".$result['stdout']));
        }
    }

    /**
     * Set the coder identity in the worktree-scoped configuration file, never in the shared
     * `.git/config`. With the one-time `extensions.worktreeConfig` setting enabled, `git config
     * --worktree` writes to the linked worktree's own `config.worktree`, so ordinary Bot and PM
     * commits in the main checkout are never authored as the coder.
     *
     * @param \Closure():void|null $onTick
     */
    private function configureAuthor(string $path, ?\Closure $onTick = null): void
    {
        $this->git($path, ['config', '--worktree', 'user.name', $this->authorName], $onTick);
        $this->git($path, ['config', '--worktree', 'user.email', $this->authorEmail], $onTick);
    }

    /**
     * Install a worktree-scoped ``prepare-commit-msg`` hook that appends the configured
     * ``Co-authored-by`` trailers to every commit made in this worktree — the worker's own
     * ``#<N>: <description>`` commit and the engine's commits alike. The hook and its trailer data file
     * live outside the managed repository (in the coder hooks directory under the worktree root),
     * and ``core.hooksPath`` is set worktree-scoped, so the main checkout's commits are unaffected.
     * The ``Co-authored-by:`` key is prefixed here, never typed by the operator.
     *
     * A worktree-scoped ``core.hooksPath`` *replaces* hook lookup for that worktree: while trailers
     * are configured, the coder worktree runs only this hook, and repository-local hooks
     * (``.git/hooks/*``) plus a shared ``core.hooksPath`` (for example Git LFS ``pre-push``) are not
     * run for coder commits. This is consistent with the controller-side neutralization of
     * engine-controlled repository hooks. With an empty trailer list the worktree-scoped
     * ``core.hooksPath`` is unset and the hook directory removed, so a worktree prepared while the
     * feature was enabled stops appending trailers once the operator turns it off.
     *
     * @param \Closure():void|null $onTick
     */
    private function configureCommitTrailers(string $path, ?\Closure $onTick = null): void
    {
        $hooksDir = $this->commitTrailerHooksDir();
        if ($this->commitTrailers === []) {
            $this->unsetCommitTrailerHooksPath($path, $onTick);
            $this->removeCommitTrailerHooks($hooksDir);

            return;
        }
        if (!is_dir($hooksDir) && !mkdir($hooksDir, 0700, true) && !is_dir($hooksDir)) {
            throw new \RuntimeException('Unable to create the coder commit-trailer hooks directory.');
        }
        $trailers = implode("\n", array_map(
            static fn (string $entry): string => 'Co-authored-by: '.$entry,
            $this->commitTrailers,
        ))."\n";
        if (file_put_contents($hooksDir.'/prepare-commit-msg', self::HOOK_SCRIPT) === false
            || !chmod($hooksDir.'/prepare-commit-msg', 0700)
            || file_put_contents($hooksDir.'/trailers', $trailers) === false) {
            throw new \RuntimeException('Unable to write the coder commit-trailer hook.');
        }
        $this->git($path, ['config', '--worktree', 'core.hooksPath', $hooksDir], $onTick);
    }

    /** The coder hook directory lives under the worktree root, outside the managed repository. */
    private function commitTrailerHooksDir(): string
    {
        return $this->root.'/coder-hooks';
    }

    /**
     * Remove the worktree-scoped ``core.hooksPath`` override. ``git config --unset-all`` exits 5
     * when the key is absent, which is the expected steady state and not an error.
     *
     * @param \Closure():void|null $onTick
     */
    private function unsetCommitTrailerHooksPath(string $path, ?\Closure $onTick = null): void
    {
        $result = Process::run(['git', 'config', '--worktree', '--unset-all', 'core.hooksPath'], $path, 30, $this->environment, $onTick);
        if ($result['exit'] !== 0 && $result['exit'] !== 5) {
            throw new \RuntimeException('Local git operation failed: '.trim($result['stderr']."\n".$result['stdout']));
        }
    }

    /** Best-effort removal of the shared trailer hook directory; an absent directory is a no-op. */
    private function removeCommitTrailerHooks(string $hooksDir): void
    {
        foreach (['prepare-commit-msg', 'trailers'] as $file) {
            $hook = $hooksDir.'/'.$file;
            if (is_file($hook)) {
                @unlink($hook);
            }
        }
        if (is_dir($hooksDir)) {
            @rmdir($hooksDir);
        }
    }

    /**
     * Fail closed: every commit must carry each configured ``Co-authored-by`` trailer. ``reconcile()``
     * applies this to every commit in ``baseHead..HEAD`` and ``commit()`` to the worker's own freshly
     * created ``#<N>: <description>`` commit, so a commit missing one fails the job without any history
     * rewrite, mirroring the unexpected-author check.
     *
     * @param \Closure():void|null $onTick
     */
    private function assertCommitTrailers(string $path, string $hash, ?\Closure $onTick = null): void
    {
        if ($this->commitTrailers === []) {
            return;
        }
        $values = $this->git($path, ['log', '-1', '--format=%(trailers:key=Co-authored-by,valueonly)', $hash], $onTick);
        $present = $values === '' ? [] : explode("\n", $values);
        foreach ($this->commitTrailers as $entry) {
            if (!in_array($entry, $present, true)) {
                throw new \RuntimeException("Coder commit {$hash} is missing the configured Co-authored-by trailer for {$entry}; history will not be rewritten.");
            }
        }
    }

    /**
     * One-time shared setting that lets each linked worktree keep its own identity in
     * `config.worktree`. It writes no coder name or email to the shared repository configuration.
     * It is a persistent change to the managed repository's `.git/config` and takes effect for the
     * whole repository.
     *
     * @param \Closure():void|null $onTick
     */
    private function enableWorktreeConfig(string $repository, ?\Closure $onTick = null): void
    {
        $this->git($repository, ['config', '--local', 'extensions.worktreeConfig', 'true'], $onTick);
    }

    /**
     * Remove a coder identity that an older version wrote to the shared `.git/config` via
     * `git config --local` in a linked worktree, before `extensions.worktreeConfig` was enabled.
     * Only a value equal to this coder's name or email is removed, so an operator's own shared
     * identity is never touched.
     *
     * @param \Closure():void|null $onTick
     */
    private function migrateSharedAuthor(string $repository, ?\Closure $onTick = null): void
    {
        foreach (['user.name' => $this->authorName, 'user.email' => $this->authorEmail] as $key => $expected) {
            $result = Process::run(['git', 'config', '--local', $key], $repository, 30, $this->environment, $onTick);
            if ($result['exit'] === 0 && trim($result['stdout']) === $expected) {
                $this->git($repository, ['config', '--local', '--unset', $key], $onTick);
            }
        }
    }

    /**
     * @param non-empty-list<string> $args
     * @param \Closure():void|null   $onTick
     */
    private function git(string $cwd, array $args, ?\Closure $onTick = null): string
    {
        $result = Process::run(['git', ...$args], $cwd, 30, $this->environment, $onTick);
        if ($result['exit'] !== 0) {
            throw new \RuntimeException('Local git operation failed: '.trim($result['stderr']."\n".$result['stdout']));
        }

        return trim($result['stdout']);
    }

    private static function inside(string $path, string $parent): bool
    {
        return $path === $parent || str_starts_with(rtrim($path, '/').'/', rtrim($parent, '/').'/');
    }
}
