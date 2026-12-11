<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * Normalizes the signature of a `code`/`unknown` failure for the plateau rule.
 *
 * The signature is deliberately NOT the 6-class taxonomy: two attempts that share a class but fail a
 * different check (or carry a different error) have different signatures and keep retrying. It is also
 * deliberately deterministic — a local check failure contributes the failing check name plus its exit
 * code (for example `composer stan exit 1`), and every other failure contributes the failure class
 * plus the first line of the error text. It never uses the LLM's one-line diagnosis: two diagnosis
 * calls on the same failure almost never repeat the same wording, which would defeat the plateau.
 */
final class FailureSignature
{
    /** Extract `composer stan exit 1` from a `Local check failed: <argv> (exit <n>).` message. */
    public static function localCheck(string $errorText): ?string
    {
        if (preg_match('/Local check failed:\s*(.+?)\s*\(exit\s+(\d+)\)/i', $errorText, $match) === 1) {
            return self::normalize($match[1]).' exit '.$match[2];
        }

        return null;
    }

    /** Lower-case, collapse whitespace and strip trailing punctuation from one line. */
    public static function normalize(string $line): string
    {
        $line = trim($line);
        $line = mb_strtolower($line, 'UTF-8');
        $line = (string) preg_replace('/\s+/u', ' ', $line);

        return trim($line, " \t\n\r\0\x0B.,;:!?");
    }

    /** The normalized signature of one failure attempt. */
    public static function compute(string $errorText, ?string $failureClass): string
    {
        $local = self::localCheck($errorText);
        if ($local !== null) {
            return $local;
        }

        $class = self::normalize((string) $failureClass);
        $firstLine = self::firstLine($errorText);
        if ($class !== '' && $firstLine !== '') {
            return $class.' '.$firstLine;
        }
        if ($firstLine !== '') {
            return $firstLine;
        }

        return $class;
    }

    /** The first line of the error text, normalized (deterministic, unlike the LLM's paraphrase). */
    private static function firstLine(string $errorText): string
    {
        $lines = explode("\n", $errorText);

        return self::normalize($lines[0]);
    }
}
