<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\GitMetadataGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The decision of the coder `.git` metadata guard ({@see GitMetadataGuard}): a command that would
 * change the ownership or permissions of `.git` (or a path under it) is denied, an ordinary command —
 * including a chmod/chown/chgrp whose target lies outside `.git` — passes.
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
     * Positive control: each form below must be denied, and removing the guard (or its `.git`-path or
     * command detection) lets every one of them pass, so this test fails when the guard is removed.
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
}
