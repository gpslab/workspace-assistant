<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Review;

/**
 * The standalone authenticated review marker.
 *
 * A manual Assistant review is accepted only when the review body carries exactly one marker of this
 * grammar, produced by the reviewer service user. The marker binds the review to the actual review run
 * id and the reviewed SHA, so a copied marker from another run or another commit is not accepted. The
 * marker is validated against the actual reviewer login by {@see ReviewTrust}; it is not a secret, but
 * a forgery without the reviewer identity is rejected.
 */
final readonly class ReviewMarker
{
    public const string MARKER_RE = '/<!--\s*openronin:review\s+run=(?<run>[A-Za-z0-9._-]+)\s+sha=(?<sha>[0-9a-f]{40})\s*-->/';
    public const string ANY_RE = '/<!--\s*openronin:review\b/';

    /** Produce the marker the review engine must put into the review body. */
    public static function produce(string $runId, string $sha): string
    {
        self::assertRunId($runId);
        self::assertSha($sha);

        return '<!-- openronin:review run='.$runId.' sha='.$sha.' -->';
    }

    /**
     * Parse the review body into the single bound marker. A body with no marker, with several markers
     * or with a malformed marker is not a review.
     *
     * @return array{run:string, sha:string}|null
     */
    public static function parse(string $body): ?array
    {
        if (preg_match_all(self::MARKER_RE, $body, $matches, PREG_SET_ORDER) !== 1) {
            return null;
        }
        if (preg_match_all(self::ANY_RE, $body, $unused) !== 1) {
            return null; // a stray, non-matching marker means the body is not a clean authenticated review
        }

        return ['run' => $matches[0]['run'], 'sha' => $matches[0]['sha']];
    }

    /**
     * Validate a review body against the expected run id and reviewed SHA. Returns null when the body
     * is a clean authenticated review of exactly that run and SHA, or a human-readable reason otherwise.
     */
    public static function validate(string $body, string $expectedRunId, string $expectedSha): ?string
    {
        self::assertRunId($expectedRunId);
        self::assertSha($expectedSha);
        $parsed = self::parse($body);
        if ($parsed === null) {
            return 'the review body carries no (or not exactly one) authenticated marker; publish the review with '.self::produce($expectedRunId, $expectedSha);
        }
        if (!hash_equals($expectedRunId, $parsed['run'])) {
            return "the review marker run '{$parsed['run']}' is not the expected run id '{$expectedRunId}'";
        }
        if (!hash_equals($expectedSha, $parsed['sha'])) {
            return "the review marker sha '{$parsed['sha']}' is not the reviewed SHA '{$expectedSha}'";
        }

        return null;
    }

    public static function assertRunId(string $runId): void
    {
        if (preg_match('/^[A-Za-z0-9._-]+$/', $runId) !== 1) {
            throw new \InvalidArgumentException("Invalid review run id '{$runId}'.");
        }
    }

    public static function assertSha(string $sha): void
    {
        if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
            throw new \InvalidArgumentException('A review marker sha must be a lowercase 40-hex SHA.');
        }
    }
}
