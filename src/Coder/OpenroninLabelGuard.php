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
 * `openronin:` as a label **write** — the `--add-label`/`--add-labels`/`--remove-label`/
 * `--remove-labels` flags, a `label create`, and a `gh api`/`glab api` POST or DELETE on a `…/labels`
 * endpoint.
 *
 * Read forms are never blocked: `gh issue list --label openronin:do-it`, a `labels=` query parameter
 * (`gh api repos/o/r/issues?labels=openronin:do-it`) and a GET of a `/labels` endpoint all pass. The
 * `gh`/`glab` word is matched only in command position (the first word of a simple command, after a
 * separator or a `sudo`/`command`/`env`/`xargs`/`-exec` prefix, optionally with a path prefix), exactly
 * like {@see GitMetadataGuard}, so a commit message, a PR body or an `echo` of a command is never
 * blocked. It is a text inspection, exactly like {@see \GpsLab\WorkspaceAssistant\SecretGuard}: a
 * command the guard can read is denied fail-closed, and a command that hides its label write through a
 * file, an indirection or a `rawurlencode`d `openronin%3A…` is the accepted cost.
 */
final class OpenroninLabelGuard
{
    /** What the model sees when the guard denies a command. */
    public const string DENY_REASON = 'The command was blocked: it would write the `openronin:` label with `gh`/`glab`. The `openronin:` label is reserved for the author and the epic orchestrator: never add, remove or create it from the engine\'s shell.';

    /** The forge CLIs the guard inspects; only these can write a label. */
    private const array FORBIDDEN = ['gh', 'glab'];

    /**
     * Words that introduce a command word, so a forbidden command may follow them (and a forbidden
     * command that follows them is still in command position).
     */
    private const array COMMAND_PREFIXES = ['sudo', 'command', 'env', 'xargs', '-exec'];

    /**
     * The label-write flags whose value (the next token, or the `=`-joined value) is checked for
     * `openronin:`. `--add-label` and `--add-labels` (and their `--remove-*` twins) are the flags of
     * `gh issue edit` / `gh pr edit` and the `glab` equivalents; `--label` (the read filter) is not
     * among them.
     */
    private const array LABEL_WRITE_FLAGS = ['--add-label', '--add-labels', '--remove-label', '--remove-labels'];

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

        // The start of a simple command is a command position; a prefix word re-opens one right after
        // itself. Every other token is an argument and never makes the next token a command.
        $expectCommand = true;
        foreach ($tokens as $index => $token) {
            if (!$expectCommand) {
                $expectCommand = in_array($token, self::COMMAND_PREFIXES, true);
                continue;
            }
            if (in_array(basename($token), self::FORBIDDEN, true)) {
                if (self::argumentsWriteOpenroninLabel(array_slice($tokens, $index + 1))) {
                    return true;
                }
            }
            $expectCommand = in_array($token, self::COMMAND_PREFIXES, true);
        }

        return false;
    }

    /**
     * True when the arguments of a `gh`/`glab` command (the tokens after the command word) write the
     * `openronin:` label: through a label-write flag, through `label create`, or through an `api`
     * POST/DELETE on a `…/labels` endpoint.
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
     * True when a label-write flag carries an `openronin:` value: `--add-label openronin:do-it` (the
     * value is the next token) or `--add-label=openronin:do-it` (the value follows the `=`).
     *
     * @param list<string> $arguments
     */
    private static function labelFlagWritesOpenronin(array $arguments): bool
    {
        foreach ($arguments as $index => $argument) {
            foreach (self::LABEL_WRITE_FLAGS as $flag) {
                if ($argument === $flag) {
                    if (self::carriesOpenronin($arguments[$index + 1] ?? '')) {
                        return true;
                    }
                } elseif (str_starts_with($argument, $flag.'=')) {
                    if (self::carriesOpenronin(substr($argument, strlen($flag) + 1))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * True when a `label create` names an `openronin:` label: the label name is the positional argument
     * right after the `label create` words.
     *
     * @param list<string> $arguments
     */
    private static function labelCreateWritesOpenronin(array $arguments): bool
    {
        if (($arguments[0] ?? null) !== 'label' || ($arguments[1] ?? null) !== 'create') {
            return false;
        }

        return self::carriesOpenronin(implode(' ', array_slice($arguments, 2)));
    }

    /**
     * True when an `api` call writes the `openronin:` label: a POST or DELETE on a `…/labels` endpoint
     * whose arguments carry `openronin:`. A GET of a `/labels` endpoint (or a `labels=` query) is a read
     * and is not refused.
     *
     * @param list<string> $arguments
     */
    private static function apiLabelWrite(array $arguments): bool
    {
        if (($arguments[0] ?? null) !== 'api') {
            return false;
        }
        $rest = array_slice($arguments, 1);
        if (!self::apiWritesLabels($rest)) {
            return false;
        }

        return self::carriesOpenronin(implode(' ', $rest));
    }

    /**
     * True when the `api` arguments are a write of a `…/labels` endpoint: the method is POST or DELETE
     * (the `-X`/`--method` flag, optionally `=`-joined or run together) and some argument is the
     * `…/labels` path. The `labels=` query of a GET is not a `/labels` path and is not matched.
     *
     * @param list<string> $arguments
     */
    private static function apiWritesLabels(array $arguments): bool
    {
        $text = implode(' ', $arguments);
        if (preg_match('/(?:^|\s)(?:-X|--method)(?:=|\s+)?(?:POST|DELETE)\b/i', $text) !== 1) {
            return false;
        }
        foreach ($arguments as $argument) {
            if (self::hasLabelsPath($argument)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the text is a `…/labels` endpoint path: the `/labels` component followed by `/`, `?` or
     * the end of the token. A `labels=` query parameter is not a `/labels` path and is not matched.
     */
    private static function hasLabelsPath(string $text): bool
    {
        return preg_match('#/labels(?:[/?]|$)#', $text) === 1;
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
