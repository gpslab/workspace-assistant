<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * The single shared read-model of the durable coder store (`coder-state/coder.sqlite`).
 *
 * It reads the store through the read-only `Store::readOnly()` surface and renders the English text
 * report; the CLI (`bin/coder-status.php`) and the follow-up Telegram command both consume this class,
 * so there is no second, divergent formatting path. It renders workers, per-job state / progress /
 * diagnostics phase / engine pid + pgid / shortened head / last error and a liveness verdict keyed on
 * the lease column that governs the job, the counts across all
 * nine states, and the last few terminal jobs. It never renders a lease token: `Store::jobRow()`
 * already omits them, and this class never reads them either (defense-in-depth).
 */
final class Status
{
    /** The number of leading characters of a git head that the report shows. */
    private const int HEAD_LENGTH = 7;

    /** How many of the most recent terminal jobs the report lists. */
    private const int TERMINAL_LIMIT = 5;

    /** @var list<string> */
    private const array TERMINAL_STATES = [Store::CANCELLED, Store::FAILED, Store::DONE];

    private readonly int $now;

    public function __construct(
        private readonly Store $store,
        ?int $now = null,
    ) {
        $this->now = $now ?? time();
    }

    public function report(): string
    {
        $jobs = $this->store->jobs();
        $workers = $this->store->workers();

        return "Coder status\n"
            ."\n".$this->workersSection($workers)
            ."\n\n".$this->jobsSection($jobs)
            ."\n\n".$this->countsSection($jobs)
            ."\n\n".$this->terminalSection($jobs)
            ."\n";
    }

    /**
     * @param list<array{id:int, active_job_id:?int, created_at:int, updated_at:int, refusal_reason:?string, refused_at:?int}> $workers
     */
    private function workersSection(array $workers): string
    {
        $lines = ['Workers:'];
        if ($workers === []) {
            $lines[] = '  (none)';

            return implode("\n", $lines);
        }
        foreach ($workers as $worker) {
            if ($worker['active_job_id'] !== null) {
                $lines[] = '  worker '.$worker['id'].': active (job '.$worker['active_job_id'].')';
            } elseif ($worker['refusal_reason'] !== null) {
                $lines[] = '  worker '.$worker['id'].': refused ('.self::refusalReason($worker['refusal_reason']).')';
            } else {
                $lines[] = '  worker '.$worker['id'].': free (liveness unknown; check `systemctl status workspace-assistant-coder.service`)';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    private function jobsSection(array $jobs): string
    {
        $lines = ['Jobs:'];
        $active = [];
        foreach ($jobs as $job) {
            if (!in_array($job['state'], self::TERMINAL_STATES, true)) {
                $active[] = $job;
            }
        }
        if ($active === []) {
            $lines[] = '  (none)';

            return implode("\n", $lines);
        }
        foreach ($active as $job) {
            foreach ($this->jobBlock($job) as $line) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $job
     *
     * @return list<string>
     */
    private function jobBlock(array $job): array
    {
        $lines = [];
        $refs = '';
        if ($job['issue_number'] !== null) {
            $refs .= ' issue '.$job['issue_number'];
        }
        if ($job['pull_request_number'] !== null) {
            $refs .= ' pr '.$job['pull_request_number'];
        }
        $lines[] = '  #'.$job['id'].' '.$job['repository'].$refs.' ('.$job['state'].')';

        $wait = $this->waitReason($job);
        if ($wait !== null) {
            $lines[] = '    wait: '.$wait;
        }
        if ($job['progress'] !== null && $job['progress'] !== '') {
            $lines[] = '    progress: '.$job['progress'];
        }
        $phase = $job['diagnostics']['phase'] ?? null;
        if (is_string($phase) && $phase !== '') {
            $lines[] = '    phase: '.$phase;
        }
        $enginePid = $job['diagnostics']['engine_pid'] ?? null;
        if ($enginePid !== null) {
            $lines[] = '    engine_pid: '.$enginePid;
        }
        $pgid = $job['diagnostics']['pgid'] ?? null;
        if ($pgid !== null) {
            $lines[] = '    pgid: '.$pgid;
        }
        $head = $job['current_head'];
        if ($head !== null && $head !== '') {
            $lines[] = '    head: '.substr($head, 0, self::HEAD_LENGTH);
        }
        $lastError = $job['last_error'];
        if ($lastError !== null && $lastError !== '') {
            $lines[] = '    last_error: '.$lastError;
        }
        $lines[] = '    lease: '.$this->liveness($job);

        return $lines;
    }

    /**
     * The wait/reconciliation reason of a non-terminal job, or null when the state is actively
     * executing. `reconciling` and the two waiting states are the only lease-holder states that wait;
     * `starting`/`running` are active and `queued` has its own "waiting for a free worker" lease line.
     *
     * @param array<string, mixed> $job
     */
    private function waitReason(array $job): ?string
    {
        return match ($job['state']) {
            Store::RECONCILING => 'reconciliation required',
            Store::WAITING_CI_REVIEW => 'waiting for CI/review',
            Store::AWAITING_ACTION => $this->awaitingReason($job),
            default => null,
        };
    }

    /** @param array<string, mixed> $job */
    private function awaitingReason(array $job): string
    {
        $kind = $job['diagnostics']['local_result']['kind'] ?? null;

        return match ($kind) {
            'publication_request' => 'awaiting controller publication',
            'escalated' => 'awaiting human decision (unresolvable merge conflict)',
            default => 'awaiting human decision',
        };
    }

    private static function refusalReason(string $reason): string
    {
        // ResourceAdmission prefixes every refusal with the same "Coder admission refused:" clause;
        // drop it so the per-worker line stays short and the operator-visible reason reads cleanly.
        return str_starts_with($reason, 'Coder admission refused: ')
            ? trim(substr($reason, strlen('Coder admission refused: ')))
            : $reason;
    }

    /**
     * A requested fix run can retain the controller ID while the controller is not polling.
     * A claim advances the generation; a retry clears the assignment without rolling it back.
     *
     * @param array<string, mixed> $job
     */
    private function liveness(array $job): string
    {
        $fixRun = $job['fix_run_requested'] && in_array($job['state'], [Store::STARTING, Store::RUNNING], true);
        $expires = $job['lease_expires_at'];
        if ($fixRun) {
            if ($job['lease_generation'] <= $job['fix_run_base_generation'] || $job['worker_id'] === null || $expires === null) {
                return 'waiting for a free worker';
            }
            if ($expires <= $this->now) {
                return 'STALE (worker lease expired)';
            }
        } elseif ($job['controller_worker_id'] !== null) {
            $expires = $job['controller_lease_expires_at'];
            if (is_int($expires) && $expires > $this->now) {
                return 'controller alive ('.self::duration($expires - $this->now).' remaining)';
            }

            return 'controller dead (Bot poll stopped)';
        }
        if ($job['state'] === Store::QUEUED) {
            return 'waiting for a free worker';
        }
        if (is_int($expires) && $expires > $this->now) {
            $heartbeat = $job['heartbeat_at'];
            $age = is_int($heartbeat) ? max(0, $this->now - $heartbeat) : 0;

            return 'alive (heartbeat '.self::duration($age).' ago, '.self::duration($expires - $this->now).' remaining)';
        }

        return 'STALE (worker dead or stuck; will reconcile)';
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    private function countsSection(array $jobs): string
    {
        $counts = array_fill_keys(Store::STATES, 0);
        foreach ($jobs as $job) {
            $counts[$job['state']] = ($counts[$job['state']] ?? 0) + 1;
        }
        $parts = [];
        foreach (Store::STATES as $state) {
            $parts[] = $state.' '.$counts[$state];
        }

        return "Counts by state:\n  ".implode(', ', $parts);
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    private function terminalSection(array $jobs): string
    {
        $terminal = [];
        foreach ($jobs as $job) {
            if (in_array($job['state'], self::TERMINAL_STATES, true)) {
                $terminal[] = $job;
            }
        }
        usort($terminal, static fn (array $a, array $b): int => self::completionTime($b) <=> self::completionTime($a));
        $terminal = array_slice($terminal, 0, self::TERMINAL_LIMIT);

        $lines = ['Recent terminal jobs:'];
        if ($terminal === []) {
            $lines[] = '  (none)';

            return implode("\n", $lines);
        }
        foreach ($terminal as $job) {
            $lines[] = $this->terminalLine($job);
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $job
     */
    private function terminalLine(array $job): string
    {
        $refs = '';
        if ($job['issue_number'] !== null) {
            $refs .= ' issue '.$job['issue_number'];
        }
        if ($job['pull_request_number'] !== null) {
            $refs .= ' pr '.$job['pull_request_number'];
        }
        $line = '  #'.$job['id'].' '.$job['repository'].$refs.' '.$job['state'];
        $completedAt = $job['completed_at'];
        if ($completedAt !== null) {
            $line .= ' at '.gmdate('Y-m-d H:i:s', $completedAt).' UTC';
        }
        $lastError = $job['last_error'];
        if ($lastError !== null && $lastError !== '') {
            $line .= ': '.$lastError;
        }

        return $line;
    }

    /**
     * The ordering key of a terminal job: `completed_at` when set, falling back to `updated_at` and
     * then the job id. Ordering by id alone would drop a long-running low-id job that finished last.
     *
     * @param array<string, mixed> $job
     */
    private static function completionTime(array $job): int
    {
        foreach (['completed_at', 'updated_at', 'id'] as $key) {
            $value = $job[$key] ?? null;
            if (is_int($value)) {
                return $value;
            }
        }

        return 0;
    }

    private static function duration(int $seconds): string
    {
        if ($seconds < 0) {
            $seconds = 0;
        }
        $parts = [];
        foreach (['h' => 3600, 'm' => 60, 's' => 1] as $unit => $size) {
            $value = intdiv($seconds, $size);
            if ($value > 0 || ($unit === 's' && $parts === [])) {
                $parts[] = $value.$unit;
                $seconds %= $size;
            }
        }

        return implode(' ', $parts);
    }
}
