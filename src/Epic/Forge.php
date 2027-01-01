<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Epic;

use GpsLab\WorkspaceAssistant\GhClient;

/**
 * The epic orchestrator's access to GitHub. Implemented by {@see GhClient}; replaced in tests.
 * Network and `gh` errors are \RuntimeException (the epic poll is skipped this time); a missing
 * task or repository is {@see ForgeNotFound}.
 */
interface Forge
{
    /** Snapshot of the task `owner/repo#N` (or `repo#N` of the default owner); $marker is the epic marker `<!-- epic:<slug> -->`;
     * $coverageHead is the task's `coverage_head`, the base of the "only master merge" check.
     * A task or repository that does not exist is a {@see ForgeNotFound}. */
    public function taskState(string $task, string $marker, ?string $coverageHead = null): TaskState;

    /**
     * Whether the task `owner/repo#N` (or `repo#N` of the default owner) exists as an issue.
     * A number that belongs to a PR, like an issue of a missing repository, is "does not exist".
     * A check that could not be done (network, rate limit, token) is a \RuntimeException.
     */
    public function taskExists(string $task): bool;

    /**
     * CI result of a repository's default branch (short name): state — SUCCESS | FAILURE | PENDING | NONE,
     * oid — the SHA of the branch head, branch — the default branch name.
     * A repository that does not exist is a {@see ForgeNotFound}.
     *
     * @return array{state: string, oid: string, branch: string}
     */
    public function masterCi(string $repo): array;

    /**
     * The current title and body of the issue `owner/repo#N`, read bot-side for the coder's prompt
     * (the same bounded snapshot standalone intake uses). `lastEditedAt` is null when the title/body
     * have never been edited. A network or `gh` error is a \RuntimeException (the poll is retried later).
     *
     * @return array{title: string, body: string, lastEditedAt: ?string}
     */
    public function issueContent(string $repository, int $issueNumber, int $timeoutSeconds): array;

    /**
     * Failed CI runs on the default branch SHA (one per workflow, the latest).
     *
     * @return list<array{id: int, url: string, workflow: string}>
     */
    public function failedRuns(string $repo, string $branch, string $sha): array;

    /** `gh run rerun <id> --failed`: restart the failed jobs of a run. */
    public function rerunFailed(string $repo, int $id): void;

    public function addLabel(string $task, string $label): void;

    public function removeLabel(string $task, string $label): void;

    /**
     * Everything `claude[bot]` left on the PR `repo#N` (REST): inline comments, review bodies, issue
     * comments; ids C1…CN in a stable order. Findings by other authors are not included.
     *
     * @return list<array{id: string, source: string, path: ?string, line: ?int, body: string}>
     */
    public function coldFindings(string $pr): array;

    /** The head commit (`headRefOid`) of the PR `repo#N` right now. */
    public function prHeadOid(string $pr): string;

    /**
     * Open PRs of the FORGE_OWNERS owners with the given numbers: one GraphQL query for all numbers.
     * "No PR" (including NOT_FOUND, an issue number) is normal; a failure is \RuntimeException.
     *
     * @param list<int> $numbers
     *
     * @return array<int, list<string>> number => repositories (`repo` for the default owner, otherwise `owner/repo`) with an open PR
     */
    public function openPrRepos(array $numbers): array;

    /** `gh pr ready` on the task's PR. */
    public function markReady(string $task, int $pr): void;

    /** `gh pr merge --merge` on the task's PR (strategy — merge commit). */
    public function merge(string $task, int $pr): void;

    /** `gh pr update-branch` on the task's PR. */
    public function updateBranch(string $task, int $pr): void;

    /** A comment on the task's PR. */
    public function commentPr(string $task, int $pr, string $body): void;

    /** The text of `CHANGELOG.md` on the repository's default branch; null — there is no file. */
    public function changelog(string $repo): ?string;

    public function tagExists(string $repo, string $version): bool;

    /** `gh release create <version> --generate-notes` in the repository. */
    public function createRelease(string $repo, string $version): void;
}
