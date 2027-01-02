<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Coder\Review\ReviewMarker;
use GpsLab\WorkspaceAssistant\Codex\CodexJsonlParser;
use GpsLab\WorkspaceAssistant\Epic\ColdFindings;

/**
 * The review status check: a turn that worked on a PR without a formal
 * review status on the PR (`gh api repos/<o>/<r>/pulls/<N>/reviews -f commit_id=<SHA> -f event=…`,
 * see {@see ReviewCommitHook}) is not released — with a 🟢/🔴 verdict or without one.
 *
 * Why code rather than a prompt rule: the rule in the review role prompt lost three times in a row
 * to the habit of a warm session (the verdict in chat, remarks via
 * `gh pr comment`, no status). The check does not set the status itself — the model does,
 * since it has the context (PR number, review body); the check only keeps the
 * turn from ending without it. On Claude Code the bot attaches it as a Stop hook via `--settings`,
 * on a review-mode run that is not an epic review — an epic review's verdict and coverage are the
 * signal's job (see ClaudeRunner, JobRunner::launchJob), with the transcript as its input
 * (bin/review-stop-hook.php). On an engine with no hook to attach it to (OpenCode) the Bot runs the
 * same check after the run instead, on the neutral record of the finished turn
 * ({@see TurnRecord}, {@see JobRunner::repeatReviewRun()}); the "this turn is the repeat" flag, which
 * a Claude Code hook reads from `stop_hook_active`, is then the history of the run itself.
 *
 * Decisions per turn (decide() / decideTurn()):
 *  - pass    — the turn did no PR work (a retelling of an old verdict) /
 *              a status matching the verdict was set successfully / the reply has no
 *              verdict but a status was set during the turn;
 *  - block   — PR work without a status (with a verdict or without — a verdict in plain
 *              text instead of 🟢/🔴 does not release the hook either) or with the opposite
 *              status, first attempt: the model receives reason() and continues
 *              the turn. Cost: a reference question about a PR in review mode costs
 *              an extra round;
 *  - missing — a repeated entry (`stop_hook_active` on Claude Code, the run after the repeat on
 *              OpenCode) and the needed status is still absent: the turn is released (no loops) but
 *              a marker is left ({@see markMissing()}), and the bot
 *              appends a warning to the reply — the failure does not pass silently.
 *
 * Two cases legitimately end without a status and take this same path (block, then missing on the
 * repeated stop; decide() has no pass for them): a manual Approve whose PR head moved past the reviewed
 * commit, and a POST that GitHub rejected. The reason text names exactly these two.
 *
 * Cold reviewer findings (manual review): if the bot managed to collect
 * the findings, it passes the hook a list of ids ($ids). The status then counts
 * only when the body of the published review contains every id; otherwise the same block / missing.
 * The body is read from the publishing command itself: `-f`/`-F`/`--field`/`--raw-field body=…` of a
 * `gh api …/pulls/N/reviews` call (line continuations with `\` joined) or a heredoc; the legacy
 * `gh pr review --body "…"` is read too, but its `--body-file`/`-F` is not. A body read from a file
 * (`body=@file`, `--input`) is not seen. In an epic run $ids = null: there coverage is
 * checked by the signal (ColdFindings::check), a second check is not needed.
 *
 * GitLab (`FORGE=gitlab`): GitLab approvals carry no commit and there is no "request changes", so the
 * published verdict is a successful `glab mr note <N> -m "…"` whose inline body carries exactly one marker
 * `<!-- verdict:approve|changes sha=<40-hex> -->`. The marker is the source of truth; `glab mr approve` /
 * `glab mr revoke` are side effects and never count. Detection accepts the `gh` and the `glab` forms
 * whatever the forge; the forge (the `--forge=` argument of the hook script) only selects the reason text.
 * The marker's sha is checked for its form only (a literal of 40 hex digits); it is not compared with the
 * MR head, because the bot has no GitLab client yet.
 */
final class ReviewStatusHook
{
    public const string PASS = 'pass';
    public const string BLOCK = 'block';
    public const string MISSING = 'missing';

    public const string APPROVE = 'approve';
    public const string REQUEST_CHANGES = 'request_changes';

    /**
     * Environment variable: the review run id of the manual review that emits the authenticated
     * marker ({@see ReviewMarker}), `null`/unset otherwise (an epic review run keeps its own `epic:`
     * marker). The Stop hook and the Bot's post-run check read it to validate the marker.
     */
    public const string MARKER_RUN_ENV = 'WORKSPACE_ASSISTANT_REVIEW_MARKER_RUN_ID';

    /**
     * Hardcoded reason for a block when the reason texts cannot be loaded: the hook must not
     * fail open on that path.
     */
    public const string FALLBACK_REASON = 'Review-status check: this turn worked with a PR but the PR has no matching review state. Publish it now with `gh api repos/<owner>/<repo>/pulls/<N>/reviews -f commit_id=<SHA> -f event=APPROVE -f body=…` (🟢) or `-f event=REQUEST_CHANGES` (🔴), where <SHA> is the literal 40-hex commit you reviewed. The only legitimate reasons to leave no status: a manual Approve when the PR head no longer equals <SHA> (name the unreviewed commits in the reply), or a POST that GitHub rejected (say why; do not republish on another commit). Then repeat your full verdict reply as your final message, its first line starting with 🟢 or 🔴.';

    /** {@see FALLBACK_REASON} for `FORGE=gitlab`. */
    public const string FALLBACK_REASON_GITLAB = 'Review-status check: this turn worked with a merge request but it has no matching review verdict. Publish it now with `glab mr note <N> -m "…"` whose body carries exactly one marker `<!-- verdict:approve sha=<SHA> -->` (🟢) or `<!-- verdict:changes sha=<SHA> -->` (🔴), where <SHA> is the literal lowercase 40-hex commit you reviewed, plus the findings; `glab mr approve <N> -s <SHA>` (or `--sha <SHA>`) / `glab mr revoke <N>` alone are not a verdict. The only legitimate reasons to leave no verdict: a manual Approve when the MR head no longer equals <SHA> (name the unreviewed commits in the reply), or a note that GitLab rejected (say why; do not republish on another commit). Then repeat your full verdict reply as your final message, its first line starting with 🟢 or 🔴.';

    /** PR (MR) work during the turn — a sign that the verdict comes from a review, not a retelling. */
    private const string PR_ACTIVITY_RE = '/\bgh\s+(?:pr\s+(?:view|diff|checks|comment|review)\b|api\b[^\n]*\bpulls\b)|\bglab\s+(?:mr\s+(?:view|diff|note|approve|revoke|checkout)\b|api\b[^\n]*merge_requests)/';

    /** A GitLab note command (a segment from {@see PmGateHook::commands()}). */
    private const string GITLAB_NOTE_RE = '/^glab\s+mr\s+note\b/';

    /**
     * Any `verdict:` marker, valid or not; the valid one is {@see GITLAB_MARKER_RE}. Both hooks share the
     * grammar: {@see ReviewCommitHook} denies a note whose markers this hook would not count.
     */
    public const string GITLAB_MARKER_ANY_RE = '/<!--\s*verdict:/';
    public const string GITLAB_MARKER_RE = '/<!--\s*verdict:(?<state>approve|changes)\s+sha=(?<sha>[0-9a-f]{40})\s*-->/';

    /**
     * The command that sets the status: a POST to pulls/N/reviews with an event (the form
     * {@see ReviewCommitHook} allows; line continuations are joined by bashCalls()) or the legacy
     * `gh pr review … --approve/--request-changes`. The `state` group is which status exactly.
     */
    private const string STATUS_CMD_RE = '/(?:^|[;&|(\n]\s*)gh\s+pr\s+review\b[\s\S]*?(?<state>--approve|--request-changes|\s-a\b|\s-r\b)/';
    private const string STATUS_API_RE = '/(?:^|[;&|(\n]\s*)gh\s+api\b[^\n]*pulls\/\d+\/reviews\b[^\n]*\bevent=["\']?(?<state>APPROVE|REQUEST_CHANGES)/';

    /**
     * @param array<string, mixed>  $input           Stop hook stdin
     * @param list<string>          $transcriptLines JSONL transcript lines
     * @param list<string>|null     $ids             finding ids the review body must cover; null/[] — do not check
     * @param string                $markerRunId     the manual review run id the marker must carry; '' — do not check
     * @param array<string, string> $markerShas      reviewed commit per PR for the marker check
     */
    public static function decide(array $input, array $transcriptLines, ?array $ids = null, string $markerRunId = '', array $markerShas = []): string
    {
        return self::decideTurn(
            self::turnRecord($transcriptLines, self::replyOf($input)),
            ($input['stop_hook_active'] ?? false) === true,
            $ids,
            $markerRunId,
            $markerShas,
        );
    }

    /**
     * The same decision on the neutral record of a turn ({@see TurnRecord}): the Bot takes it after the
     * run on an engine that has no Stop hook to attach the check to (OpenCode).
     *
     * $repeated is what `stop_hook_active` is on Claude Code: this turn already ran once with this very
     * requirement, so a missing status is released (with a marker) instead of blocking it again.
     *
     * @param list<string>|null     $ids         finding ids the review body must cover; null/[] — do not check
     * @param string                $markerRunId the manual review run id the marker must carry; '' — do not check
     * @param array<string, string> $markerShas  reviewed commit per PR for the marker check
     */
    public static function decideTurn(TurnRecord $turn, bool $repeated, ?array $ids = null, string $markerRunId = '', array $markerShas = []): string
    {
        if (!self::hasPrActivity($turn)) {
            return self::PASS;
        }

        if (self::statusSatisfied($turn)) {
            $missing = $ids === null || $ids === [] ? [] : self::missingIdsIn($turn, $ids);
            $marker = self::markerError($turn, $markerRunId, $markerShas);

            return $missing === [] && $marker === null
                ? self::PASS
                : self::stopOrRelease($repeated);
        }

        return self::stopOrRelease($repeated);
    }

    private static function stopOrRelease(bool $repeated): string
    {
        return $repeated ? self::MISSING : self::BLOCK;
    }

    /**
     * The record of a turn of a Claude Code transcript ({@see TurnRecord::fromToolCalls()} is its
     * OpenCode counterpart): its Bash calls with the outcome of each (the `is_error` of the tool
     * result) and the final text.
     *
     * @param list<string> $transcriptLines
     * @param string       $finalText       the reply of the turn: `last_assistant_message` of the hook input
     */
    public static function turnRecord(array $transcriptLines, string $finalText = ''): TurnRecord
    {
        $turn = self::currentTurn($transcriptLines);
        $failed = self::failedToolUseIds($turn);
        $calls = [];
        foreach (self::bashCalls($turn) as $callId => $command) {
            $calls[] = [
                'command' => $command,
                'status' => isset($failed[$callId]) ? TurnRecord::STATUS_ERROR : TurnRecord::STATUS_COMPLETED,
            ];
        }

        return new TurnRecord($calls, $finalText);
    }

    /**
     * The record of a turn of a Codex `--json` run: the shell calls of the stream (the PR activity
     * and the review publication the check reads) and the final text carried by the hook input's
     * `last_assistant_message` (never Codex's `transcript_path`, a different internal schema).
     *
     * The parser reads the whole stream, so a continued turn — a blocked Stop hook that made Codex
     * answer again within the same `turn.started`/`turn.completed` pair — accumulates the shell
     * calls of both answers and the last answer's verdict: the continuation is not counted by the
     * `turn.started` events.
     *
     * @param list<string> $jsonLines the `codex exec --json` stdout lines of the run
     * @param string       $finalText the reply of the turn: `last_assistant_message` of the hook input
     */
    public static function codexTurnRecord(array $jsonLines, string $finalText = ''): TurnRecord
    {
        return TurnRecord::fromToolCalls(CodexJsonlParser::parse($jsonLines)->toolCalls, $finalText);
    }

    /**
     * The reply of the turn as the Stop hook input carries it; '' when it is absent or not a string.
     *
     * @param array<string, mixed> $input
     */
    public static function replyOf(array $input): string
    {
        $last = $input['last_assistant_message'] ?? null;

        return is_string($last) ? $last : '';
    }

    /**
     * The requirement text for the model when the decision is BLOCK: which status is needed and
     * what is wrong with the one that was set.
     *
     * @param array<string, mixed>  $input
     * @param list<string>          $transcriptLines
     * @param list<string>|null     $ids
     * @param array<string, string> $markerShas
     */
    public static function reason(array $input, array $transcriptLines, ?array $ids = null, string $forge = Config::FORGE_GITHUB, string $markerRunId = '', array $markerShas = []): string
    {
        return self::reasonForTurn(self::turnRecord($transcriptLines, self::replyOf($input)), $ids, $forge, $markerRunId, $markerShas);
    }

    /**
     * {@see reason()} on the neutral record of a turn: the text of a block on Claude Code and the text
     * of the repeat on OpenCode (the same requirement, said once more to a session that can act on it).
     *
     * @param list<string>|null     $ids
     * @param array<string, string> $markerShas
     */
    public static function reasonForTurn(TurnRecord $turn, ?array $ids = null, string $forge = Config::FORGE_GITHUB, string $markerRunId = '', array $markerShas = []): string
    {
        $gitlab = $forge === Config::FORGE_GITLAB;
        $steps = $gitlab ? 'review_status_reason_steps_gitlab' : 'review_status_reason_steps';
        if (self::statusSatisfied($turn)) {
            $marker = self::markerError($turn, $markerRunId, $markerShas);
            if ($marker !== null) {
                return PromptFiles::render('review_status_reason_marker', ['problem' => $marker]);
            }
            if ($ids !== null && $ids !== []) {
                $missing = self::missingIdsIn($turn, $ids);
                if ($missing !== []) {
                    return PromptFiles::render($gitlab ? 'review_status_reason_ids_gitlab' : 'review_status_reason_ids', ['ids' => implode(', ', $missing)]);
                }
            }
        }

        $verdict = self::verdict($turn->finalText);
        if ($verdict === null) {
            return PromptFiles::load('review_status_reason_no_verdict')."\n".PromptFiles::load($steps);
        }
        $actual = self::statusSet($turn);

        return PromptFiles::render('review_status_reason', [
            'verdict' => $verdict === self::APPROVE ? '🟢' : '🔴',
            'state' => $verdict === self::APPROVE ? 'Approve' : 'Request changes',
            'problem' => match ($actual) {
                null => 'no successful review publication happened in this turn, so the PR still has no review state.',
                default => 'the last state you set in this turn is the opposite one — replace it.',
            },
        ])."\n".PromptFiles::load($steps);
    }

    /**
     * {@see reason()}, but a failure to load the texts yields {@see FALLBACK_REASON}: a block
     * decision must not turn into a pass.
     *
     * @param array<string, mixed>               $input
     * @param list<string>                       $transcriptLines
     * @param list<string>|null                  $ids
     * @param (callable(\Throwable): mixed)|null $onError
     * @param array<string, string>              $markerShas
     */
    public static function reasonOrFallback(array $input, array $transcriptLines, ?array $ids = null, ?callable $onError = null, string $forge = Config::FORGE_GITHUB, string $markerRunId = '', array $markerShas = []): string
    {
        return self::reasonForTurnOrFallback(self::turnRecord($transcriptLines, self::replyOf($input)), $ids, $onError, $forge, $markerRunId, $markerShas);
    }

    /**
     * {@see reasonForTurn()}, but a failure to load the texts yields {@see FALLBACK_REASON}: a block
     * decision must not turn into a pass.
     *
     * @param list<string>|null                  $ids
     * @param (callable(\Throwable): mixed)|null $onError
     * @param array<string, string>              $markerShas
     */
    public static function reasonForTurnOrFallback(TurnRecord $turn, ?array $ids = null, ?callable $onError = null, string $forge = Config::FORGE_GITHUB, string $markerRunId = '', array $markerShas = []): string
    {
        try {
            return self::reasonForTurn($turn, $ids, $forge, $markerRunId, $markerShas);
        } catch (\Throwable $e) {
            if ($onError !== null) {
                $onError($e);
            }

            return $forge === Config::FORGE_GITLAB ? self::FALLBACK_REASON_GITLAB : self::FALLBACK_REASON;
        }
    }

    /**
     * The status in the turn already matches the verdict of its final text (or there is no verdict
     * and a status is set).
     */
    private static function statusSatisfied(TurnRecord $turn): bool
    {
        $verdict = self::verdict($turn->finalText);
        $status = self::statusSet($turn);

        return $verdict === null ? $status !== null : $status === $verdict;
    }

    /**
     * The marker of a turn released with a missing review status (decision MISSING): the status itself
     * is missing, or — when the status is set — the review body does not cover the finding ids. Either
     * becomes a warning in the reply of the run ({@see RunResult}); the Claude Code Stop hook script
     * and the Bot's post-run check leave the same marker, so both ends of a review run are reported
     * the same way.
     *
     * Without a state directory or a session id there is nowhere to leave it: the check then says
     * nothing, exactly as before this method existed.
     *
     * @param list<string>|null $ids finding ids the review body must cover; null/[] — do not check
     */
    public static function markMissing(string $stateDir, string $sessionId, TurnRecord $turn, ?array $ids, bool $unverified = false): void
    {
        if ($stateDir === '' || $sessionId === '') {
            return;
        }
        if (!$unverified && self::statusSatisfied($turn)) {
            self::writeIdsMarker($stateDir, $sessionId, self::missingIdsIn($turn, $ids ?? []));

            return;
        }
        $marker = self::markerPath($stateDir, $sessionId);
        @mkdir(dirname($marker), 0775, true);
        @file_put_contents($marker, $unverified ? 'unverified' : '');
    }

    /**
     * Ids of findings missing from the body of the published review: the union of the bodies of successful
     * review publications in the turn (GitHub honours the latest review, but the findings of one PR
     * the model may spread over reviews of different PRs).
     *
     * @param list<string> $transcriptLines
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public static function missingIds(array $transcriptLines, array $ids): array
    {
        return self::missingIdsIn(self::turnRecord($transcriptLines), $ids);
    }

    /**
     * {@see missingIds()} on the neutral record of a turn.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public static function missingIdsIn(TurnRecord $turn, array $ids): array
    {
        $body = '';
        foreach ($turn->successfulCommands() as $command) {
            $body .= "\n".self::reviewBody($command);
        }

        return self::missingInBody($body, $ids);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public static function missingInBody(string $body, array $ids): array
    {
        return array_values(array_filter($ids, static fn (string $id): bool => preg_match(
            '/(?<![A-Za-z0-9_-])'.preg_quote($id, '/').'(?![0-9])/',
            $body,
        ) !== 1));
    }

    /**
     * Prompt lines naming the authenticated review marker of a manual review run, one marker per
     * reviewed PR. Empty when there is no reviewed commit to bind the marker to (a PR the bot did not
     * recognise keeps the form-only SHA check and no marker). The marker is produced by
     * {@see ReviewMarker::produce()} with the actual run id and reviewed SHA.
     *
     * @param array<string, string> $shas reviewed commit per PR (`owner/repo#N` => SHA)
     *
     * @return list<string>
     */
    public static function markerPromptLines(string $runId, array $shas): array
    {
        $shas = ReviewCommitHook::normalize($shas);
        if ($shas === []) {
            return [];
        }
        ReviewMarker::assertRunId($runId);
        $lines = ['This run\'s authenticated review marker binds each review to this run and the reviewed commit. Put the marker for the PR you publish in its review body, exactly as listed (its sha is the same literal 40-hex commit as `commit_id`):'];
        foreach ($shas as $pr => $sha) {
            $lines[] = "- {$pr}: ".ReviewMarker::produce($runId, $sha);
        }

        return $lines;
    }

    /**
     * The authenticated-marker error of the review publications in the turn, or null when each published
     * review body carries exactly one marker bound to the run id and one of the reviewed SHAs. With no
     * marker run id or no recorded SHA the marker cannot be produced or checked, so it passes (the
     * commit hook is still the SHA guard).
     *
     * @param array<string, string> $shas reviewed commit per PR (`owner/repo#N` => SHA)
     */
    public static function markerError(TurnRecord $turn, string $runId, array $shas): ?string
    {
        if ($runId === '') {
            return null;
        }
        $shas = ReviewCommitHook::normalize($shas);
        if ($shas === []) {
            return null;
        }
        foreach (self::publicationBodies($turn) as $body) {
            $parsed = ReviewMarker::parse($body);
            if ($parsed === null) {
                return 'the review body carries no (or not exactly one) authenticated marker; publish the review with '.ReviewMarker::produce($runId, (string) reset($shas));
            }
            if (!hash_equals($runId, $parsed['run'])) {
                return "the review marker run '{$parsed['run']}' is not the expected run id '{$runId}'";
            }
            if (!in_array($parsed['sha'], $shas, true)) {
                return "the review marker sha '{$parsed['sha']}' is not a reviewed SHA of this run";
            }
        }

        return null;
    }

    /**
     * The bodies of the successful review publications in the turn: a `gh api …/reviews` POST with an
     * event, or a `glab mr note` whose `verdict:` marker sets a state. A review comment (`gh pr review
     * --comment`) sets no state and is not a publication.
     *
     * @return list<string>
     */
    private static function publicationBodies(TurnRecord $turn): array
    {
        $bodies = [];
        foreach ($turn->successfulCommands() as $command) {
            foreach (self::gitlabNotes($command) as $note) {
                if ($note['state'] !== null) {
                    $bodies[] = $note['body'];
                }
            }
            if (preg_match(self::STATUS_API_RE, $command) === 1) {
                $bodies[] = self::apiBody($command);
            }
        }

        return array_values(array_filter($bodies, static fn (string $b): bool => trim($b) !== ''));
    }

    /**
     * The review body of a publishing command: for `gh api …/reviews` the values of
     * `-f`/`-F`/`--field`/`--raw-field body=…` and heredocs; for `gh pr review` (including chains via
     * `&&`/`;`) the `--body`/`-b` values and heredocs. `gh pr review --body-file`/`-F` are not read.
     */
    private static function reviewBody(string $command): string
    {
        $notes = '';
        foreach (self::gitlabNotes($command) as $note) {
            if ($note['state'] !== null) {
                $notes .= "\n".$note['body'];
            }
        }
        if ($notes !== '') {
            return $notes;
        }
        if (preg_match(self::STATUS_API_RE, $command) === 1) {
            return self::apiBody($command);
        }
        $body = '';
        if (preg_match_all('/(?:^|[;&|(\n]\s*)gh\s+pr\s+review\b/', $command, $starts, PREG_OFFSET_CAPTURE) === 0) {
            return '';
        }
        foreach ($starts[0] as [, $offset]) {
            $rest = substr($command, $offset);
            if (preg_match_all('/(?<![\w-])(?:--body|-b)(?:=|\s+)(?:"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\')/s', $rest, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $hit) {
                    $body .= "\n".(($hit[1] ?? '') !== '' ? $hit[1] : ($hit[2] ?? ''));
                }
            }
            if (preg_match_all('/<<-?\s*([\'"]?)(\w+)\1[^\n]*\n(.*?)\n\s*\2(?=\s|\)|$)/s', $rest, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $hit) {
                    $body .= "\n".$hit[3];
                }
            }
        }

        return $body;
    }

    /**
     * The `glab mr note` commands of a Bash command: the inline body (`-m`/`--message` values and heredocs;
     * `-F`/body files are not read) and the verdict its marker sets — null when the marker is missing,
     * malformed (not a 40-hex sha) or repeated: more than one marker is not a verdict. Only the note's own
     * command is read, not commands chained after it.
     *
     * @return list<array{body: string, state: self::APPROVE|self::REQUEST_CHANGES|null}>
     */
    private static function gitlabNotes(string $command): array
    {
        $notes = [];
        // One command at a time: the body is read only from the `glab mr note` command itself, never from
        // a chained command after `;`, `&&` or `|`.
        foreach (PmGateHook::commands($command) as $segment) {
            if (preg_match(self::GITLAB_NOTE_RE, $segment) !== 1) {
                continue;
            }
            $body = self::gitlabNoteBody($segment);
            $state = null;
            if (preg_match_all(self::GITLAB_MARKER_ANY_RE, $body, $unused) === 1
                && preg_match_all(self::GITLAB_MARKER_RE, $body, $valid, PREG_SET_ORDER) === 1) {
                $state = $valid[0]['state'] === 'approve' ? self::APPROVE : self::REQUEST_CHANGES;
            }
            $notes[] = ['body' => $body, 'state' => $state];
        }

        return $notes;
    }

    /**
     * The body of one `glab mr note` command as the Stop hook reads it: the `-m`/`--message` values in
     * `"…"` or `'…'` and the heredocs. Anything else in the command is not part of the body.
     */
    public static function gitlabNoteBody(string $segment): string
    {
        return self::gitlabNoteParts($segment)['body'];
    }

    /**
     * The body of {@see gitlabNoteBody()} with where it came from: `values` are the byte ranges of the
     * recognised `-m`/`--message` values, `heredocs` the ranges and texts of the heredocs outside them.
     *
     * @return array{body: string, values: list<array{int, int}>, heredocs: list<array{int, int, string}>}
     */
    public static function gitlabNoteParts(string $segment): array
    {
        $body = '';
        $spans = [];
        $heredocs = [];
        if (preg_match_all('/(?<![\w-])(?:--message|-m)(?:=|\s+)(?:"(?<d>(?:\$\([^\n]*<<-?\s*([\'"]?)(?<t>\w+)\2[^\n]*\n.*?\n\s*\k<t>\s*\)|[^"\\\\]|\\\\.)*)"|\'(?<s>[^\']*)\')/s', $segment, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m as $hit) {
                $spans[] = [$hit[0][1], $hit[0][1] + strlen($hit[0][0])];
                $body .= "\n".(($hit['d'][0] ?? '') !== '' ? $hit['d'][0] : ($hit['s'][0] ?? ''));
            }
        }
        if (preg_match_all('/<<-?\s*([\'"]?)(\w+)\1[^\n]*\n(.*?)\n\s*\2(?=\s|\)|$)/s', $segment, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m as $hit) {
                // A heredoc inside a `-m "$(cat <<EOF …)"` value is already part of that value.
                $inside = array_filter($spans, static fn (array $span): bool => $hit[0][1] >= $span[0] && $hit[0][1] < $span[1]);
                if ($inside === []) {
                    $body .= "\n".$hit[3][0];
                    $heredocs[] = [$hit[0][1], $hit[0][1] + strlen($hit[0][0]), $hit[3][0]];
                }
            }
        }

        return ['body' => $body, 'values' => $spans, 'heredocs' => $heredocs];
    }

    /**
     * `body=` values of the fields of a `gh api` call and its heredocs (`body=@-`, or
     * `body="$(cat <<'EOF' …)"`).
     */
    private static function apiBody(string $command): string
    {
        $body = '';
        $re = '/(?<![\w-])(?:-f|-F|--field|--raw-field)(?:=|\s+)(?:"body=((?:[^"\\\\]|\\\\.)*)"|\'body=([^\']*)\'|body=(?:"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\'|(\S+)))/s';
        if (preg_match_all($re, $command, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $body .= "\n".implode('', array_slice($hit, 1));
            }
        }
        if (preg_match_all('/<<-?\s*([\'"]?)(\w+)\1[^\n]*\n(.*?)\n\s*\2(?=\s|\)|$)/s', $command, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $body .= "\n".$hit[3];
            }
        }

        return $body;
    }

    /**
     * The verdict — 🟢/🔴 at the start of one of the first three non-empty lines (after
     * markdown wrapping and a short prefix such as "Verdict:" / "PR 1004:").
     * The model does not keep to the verdict format strictly, so we look wider than
     * the first line; a false positive is damped by the check for PR work in the turn.
     *
     * A reply may contain both emoji (the verdict + a status as a separate item) —
     * the one that comes earlier decides.
     *
     * @return self::APPROVE|self::REQUEST_CHANGES|null
     */
    public static function verdict(string $text): ?string
    {
        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $text)),
            static fn (string $l): bool => $l !== '',
        ));

        foreach (array_slice($lines, 0, 3) as $line) {
            $head = mb_substr(ltrim($line, "*_#>`- \t"), 0, 30);
            $green = mb_strpos($head, '🟢');
            $red = mb_strpos($head, '🔴');
            if ($green === false && $red === false) {
                continue;
            }

            return $red === false || ($green !== false && $green < $red) ? self::APPROVE : self::REQUEST_CHANGES;
        }

        return null;
    }

    public static function isVerdict(string $text): bool
    {
        return self::verdict($text) !== null;
    }

    /**
     * Current turn entries: everything after the last real user
     * message. Not counted: tool_result (a content array), hook feedback
     * (isMeta) and task-notification of background tasks.
     *
     * @param list<string> $lines
     *
     * @return list<array<string, mixed>>
     */
    public static function currentTurn(array $lines): array
    {
        $turn = [];
        for ($i = count($lines) - 1; $i >= 0; --$i) {
            $entry = json_decode($lines[$i], true);
            if (!is_array($entry)) {
                continue;
            }
            if (self::isRealUserMessage($entry)) {
                break;
            }
            $turn[] = $entry;
        }

        return array_reverse($turn);
    }

    private static function hasPrActivity(TurnRecord $turn): bool
    {
        foreach ($turn->commands() as $command) {
            if (preg_match(self::PR_ACTIVITY_RE, $command) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The status that stands after the turn: the last successful call
     * (GitHub honours the latest review). Only a call that did not fail counts
     * ({@see TurnRecord::successfulCommands()}): an attempt that GitHub
     * rejected does not set a status.
     *
     * @return self::APPROVE|self::REQUEST_CHANGES|null
     */
    public static function statusSet(TurnRecord $turn, bool $unwrap = false): ?string
    {
        $status = null;
        foreach ($turn->successfulCommands() as $command) {
            foreach (self::gitlabNotes($command) as $note) {
                if ($note['state'] !== null) {
                    $status = $note['state'];
                }
            }
            foreach ($unwrap ? PmGateHook::commands($command) : [$command] as $segment) {
                if (preg_match(self::STATUS_CMD_RE, $segment, $m) === 1 || preg_match(self::STATUS_API_RE, $segment, $m) === 1) {
                    $status = in_array(trim($m['state']), ['--approve', '-a', 'APPROVE'], true)
                        ? self::APPROVE
                        : self::REQUEST_CHANGES;
                }
            }
        }

        return $status;
    }

    /**
     * @param list<array<string, mixed>> $turn
     *
     * @return array<string, string> tool_use id => Bash command
     */
    private static function bashCalls(array $turn): array
    {
        $calls = [];
        foreach ($turn as $entry) {
            if (($entry['type'] ?? null) !== 'assistant') {
                continue;
            }
            foreach (self::contentBlocks($entry) as $block) {
                if (($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === 'Bash') {
                    $command = $block['input']['command'] ?? null;
                    if (is_string($command)) {
                        // A command continued with `\` + newline is one line for the patterns.
                        $calls[(string) ($block['id'] ?? count($calls))] = str_replace(["\\\r\n", "\\\n"], ' ', $command);
                    }
                }
            }
        }

        return $calls;
    }

    /**
     * @param list<array<string, mixed>> $turn
     *
     * @return array<string, true>
     */
    private static function failedToolUseIds(array $turn): array
    {
        $failed = [];
        foreach ($turn as $entry) {
            if (($entry['type'] ?? null) !== 'user') {
                continue;
            }
            foreach (self::contentBlocks($entry) as $block) {
                if (($block['type'] ?? null) === 'tool_result' && ($block['is_error'] ?? false) === true) {
                    $failed[(string) ($block['tool_use_id'] ?? '')] = true;
                }
            }
        }

        return $failed;
    }

    /**
     * @param array<string, mixed> $entry
     */
    public static function isRealUserMessage(array $entry): bool
    {
        if (($entry['type'] ?? null) !== 'user' || ($entry['isMeta'] ?? false) === true) {
            return false;
        }
        $content = $entry['message']['content'] ?? null;

        return is_string($content) && !str_starts_with(ltrim($content), '<task-notification>');
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return list<array<string, mixed>>
     */
    private static function contentBlocks(array $entry): array
    {
        $content = $entry['message']['content'] ?? null;
        if (!is_array($content)) {
            return [];
        }

        return array_values(array_filter($content, 'is_array'));
    }

    /**
     * JSON for `claude --settings`: a Stop hook on bin/review-stop-hook.php of this
     * bot copy (path from __DIR__ — claude runs with the managed repository as cwd).
     */
    public static function settingsJson(string $stateDir, string $forge): string
    {
        // `--forge=` goes after the state directory ($argv[1] stays the state directory); the hook
        // does not load the config, and a missing or unknown value means github.
        $command = escapeshellarg(PHP_BINARY).' '
            .escapeshellarg(dirname(__DIR__).'/bin/review-stop-hook.php').' '
            .escapeshellarg($stateDir).' '
            .escapeshellarg('--forge='.$forge);

        return (string) json_encode(
            ['hooks' => ['Stop' => [['hooks' => [['type' => 'command', 'command' => $command]]]]]],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * The Stop hook command of a Codex review run: the same script as {@see settingsJson()}, but
     * pointed at the bot's captured `codex exec --json` stdout ($jsonStdoutPath) instead of Codex's
     * `transcript_path`. `--json-stdout=` is how the hook tells a Codex call from a Claude one: Codex
     * does not parse its own `transcript_path` (a different schema), so the turn record comes from
     * this file. The `hooks.json` wrapper that carries this command is rendered by
     * `CodexConfigRenderer::hooksJson()`.
     */
    public static function codexStopHookCommand(string $stateDir, string $forge, string $jsonStdoutPath): string
    {
        return escapeshellarg(PHP_BINARY).' '
            .escapeshellarg(dirname(__DIR__).'/bin/review-stop-hook.php').' '
            .escapeshellarg($stateDir).' '
            .escapeshellarg('--forge='.$forge).' '
            .escapeshellarg('--json-stdout='.$jsonStdoutPath);
    }

    public static function markerPath(string $stateDir, string $sessionId): string
    {
        return $stateDir.'/review-status-missing/'.preg_replace('/[^A-Za-z0-9-]/', '', $sessionId);
    }

    public static function idsMarkerPath(string $stateDir, string $sessionId): string
    {
        return $stateDir.'/review-ids-missing/'.preg_replace('/[^A-Za-z0-9-]/', '', $sessionId);
    }

    /**
     * Marker "the review body lacks finding ids": the content is ids, one per line.
     *
     * @param list<string> $missing
     */
    public static function writeIdsMarker(string $stateDir, string $sessionId, array $missing): void
    {
        $path = self::idsMarkerPath($stateDir, $sessionId);
        @mkdir(dirname($path), 0775, true);
        @file_put_contents($path, implode("\n", $missing));
    }

    /**
     * Missing ids from the session marker (the marker is deleted); null — no marker.
     *
     * @return list<string>|null
     */
    public static function consumeIdsMarker(string $stateDir, string $sessionId): ?array
    {
        $path = self::idsMarkerPath($stateDir, $sessionId);
        if (!is_file($path)) {
            return null;
        }
        $raw = (string) @file_get_contents($path);
        @unlink($path);

        return array_values(array_filter(explode("\n", $raw), static fn (string $l): bool => $l !== ''));
    }

    /** Whether there is a "status not set" marker for the session; the marker is deleted. */
    public static function consumeMarker(string $stateDir, string $sessionId, ?bool &$unverified = null): bool
    {
        $path = self::markerPath($stateDir, $sessionId);
        if (!is_file($path)) {
            return false;
        }
        $unverified = @file_get_contents($path) === 'unverified';
        @unlink($path);

        return true;
    }
}
