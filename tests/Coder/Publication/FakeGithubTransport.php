<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Github\GithubHttpException;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubTransport;
use GpsLab\WorkspaceAssistant\Coder\Process;

/** Stateful fake GitHub API with explicit actor attribution and crash injection. */
final class FakeGithubTransport implements GithubTransport
{
    /** @var array<string, string> token => login */
    public array $actors = [];
    /** @var array<string, list<string>|null> actor => oauth scopes; null means the `x-oauth-scopes` header is absent */
    public array $selfScopes = [];
    /** @var array<string, array<string, mixed>> */
    public array $issues = [];
    /** @var array<string, list<array<string, mixed>>> repository#issue => issue events */
    public array $issueEvents = [];
    /** @var array<string, string> repository:branch => SHA */
    public array $branches = [];
    /** @var array<string, array<string, mixed>> */
    public array $pullRequests = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $comments = [];
    /** @var array<string, list<array<string, mixed>>> repository#pr => reviews */
    public array $reviews = [];
    /** @var array<string, list<array<string, mixed>>> repository#pr => review comments */
    public array $reviewComments = [];
    /** @var list<array{actor:string,action:string,repository:string,parameters:array<string, mixed>,push:bool}> */
    public array $calls = [];
    /** @var array<string, true> */
    public array $failedProbes = [];
    public ?string $crashBefore = null;
    public ?string $crashAfter = null;
    public bool $staleCreatedTitle = false;
    public ?string $headBeforeDelete = null;
    public string $baseSha = '0000000000000000000000000000000000000000';
    /** @var array<string, list<array<string, mixed>>> repository:head => check runs */
    public array $checkRuns = [];
    /** @var array<string, list<list<array<string, mixed>>>> repository:head => successive check-run pages consumed on each read */
    public array $checkRunReads = [];
    /** @var array<string, list<array<string, mixed>>> repository#number => successive PR snapshots consumed on each read */
    public array $prReads = [];
    /** @var array<string, list<array<string, mixed>>> repository:head => workflow runs */
    public array $workflowRuns = [];
    /** @var array<string, array<string, mixed>> repository#runId => workflow run */
    public array $workflowRunById = [];
    /** @var array<string, list<string>> repository#checkRunId => annotation messages */
    public array $annotations = [];
    /** @var list<int> */
    public array $reruns = [];
    /** @var array<string, int> action => HTTP status to throw */
    public array $httpErrors = [];
    /** @var array<string, \RuntimeException> action => transient/permanent exception to throw for self/probe taxonomy tests */
    public array $selfProbeErrors = [];
    /** @var string|null when set, the `fetch` action performs a real `git fetch` from this remote */
    public ?string $fetchRemote = null;
    private int $nextPr = 70;

    public function call(string $action, string $repository, array $parameters, array $environment, int $timeoutSeconds): array
    {
        $token = $environment['GH_TOKEN'] ?? '';
        $actor = $this->actors[$token] ?? 'unknown';
        $push = in_array($action, ['push', 'fetch', 'delete_branch'], true);
        if ($push) {
            $expected = 'AUTHORIZATION: basic '.base64_encode('x-access-token:'.$token);
            if (($environment['GIT_CONFIG_VALUE_1'] ?? '') !== $expected
                || ($environment['GIT_CONFIG_KEY_1'] ?? '') !== 'http.https://github.com/'.$repository.'.git.extraheader'
                || ($environment['GIT_CONFIG_VALUE_0'] ?? null) !== '') {
                throw new \RuntimeException('The fake git operation did not use a repository-scoped coder credential.');
            }
        }
        $this->calls[] = ['actor' => $actor, 'action' => $action, 'repository' => $repository, 'parameters' => $parameters, 'push' => $push];
        if (isset($this->selfProbeErrors[$action])) {
            throw $this->selfProbeErrors[$action];
        }
        if (isset($this->httpErrors[$action])) {
            throw new GithubHttpException($this->httpErrors[$action], 'repos/'.$repository.'/'.$action, self::fakeRunId($parameters), 'HTTP '.$this->httpErrors[$action]);
        }
        if ($this->crashBefore === $action) {
            $this->crashBefore = null;
            throw new \RuntimeException('Injected crash before '.$action);
        }
        $result = $this->apply($action, $repository, $parameters, $actor);
        if ($this->crashAfter === $action) {
            $this->crashAfter = null;
            throw new \RuntimeException('Injected crash after '.$action);
        }

        return $result;
    }

    /** @param array<string, mixed> $parameters
     * @return array<string, mixed>|list<array<string, mixed>>
     */
    private function apply(string $action, string $repository, array $parameters, string $actor): array
    {
        $number = (int) ($parameters['number'] ?? 0);
        $branch = (string) ($parameters['branch'] ?? '');
        $issueKey = $repository.'#'.$number;
        switch ($action) {
            case 'self':
                return ['login' => $actor];
            case 'self_scopes':
                $scopes = $this->selfScopes[$actor] ?? null;

                return $scopes === null ? ['present' => false, 'scopes' => []] : ['present' => true, 'scopes' => $scopes];
            case 'probe':
                if (isset($this->failedProbes[$repository])) {
                    throw new \RuntimeException('Read-only repository probe failed.');
                }

                return ['full_name' => $repository];
            case 'issue':
                return $this->issues[$issueKey] ?? throw new \RuntimeException('Issue not found.');
            case 'issue_events':
                return $this->issueEvents[$issueKey] ?? [];
            case 'branch':
                $sha = $this->branches[$repository.':'.$branch] ?? null;

                return $sha === null ? [] : ['object' => ['sha' => $sha]];
            case 'find_pr':
                return array_values(array_filter($this->pullRequests, static fn (array $pr): bool => ($pr['_repository'] ?? null) === $repository && ($pr['head']['ref'] ?? null) === $branch));
            case 'pr':
                $queued = $this->prReads[$issueKey] ?? [];
                if ($queued !== []) {
                    $snapshot = array_shift($this->prReads[$issueKey]);

                    return $snapshot ?? [];
                }

                return $this->pullRequests[$issueKey] ?? [];
            case 'comments':
                return $this->comments[$issueKey] ?? [];
            case 'reviews':
                return $this->reviews[$issueKey] ?? [];
            case 'review_comments':
                return $this->reviewComments[$issueKey] ?? [];
            case 'push':
                $this->branches[$repository.':'.$branch] = (string) $parameters['head'];
                // GitHub syncs a pushed PR-branch head into the pull request automatically; mirror it
                // so a follow-up fix-run push is visible to the CI readiness read.
                foreach ($this->pullRequests as $key => $pr) {
                    if (($pr['_repository'] ?? null) === $repository && ($pr['head']['ref'] ?? null) === $branch) {
                        $this->pullRequests[$key]['head']['sha'] = (string) $parameters['head'];
                    }
                }

                return [];
            case 'delete_branch':
                $key = $repository.':'.$branch;
                if ($this->headBeforeDelete !== null) {
                    $this->branches[$key] = $this->headBeforeDelete;
                    $this->headBeforeDelete = null;
                }
                $current = $this->branches[$key] ?? null;
                if ($current !== null && !hash_equals(strtolower((string) $parameters['head']), strtolower($current))) {
                    throw new \RuntimeException('The remote branch head changed before guarded deletion.');
                }
                unset($this->branches[$key]);

                return [];
            case 'fetch':
                // The controller pre-fetches the base ref over HTTPS; when a real remote is configured the
                // fake performs the actual git fetch, otherwise it only records the request.
                if ($this->fetchRemote !== null) {
                    $this->realFetch($this->fetchRemote, (string) $parameters['worktree'], (string) $parameters['base_ref']);
                }

                return [];
            case 'create_pr':
                $number = $this->nextPr++;
                $pr = $this->newPr($repository, $number, $branch, (string) $parameters['title'], (string) $parameters['body']);
                $pr['head']['sha'] = $this->branches[$repository.':'.$branch] ?? '';
                if ($this->staleCreatedTitle) {
                    $pr['title'] = 'stale';
                }
                $this->pullRequests[$repository.'#'.$number] = $pr;

                return $pr;
            case 'update_pr':
                $pr = &$this->pullRequests[$issueKey];
                $pr['title'] = (string) $parameters['title'];
                $pr['body'] = (string) $parameters['body'];

                return $pr;
            case 'ready':
                $this->pullRequests[$issueKey]['draft'] = false;

                return [];
            case 'add_label':
            case 'remove_label':
                $labels = array_values(array_filter($this->issues[$issueKey]['labels'] ?? [], static fn (array $label): bool => $label['name'] !== $parameters['label']));
                if ($action === 'add_label') {
                    $labels[] = ['name' => (string) $parameters['label']];
                }
                $this->issues[$issueKey]['labels'] = $labels;

                return [];
            case 'comment':
                $comment = ['id' => count($this->comments[$issueKey] ?? []) + 1, 'body' => (string) $parameters['body'], 'user' => ['login' => $actor]];
                $this->comments[$issueKey][] = $comment;

                return $comment;
            case 'react_issue':
            case 'react_review_comment':
            case 'react_issue_comment':
                return ['id' => count($this->calls), 'content' => 'eyes', 'user' => ['login' => $actor]];
            case 'check_runs':
                $key = $repository.':'.(string) $parameters['head'];
                $queued = $this->checkRunReads[$key] ?? [];
                if ($queued !== []) {
                    $page = array_shift($this->checkRunReads[$key]);

                    return $page ?? [];
                }

                return $this->checkRuns[$key] ?? [];
            case 'workflow_runs':
                return $this->workflowRuns[$repository.':'.(string) $parameters['head']] ?? [];
            case 'workflow_run':
                return $this->workflowRunById[$repository.'#'.(int) $parameters['run_id']] ?? [];
            case 'check_annotations':
                return array_map(static fn (string $message): array => ['message' => $message], $this->annotations[$repository.'#'.(int) $parameters['check_run_id']] ?? []);
            case 'rerun_failed_jobs':
                $this->reruns[] = (int) $parameters['run_id'];

                return [];
            default:
                throw new \InvalidArgumentException('Unknown fake action '.$action);
        }
    }

    /** @return array<string, mixed> */
    public function newPr(string $repository, int $number, string $branch, string $title, string $body): array
    {
        return [
            '_repository' => $repository, 'number' => $number, 'state' => 'open', 'merged' => false,
            'draft' => true, 'title' => $title, 'body' => $body, 'head' => ['ref' => $branch],
            'base' => ['ref' => 'master', 'sha' => $this->baseSha],
            'mergeable' => true, 'mergeable_state' => 'blocked',
        ];
    }

    /** @return list<array{actor:string,action:string,repository:string,parameters:array<string, mixed>,push:bool}> */
    public function writes(?string $action = null): array
    {
        $reads = ['self', 'self_scopes', 'probe', 'issue', 'issue_events', 'branch', 'find_pr', 'pr', 'comments', 'reviews', 'review_comments', 'check_runs', 'workflow_runs', 'workflow_run', 'check_annotations', 'fetch'];

        return array_values(array_filter($this->calls, static fn (array $call): bool => !in_array($call['action'], $reads, true) && ($action === null || $call['action'] === $action)));
    }

    /** Perform the real `git fetch` the controller would run, mirroring the transport refspec. */
    private function realFetch(string $remote, string $worktree, string $baseRef): void
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        $result = Process::run(
            ['git', 'fetch', $remote, '+refs/heads/'.$baseRef.':refs/remotes/origin/'.$baseRef],
            $worktree,
            30,
            $environment,
        );
        if ($result['exit'] !== 0) {
            throw new \RuntimeException('The fake git fetch failed: '.trim($result['stderr']."\n".$result['stdout']));
        }
    }

    /** @param array<string, mixed> $parameters */
    private static function fakeRunId(array $parameters): ?int
    {
        foreach (['run_id', 'check_run_id'] as $key) {
            $value = $parameters[$key] ?? null;
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                return (int) $value;
            }
        }

        return null;
    }
}
