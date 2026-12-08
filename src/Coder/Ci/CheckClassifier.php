<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Ci;

/**
 * Pure, I/O-free classification of one non-green check of the current head.
 *
 * The rules below are evaluated in order and the first match wins. Green means `success`, `neutral`
 * or `skipped`; this class is never asked to classify a green check. The outcome `base_pending`
 * covers a base check that is queued/in-progress or otherwise ambiguous, which the controller turns
 * into a bounded wait and then `uncertain`.
 */
final class CheckClassifier
{
    public const string UNCERTAIN = 'uncertain';
    public const string INFRASTRUCTURE = 'infrastructure';
    public const string BASE_FAILURE = 'base_failure';
    public const string FLAKY = 'flaky';
    public const string REGRESSION = 'regression';
    public const string BASE_PENDING = 'base_pending';

    /** Conclusions that count as green. */
    public const array GREEN_CONCLUSIONS = ['success', 'neutral', 'skipped'];
    /** Conclusions that are immediately uncertain. */
    public const array UNCERTAIN_CONCLUSIONS = ['action_required', 'stale'];
    /**
     * Conclusions that are infrastructure failures regardless of annotations.
     *
     * `cancelled` is deliberately absent: it is a normal artifact of `concurrency: cancel-in-progress`
     * (or of a re-run), not a rerun-able failure, so it is never routed to `rerun-failed-jobs`.
     * `CiController::buildChecks()` drops a `cancelled` check whose identity is handled by a sibling —
     * a green `success` sibling, or a still queued/in-progress replacement run; a `cancelled` check
     * without either falls through to `uncertain` here.
     */
    public const array INFRASTRUCTURE_CONCLUSIONS = ['timed_out', 'startup_failure'];
    /** The fixed GitHub runner-loss annotation signatures (no generic disk/network messages). */
    public const array RUNNER_LOSS_SIGNATURES = [
        'runner lost communication',
        'runner received a shutdown signal',
        'hosted compute agent lost',
    ];

    /** The GitHub Actions app slug: its checks resolve their workflow name from a linked workflow run. */
    public const string ACTIONS_APP_SLUG = 'github-actions';

    public function isGreen(?string $conclusion): bool
    {
        return $conclusion !== null && in_array(strtolower($conclusion), self::GREEN_CONCLUSIONS, true);
    }

    /**
     * @param list<string>|null $annotations annotation messages; null when unreadable
     */
    public function classify(Check $check, ?BaseCheck $base, ?array $annotations): string
    {
        $conclusion = $check->conclusion === null ? null : strtolower($check->conclusion);

        // 1. Uncertain: unmapped/unknown conclusion, no resolvable identity, or unreadable data.
        if ($conclusion === null) {
            return self::UNCERTAIN;
        }
        if (in_array($conclusion, self::UNCERTAIN_CONCLUSIONS, true)) {
            return self::UNCERTAIN;
        }
        if ($conclusion !== 'failure' && !in_array($conclusion, self::INFRASTRUCTURE_CONCLUSIONS, true)) {
            return self::UNCERTAIN;
        }
        if ($check->name === '' || $check->appSlug === '') {
            return self::UNCERTAIN;
        }
        if ($check->appSlug === self::ACTIONS_APP_SLUG && ($check->workflowName === null || $check->workflowName === '')) {
            return self::UNCERTAIN;
        }
        if ($annotations === null) {
            return self::UNCERTAIN;
        }
        if ($check->workflowRunId !== null && $check->workflowRunStatus === null) {
            return self::UNCERTAIN;
        }

        // 2. Infrastructure: an infrastructure conclusion, or a failure with a runner-loss signature.
        if (in_array($conclusion, self::INFRASTRUCTURE_CONCLUSIONS, true)) {
            return self::INFRASTRUCTURE;
        }
        if ($this->hasRunnerLossSignature($annotations)) {
            return self::INFRASTRUCTURE;
        }

        // Rules 3-6 below only apply to a `failure` conclusion: infrastructure returned above and any
        // other conclusion was already ruled uncertain.
        if ($base !== null && $base->failed()) {
            return self::BASE_FAILURE;
        }
        if ($this->hasDifferentIdentityConclusion($check)) {
            return self::FLAKY;
        }
        if ($base === null || $this->isGreen($base->conclusion)) {
            return self::REGRESSION;
        }

        // Base pending or ambiguous (present, but neither green, failed nor absent).
        return self::BASE_PENDING;
    }

    /** @param list<string> $annotations */
    private function hasRunnerLossSignature(array $annotations): bool
    {
        foreach ($annotations as $message) {
            $lower = strtolower($message);
            foreach (self::RUNNER_LOSS_SIGNATURES as $signature) {
                if (str_contains($lower, $signature)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasDifferentIdentityConclusion(Check $check): bool
    {
        $current = strtolower((string) $check->conclusion);
        foreach ($check->identityConclusions as $other) {
            if ($other !== null && strtolower($other) !== $current) {
                return true;
            }
        }

        return false;
    }
}
