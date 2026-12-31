<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Log;

/**
 * Resolves the per-repository checkout a coder job runs from.
 *
 * The worker is single-repository only by construction today: it always builds its worktrees from
 * the one configured repository (`REPO_PATH`). Multi-repository jobs need a dedicated checkout per
 * `owner/repo`, kept under `CODER_CHECKOUTS_DIR` (default `dirname(REPO_PATH)/coder-checkouts`).
 * This resolver maps a job's `owner/repo` to `<checkouts>/<owner>/<repo>`, cloning it on first use
 * and fetching it afterwards, so the worktree for any repository in the coder's scope can be
 * prepared. Which repositories the coder identity can push to and open pull requests in is a
 * deployment fact, never resolved here.
 */
final class Checkout
{
    /** The same `owner/repo` grammar the GitHub clients validate. */
    private const string REPOSITORY = '~^[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._-]*$~';

    public function __construct(
        private readonly string $checkoutsDir,
    ) {
    }

    /** The deterministic checkout path for a repository, without touching disk. */
    public function path(string $repository): string
    {
        if (preg_match(self::REPOSITORY, $repository) !== 1) {
            throw new \InvalidArgumentException("Invalid coder repository '{$repository}'.");
        }
        [$owner, $repo] = explode('/', $repository, 2);

        return $this->checkoutsDir.'/'.$owner.'/'.$repo;
    }

    /**
     * Ensure the checkout exists and is current: clone on first use, fetch afterwards, and return the
     * checkout path. The clone URL is built from the repository, exactly like the controller's push
     * URL; the fetch uses the checkout's own `origin`. A fetch failure is best-effort (a warning), so
     * a checkout without a reachable origin still executes from its last-known snapshot — freshness of
     * a checkout is the deployment's job, exactly as the bot keeps `REPO_PATH` fresh for the worker.
     *
     * @param \Closure():void|null $onTick
     */
    public function resolve(string $repository, ?\Closure $onTick = null): string
    {
        $path = $this->path($repository);
        $environment = ExecutionEnvironment::sanitize();
        if (!self::isGitRepository($path)) {
            $this->clone(self::cloneUrl($repository), $path, $environment, $onTick);

            return $path;
        }
        $this->fetch($path, $environment, $onTick);

        return $path;
    }

    private static function cloneUrl(string $repository): string
    {
        return 'https://github.com/'.$repository.'.git';
    }

    /**
     * @param array<string, string> $environment
     * @param \Closure():void|null  $onTick
     */
    private function clone(string $url, string $path, array $environment, ?\Closure $onTick): void
    {
        $parent = dirname($path);
        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new \RuntimeException('Unable to create the coder checkout directory.');
        }
        $result = Process::run(['git', 'clone', '--quiet', $url, $path], $parent, 120, $environment, $onTick);
        if ($result['exit'] !== 0) {
            throw new \RuntimeException('Unable to clone the coder checkout: '.trim($result['stderr']."\n".$result['stdout']));
        }
    }

    /**
     * @param array<string, string> $environment
     * @param \Closure():void|null  $onTick
     */
    private function fetch(string $path, array $environment, ?\Closure $onTick): void
    {
        $result = Process::run(['git', 'fetch', '--prune', 'origin'], $path, 120, $environment, $onTick);
        if ($result['exit'] !== 0) {
            Log::line('warning: coder checkout fetch failed for '.$path.': '.trim($result['stderr']."\n".$result['stdout']));
        }
    }

    /** A git checkout has either a `.git` directory (main) or a `.git` file (linked worktree). */
    private static function isGitRepository(string $path): bool
    {
        return is_dir($path.'/.git') || is_file($path.'/.git');
    }
}
