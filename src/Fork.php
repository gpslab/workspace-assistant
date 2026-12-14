<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

/**
 * The `fork` prompt contract, parsed deterministically: the fenced `fork` block a PM reply appends
 * when the author must pick one option, and the `fork:<thread_id>:<label>` callback_data of the
 * inline buttons built from it. Pure: no I/O, no state.
 */
final class Fork
{
    /**
     * The single `fork` block of a reply: the visible text with the block stripped and the option
     * labels (one per line, trimmed, empty lines dropped). Null when the text has zero such blocks
     * or more than one — the caller then sends the text as-is with no keyboard.
     *
     * @return array{text: string, labels: list<string>}|null
     */
    public static function parseBlock(string $text): ?array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        $count = preg_match_all('/^```fork[ \t]*\n(.*?)^```[ \t]*$/ms', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($count !== 1) {
            return null;
        }

        $labels = [];
        foreach (explode("\n", $matches[1][0][0]) as $line) {
            $label = trim($line);
            if ($label !== '') {
                $labels[] = $label;
            }
        }

        $offset = $matches[0][0][1];
        $length = strlen($matches[0][0][0]);
        $stripped = rtrim(substr($text, 0, $offset).substr($text, $offset + $length));

        return ['text' => $stripped, 'labels' => $labels];
    }

    /**
     * The callback_data of a fork button: 'fork:<thread_id>:<label>'. The label is the remainder
     * after the first two colons and may itself contain colons. Null on a malformed value.
     *
     * @return array{thread_id: int, label: string}|null
     */
    public static function parseCallbackData(string $data): ?array
    {
        if (!str_starts_with($data, 'fork:')) {
            return null;
        }

        $rest = substr($data, strlen('fork:'));
        $colon = strpos($rest, ':');
        if ($colon === false) {
            return null;
        }

        $threadIdRaw = substr($rest, 0, $colon);
        $label = substr($rest, $colon + 1);
        if (!ctype_digit($threadIdRaw) || $label === '') {
            return null;
        }

        return ['thread_id' => (int) $threadIdRaw, 'label' => $label];
    }
}
