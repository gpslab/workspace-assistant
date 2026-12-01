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

    public function __construct(
        private readonly string $repository,
        private readonly string $root,
        private readonly string $authorName,
        private readonly string $authorEmail,
    ) {
        $this->environment = ExecutionEnvironment::sanitize();
    }

    /**
     * @param \Closure():void|null $onTick
     *
     * @return array{path:string, branch:string, base_head:string, created:bool}
     */
    public function prepare(int $jobId, ?string $storedBaseHead = null, ?\Closure $onTick = null): array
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

        $this->configureAuthor($path, $onTick);
        $this->reconcile($path, $branch, $baseHead, $onTick);
        $this->installDependencies($path, $onTick);

        return ['path' => $path, 'branch' => $branch, 'base_head' => $baseHead, 'created' => $created];
    }

    public static function branch(int $jobId): string
    {
        return 'coder/job-'.$jobId;
    }

    /**
     * @param \Closure():void|null $onTick
     *
     * @return array{head:string, status:string, commits:list<string>}
     */
    public function reconcile(string $path, string $branch, string $baseHead, ?\Closure $onTick = null): array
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
        $log = $this->git($path, ['log', '--format=%H%x09%an%x09%ae', $baseHead.'..HEAD'], $onTick);
        if ($log !== '') {
            foreach (explode("\n", $log) as $line) {
                [$hash, $name, $email] = array_pad(explode("\t", $line), 3, '');
                if ($name !== $this->authorName || $email !== $this->authorEmail) {
                    throw new \RuntimeException("Coder commit {$hash} has an unexpected author; history will not be rewritten.");
                }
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
     * @param \Closure():void|null $onTick
     *
     * @return array{head:string, committed:bool}
     */
    public function commit(string $path, int $jobId, ?\Closure $onTick = null): array
    {
        // This is deliberately repeated on resume and immediately before committing. No amend,
        // rebase, filter-branch or other history rewrite exists in this component.
        $this->configureAuthor($path, $onTick);
        if ($this->git($path, ['config', '--worktree', 'user.name'], $onTick) !== $this->authorName
            || $this->git($path, ['config', '--worktree', 'user.email'], $onTick) !== $this->authorEmail) {
            throw new \RuntimeException('Coder git author configuration did not stick.');
        }
        $this->git($path, ['add', '-A'], $onTick);
        $patch = $this->git($path, ['diff', '--cached', '-p', '-U0', '--no-color', '--no-ext-diff', '--no-textconv'], $onTick);
        $findings = (new PatchSecrets())->scan($patch, false);
        if ($findings !== []) {
            $this->git($path, ['reset', '-q'], $onTick);
            throw new SecretFoundException($findings);
        }
        $committed = Process::run(['git', 'diff', '--cached', '--quiet'], $path, 30, $this->environment, $onTick)['exit'] !== 0;
        if ($committed) {
            $this->git($path, ['commit', '-m', 'Coder job '.$jobId], $onTick);
        }

        return ['head' => $this->git($path, ['rev-parse', 'HEAD'], $onTick), 'committed' => $committed];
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
