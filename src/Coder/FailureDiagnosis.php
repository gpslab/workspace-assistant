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
 *
 * `parse()` enforces the verdict/fix consistency the prompt asks for: a `not_retryable` verdict with a
 * non-empty `Fix` that is not a refusal placeholder is contradictory (a named code change is a fix by
 * definition), so it is re-classified to `retryable` and the raw verdict is preserved in
 * {@see Diagnosis::$originalVerdict}. The check is deterministic and fails closed toward retry.
 */
final class FailureDiagnosis
{
    /**
     * The `Fix` tokens that mean "no code change applies", so a `not_retryable` verdict with one of
     * them is not re-classified. A fix is a refusal when it equals a token or starts with one followed
     * by a non-alphanumeric character, so "none needed" and "escalate to the author" are refusals too.
     * The explicit "no change" tokens are what the prompt asks for; the action tokens (`escalate`,
     * `ask`, `wait`, `rotate`) name human/upstream handoffs the retry engine cannot perform, not code
     * changes. Matching is case-insensitive and ignores surrounding backticks/quotes and trailing
     * punctuation.
     *
     * @var list<string>
     */
    private const array REFUSAL_TOKENS = [
        'none',
        'n/a',
        'not applicable',
        'not needed',
        'not possible',
        'no code change',
        'no change',
        'no fix',
        'escalate',
        'ask',
        'wait',
        'rotate',
    ];

    /**
     * Single-character refusal placeholders matched exactly only, so a leading dash in an otherwise
     * concrete fix is not mistaken for a refusal.
     *
     * @var list<string>
     */
    private const array REFUSAL_EXACT = ['-', '—'];

    /** @param array<string, mixed> $diagnostics */
    public static function prompt(string $lastError, array $diagnostics): string
    {
        $json = (string) json_encode($diagnostics, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return "Diagnose why this coder run failed. Reply with exactly three lines and nothing else, in this form:\n"
            ."Reason: <one line, the root cause>\n"
            ."Verdict: retryable\n"
            ."Fix: <one line, what to change to fix it>\n\n"
            ."Use exactly `Verdict: retryable` or `Verdict: not_retryable` on the second line.\n"
            ."`Verdict: retryable` means a concrete code change can fix the failure.\n"
            ."`Verdict: not_retryable` means no code change can fix it (a human/design decision, an upstream issue, or an environmental problem).\n"
            ."`Fix` is a concrete code change, or `none` when no code change applies.\n"
            ."If you name a concrete code change in `Fix`, the verdict must be `retryable`.\n\n"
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

        // A `not_retryable` verdict that names a concrete code change is contradictory: the named
        // change is a fix, so the verdict must be `retryable`. Re-classify, preserving the raw
        // verdict, but only when the fix is non-empty and not an explicit "no code change" refusal.
        $originalVerdict = null;
        $fixHint = (string) $fix;
        if ($normalized === Diagnosis::NOT_RETRYABLE && trim($fixHint) !== '' && !self::isRefusalPlaceholder($fixHint)) {
            $originalVerdict = Diagnosis::NOT_RETRYABLE;
            $normalized = Diagnosis::RETRYABLE;
        }

        return new Diagnosis($reason, $normalized, $fixHint, $originalVerdict);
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

    private static function isRefusalPlaceholder(string $fix): bool
    {
        $normalized = self::normalizeFix($fix);
        if ($normalized === '') {
            return false;
        }
        if (in_array($normalized, self::REFUSAL_EXACT, true)) {
            return true;
        }
        foreach (self::REFUSAL_TOKENS as $token) {
            if (str_starts_with($normalized, $token)
                && (strlen($normalized) === strlen($token) || !ctype_alnum($normalized[strlen($token)]))
            ) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeFix(string $fix): string
    {
        $fix = trim($fix);
        // Strip surrounding quotes/backticks and trailing punctuation the same way normalizeVerdict()
        // strips the verdict, so `none`, "none", None. and N/A. all normalize to a bare token.
        $fix = trim($fix, " \t\n\r\0\x0B.,;:!?`'\"");
        $fix = trim($fix);

        return mb_strtolower($fix, 'UTF-8');
    }
}
