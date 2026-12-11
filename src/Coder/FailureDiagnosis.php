<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/**
 * The single-shot LLM diagnosis pass for `code`/`unknown` failures.
 *
 * `prompt()` builds a short, deterministic instruction over the persisted `last_error` and the run
 * diagnostics; `parse()` turns the engine's one-shot answer into a {@see Diagnosis}. The engine call
 * itself is the caller's responsibility: the Worker runs it through the shared supervisor so a limit
 * hit during the diagnosis is re-classified and handled by the rule layer, never as a `code` retry.
 */
final class FailureDiagnosis
{
    /** @param array<string, mixed> $diagnostics */
    public static function prompt(string $lastError, array $diagnostics): string
    {
        $json = (string) json_encode($diagnostics, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return "Diagnose why this coder run failed. Reply with exactly three lines and nothing else, in this form:\n"
            ."Reason: <one line, the root cause>\n"
            ."Verdict: retryable\n"
            ."Fix: <one line, what to change to fix it>\n\n"
            ."Use exactly `Verdict: retryable` or `Verdict: not_retryable` on the second line.\n\n"
            ."Failure error:\n{$lastError}\n\n"
            ."Run diagnostics (JSON):\n{$json}\n";
    }

    /**
     * The prompt of a resumed run: the original goal plus the previous attempt's reason and fix hint,
     * so the retry is guided by the diagnosis instead of blindly repeating the same failure.
     */
    public static function retryPrompt(string $prompt, string $reason, string $fixHint): string
    {
        $context = 'Your previous attempt failed. Fix the failure and re-run every check before finishing.';
        if ($reason !== '') {
            $context .= "\nFailure reason: {$reason}";
        }
        if ($fixHint !== '') {
            $context .= "\nSuggested fix: {$fixHint}";
        }

        return trim($prompt)."\n\n".$context;
    }

    /** @return Diagnosis|null null when the answer is not a parseable diagnosis (fail closed). */
    public static function parse(string $answer): ?Diagnosis
    {
        $reason = self::line($answer, 'reason');
        $verdict = self::line($answer, 'verdict');
        $fix = self::line($answer, 'fix');

        if ($reason === null || $reason === '') {
            return null;
        }
        $normalized = self::normalizeVerdict((string) $verdict);
        if ($normalized === null) {
            return null;
        }

        return new Diagnosis($reason, $normalized, (string) $fix);
    }

    private static function line(string $answer, string $key): ?string
    {
        $pattern = '/^\s*'.preg_quote($key, '/').'\s*:\s*(.+?)\s*$/mi';
        if (preg_match($pattern, $answer, $match) === 1) {
            return trim($match[1]);
        }

        return null;
    }

    private static function normalizeVerdict(string $verdict): ?string
    {
        $verdict = preg_replace('/[\s_-]+/', '_', mb_strtolower(trim($verdict), 'UTF-8'));
        $verdict = trim((string) $verdict, " \t\n\r\0\x0B.,;:!?");

        return match ($verdict) {
            'not_retryable' => Diagnosis::NOT_RETRYABLE,
            'retryable' => Diagnosis::RETRYABLE,
            default => null,
        };
    }
}
