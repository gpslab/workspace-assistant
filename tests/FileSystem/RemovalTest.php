<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\FileSystem;

use GpsLab\WorkspaceAssistant\FileSystem\Removal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * {@see Removal} removes files and directory trees without following symlinks, and must never raise
 * a PHP warning against an unreadable entry (a foreign user's 0700 directory).
 */
#[CoversClass(Removal::class)]
final class RemovalTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/removal-'.uniqid('', true);
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testRemoveTreeRemovesANestedTree(): void
    {
        $dir = $this->root.'/a/b/c';
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/leaf.txt', 'x');

        Removal::removeTree($this->root.'/a');

        self::assertDirectoryDoesNotExist($this->root.'/a');
    }

    public function testRemoveTreeDoesNotFollowASymlink(): void
    {
        $target = $this->root.'/target';
        mkdir($target, 0700, true);
        file_put_contents($target.'/keep.txt', 'keep me');
        symlink($target, $this->root.'/link');

        Removal::removeTree($this->root.'/link');

        self::assertFileExists($target.'/keep.txt');
        self::assertFalse(is_link($this->root.'/link'));
    }

    /**
     * scandir() needs read and search permission, so a 0000 directory reproduces the warning even in
     * a same-user test (a 0700 dir would not). The guard must return before scandir(): no warning.
     * Under root (which bypasses DAC) the directory stays readable, so the check is skipped instead
     * of passing vacuously.
     */
    public function testRemoveTreeRaisesNoWarningOnAnUnreadableDirectory(): void
    {
        $dir = $this->root.'/locked';
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/secret.txt', 'x');
        chmod($dir, 0000);

        try {
            if (is_readable($dir)) {
                self::markTestSkipped('The process bypasses DAC (root): a 0000 directory is still readable.');
            }
            $warnings = $this->capturedWarnings(static function () use ($dir): void {
                Removal::removeTree($dir);
            });
        } finally {
            chmod($dir, 0700);
        }

        // The guard's @rmdir() of the empty-unreadable case is suppressed and may still be reported;
        // what the guard must prevent is the unsuppressed scandir() that would list an unreadable dir.
        $scandirWarnings = array_values(array_filter(
            $warnings,
            static fn (string $message): bool => str_contains($message, 'scandir'),
        ));
        self::assertSame([], $scandirWarnings);
    }

    /**
     * Collects every PHP warning (suppressed or not) raised while {@see $run} runs.
     *
     * @param \Closure(): void $run
     *
     * @return list<string>
     */
    private function capturedWarnings(\Closure $run): array
    {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $run();
        } finally {
            restore_error_handler();
        }

        return $warnings;
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removeTree($path.'/'.$entry);
        }
        @rmdir($path);
    }
}
