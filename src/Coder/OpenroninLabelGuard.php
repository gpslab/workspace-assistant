<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Shell-command guard against writing the `openronin:` label from the engine's shell.
 *
 * The PM/chat mode runs `gh`/`glab` in the engine's shell, so it could set `openronin:do-it` on an
 * issue by itself — the signal that starts coding work, reserved for the human and the epic
 * orchestrator. Nothing in the engine's shell enforces that rule today, so the guard prevents the
 * command instead: it denies a `gh`/`glab` command (in command position) whose arguments carry
 * `openronin:` as a label **write**.
 *
 * The write forms are: the `--add-label`/`--add-labels`/`--remove-label`/`--remove-labels` flags of
 * `gh issue edit`/`gh pr edit`; `--label`/`-l` on a `create`/`update` (gh and glab both create with a
 * label, glab `update` also adds one) and glab `update`'s `--unlabel`/`-u`; a `label create`; and an
 * `api` call whose method is a write (anything but GET/HEAD, or an implicit POST from a field/input
 * flag) against a `…/labels` endpoint, or a PATCH of an `…/issues/N` / `…/merge_requests/N` whose
 * fields carry `openronin:`.
 *
 * Read forms are never blocked: `gh issue list --label openronin:do-it` (and `-l` on `list`), a
 * `labels=` query parameter (`gh api repos/o/r/issues?labels=openronin:do-it`) and a GET of a
 * `/labels` endpoint all pass. The `gh`/`glab` word is matched only in command position — the first
 * word of a simple command, after a separator, a `NAME=value` assignment or a `sudo`/`command`/`env`/
 * `xargs`/`-exec`/`timeout`/`nohup`/`time`/`nice`/`stdbuf` prefix (with `timeout` consuming its
 * duration argument) — optionally with a path prefix, so a commit message, a PR body or an `echo` of a
 * command is never blocked. It is a text inspection, exactly like
 * {@see \GpsLab\WorkspaceAssistant\SecretGuard}: a command the guard can read is denied fail-closed,
 * and a command that hides its label write through a file, an indirection or a `rawurlencode`d
 * `openronin%3A…` is the accepted cost.
 */
final class OpenroninLabelGuard
{
    /** What the model sees when the guard denies a command. */
    public const string DENY_REASON = 'The command was blocked: it would write the `openronin:` label with `gh`/`glab`. The `openronin:` label is reserved for the author and the epic orchestrator: never add, remove or create it from the engine\'s shell.';

    /** The forge CLIs the guard inspects; only these can write a label. */
    private const array FORBIDDEN = ['gh', 'glab'];

    /**
     * Words that introduce a command word, mapped to the number of following tokens they consume before
     * the command itself: `timeout` takes its duration argument, the rest take none. A `NAME=value`
     * assignment never consumes the command position (see {@see isAssignment()}).
     */
    private const array COMMAND_PREFIXES = [
        'sudo' => 0,
        'command' => 0,
        'env' => 0,
        'xargs' => 0,
        '-exec' => 0,
        'timeout' => 1,
        'nohup' => 0,
        'time' => 0,
        'nice' => 0,
        'stdbuf' => 0,
    ];

    /** Global flags (each with a value) that may precede the subcommand; skipped before matching it. */
    private const array GLOBAL_VALUE_FLAGS = ['-R', '--repo', '--hostname'];

    /**
     * Label-write flags checked on every subcommand: `--add-label`/`--add-labels`/`--remove-label`/
     * `--remove-labels` are the `gh issue edit`/`gh pr edit` flags, `--unlabel`/`-u` the glab `update`
     * remove flags. They never mean a read.
     */
    private const array LABEL_WRITE_FLAGS = ['--add-label', '--add-labels', '--remove-label', '--remove-labels', '--unlabel', '-u'];

    /**
     * The `--label`/`-l` flags, which are a label write on a `create`/`update` and a read filter on a
     * `list`, so they are checked only for the write verbs (see {@see LABEL_SELECT_WRITE_VERBS}).
     */
    private const array LABEL_SELECT_FLAGS = ['--label', '-l'];

    /** The subcommand verbs on which `--label`/`-l` writes the label (as opposed to filtering on `list`). */
    private const array LABEL_SELECT_WRITE_VERBS = ['create', 'update'];

    /**
     * The reason to deny a command, or null when it does not write the `openronin:` label.
     */
    public static function decide(string $command): ?string
    {
        foreach (self::simpleCommands($command) as $segment) {
            if (self::segmentWritesOpenroninLabel($segment)) {
                return self::DENY_REASON;
            }
        }

        return null;
    }

    /**
     * The simple commands of the shell line, split on `;`, `&&`, `||`, `|`, `&`, parentheses and
     * newlines. Each element is the span of text of one simple command (no separators).
     *
     * @return list<string>
     */
    private static function simpleCommands(string $command): array
    {
        $segments = preg_split('/(?:&&|\|\||[;|&()\n])/', $command);

        return $segments === false ? [] : $segments;
    }

    /**
     * True when the simple command invokes `gh` or `glab` in command position and that command's
     * arguments write the `openronin:` label.
     */
    private static function segmentWritesOpenroninLabel(string $segment): bool
    {
        $tokens = preg_split('/\s+/', trim($segment));
        if ($tokens === false) {
            return false;
        }
        $tokens = array_values(array_filter($tokens, static fn (string $token): bool => $token !== ''));

        // The start of a simple command is a command position. A `NAME=value` assignment keeps it a
        // command position; a prefix word re-opens one right after itself (skipping its own arguments);
        // every other token is an argument and never makes the next token a command.
        $expectCommand = true;
        $skip = 0;
        foreach ($tokens as $index => $token) {
            if ($skip > 0) {
                --$skip;
                continue;
            }
            if (!$expectCommand) {
                $expectCommand = array_key_exists($token, self::COMMAND_PREFIXES);
                if ($expectCommand) {
                    $skip = self::COMMAND_PREFIXES[$token];
                }
                continue;
            }
            if (self::isAssignment($token)) {
                continue;
            }
            if (in_array(basename($token), self::FORBIDDEN, true)) {
                if (self::argumentsWriteOpenroninLabel(array_slice($tokens, $index + 1))) {
                    return true;
                }
            }
            if (array_key_exists($token, self::COMMAND_PREFIXES)) {
                $skip = self::COMMAND_PREFIXES[$token];
            } else {
                $expectCommand = false;
            }
        }

        return false;
    }

    /**
     * True when the token is a `NAME=value` assignment, which occupies the command position without
     * being the command (a leading `GH_REPO=…` or an assignment after `env`).
     */
    private static function isAssignment(string $token): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $token) === 1;
    }

    /**
     * True when the arguments of a `gh`/`glab` command (the tokens after the command word) write the
     * `openronin:` label: through a label-write flag, through `label create`, or through an `api` write.
     *
     * @param list<string> $arguments
     */
    private static function argumentsWriteOpenroninLabel(array $arguments): bool
    {
        if ($arguments === []) {
            return false;
        }

        return self::labelFlagWritesOpenronin($arguments)
            || self::labelCreateWritesOpenronin($arguments)
            || self::apiLabelWrite($arguments);
    }

    /**
     * The arguments with leading global flags (`-R`/`--repo`/`--hostname`, each with its value) removed,
     * so the resource and subcommand words are the first remaining tokens.
     *
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    private static function subcommandArguments(array $arguments): array
    {
        $index = 0;
        $count = count($arguments);
        while ($index < $count) {
            $argument = $arguments[$index];
            if (in_array($argument, self::GLOBAL_VALUE_FLAGS, true)) {
                $index += 2;
                continue;
            }
            if (preg_match('/^(?:--repo|--hostname)=.+/', $argument) === 1
                || (str_starts_with($argument, '-R') && strlen($argument) > 2)) {
                ++$index;
                continue;
            }
            break;
        }

        return array_slice($arguments, $index);
    }

    /**
     * The subcommand verb (`edit`, `create`, `update`, `list`, …) after the leading global flags, or
     * null when there is none.
     *
     * @param list<string> $arguments
     */
    private static function subcommandVerb(array $arguments): ?string
    {
        $arguments = self::subcommandArguments($arguments);

        return $arguments[1] ?? null;
    }

    /**
     * True when a label-write flag carries an `openronin:` value, respecting the subcommand: the
     * always-write flags (`--add-label`, `--remove-label`, `--unlabel`, …) on any subcommand, and
     * `--label`/`-l` only on a `create`/`update`.
     *
     * @param list<string> $arguments
     */
    private static function labelFlagWritesOpenronin(array $arguments): bool
    {
        $selectIsWrite = in_array(self::subcommandVerb($arguments), self::LABEL_SELECT_WRITE_VERBS, true);
        foreach ($arguments as $index => $argument) {
            $next = $arguments[$index + 1] ?? null;
            foreach (self::LABEL_WRITE_FLAGS as $flag) {
                if (self::flagCarriesOpenronin($argument, $next, $flag)) {
                    return true;
                }
            }
            if ($selectIsWrite) {
                foreach (self::LABEL_SELECT_FLAGS as $flag) {
                    if (self::flagCarriesOpenronin($argument, $next, $flag)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * True when $argument is the flag $flag with an `openronin:` value: `--flag openronin:do-it` (the
     * value is the next token), `--flag=openronin:do-it` (the value follows the `=`), or a short flag
     * run together with its value (`-lopenronin:do-it`).
     */
    private static function flagCarriesOpenronin(string $argument, ?string $next, string $flag): bool
    {
        if ($argument === $flag) {
            return $next !== null && self::carriesOpenronin($next);
        }
        if (str_starts_with($argument, $flag.'=')) {
            return self::carriesOpenronin(substr($argument, strlen($flag) + 1));
        }
        if (strlen($flag) === 2 && $flag[0] === '-' && $flag[1] !== '-'
            && strlen($argument) > 2 && str_starts_with($argument, $flag)) {
            return self::carriesOpenronin(substr($argument, 2));
        }

        return false;
    }

    /**
     * True when a `label create` names an `openronin:` label: the label name is the positional argument
     * right after the `label create` words (after any leading global flags).
     *
     * @param list<string> $arguments
     */
    private static function labelCreateWritesOpenronin(array $arguments): bool
    {
        $arguments = self::subcommandArguments($arguments);
        if (($arguments[0] ?? null) !== 'label' || ($arguments[1] ?? null) !== 'create') {
            return false;
        }

        return self::carriesOpenronin(implode(' ', array_slice($arguments, 2)));
    }

    /**
     * True when an `api` call writes the `openronin:` label: a write method (anything but GET/HEAD, or
     * an implicit POST from a field/input flag) against a `…/labels` endpoint, or a PATCH of an
     * `…/issues/N` / `…/merge_requests/N` whose fields carry `openronin:`. A GET of a `/labels` endpoint
     * (or a `labels=` query) is a read and is not refused.
     *
     * @param list<string> $arguments
     */
    private static function apiLabelWrite(array $arguments): bool
    {
        $arguments = self::subcommandArguments($arguments);
        if (($arguments[0] ?? null) !== 'api') {
            return false;
        }
        $rest = array_slice($arguments, 1);
        if (!self::apiIsWrite($rest)) {
            return false;
        }
        if (self::apiHasLabelsPath($rest)) {
            return self::carriesOpenronin(implode(' ', $rest));
        }
        if (self::apiMethod($rest) === 'PATCH' && self::apiHasIssuePath($rest)) {
            return self::carriesOpenronin(implode(' ', $rest));
        }

        return false;
    }

    /**
     * True when an `api` request is a write: its method is anything but GET/HEAD, or no method is given
     * and a field/input flag (`-f`/`-F`/`--field`/`--raw-field`/`--input`) makes it an implicit POST.
     *
     * @param list<string> $arguments
     */
    private static function apiIsWrite(array $arguments): bool
    {
        $method = self::apiMethod($arguments);
        if ($method === null) {
            return self::apiHasFieldFlag($arguments);
        }

        return !in_array($method, ['GET', 'HEAD'], true);
    }

    /**
     * The method of an `api` call: `GET`, `POST`, … for a literal word, `''` for a non-literal one
     * (`"$M"`, `$(…)`), and null when no `-X`/`--method` flag is present. The last flag wins, like in gh
     * and glab.
     *
     * @param list<string> $arguments
     */
    private static function apiMethod(array $arguments): ?string
    {
        $method = null;
        foreach ($arguments as $index => $argument) {
            if ($argument === '-X' || $argument === '--method') {
                $method = self::literalMethod($arguments[$index + 1] ?? null);
            } elseif (str_starts_with($argument, '--method=')) {
                $method = self::literalMethod(substr($argument, strlen('--method=')));
            } elseif (str_starts_with($argument, '-X=')) {
                $method = self::literalMethod(substr($argument, strlen('-X=')));
            } elseif (str_starts_with($argument, '-X') && strlen($argument) > 2) {
                $method = self::literalMethod(substr($argument, strlen('-X')));
            }
        }

        return $method;
    }

    /** The upper-cased method word of a flag value, or `''` when it is missing or not a literal word. */
    private static function literalMethod(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        $value = trim($value, " \t'\"");

        return preg_match('/^[A-Za-z]+$/', $value) === 1 ? strtoupper($value) : '';
    }

    /**
     * True when an `api` call carries a field/input flag, which makes the request a POST when no method
     * flag overrides it.
     *
     * @param list<string> $arguments
     */
    private static function apiHasFieldFlag(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if (preg_match('/^(?:-f|-F|--field|--raw-field|--input)(?:=|$)/', $argument) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when an argument is a `…/labels` endpoint path: the `/labels` component followed by `/`, `?`
     * or the end of the token. A `labels=` query parameter is not a `/labels` path and is not matched.
     *
     * @param list<string> $arguments
     */
    private static function apiHasLabelsPath(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if (preg_match('#/labels(?:[/?]|$)#', $argument) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when an argument is an `…/issues/N` or `…/merge_requests/N` endpoint path, the write targets
     * of a PATCH whose fields can set the label set.
     *
     * @param list<string> $arguments
     */
    private static function apiHasIssuePath(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if (preg_match('#/(?:issues|merge_requests)/\d+(?:[?]|$)#', $argument) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the text names the `openronin:` label namespace, optionally with a tail
     * (`openronin:do-it`, `labels[]=openronin:do-it`). A longer name that merely contains the
     * characters (`notopenronin:do-it`, `x-openronin:do-it`) is a different label namespace and is
     * allowed.
     */
    private static function carriesOpenronin(string $text): bool
    {
        return preg_match('/(?:^|[^A-Za-z0-9_.-])openronin:/', $text) === 1;
    }
}
