<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\FileSystem;

/**
 * Removal of a file or a directory tree.
 *
 * A symlink is removed as a link, never followed: a run home holds symlinks into the user's login
 * home (Kimi's `credentials/`, `sessions/`, `oauth/`, Codex's `sessions/`), and removing their
 * target tree would delete the login and the sessions of every topic.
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
        //
        // Trade-off: a non-empty unreadable directory is left behind silently (it cannot be removed
        // without listing it, and a warning here would fail the run). An empty one is still removed:
        // rmdir() needs no permission on the directory itself, only on its parent.
        if (!is_readable($path) || !is_executable($path)) {
            @rmdir($path);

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
