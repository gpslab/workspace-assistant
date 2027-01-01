<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * The coder prompt for one GitHub issue, shared by standalone intake and epic dispatch so the format,
 * URL and limits cannot drift between the two entry points. `$url` is the issue's `html_url` when the
 * caller has it; null falls back to {@see self::canonicalUrl()}.
 */
final class IssuePrompt
{
    /** The canonical issue URL when no `html_url` is available. */
    public static function canonicalUrl(string $repository, int $number): string
    {
        return "https://github.com/{$repository}/issues/{$number}";
    }

    public static function format(string $repository, int $number, string $title, string $body, ?string $url = null): string
    {
        $url ??= self::canonicalUrl($repository, $number);

        return "Implement GitHub issue {$repository}#{$number}: {$title}\n\n{$body}\n\nIssue URL: {$url}\n"
            .'Work in the isolated local checkout. Do not push, open a pull request, mutate labels, or comment on GitHub.'."\n"
            .'Commit each change with the subject "#'.$number.': <short description of what this commit does>" (the issue number is '.$number.').';
    }
}
