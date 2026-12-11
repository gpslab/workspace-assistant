<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\Coder\ProcessSupervisor;
use GpsLab\WorkspaceAssistant\RunAnswer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProcessSupervisor::class)]
final class ProcessSupervisorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-supervisor-'.uniqid('', true);
        mkdir($this->root.'/worktree', 0700, true);
    }

    protected function tearDown(): void
    {
        ProcessSupervisor::setGroupAliveProbe(null);
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    public function testCrashRecoveryMatchesSupervisorByStartTimeAfterEngineExits(): void
    {
        /** @var array<string, mixed> $latest */
        $latest = [];
        $reconciled = null;
        $supervisor = new ProcessSupervisor();

        $status = $supervisor->run(
            fn (): FakeCoderRunner => new FakeCoderRunner($this->root.'/worktree', $this->root, $this->root.'/logs', 'crash'),
            'Crash fixture',
            null,
            'crash-run',
            $this->root.'/run',
            10,
            static function (array $update) use (&$latest): void {
                $latest = $update;
            },
            function () use (&$latest, &$reconciled): bool {
                $enginePid = $latest['engine_pid'] ?? null;
                if (($latest['phase'] ?? null) !== 'running' || !is_int($enginePid) || file_exists('/proc/'.$enginePid)) {
                    return false;
                }
                // No engine environment marker remains: only the forked supervisor can prove identity.
                $pgid = $latest['pgid'] ?? null;
                if (!is_int($pgid)) {
                    return false;
                }
                $reconciled = ProcessSupervisor::reconcile($pgid, 'crash-run', $latest);

                return true;
            },
        );

        self::assertTrue($reconciled, 'The surviving supervisor-only group must be reconciled without /proc/environ.');
        self::assertSame('cancelled', $status['phase']);
        $pgid = $status['pgid'] ?? null;
        self::assertIsInt($pgid);
        self::assertFalse($this->groupAlive($pgid));
    }

    public function testCrashRecoveryReconcilesHeadlessGroupWhoseMembersCarryTheRunMarker(): void
    {
        [$pid, , $identity] = $this->forkHeadlessGroup('headless-run', [ProcessSupervisor::RUN_ID_ENV => 'headless-run']);

        self::assertTrue($this->groupAlive($pid), 'The member must keep the headless group alive.');
        self::assertTrue(
            ProcessSupervisor::reconcile($pid, 'headless-run', $identity),
            'The headless group whose members carry the run marker must be recognised and terminated.',
        );
        self::assertFalse($this->groupAlive($pid), 'The marker-carrying member must be terminated.');
    }

    public function testCrashRecoveryRefusesHeadlessGroupWhoseMembersLackTheRunMarker(): void
    {
        [$pid, , $identity] = $this->forkHeadlessGroup('headless-run', []);

        self::assertTrue($this->groupAlive($pid), 'The member must keep the headless group alive.');
        try {
            ProcessSupervisor::reconcile($pid, 'headless-run', $identity);
            self::fail('An unrelated headless group must not be terminated.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('does not match', $e->getMessage());
        }
        self::assertTrue($this->groupAlive($pid), 'The unrelated headless group must survive.');

        ProcessSupervisor::terminateGroup($pid);
        self::assertFalse($this->groupAlive($pid));
    }

    public function testCrashRecoveryTreatsAGroupThatEmptiesBetweenTheAliveProbeAndTheReprobeAsGone(): void
    {
        // The race: reconcile() first probes groupAlive() (alive), identityMatches() then fails, and
        // by the time reconcile() re-probes groupAlive() the group has emptied. A group that is
        // already gone is "nothing to terminate", not a foreign group to refuse. The run_id mismatch
        // is only the deterministic vehicle for identityMatches() returning false; the probe seam
        // simulates the group emptying between the two groupAlive() calls.
        $probes = 0;
        ProcessSupervisor::setGroupAliveProbe(static function (int $pgid) use (&$probes): bool {
            ++$probes;

            return $probes === 1;
        });

        self::assertFalse(
            ProcessSupervisor::reconcile(42, 'some-run', ['run_id' => 'other-run', 'pgid' => 42]),
            'A group that has already emptied must be treated as gone, not as a foreign group to refuse.',
        );
        self::assertSame(2, $probes, 'The alive probe and the re-probe must both run.');
    }

    public function testCrashRecoveryStillRefusesAMismatchedGroupThatStaysAlive(): void
    {
        // The re-probe must not weaken the guard: a mismatched group that is still alive when
        // re-probed is still refused.
        ProcessSupervisor::setGroupAliveProbe(static fn (int $pgid): bool => true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not match');

        ProcessSupervisor::reconcile(42, 'some-run', ['run_id' => 'other-run', 'pgid' => 42]);
    }

    public function testCrashRecoveryRefusesLivePidWhoseRecordedStartTimeDiffers(): void
    {
        $readyFile = $this->root.'/ready';
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            // A live group leader that stays alive: the recorded identity claims a different start
            // time, as if the pid had been reused by an unrelated process.
            if (posix_setsid() === -1) {
                posix_kill(posix_getpid(), SIGKILL);
                exit(250);
            }
            file_put_contents($readyFile, '1');
            usleep(5_000_000);
            posix_kill(posix_getpid(), SIGKILL);
            exit(250);
        }

        // Wait until the leader has setsid()ed, so its process group is ours before we observe it.
        $deadline = microtime(true) + 5;
        while (!file_exists($readyFile) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertFileExists($readyFile, 'The group leader must setsid() before the parent observes it.');

        $identity = ProcessSupervisor::identity($pid, 'reused-run');
        $identity['supervisor_start_time'] = (string) (((int) $identity['supervisor_start_time']) + 1);

        self::assertTrue($this->groupAlive($pid), 'The live leader must keep the group alive.');
        try {
            ProcessSupervisor::reconcile($pid, 'reused-run', $identity);
            self::fail('A reused pid with a different start time must not be terminated.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('does not match', $e->getMessage());
        }
        self::assertTrue($this->groupAlive($pid), 'The reused-pid group must survive.');

        ProcessSupervisor::terminateGroup($pid);
        self::assertFalse($this->groupAlive($pid));
    }

    /**
     * A failed engine run whose answer keeps the final text apart from the real engine error: the
     * supervisor records the error (not the success-looking summary) in `status.error`, while
     * `status.answer` keeps the final text. This is the positive control for the errorText/text split.
     */
    public function testAFailedRunRecordsTheRealEngineErrorAndKeepsTheFinalTextAsTheAnswer(): void
    {
        $supervisor = new ProcessSupervisor();
        $status = $supervisor->run(
            static fn (): AgentRunner => new ErrorAnswerRunner(
                new RunAnswer(true, 'Engine finished!', 's-1', errorText: 'The engine crashed.'),
            ),
            'prompt',
            null,
            'error-run',
            $this->root.'/run',
            10,
            static function (array $update): void {},
            static fn (): bool => false,
        );

        self::assertSame('failed', $status['phase']);
        self::assertSame('The engine crashed.', $status['error']);
        self::assertSame('Engine finished!', $status['answer']);
    }

    /** A failing engine without a separate error text falls back to the answer text for `status.error`. */
    public function testAFailedRunWithoutErrorTextFallsBackToTheAnswerText(): void
    {
        $supervisor = new ProcessSupervisor();
        $status = $supervisor->run(
            static fn (): AgentRunner => new ErrorAnswerRunner(new RunAnswer(true, 'The engine crashed.', 's-1')),
            'prompt',
            null,
            'error-run-fallback',
            $this->root.'/run',
            10,
            static function (array $update): void {},
            static fn (): bool => false,
        );

        self::assertSame('failed', $status['phase']);
        self::assertSame('The engine crashed.', $status['error']);
        self::assertSame('The engine crashed.', $status['answer']);
    }

    /**
     * The engine's structured limit signals must survive the supervisor boundary: `limit_class`,
     * `error_class` and `error_text` are each persisted, so the failure classifier can tell a budget
     * limit from a code failure. This is the positive control for the three-signal persistence.
     */
    public function testAFailedRunPersistsAllThreeLimitSignals(): void
    {
        $supervisor = new ProcessSupervisor();
        $status = $supervisor->run(
            static fn (): AgentRunner => new ErrorAnswerRunner(new RunAnswer(
                true,
                'Engine finished!',
                's-1',
                limitClass: 'quota',
                errorClass: 'quota',
                errorText: 'You exceeded your quota.',
            )),
            'prompt',
            null,
            'error-run-signals',
            $this->root.'/run',
            10,
            static function (array $update): void {},
            static fn (): bool => false,
        );

        self::assertSame('failed', $status['phase']);
        self::assertSame('quota', $status['limit_class']);
        self::assertSame('quota', $status['error_class']);
        self::assertSame('You exceeded your quota.', $status['error_text']);
    }

    /**
     * A timeout (or any failure that produced no result) must clear the limit signals, so a merge into
     * the persisted job diagnostics cannot keep a stale classification from an earlier run — a later
     * timeout must not be misread as the earlier rate limit.
     */
    public function testATimeoutClearsTheLimitSignals(): void
    {
        $supervisor = new ProcessSupervisor();
        $status = $supervisor->run(
            static fn (): AgentRunner => new TimeoutRunner(),
            'prompt',
            null,
            'timeout-run',
            $this->root.'/run',
            10,
            static function (array $update): void {},
            static fn (): bool => false,
        );

        self::assertSame('failed', $status['phase']);
        self::assertArrayHasKey('limit_class', $status, 'A timeout status must carry an explicit null limit_class.');
        self::assertArrayHasKey('error_class', $status);
        self::assertArrayHasKey('error_text', $status);
        self::assertNull($status['limit_class']);
        self::assertNull($status['error_class']);
        self::assertNull($status['error_text']);
    }

    /**
     * Fork a group leader that setsid()s, spawns an exec'd member with the given environment, then
     * exits, leaving a headless group. Returns the leader pid, the member pid and the durable identity
     * captured while the leader was still alive.
     *
     * @param array<string, string> $memberEnv
     *
     * @return array{0: int, 1: string, 2: array<string, mixed>}
     */
    private function forkHeadlessGroup(string $runId, array $memberEnv): array
    {
        $go = $this->root.'/go';
        $memberFile = $this->root.'/member';
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            // Group leader: its own session + process group, then an exec'd member that outlives it.
            if (posix_setsid() === -1) {
                posix_kill(posix_getpid(), SIGKILL);
                exit(250);
            }
            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, '-r', 'usleep(5000000); exit(0);'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $this->root,
                $memberEnv,
            );
            if (!is_resource($proc)) {
                posix_kill(posix_getpid(), SIGKILL);
                exit(250);
            }
            file_put_contents($memberFile, (string) proc_get_status($proc)['pid']);
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $deadline = microtime(true) + 5;
            while (!file_exists($go) && microtime(true) < $deadline) {
                usleep(10_000);
            }
            posix_kill(posix_getpid(), SIGKILL);
            exit(250);
        }

        $deadline = microtime(true) + 5;
        $member = null;
        while (microtime(true) < $deadline) {
            $member = @file_get_contents($memberFile);
            if (is_string($member) && ctype_digit($member)) {
                break;
            }
            usleep(20_000);
        }
        self::assertIsString($member, 'The headless group member did not appear.');

        // Capture the durable identity while the leader is still alive, then let it exit so the group
        // survives only through its exec'd member (a headless group).
        $identity = ProcessSupervisor::identity($pid, $runId);
        file_put_contents($go, '1');
        pcntl_waitpid($pid, $status);

        return [$pid, $member, $identity];
    }

    private function groupAlive(int $pgid): bool
    {
        foreach (glob('/proc/[0-9]*') ?: [] as $path) {
            $pid = (int) basename($path);
            $stat = @file_get_contents($path.'/stat');
            if (!is_string($stat) || posix_getpgid($pid) !== $pgid) {
                continue;
            }
            $end = strrpos($stat, ')');
            $fields = $end === false ? [] : (preg_split('/\s+/', trim(substr($stat, $end + 1))) ?: []);
            if (($fields[0] ?? '') !== 'Z') {
                return true;
            }
        }

        return false;
    }
}
