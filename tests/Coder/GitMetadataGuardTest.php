<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\GitMetadataGuard;
use GpsLab\WorkspaceAssistant\GitHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The decision of the coder `.git` metadata guard ({@see GitMetadataGuard}): a command that would
 * change the ownership or permissions of `.git` (or a path under it) is denied, an ordinary command —
 * including a chmod/chown/chgrp whose target lies outside `.git` — passes. The guard is also pinned
 * end-to-end through `bin/secret-guard-hook.php`, the hook every engine shell call reaches.
 */
#[CoversClass(GitMetadataGuard::class)]
final class GitMetadataGuardTest extends TestCase
{
    public function testChmodOnGitIsDenied(): void
    {
        self::assertNotNull(GitMetadataGuard::decide('chmod -R 777 .git/objects'));
    }

    public function testChownOnGitIsDenied(): void
    {
        self::assertNotNull(GitMetadataGuard::decide('chown -R coder:coder .git'));
    }

    public function testChgrpOnGitIsDenied(): void
    {
        self::assertNotNull(GitMetadataGuard::decide('chgrp -R coder-share .git/objects'));
    }

    public function testAnAbsoluteGitPathIsDenied(): void
    {
        self::assertNotNull(GitMetadataGuard::decide('chmod 644 /srv/repo/.git/config'));
    }

    public function testARelativeDotGitPathIsDenied(): void
    {
        self::assertNotNull(GitMetadataGuard::decide('chmod 700 ./.git'));
    }

    public function testTheDenyReasonNamesTheOperationAndScope(): void
    {
        $reason = GitMetadataGuard::decide('chmod 777 .git/objects');

        self::assertSame(GitMetadataGuard::DENY_REASON, $reason);
        self::assertStringContainsString('ownership or permissions', (string) $reason);
        self::assertStringContainsString('.git', (string) $reason);
    }

    public function testChmodOutsideGitIsAllowed(): void
    {
        self::assertNull(GitMetadataGuard::decide('chmod 755 vendor/bin/phpunit'));
    }

    public function testComposerInstallIsAllowed(): void
    {
        self::assertNull(GitMetadataGuard::decide('composer install --no-interaction --prefer-dist --no-progress --no-plugins --no-scripts'));
    }

    public function testAGitCommandIsAllowed(): void
    {
        self::assertNull(GitMetadataGuard::decide('git status --short && git diff --stat'));
    }

    public function testADirectoryNamedLikeABareRepositoryIsAllowed(): void
    {
        // `fixture.git` is a bare-repository directory name, not the `.git` path component.
        self::assertNull(GitMetadataGuard::decide('chmod 755 fixture.git'));
    }

    public function testGitignoreIsNotTheGitDirectory(): void
    {
        self::assertNull(GitMetadataGuard::decide('chmod 644 .gitignore'));
    }

    public function testACommandWithoutAMetadataCommandIsAllowed(): void
    {
        self::assertNull(GitMetadataGuard::decide('ls -la .git && grep -r x .git/config'));
    }

    public function testAnEmptyCommandPasses(): void
    {
        self::assertNull(GitMetadataGuard::decide(''));
    }

    /**
     * A commit message or grep pattern that merely mentions the words is not a command and is allowed:
     * the forbidden word is only matched in command position.
     */
    public function testACommitMessageMentioningBothWordsIsAllowed(): void
    {
        self::assertNull(GitMetadataGuard::decide('git commit -m "#360: forbid .git chown/chmod with a fail-closed guard"'));
    }

    public function testAChmodOutsideGitFollowedByAGitReadIsAllowed(): void
    {
        self::assertNull(GitMetadataGuard::decide('chmod +x bin/run.sh && cat .git/HEAD'));
    }

    public function testAGrepForChmodOverGitIsAllowed(): void
    {
        self::assertNull(GitMetadataGuard::decide('grep -rn chmod src/ .git/hooks'));
    }

    /** The hook every engine shell call reaches enforces the guard, not only the class itself. */
    public function testTheSecretGuardHookDeniesAGitOwnershipChange(): void
    {
        $result = $this->runHook('{"command":"chmod -R 777 .git/objects"}');

        self::assertSame(0, $result['code'], $result['stderr']);
        $deny = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('deny', $deny['hookSpecificOutput']['permissionDecision'] ?? null);
        self::assertSame(GitMetadataGuard::DENY_REASON, $deny['hookSpecificOutput']['permissionDecisionReason'] ?? null);
    }

    public function testTheSecretGuardHookLetsAnOrdinaryCommandPass(): void
    {
        $result = $this->runHook('{"command":"git status --short"}');

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    /**
     * Positive control: each form below must be denied, and removing the guard (or its `.git`-path or
     * command-position detection) lets every one of them pass, so this test fails when the guard is
     * removed.
     */
    public function testPositiveControlEveryOwnershipChangeOnGitIsDenied(): void
    {
        foreach ([
            'chmod 777 .git',
            'chmod -R 777 .git/objects',
            'chown coder .git/HEAD',
            'chgrp coder-share .git/config',
            'sudo chmod 777 .git/objects',
            '/bin/chmod 777 .git',
            'command chmod 777 .git',
        ] as $command) {
            self::assertNotNull(GitMetadataGuard::decide($command), $command.' must be denied.');
        }
    }

    /**
     * Runs `bin/secret-guard-hook.php` with the engine-neutral input on stdin and a clean, coder-style
     * environment, like the OpenCode plugin and the Claude PreToolUse hook do.
     *
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runHook(string $stdin): array
    {
        $env = getenv();
        foreach ([GitHooks::ENV_FILE_ENV, GitHooks::DIAGNOSIS_ENV] as $name) {
            unset($env[$name]);
        }
        $env[GitHooks::ENV_FILE_ENV] = $this->emptyEnv();

        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2).'/bin/secret-guard-hook.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($proc);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($proc);

        return ['code' => $code, 'stdout' => $out, 'stderr' => $err];
    }

    /** A minimal, empty env file so the secret scanner does not log a "not readable" line to stderr. */
    private function emptyEnv(): string
    {
        $path = sys_get_temp_dir().'/coder-git-guard-'.bin2hex(random_bytes(4)).'.env';
        file_put_contents($path, '');

        return $path;
    }
}
