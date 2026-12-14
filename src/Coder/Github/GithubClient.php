<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Github;

/** Explicitly authenticated GitHub operations used by the standalone controller. */
interface GithubClient
{
    public function selfLogin(): string;

    /** @return list<string>|null the token's OAuth scopes, or null when the `x-oauth-scopes` header is absent. */
    public function selfScopes(): ?array;

    /** A non-mutating access probe, not a claim about every future write permission. */
    public function probeRepository(string $repository): void;

    /** @return array<string, mixed> */
    public function issue(string $repository, int $number): array;

    /** @return list<array<string, mixed>> */
    public function issueEvents(string $repository, int $issueNumber): array;

    public function branchHead(string $repository, string $branch): ?string;

    /** @return array<string, mixed>|null */
    public function findPullRequest(string $repository, string $branch): ?array;

    /** @return array<string, mixed>|null */
    public function pullRequest(string $repository, int $number): ?array;

    /** @return list<array<string, mixed>> */
    public function comments(string $repository, int $issueNumber): array;

    /** @return list<array<string, mixed>> every page of pull request reviews */
    public function reviews(string $repository, int $pullRequestNumber): array;

    /** @return list<array<string, mixed>> every page of pull request review comments (inline) */
    public function reviewComments(string $repository, int $pullRequestNumber): array;

    public function push(string $repository, string $branch, string $worktree, string $expectedHead): void;

    public function fetch(string $repository, string $baseRef, string $worktree): void;

    public function deleteBranch(string $repository, string $branch, string $expectedHead): void;

    /** @return array<string, mixed> */
    public function createDraftPullRequest(string $repository, string $branch, string $base, string $title, string $body): array;

    /** @return array<string, mixed> */
    public function updateDraftPullRequest(string $repository, int $number, string $title, string $body): array;

    public function markReady(string $repository, int $number): void;

    /** @return list<array<string, mixed>> every page of check runs for one head */
    public function checkRuns(string $repository, string $headSha): array;

    /** @return list<array<string, mixed>> every page of workflow runs for one head */
    public function workflowRuns(string $repository, string $headSha): array;

    /** @return array<string, mixed> */
    public function workflowRun(string $repository, int $runId): array;

    /** @return list<string> annotation messages of one check run */
    public function checkAnnotations(string $repository, int $checkRunId): array;

    public function rerunFailedJobs(string $repository, int $runId): void;

    public function addLabel(string $repository, int $issueNumber, string $label): void;

    public function removeLabel(string $repository, int $issueNumber, string $label): void;

    /** @return array<string, mixed> */
    public function comment(string $repository, int $issueNumber, string $body): array;

    /** @return array<string, mixed> */
    public function reactToIssue(string $repository, int $number): array;

    /** @return array<string, mixed> */
    public function reactToReviewComment(string $repository, int $commentId): array;

    /** @return array<string, mixed> */
    public function reactToIssueComment(string $repository, int $commentId): array;
}
