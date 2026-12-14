<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Review;

use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Store;

/**
 * Trusted @mention acknowledgement for one standalone coder pull request.
 *
 * A trusted commenter (the human author or an allowlisted trusted human) writes an issue comment
 * containing a word-bounded `@<coderLogin>` on the coder's pull request; the coder acknowledges the ping
 * with a single 👀 reaction and nothing else. It never executes the instruction in the comment and never
 * posts a text response. Only issue comments on a PR are read (`comments()`, never `reviews()` /
 * `reviewComments()`), so a comment on the author's issue without a PR is never reacted to.
 *
 * The reaction is durable and idempotent: a "comment reacted" marker keyed by the comment's immutable id
 * is written only after a successful POST, so a failure is retried on the next poll and a crash between
 * the POST and the marker is harmless (GitHub returns the already-existing reaction and the marker is
 * completed on the next poll). This is deliberately unlike the fire-and-forget `reactToIssue`.
 */
final readonly class MentionReactor
{
    /** @var \Closure():int */
    private \Closure $clock;

    /** @param \Closure():int|null $clock */
    public function __construct(
        private Store $store,
        private IdentityRouter $clients,
        private ReviewTrust $trust,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /**
     * React to unhandled trusted @mentions in the issue comments of one job's pull request. The job is a
     * `Store::reactionCandidates()` row, so its `pull_request_number` is already present.
     *
     * @param array<string, mixed> $job
     */
    public function react(array $job): void
    {
        $repository = (string) $job['repository'];
        $number = $job['pull_request_number'];
        if (!is_int($number)) {
            return;
        }
        $coderLogin = $this->trust->coderLogin();
        foreach ($this->clients->polling()->comments($repository, $number) as $comment) {
            $commentId = self::commentId($comment['id'] ?? null);
            $author = self::login($comment['user']['login'] ?? null);
            $body = self::text($comment['body'] ?? null);
            if ($commentId === null || $author === null || $body === null) {
                continue;
            }
            if (!self::mentions($body, $coderLogin) || !$this->trust->isTrustedCommenter($author)) {
                continue;
            }
            if ($this->store->commentReacted($repository, $commentId)) {
                continue;
            }
            // POST first; the durable marker is written only after a successful reaction, so a crash
            // between the two is reconciled (and deduplicated by GitHub) on the next poll.
            $this->clients->forAction(IdentityRouter::REACT)->reactToIssueComment($repository, $commentId);
            $this->store->markCommentReacted($repository, $commentId, $job['id'], ($this->clock)());
        }
    }

    /**
     * A case-insensitive, word-bounded `@<coderLogin>` mention: `@coderX` and `@coder-ops` are a
     * different login and are not a mention of `@coder`. GitHub logins may contain `-`, so both the
     * lookbehind and the lookahead exclude `\w` and `-`; `\b` alone would treat the hyphen as a boundary.
     */
    private static function mentions(string $body, string $coderLogin): bool
    {
        if ($coderLogin === '') {
            return false;
        }

        return preg_match('/(?<![\w-])@'.preg_quote($coderLogin, '/').'(?![\w-])/i', $body) === 1;
    }

    private static function commentId(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }

    private static function login(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
