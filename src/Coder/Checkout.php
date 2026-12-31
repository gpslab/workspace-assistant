<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Resolves the per-repository checkout a coder job runs from.
 *
 * The worker is single-repository only by construction today: it always builds its worktrees from
 * the one configured repository (`REPO_PATH`). Multi-repository jobs need a dedicated checkout per
 * `owner/repo`, kept under `CODER_CHECKOUTS_DIR` (default `dirname(REPO_PATH)/coder-checkouts`).
 *
 * This is a pure path mapping: the checkouts themselves are provisioned and kept fresh by the
 * deployment, never cloned or fetched by the worker. The worker runs credential-free (it has no
 * forge token, no SSH key and no reachable credential helper), so it cannot perform network git —
 * the same reason the controller, not the worker, pre-fetches base refs over HTTPS. Which
 * repositories the coder identity can push to and open pull requests in is a deployment fact,
 * never resolved here.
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
}
