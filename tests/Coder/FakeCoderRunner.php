<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\Coder\CheckContract;
use GpsLab\WorkspaceAssistant\Coder\ImplementationChecks;
use GpsLab\WorkspaceAssistant\Coder\Process;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\RunAnswer;
use GpsLab\WorkspaceAssistant\RunnerState;
use GpsLab\WorkspaceAssistant\TurnRecord;

/** A local fake engine whose behavior crosses the supervisor's real process boundary. */
final class FakeCoderRunner implements AgentRunner
{
    /** @var resource|null */
    private $process;
    private int $pid = 0;

    public function __construct(
        private readonly string $worktree,
        private readonly string $stateDir,
        private readonly string $logDir,
        private readonly string $mode = 'write',
    ) {
    }

    public function start(string $prompt, ?string $sessionId): void
    {
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0700, true);
        }
        file_put_contents($this->logDir.'/sessions.log', json_encode([
            'prompt' => $prompt, 'session_id' => $sessionId,
        ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
        $environment = [];
        foreach (['GH_TOKEN', 'GITHUB_TOKEN', 'GITLAB_TOKEN', 'GL_TOKEN', 'SSH_AUTH_SOCK', 'SSH_AGENT_PID', 'GIT_ASKPASS', 'SSH_ASKPASS', 'GIT_SSH_COMMAND', 'GIT_TERMINAL_PROMPT', 'GH_CONFIG_DIR', 'GLAB_CONFIG_DIR', 'XDG_CONFIG_HOME'] as $name) {
            $environment[$name] = getenv($name);
        }
        file_put_contents($this->logDir.'/environment.json', json_encode($environment, JSON_THROW_ON_ERROR));

        if ($this->mode === 'forge_config') {
            $result = [];
            foreach (['gh', 'glab'] as $cli) {
                /** @var array<string, string> $cliEnvironment */
                $cliEnvironment = getenv();
                $result[$cli] = Process::run([$cli, 'auth', 'token'], $this->worktree, 5, $cliEnvironment);
            }
            file_put_contents($this->logDir.'/forge-cli.json', json_encode($result, JSON_THROW_ON_ERROR));
        }

        if ($this->mode === 'expire') {
            $store = new Store($this->stateDir);
            $expired = $store->reconcileExpiredLeases(time() + 1000);
            file_put_contents($this->logDir.'/expiry.json', json_encode([
                'expired' => $expired, 'jobs' => $store->jobs(),
            ], JSON_THROW_ON_ERROR));
        }
        if (str_starts_with($this->mode, 'epic_terminal')) {
            $state = $this->mode === 'epic_terminal_cancel' ? Store::CANCELLED : Store::DONE;
            $store = new Store($this->stateDir);
            foreach ($store->jobs(Store::RUNNING) as $job) {
                if (($job['source'] ?? null) === Store::SOURCE_EPIC && $job['issue_number'] !== null) {
                    $store->terminateEpic((string) $job['repository'], (int) $job['issue_number'], $state, time());
                    break;
                }
            }
        }
        if ($this->mode === 'worker_env') {
            // Simulate a worker-side environmental failure: revoke the shared branch namespace so the
            // worker's own `git commit` fails "Permission denied" (never an engine `RunAnswer`). The
            // self-heal's `prepare()` skips `git worktree add` on an existing worktree and never touches
            // `refs/heads/coder`, so the restore still succeeds and parks; the next lease then reaches
            // the `environmental` terminal.
            /** @var array<string, string> $environment */
            $environment = getenv();
            $common = Process::run(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], $this->worktree, 30, $environment);
            $commonDir = trim($common['stdout']);
            if ($common['exit'] !== 0 || $commonDir === '' || !is_dir($commonDir.'/refs/heads/coder')) {
                throw new \RuntimeException('The fake engine could not locate the shared coder branch namespace.');
            }
            chmod($commonDir.'/refs/heads/coder', 0555);
        }
        if ($this->mode === 'dependency') {
            $composer = json_decode((string) file_get_contents($this->worktree.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
            $composer['require']['example/package'] = '^1.0';
            file_put_contents($this->worktree.'/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        } elseif ($this->mode === 'resolve') {
            // Simulate the engine resolving the worker-produced conflict markers (never merging,
            // rebasing, squashing or resetting): when the worker's no-commit merge left conflict markers
            // in `coder.txt`, write a resolved content and stage it. A clean merge leaves nothing to do.
            $conflict = is_file($this->worktree.'/coder.txt') ? (string) file_get_contents($this->worktree.'/coder.txt') : '';
            if (str_contains($conflict, '<<<<<<<')) {
                file_put_contents($this->worktree.'/coder.txt', "resolved\n");
                $this->git(['add', 'coder.txt']);
            }
        } elseif ($this->mode === 'unresolved') {
            // Simulate the engine exiting `done` without resolving a conflict: it leaves the worker's
            // conflict markers untouched, so the worker must fail closed instead of committing them.
        } elseif ($this->mode === 'merge_default') {
            // Simulate the engine merging the base with the default "Merge …" subject (no `#<N>:` prefix)
            // — the merge-commit subject-gate exemption every fix run must honour.
            $this->git(['merge', '--no-edit', 'master']);
        } elseif ($this->mode === 'merge_default_main') {
            // The same as `merge_default`, but against a fixture whose base branch is `main`, so the
            // worker must read `Config::$baseBranch` (never hard-code `master`) to resolve and verify it.
            $this->git(['merge', '--no-edit', 'main']);
        } elseif ($this->mode === 'fast_forward') {
            // Simulate the engine fast-forwarding the branch onto a newer `origin/master` without merging:
            // the foreign base commits land ahead of any coder commit and must be skipped by the worker's
            // fast-forward base advance, never re-validated as an unexpected author.
            $this->git(['merge', '--ff-only', 'origin/master']);
        } elseif ($this->mode === 'merge_smuggled') {
            // Simulate the engine merging a smuggled branch (a second parent not on the base lineage):
            // branch off the base, commit anything, then merge it, so the worker's topology guard must
            // reject the merge instead of treating it as the new diff-scope base head.
            $this->git(['switch', '-q', '-c', 'evil', 'master']);
            file_put_contents($this->worktree.'/evil.txt', "evil\n");
            $this->git(['add', '-A']);
            $this->git(['commit', '-q', '-m', 'Smuggled commit']);
            $this->git(['switch', '-q', '-']);
            $this->git(['merge', '-m', 'Merge smuggled', 'evil']);
        } elseif ($this->mode === 'rebase') {
            // Simulate the engine resetting the branch to the base instead of leaving the worker's merge
            // (the engine's old rebase escape hatch): HEAD becomes a linear commit with no second parent,
            // so the worker's topology guard must escalate the resolution as unresolvable.
            $this->git(['reset', '--hard', 'master']);
        } elseif ($this->mode === 'tamper') {
            $composer = json_decode((string) file_get_contents($this->worktree.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
            $composer['scripts']['test'] = 'true';
            file_put_contents($this->worktree.'/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        } elseif ($this->mode === 'secret') {
            file_put_contents($this->worktree.'/secret.txt', 'token = ghp_'.str_repeat('Ab3', 13)."\n");
        } elseif ($this->mode === 'php') {
            mkdir($this->worktree.'/src', 0700, true);
            file_put_contents($this->worktree.'/src/Fixture.php', "<?php\nfinal class Fixture {}\n");
        } elseif ($this->mode === 'env_break') {
            // Simulate a self-heal whose restore cannot succeed: the engine removes the worktree's gitdir
            // link before reporting the environmental error, so the worker's self-heal `prepare()` fails
            // closed and the job reaches the `self_heal_failed` terminal.
            if (is_file($this->worktree.'/.git')) {
                unlink($this->worktree.'/.git');
            }
        } elseif (!in_array($this->mode, ['block', 'crash', 'quota', 'rate', 'env', 'env_break', 'claude', 'timeout', 'code', 'unknown'], true)) {
            file_put_contents($this->worktree.'/coder.txt', $prompt."\n");
        }

        if ($this->mode === 'foreign_branch') {
            $this->git(['switch', '-c', 'foreign-branch']);
            $this->git(['add', '-A']);
            $this->git(['commit', '-q', '-m', 'Foreign branch commit']);
        } elseif ($this->mode === 'foreign_author') {
            $this->git(['add', '-A']);
            $this->git(['-c', 'user.name=Foreign Author', '-c', 'user.email=foreign@example.test', 'commit', '-q', '-m', 'Foreign author commit']);
        }

        if ($this->mode === 'forge_checks') {
            $this->forgeTargetedCheckReport($prompt);
        } elseif ($this->mode !== 'skip_checks' && !in_array($this->mode, ['expire', 'block', 'crash', 'quota', 'rate', 'env', 'env_break', 'claude', 'timeout', 'code', 'unknown'], true)) {
            $this->runTargetedChecks($prompt, $this->mode === 'tolerate_targeted_failure');
            $checkLog = getenv('CODER_TEST_CHECK_LOG');
            if (is_string($checkLog) && $checkLog !== '') {
                file_put_contents($checkLog, "engine_done\n", FILE_APPEND);
            }
        }

        if (in_array($this->mode, ['block', 'crash'], true)) {
            $code = $this->mode === 'block'
                ? '$child = pcntl_fork(); if ($child === 0) { while (true) { usleep(200000); } } file_put_contents($argv[1], json_encode([getmypid(), $child])); while (true) { usleep(200000); }'
                : 'exit(0);';
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, '-r', $code, $this->logDir.'/processes.json'],
                [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                $this->worktree,
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('The fake engine process did not start.');
            }
            $this->process = $process;
            fclose($pipes[0]);
            $status = proc_get_status($this->process);
            $this->pid = $status['pid'];
        } else {
            $this->pid = (int) getmypid();
        }
    }

    public function poll(): RunnerState
    {
        return match ($this->mode) {
            'block' => RunnerState::Running,
            'timeout' => RunnerState::Timeout,
            default => RunnerState::Done,
        };
    }

    /** @param list<string> $arguments */
    private function git(array $arguments): void
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        $result = Process::run(['git', ...$arguments], $this->worktree, 30, $environment);
        if ($result['exit'] !== 0) {
            throw new \RuntimeException('The fake engine git operation failed: '.$result['stderr']);
        }
    }

    /** The scripted code failure error text, so a test can vary the signature between runs. */
    private function scriptedCodeError(): string
    {
        $path = $this->logDir.'/code-error.txt';
        $error = is_file($path) ? (string) file_get_contents($path) : '';

        return $error !== '' ? $error : 'The coder engine failed.';
    }

    private function runTargetedChecks(string $prompt, bool $tolerateFailure = false): void
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        $result = Process::run($this->targetedCheckArgv($prompt), $this->worktree, 30, $environment);
        // ``tolerate_targeted_failure`` keeps the engine running past a failing helper so the worker
        // reads the signed report with its non-zero exit and gates it itself, instead of the engine
        // failing first. The report is still written by the broker before the helper exits.
        if ($result['exit'] !== 0 && !$tolerateFailure) {
            throw new \RuntimeException('The fake engine targeted checks failed: '.$result['stderr']);
        }
    }

    private function forgeTargetedCheckReport(string $prompt): void
    {
        $argv = $this->targetedCheckArgv($prompt);
        $report = dirname($argv[2]).'/targeted-results.json';
        $commands = [['composer', 'cs:check']];
        $payload = json_encode([
            'commands' => $commands,
            'check_definitions' => CheckContract::definitions((string) file_get_contents($this->worktree.'/composer.json')),
            'worktree' => $this->worktree,
            'checks' => [[
                'argv' => ['composer', 'cs:check'], 'exit' => 0, 'seconds' => 0.0, 'timed_out' => false,
            ]],
        ], JSON_THROW_ON_ERROR);
        file_put_contents($report, json_encode([
            'payload' => $payload, 'signature' => str_repeat('0', 64),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return list<string> */
    private function targetedCheckArgv(string $prompt): array
    {
        $start = strpos($prompt, ImplementationChecks::PROMPT_MARKER);
        if ($start === false) {
            throw new \RuntimeException('The fake engine received no targeted check contract.');
        }
        $json = substr($prompt, $start + strlen(ImplementationChecks::PROMPT_MARKER));
        $json = strtok($json, "\n");
        $argv = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($argv) || !array_is_list($argv)) {
            throw new \RuntimeException('The targeted check helper argv is invalid.');
        }
        foreach ($argv as $argument) {
            if (!is_string($argument)) {
                throw new \RuntimeException('The targeted check helper argv is invalid.');
            }
        }

        return $argv;
    }

    public function result(): RunAnswer
    {
        if ($this->mode === 'crash') {
            if (is_resource($this->process)) {
                proc_close($this->process);
                $this->process = null;
            }
            // Keep only the supervisor alive after the fake engine has exited.
            usleep(2_000_000);
        }

        return match ($this->mode) {
            'quota' => new RunAnswer(true, 'Engine finished.', 'coder-session-1', limitClass: 'quota', errorText: 'You exceeded your current quota.'),
            'rate' => new RunAnswer(true, 'Engine finished.', 'coder-session-1', limitClass: 'rate', errorText: 'Rate limit reached, please retry later.'),
            'env' => new RunAnswer(true, 'Engine finished.', 'coder-session-1', errorText: '.git/config: Permission denied'),
            'env_break' => new RunAnswer(true, 'Engine finished.', 'coder-session-1', errorText: '.git/config: Permission denied'),
            // The default Claude engine's real failure shape: `isError` with only `text`, no
            // `errorText`/`limitClass`/`errorClass` (RunAnswer::fromJson() never sets them).
            'claude' => new RunAnswer(true, "You've hit your session limit · resets 3pm (UTC)", 'coder-session-1'),
            'code' => new RunAnswer(true, 'Engine failed.', 'coder-session-1', errorText: $this->scriptedCodeError()),
            // An `unknown` failure: `is_error` with no text and no errorText, so the classifier finds
            // no signal at all (an empty error text the diagnosis must then make sense of).
            'unknown' => new RunAnswer(true, '', 'coder-session-1'),
            // A Codex resume of a thread whose rollout is gone: the `session_not_found` class the
            // worker reacts to by clearing the persisted id and rerunning fresh.
            'codex_session_gone' => new RunAnswer(true, 'No rollout found for thread id thread-1', 'coder-session-1', errorClass: 'session_not_found'),
            default => new RunAnswer(false, 'Fake engine finished.', 'coder-session-1'),
        };
    }

    public function kill(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
        }
    }

    public function sessionId(): string
    {
        return 'coder-session-1';
    }

    public function pid(): int
    {
        return $this->pid;
    }

    public function getProgressLines(): array
    {
        return ['fake progress'];
    }

    public function promptHash(): string
    {
        return 'fake';
    }

    public function promptWarnings(): array
    {
        return [];
    }

    public function timeoutReason(): string
    {
        return $this->mode === 'timeout' ? 'The coder run timed out.' : '';
    }

    public function diagnosticsPath(): ?string
    {
        return null;
    }

    public function actualModel(): ?string
    {
        return null;
    }

    public function turnRecord(): ?TurnRecord
    {
        return null;
    }
}
