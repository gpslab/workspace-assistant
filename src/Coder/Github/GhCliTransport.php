<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Github;

use GpsLab\WorkspaceAssistant\Coder\ExecutionEnvironment;
use GpsLab\WorkspaceAssistant\Coder\GitNeutralizer;
use GpsLab\WorkspaceAssistant\Coder\Process;

/** argv-only gh/git transport. Identity is supplied to each child, never through putenv(). */
final readonly class GhCliTransport implements GithubTransport
{
    /** Actions whose HTTP refusals carry a typed {@see GithubHttpException}. */
    private const array TYPED_HTTP_ACTIONS = ['check_runs', 'workflow_runs', 'workflow_run', 'check_annotations', 'rerun_failed_jobs', 'issue', 'issue_events', 'remove_label'];

    public function __construct(private string $workingDirectory = '.')
    {
    }

    public function call(string $action, string $repository, array $parameters, array $environment, int $timeoutSeconds): array
    {
        $repo = self::repository($repository, $action);
        $branch = (string) ($parameters['branch'] ?? '');
        $number = (int) ($parameters['number'] ?? 0);
        $path = implode('/', array_map('rawurlencode', explode('/', $branch)));
        $url = 'https://github.com/'.$repo.'.git';
        $cwd = $this->workingDirectory;
        $argv = match ($action) {
            'self' => ['gh', 'api', 'user'],
            'self_scopes' => ['gh', 'api', 'user', '-i'],
            'probe' => ['gh', 'api', "repos/{$repo}"],
            'issue' => ['gh', 'api', "repos/{$repo}/issues/{$number}"],
            'issue_events' => ['gh', 'api', '--paginate', '--slurp', "repos/{$repo}/issues/{$number}/events?per_page=100"],
            'branch' => ['gh', 'api', "repos/{$repo}/git/ref/heads/{$path}"],
            'find_pr' => ['gh', 'api', "repos/{$repo}/pulls?state=all&head=".rawurlencode(explode('/', $repo)[0].':'.$branch).'&per_page=100'],
            'pr' => ['gh', 'api', "repos/{$repo}/pulls/{$number}"],
            'comments' => ['gh', 'api', '--paginate', '--slurp', "repos/{$repo}/issues/{$number}/comments?per_page=100"],
            'reviews' => ['gh', 'api', '--paginate', '--slurp', "repos/{$repo}/pulls/{$number}/reviews?per_page=100"],
            'review_comments' => ['gh', 'api', '--paginate', '--slurp', "repos/{$repo}/pulls/{$number}/comments?per_page=100"],
            'delete_branch' => ['git', 'push', '--force-with-lease=refs/heads/'.$branch.':'.(string) $parameters['head'], '--delete', $url, 'refs/heads/'.$branch],
            'fetch' => ['git', 'fetch', $url, '+refs/heads/'.(string) $parameters['base_ref'].':refs/remotes/origin/'.(string) $parameters['base_ref']],
            'create_pr' => ['gh', 'api', '-X', 'POST', "repos/{$repo}/pulls", '-f', 'title='.(string) $parameters['title'], '-f', 'body='.(string) $parameters['body'], '-f', 'head='.$branch, '-f', 'base='.(string) $parameters['base'], '-F', 'draft=true'],
            'update_pr' => ['gh', 'api', '-X', 'PATCH', "repos/{$repo}/pulls/{$number}", '-f', 'title='.(string) $parameters['title'], '-f', 'body='.(string) $parameters['body']],
            'ready' => ['gh', 'pr', 'ready', (string) $number, '--repo', $repo],
            'add_label' => ['gh', 'api', '-X', 'POST', "repos/{$repo}/issues/{$number}/labels", '-f', 'labels[]='.(string) $parameters['label']],
            'remove_label' => ['gh', 'api', '-X', 'DELETE', "repos/{$repo}/issues/{$number}/labels/".rawurlencode((string) $parameters['label'])],
            'comment' => ['gh', 'api', '-X', 'POST', "repos/{$repo}/issues/{$number}/comments", '-f', 'body='.(string) $parameters['body']],
            'react_issue' => ['gh', 'api', '-X', 'POST', "repos/{$repo}/issues/{$number}/reactions", '-f', 'content=eyes'],
            'react_review_comment' => ['gh', 'api', '-X', 'POST', "repos/{$repo}/pulls/comments/".(int) $parameters['id'].'/reactions', '-f', 'content=eyes'],
            'react_issue_comment' => ['gh', 'api', '-X', 'POST', "repos/{$repo}/issues/comments/".(int) $parameters['id'].'/reactions', '-f', 'content=eyes'],
            'check_runs' => ['gh', 'api', '--paginate', '--slurp', "repos/{$repo}/commits/".rawurlencode((string) $parameters['head']).'/check-runs?per_page=100'],
            'workflow_runs' => ['gh', 'api', '--paginate', '--slurp', "repos/{$repo}/actions/runs?head_sha=".rawurlencode((string) $parameters['head']).'&per_page=100'],
            'workflow_run' => ['gh', 'api', "repos/{$repo}/actions/runs/".(int) $parameters['run_id']],
            'check_annotations' => ['gh', 'api', '--paginate', '--slurp', "repos/{$repo}/check-runs/".(int) $parameters['check_run_id'].'/annotations?per_page=100'],
            'rerun_failed_jobs' => ['gh', 'api', '-X', 'POST', "repos/{$repo}/actions/runs/".(int) $parameters['run_id'].'/rerun-failed-jobs'],
            'push' => ['git', 'push', $url, (string) $parameters['head'].':refs/heads/'.$branch],
            default => throw new \InvalidArgumentException("Unknown GitHub transport action '{$action}'."),
        };
        /** @var array<string, string> $inherited */
        $inherited = getenv();
        $environment = [...ExecutionEnvironment::sanitize($inherited), ...$environment];

        if ($action === 'push' || $action === 'fetch') {
            $cwd = (string) $parameters['worktree'];
            // Neutralize engine-controlled repository configuration and refuse the network operation
            // when the repository holds its own http.* keys; the credential-bearing push and fetch
            // share one environment.
            $environment = GitNeutralizer::environment($environment, $cwd, true);
            if ($action === 'push') {
                $head = $this->run(['git', 'rev-parse', 'HEAD'], $cwd, $environment, $timeoutSeconds);
                if (trim($head['stdout']) !== (string) $parameters['head']) {
                    throw new \RuntimeException('The worktree head changed before coder push.');
                }
            }
            $argv = ['git', ...array_slice($argv, 1)];
        } elseif ($action === 'delete_branch') {
            // Remote branch deletion runs in the shared managed checkout; neutralize its repository
            // configuration, refuse repo-local http.* keys and add the exact safe.directory the same
            // way as push.
            $environment = GitNeutralizer::environment($environment, $cwd, true);
            $argv = ['git', ...array_slice($argv, 1)];
        }
        $result = $this->run($argv, $cwd, $environment, $timeoutSeconds);
        if ($result['exit'] !== 0) {
            $combined = $result['stderr'].$result['stdout'];
            if (in_array($action, ['branch', 'pr'], true) && str_contains($combined, 'HTTP 404')) {
                return [];
            }
            if (in_array($action, self::TYPED_HTTP_ACTIONS, true)) {
                // A typed HTTP refusal is matched on stderr only, so an unrelated stdout token never
                // turns a generic failure into a 403. Label reconciliation classifies the status.
                $status = self::httpStatus($result['stderr']);
                if ($status !== null) {
                    throw new GithubHttpException($status, self::endpoint($action, $repository, $parameters), self::runId($parameters), 'GitHub '.$action.' failed with HTTP '.$status.'.');
                }
            }
            if (in_array($action, ['self', 'probe'], true)) {
                // The startup self/probe taxonomy: a timeout, a dropped connection or a rate limit is
                // transient (retry with backoff), a definitive HTTP refusal is permanent (sticky disable).
                // The exit code alone cannot tell them apart, so the process timeout is read explicitly
                // and a rate limit is recognised by its status rather than lumped in with a bad token.
                if ($result['timed_out']) {
                    throw new GithubTransientException('GitHub '.$action.' timed out.');
                }
                $status = self::httpStatus($result['stderr']);
                if ($status !== null && $status >= 400 && $status < 500 && !self::isRateLimited($status, $result['stderr'])) {
                    throw new GithubPermanentException('GitHub '.$action.' failed with HTTP '.$status.'.');
                }

                throw new GithubTransientException('GitHub '.$action.' failed: '.trim($result['stderr']."\n".$result['stdout']));
            }
            throw new \RuntimeException('GitHub '.$action.' failed: '.trim($result['stderr']."\n".$result['stdout']));
        }
        if (in_array($action, ['push', 'fetch', 'ready', 'delete_branch', 'add_label', 'remove_label', 'rerun_failed_jobs'], true)) {
            return [];
        }
        if ($action === 'self_scopes') {
            // `gh api user -i` prints headers and the JSON body, so the stdout is not decodable as a
            // whole. Parse the `x-oauth-scopes` header line instead of json-decoding the response.
            return self::parseScopes($result['stdout']);
        }
        $decoded = json_decode($result['stdout'], true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('GitHub '.$action.' returned an invalid JSON response.');
        }

        if (in_array($action, ['comments', 'reviews', 'review_comments', 'check_runs', 'workflow_runs', 'check_annotations', 'issue_events'], true)) {
            return $this->flattenPages($decoded, $action);
        }

        return $decoded;
    }

    /** @param list<string> $argv
     * @param array<string, string> $environment
     *
     * @return array{exit:int,stdout:string,stderr:string,timed_out:bool}
     */
    private function run(array $argv, string $cwd, array $environment, int $timeoutSeconds): array
    {
        return Process::run($argv, $cwd, $timeoutSeconds, $environment);
    }

    /** @param array<mixed> $decoded
     * @return list<array<string, mixed>>
     */
    private function flattenPages(array $decoded, string $action): array
    {
        // `check_runs` and `workflow_runs` return one object per page (`{"total_count":N,"check_runs":[...]}` /
        // `{"total_count":N,"workflow_runs":[...]}`); `comments` and `check_annotations` return a plain list.
        $recordsKey = match ($action) {
            'check_runs' => 'check_runs',
            'workflow_runs' => 'workflow_runs',
            default => null,
        };
        $items = [];
        foreach ($decoded as $page) {
            if (!is_array($page)) {
                throw new \RuntimeException('GitHub '.$action.' returned an invalid page.');
            }
            $records = $recordsKey === null ? $page : ($page[$recordsKey] ?? null);
            if ($records === null) {
                continue;
            }
            if (!is_array($records)) {
                throw new \RuntimeException('GitHub '.$action.' returned an invalid page.');
            }
            foreach ($records as $item) {
                if (!is_array($item)) {
                    throw new \RuntimeException('GitHub '.$action.' returned an invalid record.');
                }
                $items[] = $item;
            }
        }

        return $items;
    }

    private static function httpStatus(string $combined): ?int
    {
        if (preg_match('~HTTP\s+(\d{3})~', $combined, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /** A 429 is always a rate limit, and a 403 is one when its stderr names the limit; both clear on their own. */
    private static function isRateLimited(int $status, string $stderr): bool
    {
        if ($status === 429) {
            return true;
        }

        return $status === 403 && stripos($stderr, 'rate limit') !== false;
    }

    /** @param array<string, mixed> $parameters */
    private static function endpoint(string $action, string $repository, array $parameters): string
    {
        $repo = self::repository($repository, $action);

        return match ($action) {
            'check_runs' => "repos/{$repo}/commits/".(string) ($parameters['head'] ?? '').'/check-runs',
            'workflow_runs' => "repos/{$repo}/actions/runs",
            'workflow_run' => "repos/{$repo}/actions/runs/".(int) ($parameters['run_id'] ?? 0),
            'check_annotations' => "repos/{$repo}/check-runs/".(int) ($parameters['check_run_id'] ?? 0).'/annotations',
            'rerun_failed_jobs' => "repos/{$repo}/actions/runs/".(int) ($parameters['run_id'] ?? 0).'/rerun-failed-jobs',
            'issue' => "repos/{$repo}/issues/".(int) ($parameters['number'] ?? 0),
            'issue_events' => "repos/{$repo}/issues/".(int) ($parameters['number'] ?? 0).'/events',
            'remove_label' => "repos/{$repo}/issues/".(int) ($parameters['number'] ?? 0).'/labels/'.rawurlencode((string) ($parameters['label'] ?? '')),
            default => $action,
        };
    }

    /** @param array<string, mixed> $parameters */
    private static function runId(array $parameters): ?int
    {
        foreach (['run_id', 'check_run_id'] as $key) {
            $value = $parameters[$key] ?? null;
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * Parse the `x-oauth-scopes` response header out of `gh api user -i` output. The header is present
     * only for a classic PAT; a fine-grained PAT omits it, so its absence is reported, not guessed at.
     *
     * @return array{present: bool, scopes: list<string>}
     */
    private static function parseScopes(string $stdout): array
    {
        // Match horizontal whitespace only: `\s` would swallow the trailing `\r\n` and, for an empty
        // header value, run the capture into the next header line, misreading it as a scope.
        if (preg_match('~^x-oauth-scopes:[ \t]*([^\r\n]*)~im', $stdout, $matches) !== 1) {
            return ['present' => false, 'scopes' => []];
        }
        $scopes = array_values(array_filter(
            array_map('trim', explode(',', (string) $matches[1])),
            static fn (string $scope): bool => $scope !== '',
        ));

        return ['present' => true, 'scopes' => $scopes];
    }

    private static function repository(string $repository, string $action): string
    {
        if ($action === 'self' || $action === 'self_scopes') {
            return '';
        }
        if (preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._-]*$~', $repository) !== 1) {
            throw new \InvalidArgumentException("Invalid GitHub repository '{$repository}'.");
        }

        return $repository;
    }
}
