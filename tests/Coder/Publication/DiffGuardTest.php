<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Process;
use GpsLab\WorkspaceAssistant\Coder\Publication\DiffGuard;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationRefused;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DiffGuard::class)]
final class DiffGuardTest extends TestCase
{
    private string $root;
    private string $worktree;
    private string $markers;
    private string $base;
    private string $head;
    private ?bool $fsmonitorInvokesHook = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-diffguard-'.uniqid('', true);
        $this->worktree = $this->root.'/worktree';
        $this->markers = $this->root.'/markers';
        mkdir($this->worktree, 0700, true);
        mkdir($this->markers, 0700, true);
        $this->git($this->worktree, ['init', '-q', '-b', 'master']);
        $this->git($this->worktree, ['config', 'user.name', 'Fixture']);
        $this->git($this->worktree, ['config', 'user.email', 'fixture@example.test']);
        file_put_contents($this->worktree.'/README.md', "base\n");
        $this->git($this->worktree, ['add', '-A']);
        $this->git($this->worktree, ['commit', '-q', '-m', 'Base']);
        $this->base = $this->git($this->worktree, ['rev-parse', 'HEAD']);
        file_put_contents($this->worktree.'/README.md', "base\nchange\n");
        $this->git($this->worktree, ['add', '-A']);
        $this->git($this->worktree, ['commit', '-q', '-m', 'Change']);
        $this->head = $this->git($this->worktree, ['rev-parse', 'HEAD']);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testValidateNeverRunsFsmonitor(): void
    {
        if (!$this->fsmonitorInvokesHook()) {
            self::markTestSkipped('This git does not invoke the external core.fsmonitor hook on this environment.');
        }
        $this->git($this->worktree, ['config', 'core.fsmonitor', 'echo x >> '.$this->markers.'/fsmonitor; exit 0']);

        $paths = (new DiffGuard())->validate($this->worktree, $this->base, $this->head);

        self::assertSame(['README.md'], $paths);
        self::assertFileDoesNotExist($this->markers.'/fsmonitor');
    }

    public function testValidateNeverRunsFilters(): void
    {
        $this->git($this->worktree, ['config', 'filter.poison.clean', 'echo x >> '.$this->markers.'/clean; cat']);
        // A tracked file mapped to the filter, touched so it is stat-dirty but content-identical,
        // makes `git status` run the clean filter to confirm the content did not change.
        file_put_contents($this->worktree.'/.git/info/attributes', "README.md filter=poison\n");
        touch($this->worktree.'/README.md');

        $paths = (new DiffGuard())->validate($this->worktree, $this->base, $this->head);

        self::assertSame(['README.md'], $paths);
        self::assertFileDoesNotExist($this->markers.'/clean');
    }

    public function testFsmonitorWouldRunWithoutNeutralization(): void
    {
        if (!$this->fsmonitorInvokesHook()) {
            self::markTestSkipped('This git does not invoke the external core.fsmonitor hook on this environment.');
        }
        // The probe is the real positive control: it already proved that this git invokes the hook for
        // this exact command, so this test can only pass or skip. It documents the trigger the diff
        // guard must neutralize, rather than adding independent evidence.
        $this->git($this->worktree, ['config', 'core.fsmonitor', 'echo x >> '.$this->markers.'/fsmonitor; exit 0']);

        // The exact status subcommand the diff guard runs triggers the planted fsmonitor.
        $result = Process::run(['git', 'status', '--porcelain'], $this->worktree, 30, $this->environment());
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertFileExists($this->markers.'/fsmonitor');
    }

    public function testCleanFilterWouldRunWithoutNeutralization(): void
    {
        $this->git($this->worktree, ['config', 'filter.poison.clean', 'echo x >> '.$this->markers.'/clean; cat']);
        file_put_contents($this->worktree.'/.git/info/attributes', "README.md filter=poison\n");
        touch($this->worktree.'/README.md');

        // The exact status subcommand the diff guard runs triggers the planted clean filter.
        $result = Process::run(['git', 'status', '--porcelain'], $this->worktree, 30, $this->environment());
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertFileExists($this->markers.'/clean');
    }

    public function testEnvDistTemplateIsNotProtected(): void
    {
        file_put_contents($this->worktree.'/.env.dist', "CODER_FOO=1\n");
        $this->git($this->worktree, ['add', '-A']);
        $this->git($this->worktree, ['commit', '-q', '-m', 'Add env.dist template']);

        $paths = (new DiffGuard())->validate($this->worktree, $this->base, $this->git($this->worktree, ['rev-parse', 'HEAD']));

        self::assertContains('.env.dist', $paths);
    }

    public function testDotEnvIsStillProtected(): void
    {
        file_put_contents($this->worktree.'/.env', "SECRET=1\n");
        $this->git($this->worktree, ['add', '-A']);
        $this->git($this->worktree, ['commit', '-q', '-m', 'Add .env']);

        try {
            (new DiffGuard())->validate($this->worktree, $this->base, $this->git($this->worktree, ['rev-parse', 'HEAD']));
            self::fail('A .env file must reject publication.');
        } catch (PublicationRefused $e) {
            self::assertSame(PublicationRefused::PROTECTED_PATH, $e->reason);
        }
    }

    public function testSecretEnvVariantIsStillProtected(): void
    {
        file_put_contents($this->worktree.'/.env.local', "SECRET=1\n");
        $this->git($this->worktree, ['add', '-A']);
        $this->git($this->worktree, ['commit', '-q', '-m', 'Add .env.local']);

        try {
            (new DiffGuard())->validate($this->worktree, $this->base, $this->git($this->worktree, ['rev-parse', 'HEAD']));
            self::fail('A secret env variant must reject publication.');
        } catch (PublicationRefused $e) {
            self::assertSame(PublicationRefused::PROTECTED_PATH, $e->reason);
        }
    }

    public function testOperatorProtectedPathStillAppliesToEnvDist(): void
    {
        file_put_contents($this->worktree.'/.env.dist', "CODER_FOO=1\n");
        $this->git($this->worktree, ['add', '-A']);
        $this->git($this->worktree, ['commit', '-q', '-m', 'Add env.dist template']);

        try {
            (new DiffGuard(['.env.dist']))->validate($this->worktree, $this->base, $this->git($this->worktree, ['rev-parse', 'HEAD']));
            self::fail('An operator-protected .env.dist must still reject publication.');
        } catch (PublicationRefused $e) {
            self::assertSame(PublicationRefused::PROTECTED_PATH, $e->reason);
        }
    }

    public function testTokenShapedSecretInEnvDistIsStillRefused(): void
    {
        file_put_contents($this->worktree.'/.env.dist', 'ghp_'.str_repeat('A', 36)."\n");
        $this->git($this->worktree, ['add', '-A']);
        $this->git($this->worktree, ['commit', '-q', '-m', 'Add token to env.dist']);

        try {
            (new DiffGuard())->validate($this->worktree, $this->base, $this->git($this->worktree, ['rev-parse', 'HEAD']));
            self::fail('A token-shaped secret in .env.dist must reject publication.');
        } catch (PublicationRefused $e) {
            self::assertSame(PublicationRefused::SECRET, $e->reason);
        }
    }

    /**
     * Detect at runtime whether this git invokes the external `core.fsmonitor` hook for the trigger the
     * fsmonitor tests use (`git status --porcelain`, the same command the diff guard runs). Whether the
     * hook is invoked is environment-dependent (git build / runner configuration), not a function of
     * the git version, so the fsmonitor tests probe it instead of guessing.
     */
    private function fsmonitorInvokesHook(): bool
    {
        if ($this->fsmonitorInvokesHook !== null) {
            return $this->fsmonitorInvokesHook;
        }
        $probe = $this->markers.'/fsmonitor-probe';
        $this->git($this->worktree, ['config', 'core.fsmonitor', 'echo x >> '.$probe.'; exit 0']);
        $result = Process::run(['git', 'status', '--porcelain'], $this->worktree, 30, $this->environment());
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        $this->fsmonitorInvokesHook = file_exists($probe);
        @unlink($probe);

        return $this->fsmonitorInvokesHook;
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        /** @var array<string, string> $environment */
        $environment = getenv();

        return $environment;
    }

    /** @param list<string> $args */
    private function git(string $cwd, array $args): string
    {
        $result = Process::run(['git', ...$args], $cwd, 30, $this->environment());
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);

        return trim($result['stdout']);
    }
}
