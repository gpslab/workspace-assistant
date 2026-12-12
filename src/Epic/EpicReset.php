<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Epic;

use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\Database;

/**
 * Maintainer-only reset of a finished (`done`) epic, driven by `bin/epic-reset.php`.
 *
 * Run it with the bot stopped: the tool commits, `pull --rebase`s, pushes and deletes DB rows in the
 * same working tree the running bot uses. A concurrent bot run can collide (for example, `rebase
 * --abort` here undoing a rebase the bot started, or the bot's `add -A` picking up the half-staged
 * rotation).
 *
 * A `done` epic is one-shot: every `/epic start` path refuses on the persisted record, and the
 * journal rotation of a re-run is the only way to start the same plan again. The rotation must never
 * touch product behaviour — the start guards stay as they are; this tool only makes the finished
 * record go away so the same plan can be started again with `/epic start <slug>`.
 *
 * The ordered, idempotent plan:
 *
 *  1. **Pre-flight** (each refusal throws {@see EpicResetRefusal}, nothing changed): the slug matches
 *     {@see ChatSurface::EPIC_SLUG_RE}; the effective uid owns `state.sqlite` (checked before the
 *     database is opened — see {@see assertStateSqliteOwner()}); the epic exists with `status = 'done'`;
 *     the managed tree is clean except for the journal rotation itself (a scoped `git status` over the
 *     arcs dir).
 *  2. **Git phase**: rotate `<slug>.journal.md` → `<slug>.journal.md.round-<n>` (next free `n`, outside
 *     the `/epic` candidates' `*.md` glob by construction) and commit exactly the two journal paths —
 *     never `GitManager::commitAndPush()`, whose `add -A` would sweep unrelated dirt in — then push.
 *     The commit carries an explicit pathspec, so dirt staged elsewhere never enters it. A
 *     non-fast-forward push is retried once after `pull --rebase`; a second failure aborts before the
 *     DB phase. An already-rotated journal (an interrupted run) is skipped.
 *  3. **DB phase**: one transaction deleting the slug's rows from `epics`, `epic_tasks`, `epic_releases`.
 *  4. **State phase**: truncate `failures.log`, delete `signal.json`, keep `cold-*.json`.
 *
 * A rerun after a completed reset reports "already reset" and still finishes an interrupted state
 * phase (the state cleanup is idempotent). Note the `pull --rebase` retry needs a tree without
 * unstaged changes: unstaged dirt outside the arcs dir, which the pre-flight allows, makes the rebase
 * refuse to run, so the retry path fails in exactly the case the pre-flight lets through — the tool
 * still aborts safely before the DB phase.
 */
final class EpicReset
{
    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
        private readonly ?int $euid = null,
    ) {
    }

    /**
     * The owner guard of `state.sqlite`, shared with `bin/epic-reset.php` so it runs **before** the
     * {@see Database} is constructed: opening the DB creates it (and runs migrations) under the wrong
     * uid when the file is missing, which a later check would not catch.
     *
     * @throws EpicResetRefusal when the file does not exist, or is not owned by the effective uid
     */
    public static function assertStateSqliteOwner(string $stateDir, ?int $euid = null): void
    {
        $euid ??= function_exists('posix_geteuid') ? posix_geteuid() : null;
        if ($euid === null) {
            return; // posix unavailable: the ownership cannot be verified here
        }
        $path = $stateDir.'/state.sqlite';
        $owner = @fileowner($path);
        if ($owner === false) {
            throw new EpicResetRefusal("{$path} does not exist — the bot has not created the state yet; run it once first");
        }
        if ($owner !== $euid) {
            throw new EpicResetRefusal("{$path} is owned by uid {$owner}, not by the effective uid {$euid} — run as the service user");
        }
    }

    /**
     * Run the reset. Refusal is an {@see EpicResetRefusal}; success is a list of output lines.
     *
     * @return list<string>
     *
     * @throws EpicResetRefusal when a pre-flight check fails or the git phase cannot be completed
     */
    public function run(string $slug, bool $dryRun = false): array
    {
        if (preg_match(ChatSurface::EPIC_SLUG_RE, $slug) !== 1) {
            throw new EpicResetRefusal("invalid epic slug '{$slug}'");
        }
        self::assertStateSqliteOwner($this->config->stateDir, $this->euid);

        $epicsDir = $this->config->epicsDir;
        $repoPath = $this->config->repoPath;
        $journalRel = $epicsDir.'/'.$slug.'.journal.md';
        $journalAbs = Run::journalPath($repoPath, $epicsDir, $slug);
        $rotation = $this->rotations($journalAbs);

        $epic = $this->db->epicGet($slug);
        if ($epic === null) {
            if ($rotation['name'] !== null) {
                // The git and DB phases finished on an earlier run; still finish an interrupted state phase.
                $output = ["epic reset: '{$slug}' is already reset — the record is gone and the journal is rotated to {$rotation['name']}."];
                array_push($output, ...$this->statePhase($slug));

                return $output;
            }

            throw new EpicResetRefusal("unknown epic '{$slug}': there is no record in the database");
        }
        if ($epic['status'] !== 'done') {
            throw new EpicResetRefusal("epic '{$slug}' is not done (status '{$epic['status']}'); only a done epic is reset");
        }

        $unexpected = $this->unexpectedChanges($journalRel);
        if ($unexpected !== []) {
            throw new EpicResetRefusal("the managed repository has unexpected changes in '{$epicsDir}':\n  ".implode("\n  ", $unexpected)."\nthe only allowed change is the journal rotation of '{$slug}'");
        }

        if (is_file($journalAbs)) {
            $targetRel = $journalRel.'.round-'.($rotation['max'] + 1);
            $alreadyRotated = false;
        } elseif ($rotation['name'] !== null) {
            $targetRel = $epicsDir.'/'.$rotation['name'];
            $alreadyRotated = true;
        } else {
            $targetRel = null;
            $alreadyRotated = false;
        }

        if ($dryRun) {
            return $this->plan($slug, $journalRel, $targetRel, $alreadyRotated);
        }

        $output = [];
        if ($targetRel !== null) {
            array_push($output, ...$this->gitPhase($slug, $journalRel, $journalAbs, $targetRel, $alreadyRotated));
        } else {
            $output[] = "journal: {$journalRel} does not exist — nothing to rotate";
        }
        array_push($output, ...$this->dbPhase($slug));
        array_push($output, ...$this->statePhase($slug));
        $output[] = "epic reset: '{$slug}' is reset — /epic start {$slug} now works.";

        return $output;
    }

    /**
     * @return list<string>
     */
    private function unexpectedChanges(string $journalRel): array
    {
        $changed = $this->changedPaths();

        return array_values(array_filter(
            $changed,
            static fn (string $path): bool => $path !== $journalRel && !str_starts_with($path, $journalRel.'.'),
        ));
    }

    /**
     * Paths changed under the arcs dir (a scoped `git status`), relative to the repository root.
     *
     * @return list<string>
     */
    private function changedPaths(): array
    {
        $res = $this->git(['status', '--porcelain', '-z', '--untracked-files=all', '--', $this->config->epicsDir]);
        if ($res['exit'] !== 0) {
            throw new EpicResetRefusal('could not check the managed repository: '.trim($res['stderr']."\n".$res['stdout']));
        }

        $entries = explode("\0", $res['stdout']);
        $paths = [];
        for ($i = 0, $n = count($entries); $i < $n; ++$i) {
            if (strlen($entries[$i]) < 4) {
                continue;
            }
            $paths[substr($entries[$i], 3)] = true;
            if (str_contains(substr($entries[$i], 0, 2), 'R') || str_contains(substr($entries[$i], 0, 2), 'C')) {
                ++$i; // a rename/copy entry is followed by its source path — the new path is the change
            }
        }

        return array_keys($paths);
    }

    /**
     * The newest rotation of the journal, as `{max: <round>, name: <basename|null>}`.
     *
     * @return array{max: int, name: ?string}
     */
    private function rotations(string $journalAbs): array
    {
        $max = 0;
        $name = null;
        foreach (glob($journalAbs.'.round-*') ?: [] as $path) {
            $base = basename($path);
            if (preg_match('/\.round-(\d+)$/', $base, $m) === 1 && (int) $m[1] > $max) {
                $max = (int) $m[1];
                $name = $base;
            }
        }

        return ['max' => $max, 'name' => $name];
    }

    /**
     * @return list<string>
     */
    private function gitPhase(string $slug, string $journalRel, string $journalAbs, string $targetRel, bool $alreadyRotated): array
    {
        $targetAbs = $this->config->repoPath.'/'.$targetRel;
        $lines = [];
        if ($alreadyRotated) {
            $lines[] = "journal: already rotated to {$targetRel} — the rename is skipped";
        } else {
            if (!rename($journalAbs, $targetAbs)) {
                throw new EpicResetRefusal("could not rotate the journal {$journalRel}");
            }
            $lines[] = "journal: {$journalRel} -> {$targetRel}";
        }

        // Stage the two journal paths, path-scoped. The source may already be committed as deleted (a
        // rerun) or never tracked (the journal was never committed), in which case git does not know it.
        $sourceTracked = $this->tracked($journalRel);
        $this->stage($targetRel);
        if ($sourceTracked) {
            $this->stage($journalRel);
        }

        // Commit only the journal paths, with an explicit pathspec, so dirt staged elsewhere never
        // enters the reset commit. The source is in the pathspec whenever it was tracked (its deletion
        // is staged now), which lets git record the rotation as a rename.
        $paths = [$targetRel];
        if ($sourceTracked) {
            $paths[] = $journalRel;
        }
        if ($this->git(['diff', '--cached', '--quiet', '--', ...$paths])['exit'] !== 0) {
            $commit = $this->git(['commit', '-m', "reset epic {$slug}: rotate the journal", '--', ...$paths]);
            if ($commit['exit'] !== 0) {
                throw new EpicResetRefusal('git commit failed: '.trim($commit['stderr']));
            }
            $lines[] = 'committed the journal rotation (the two journal paths only)';
        }

        // The rotation must actually be committed before anything is reported as pushed.
        if ($this->git(['status', '--porcelain', '--', $targetRel])['stdout'] !== '') {
            throw new EpicResetRefusal("the journal rotation {$targetRel} was not committed — refusing to continue");
        }

        if (!$this->push()) {
            throw new EpicResetRefusal("could not push the journal rotation: the commit stays local and the bot's next pull --rebase recovers it — nothing else was changed");
        }
        $lines[] = 'pushed the journal rotation';

        return $lines;
    }

    /**
     * Stages one path (`git add -A -- <path>`). The path is known to git or exists on disk, so the
     * pathspec always matches.
     */
    private function stage(string $path): void
    {
        $res = $this->git(['add', '-A', '--', $path]);
        if ($res['exit'] !== 0) {
            throw new EpicResetRefusal('git add failed: '.trim($res['stderr']."\n".$res['stdout']));
        }
    }

    /** Whether the path is tracked in the index. */
    private function tracked(string $path): bool
    {
        return $this->git(['ls-files', '--error-unmatch', '--', $path])['exit'] === 0;
    }

    private function push(): bool
    {
        $timeout = $this->config->gitTimeout;
        if ($this->git(['push'], $timeout)['exit'] === 0) {
            return true;
        }
        if ($this->git(['pull', '--rebase'], $timeout)['exit'] !== 0) {
            $this->git(['rebase', '--abort']);

            return false;
        }

        return $this->git(['push'], $timeout)['exit'] === 0;
    }

    /**
     * @return list<string>
     */
    private function dbPhase(string $slug): array
    {
        $tasks = count($this->db->epicTasks($slug));
        $releases = count($this->db->epicReleases($slug));
        $this->db->epicDelete($slug);

        return ["database: deleted the epic record, {$tasks} task rows and {$releases} release rows for '{$slug}'"];
    }

    /**
     * @return list<string>
     */
    private function statePhase(string $slug): array
    {
        $lines = [];
        $failures = Run::failuresPath($this->config->stateDir, $slug);
        if (is_file($failures)) {
            file_put_contents($failures, '');
            $lines[] = "state: truncated state/epics/{$slug}/failures.log";
        }
        $signal = Run::signalPath($this->config->stateDir, $slug);
        if (is_file($signal)) {
            unlink($signal);
            $lines[] = "state: deleted state/epics/{$slug}/signal.json";
        }
        $lines[] = "state: kept cold-*.json in state/epics/{$slug}/";

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function plan(string $slug, string $journalRel, ?string $targetRel, bool $alreadyRotated): array
    {
        $lines = ["epic reset: {$slug} — dry-run, nothing changed. The ordered plan:"];
        $lines[] = '  1. git: '.($targetRel === null
            ? "no journal to rotate ({$journalRel} does not exist)"
            : ($alreadyRotated
                ? "journal already rotated to {$targetRel} — skip the rename"
                : "rotate {$journalRel} -> {$targetRel}"));
        $lines[] = '  2. git: commit exactly the two journal paths and push (one pull --rebase retry on a non-fast-forward)';
        $lines[] = "  3. database: delete the rows of '{$slug}' from epics, epic_tasks and epic_releases in one transaction";
        $lines[] = '  4. state: truncate failures.log, delete signal.json, keep cold-*.json';
        $lines[] = "Then run `php bin/epic-reset.php {$slug}` to apply.";

        return $lines;
    }

    /**
     * Runs git with a hard timeout and non-blocking pipe reads, in the managed repository. The
     * `GIT_CONFIG_*` variables of the caller's environment are dropped: the tool runs git with the
     * repository's own config, not with the bot's hooks/credential shims.
     *
     * @param list<string> $args
     *
     * @return array{exit: int, stdout: string, stderr: string}
     *
     * @phpstan-impure
     */
    private function git(array $args, int $timeout = 30): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        /** @var array<string, string> $env */
        $env = getenv();
        foreach (array_keys($env) as $key) {
            if (str_starts_with($key, 'GIT_CONFIG_')) {
                unset($env[$key]);
            }
        }
        $env['GIT_TERMINAL_PROMPT'] = '0';

        $proc = @proc_open(['git', ...$args], $descriptors, $pipes, $this->config->repoPath, $env);
        if (!is_resource($proc)) {
            throw new EpicResetRefusal('could not start git');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeout;
        $timedOut = false;
        while (true) {
            $running = proc_get_status($proc)['running'];
            $stdout .= stream_get_contents($pipes[1]) ?: '';
            $stderr .= stream_get_contents($pipes[2]) ?: '';
            if (!$running) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                break;
            }
            usleep(50_000);
        }
        if ($timedOut) {
            proc_terminate($proc, 15);
            usleep(300_000);
            $status = proc_get_status($proc);
            if ($status['running'] === true) {
                proc_terminate($proc, 9);
            }
        }
        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        if ($timedOut) {
            $exit = 124;
            $stderr = trim($stderr."\ngit ".implode(' ', $args)." - timeout {$timeout}s");
        }

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
