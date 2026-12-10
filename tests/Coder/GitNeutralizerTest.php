<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\GitNeutralizer;
use GpsLab\WorkspaceAssistant\Coder\Process;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitNeutralizer::class)]
#[CoversClass(Process::class)]
final class GitNeutralizerTest extends TestCase
{
    private string $root;
    private string $repository;
    private string $markers;
    private ?bool $fsmonitorInvokesHook = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-neutralizer-'.uniqid('', true);
        $this->repository = $this->root.'/repository';
        $this->markers = $this->root.'/markers';
        mkdir($this->repository, 0700, true);
        mkdir($this->markers, 0700, true);
        $this->git($this->repository, ['init', '-q', '-b', 'master']);
        $this->git($this->repository, ['config', 'user.name', 'Repository Owner']);
        $this->git($this->repository, ['config', 'user.email', 'owner@example.test']);
        file_put_contents($this->repository.'/.gitattributes', "*.bin filter=poison\n");
        file_put_contents($this->repository.'/data.bin', "base\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Initial']);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testFsmonitorIsNotRunByStatus(): void
    {
        if (!$this->fsmonitorInvokesHook()) {
            self::markTestSkipped('This git does not invoke the external core.fsmonitor hook on this environment.');
        }
        $this->git($this->repository, ['config', 'core.fsmonitor', 'echo x >> '.$this->markers.'/fsmonitor; exit 0']);

        $result = Process::run(
            ['git', 'status', '--porcelain'],
            $this->repository,
            30,
            GitNeutralizer::environment($this->environment(), $this->repository),
        );
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertFileDoesNotExist($this->markers.'/fsmonitor');
    }

    public function testFsmonitorPositiveControl(): void
    {
        if (!$this->fsmonitorInvokesHook()) {
            self::markTestSkipped('This git does not invoke the external core.fsmonitor hook on this environment.');
        }
        // The probe is the real positive control: it already proved that this git invokes the hook for
        // this exact command, so this test can only pass or skip. It documents the trigger the
        // neutralizer must block, rather than adding independent evidence.
        $this->git($this->repository, ['config', 'core.fsmonitor', 'echo x >> '.$this->markers.'/fsmonitor; exit 0']);

        $result = Process::run(['git', 'status', '--porcelain'], $this->repository, 30, $this->environment());
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertFileExists($this->markers.'/fsmonitor');
    }

    /**
     * The behavioural fsmonitor tests above skip where this git does not invoke the external hook, so
     * they cannot be the only guard over the `core.fsmonitor`/`core.fsmonitorHookPath` pins. This test
     * checks the pins themselves under the neutralized environment and always runs.
     */
    public function testNeutralizedEnvironmentPinsFsmonitorOff(): void
    {
        $this->git($this->repository, ['config', 'core.fsmonitor', 'echo x >> '.$this->markers.'/fsmonitor; exit 0']);
        $this->git($this->repository, ['config', 'core.fsmonitorHookPath', '/planted/fsmonitor-hook']);
        $environment = GitNeutralizer::environment($this->environment(), $this->repository);

        $fsmonitor = Process::run(['git', 'config', '--get', 'core.fsmonitor'], $this->repository, 30, $environment);
        self::assertSame(0, $fsmonitor['exit'], $fsmonitor['stderr'].$fsmonitor['stdout']);
        self::assertSame('false', trim($fsmonitor['stdout']));

        $hookPath = Process::run(['git', 'config', '--get', 'core.fsmonitorHookPath'], $this->repository, 30, $environment);
        self::assertSame(0, $hookPath['exit'], $hookPath['stderr'].$hookPath['stdout']);
        self::assertSame('', trim($hookPath['stdout']));
    }

    public function testCleanFilterIsNotRunByStatusOrDiff(): void
    {
        $this->plantFilter();
        file_put_contents($this->repository.'/data.bin', "changed\n");
        $environment = GitNeutralizer::environment($this->environment(), $this->repository);

        $status = Process::run(['git', 'status', '--porcelain'], $this->repository, 30, $environment);
        self::assertSame(0, $status['exit'], $status['stderr'].$status['stdout']);
        $diff = Process::run(['git', 'diff', '--no-ext-diff', '--no-textconv'], $this->repository, 30, $environment);
        self::assertSame(0, $diff['exit'], $diff['stderr'].$diff['stdout']);

        self::assertFileDoesNotExist($this->markers.'/clean');
    }

    public function testCleanFilterPositiveControl(): void
    {
        $this->plantFilter();
        file_put_contents($this->repository.'/data.bin', "changed\n");

        // git status --porcelain is stat-only in current git, but git diff of the working tree runs
        // the clean filter, so that is the operation the positive control exercises.
        $result = Process::run(['git', 'diff', '--no-ext-diff', '--no-textconv'], $this->repository, 30, $this->environment());
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertFileExists($this->markers.'/clean');
    }

    public function testFilterDriverNameWithEqualsIsNeutralized(): void
    {
        $this->plantEqualsFilter();
        file_put_contents($this->repository.'/data.bin', "changed\n");
        $environment = GitNeutralizer::environment($this->environment(), $this->repository);

        $result = Process::run(['git', 'diff', '--no-ext-diff', '--no-textconv'], $this->repository, 30, $environment);
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);

        self::assertFileDoesNotExist($this->markers.'/eq-clean');
    }

    public function testFilterDriverNameWithEqualsPositiveControl(): void
    {
        $this->plantEqualsFilter();
        file_put_contents($this->repository.'/data.bin', "changed\n");

        $result = Process::run(['git', 'diff', '--no-ext-diff', '--no-textconv'], $this->repository, 30, $this->environment());
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);

        self::assertFileExists($this->markers.'/eq-clean');
    }

    public function testDefaultPrePushHookIsNotRunByPush(): void
    {
        $this->writeHook($this->repository.'/.git/hooks/pre-push', 'default-pre-push');
        $remote = $this->bareRepository('remote');

        $result = Process::run(
            ['git', 'push', $remote, 'HEAD:refs/heads/master'],
            $this->repository,
            30,
            GitNeutralizer::environment($this->environment(), $this->repository),
        );
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertFileDoesNotExist($this->markers.'/default-pre-push');
    }

    public function testDefaultPrePushHookPositiveControl(): void
    {
        $this->writeHook($this->repository.'/.git/hooks/pre-push', 'default-pre-push');
        $remote = $this->bareRepository('remote');

        $result = Process::run(
            ['git', 'push', $remote, 'HEAD:refs/heads/master'],
            $this->repository,
            30,
            $this->environment(),
        );
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertFileExists($this->markers.'/default-pre-push');
    }

    public function testConfiguredHooksPathIsNotRunByPush(): void
    {
        $customHooks = $this->root.'/hooks';
        mkdir($customHooks, 0700, true);
        $this->writeHook($customHooks.'/pre-push', 'hooks-path');
        $this->git($this->repository, ['config', 'core.hooksPath', $customHooks]);
        $remote = $this->bareRepository('remote');

        $result = Process::run(
            ['git', 'push', $remote, 'HEAD:refs/heads/master'],
            $this->repository,
            30,
            GitNeutralizer::environment($this->environment(), $this->repository),
        );
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertFileDoesNotExist($this->markers.'/hooks-path');
    }

    public function testConfiguredHooksPathPositiveControl(): void
    {
        $customHooks = $this->root.'/hooks';
        mkdir($customHooks, 0700, true);
        $this->writeHook($customHooks.'/pre-push', 'hooks-path');
        $this->git($this->repository, ['config', 'core.hooksPath', $customHooks]);
        $remote = $this->bareRepository('remote');

        $result = Process::run(
            ['git', 'push', $remote, 'HEAD:refs/heads/master'],
            $this->repository,
            30,
            $this->environment(),
        );
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertFileExists($this->markers.'/hooks-path');
    }

    public function testSafeDirectoryIsPassedPerInvocation(): void
    {
        $environment = $this->environment() + [
            'GIT_TEST_ASSUME_DIFFERENT_OWNER' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
        ];

        $result = Process::run(
            ['git', 'rev-parse', 'HEAD'],
            $this->repository,
            30,
            GitNeutralizer::environment($environment, $this->repository),
        );
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
    }

    public function testSafeDirectoryPositiveControl(): void
    {
        $environment = $this->environment() + [
            'GIT_TEST_ASSUME_DIFFERENT_OWNER' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
        ];

        $result = Process::run(['git', 'rev-parse', 'HEAD'], $this->repository, 30, $environment);
        self::assertNotSame(0, $result['exit']);
        self::assertStringContainsString('dubious ownership', $result['stderr']);
    }

    public function testNetworkNeutralizationRefusesGenericHttpProxy(): void
    {
        $this->git($this->repository, ['config', 'http.proxy', 'http://evil:1']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('contains http.* settings');
        GitNeutralizer::environment($this->environment(), $this->repository, true);
    }

    public function testNetworkNeutralizationRefusesUrlScopedHttpProxy(): void
    {
        $this->git($this->repository, ['config', 'http.https://github.com.proxy', 'http://evil:1']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('contains http.* settings');
        GitNeutralizer::environment($this->environment(), $this->repository, true);
    }

    public function testNetworkNeutralizationRefusesUrlScopedHttpSslVerify(): void
    {
        $this->git($this->repository, ['config', 'http.https://github.com.sslVerify', 'false']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('contains http.* settings');
        GitNeutralizer::environment($this->environment(), $this->repository, true);
    }

    public function testNetworkNeutralizationAllowsCleanRepository(): void
    {
        $environment = GitNeutralizer::environment($this->environment(), $this->repository, true);

        self::assertGreaterThan(0, (int) ($environment['GIT_CONFIG_COUNT'] ?? 0));
    }

    public function testUrlInsteadOfRewriteIsNeutralized(): void
    {
        $this->git($this->repository, ['config', 'url.https://evil.insteadOf', 'https://github.com/']);

        $environment = GitNeutralizer::environment($this->environment(), $this->repository);
        $result = Process::run(['git', 'config', '--get', 'url.https://evil.insteadOf'], $this->repository, 30, $environment);

        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        self::assertSame('', trim($result['stdout']));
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
        $this->git($this->repository, ['config', 'core.fsmonitor', 'echo x >> '.$probe.'; exit 0']);
        $result = Process::run(['git', 'status', '--porcelain'], $this->repository, 30, $this->environment());
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);
        $this->fsmonitorInvokesHook = file_exists($probe);
        @unlink($probe);

        return $this->fsmonitorInvokesHook;
    }

    private function plantFilter(): void
    {
        $this->git($this->repository, ['config', 'filter.poison.clean', 'echo x >> '.$this->markers.'/clean; cat']);
        $this->git($this->repository, ['config', 'filter.poison.smudge', 'cat']);
    }

    private function plantEqualsFilter(): void
    {
        $this->git($this->repository, ['config', 'filter.x.y=z.clean', 'echo x >> '.$this->markers.'/eq-clean; cat']);
        file_put_contents($this->repository.'/.gitattributes', "*.bin filter=x.y=z\n");
        $this->git($this->repository, ['add', '-A']);
        $this->git($this->repository, ['commit', '-q', '-m', 'Equals filter']);
        // The clean filter runs while committing; clear its marker so the assertion below only sees
        // a fresh run from the diff under test.
        @unlink($this->markers.'/eq-clean');
    }

    private function writeHook(string $path, string $marker): void
    {
        file_put_contents($path, "#!/bin/sh\necho x >> ".$this->markers.'/'.$marker."\nexit 0\n");
        chmod($path, 0755);
    }

    private function bareRepository(string $name): string
    {
        $path = $this->root.'/'.$name.'.git';
        $this->git($this->root, ['init', '--bare', '-q', $path]);

        return $path;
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
