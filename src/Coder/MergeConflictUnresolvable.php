<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * The engine's merge-conflict resolution is structurally unacceptable — a rebase/squash/reset (no merge
 * commit) or a merge that dropped one side. This is a deterministic topology violation, not a transient
 * git failure, so the worker escalates it to `awaiting_action` for a human decision instead of retrying
 * it (and instead of misreporting a transient fetch or rev-parse error as an unresolvable conflict).
 */
final class MergeConflictUnresolvable extends \RuntimeException
{
}
