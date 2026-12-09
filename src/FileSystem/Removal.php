<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\FileSystem;

/**
 * Removal of a file or a directory tree.
 *
 * A symlink is removed as a link, never followed: a run home holds symlinks into the user's Kimi
 * home (`credentials/`, `sessions/`, `oauth/`), and removing its target tree would delete the
 * login and the sessions of every topic.
 */
final class Removal
{
    public static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);

            return;
        }
        // scandir() needs both read and search permission. An unreadable entry (another user's
        // 0700 directory) must not raise a warning; @scandir() is not used because it would also
        // swallow EMFILE/EIO and hide a real descriptor leak or I/O fault.
        if (!is_readable($path) || !is_executable($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($path.'/'.$entry);
        }
        @rmdir($path);
    }

    private function __construct()
    {
    }
}
