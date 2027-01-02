<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/** Immutable dispatch pin, distinct from the evolving worktree base_head. */
final class EpicBase
{
    public static function valid(string $oid): bool
    {
        return preg_match('/^[0-9a-f]{40}$/D', $oid) === 1 && $oid !== str_repeat('0', 40);
    }

    /** @param \Closure():void $tick */
    public static function available(string $checkout, string $oid, int $seconds, \Closure $tick): bool
    {
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        $environment = ExecutionEnvironment::sanitize();
        $environment['GIT_NO_LAZY_FETCH'] = '1';
        do {
            $tick();
            $probe = Process::run(['git', 'cat-file', '-t', $oid], $checkout, min(5, $seconds), $environment, $tick);
            if ($probe['exit'] === 0 && trim($probe['stdout']) === 'commit') {
                return true;
            }
            usleep(250_000);
        } while (hrtime(true) < $deadline);
        $tick();

        return false;
    }
}
