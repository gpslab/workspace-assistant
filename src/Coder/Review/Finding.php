<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Review;

/**
 * One immutable standalone review finding.
 *
 * A finding's identity is its immutable id — `source_type:source_id` — derived from the GitHub object
 * that published it (a review, an inline review comment or a plain comment). Positional `C1…CN`
 * aliases belong to the epic cold-review flow ({@see \GpsLab\WorkspaceAssistant\Epic\ColdFindings})
 * and are never standalone identity: deduplication and coder responses reference the immutable id.
 *
 * Provenance is immutable: `commitId` is the reviewed SHA the finding binds to, `originalCommitId` is
 * the SHA it was first published against, `outdated` marks a finding whose `originalCommitId` no
 * longer matches the head it was collected against, and `collectedHead` is the PR head read when the
 * finding was collected. An outdated finding cannot drive a change to a new head without re-evaluation.
 */
final readonly class Finding
{
    public const string SOURCE_REVIEW = 'review';
    public const string SOURCE_REVIEW_COMMENT = 'review_comment';
    public const string SOURCE_COMMENT = 'comment';

    public const array SOURCE_TYPES = [self::SOURCE_REVIEW, self::SOURCE_REVIEW_COMMENT, self::SOURCE_COMMENT];

    public function __construct(
        public string $id,
        public string $sourceType,
        public string $sourceId,
        public string $author,
        public string $body,
        public ?string $path,
        public ?int $line,
        public string $commitId,
        public string $originalCommitId,
        public bool $outdated,
        public string $collectedHead,
    ) {
        if (self::immutableId($sourceType, $sourceId) !== $id) {
            throw new \InvalidArgumentException("The finding id '{$id}' is not the immutable id of {$sourceType}:{$sourceId}.");
        }
        if (trim($author) === '') {
            throw new \InvalidArgumentException('A finding needs a non-empty author.');
        }
        self::sha($commitId, 'commit_id');
        self::sha($originalCommitId, 'original_commit_id');
        self::sha($collectedHead, 'collected_head');
    }

    /** Immutable identity of a GitHub finding source, used for deduplication and responses. */
    public static function immutableId(string $sourceType, string $sourceId): string
    {
        if (!in_array($sourceType, self::SOURCE_TYPES, true)) {
            throw new \InvalidArgumentException("Unknown finding source type '{$sourceType}'.");
        }
        if (preg_match('/^\d+$/', $sourceId) !== 1) {
            throw new \InvalidArgumentException("A finding source id must be a numeric GitHub id, not '{$sourceId}'.");
        }

        return $sourceType.':'.$sourceId;
    }

    /** The positional alias is presentation only and never standalone identity. */
    public static function isPositionalAlias(string $id): bool
    {
        return preg_match('/^C\d+$/', $id) === 1;
    }

    /**
     * Build a finding from raw GitHub data, deriving the immutable id. `$outdated` is computed by the
     * caller (the collected head no longer equals the reviewed SHA of the finding's source).
     */
    public static function fromGitHub(
        string $sourceType,
        string $sourceId,
        string $author,
        string $body,
        ?string $path,
        ?int $line,
        string $commitId,
        string $originalCommitId,
        string $collectedHead,
    ): self {
        return new self(
            self::immutableId($sourceType, $sourceId),
            $sourceType,
            $sourceId,
            $author,
            $body,
            $path,
            $line,
            strtolower($commitId),
            strtolower($originalCommitId),
            strtolower($collectedHead) !== strtolower($originalCommitId),
            strtolower($collectedHead),
        );
    }

    /** A copy with the `outdated` flag and `collectedHead` re-bound to a later collected head. */
    public function recollected(string $collectedHead, string $originalCommitId): self
    {
        self::sha($collectedHead, 'collected_head');
        self::sha($originalCommitId, 'original_commit_id');

        return new self(
            $this->id, $this->sourceType, $this->sourceId, $this->author, $this->body,
            $this->path, $this->line, $this->commitId, strtolower($originalCommitId),
            strtolower($collectedHead) !== strtolower($originalCommitId), strtolower($collectedHead),
        );
    }

    /** @return array<string, mixed> the durable row shape */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'author' => $this->author,
            'body' => $this->body,
            'path' => $this->path,
            'line' => $this->line,
            'commit_id' => $this->commitId,
            'original_commit_id' => $this->originalCommitId,
            'outdated' => $this->outdated,
            'collected_head' => $this->collectedHead,
        ];
    }

    /** @param array<string, mixed> $row
     * @throws \InvalidArgumentException when a required immutable field is missing or malformed
     */
    public static function fromArray(array $row): self
    {
        foreach (['id', 'source_type', 'source_id', 'author', 'body', 'commit_id', 'original_commit_id', 'collected_head'] as $key) {
            if (!is_string($row[$key] ?? null) || $row[$key] === '') {
                throw new \InvalidArgumentException("A stored finding is missing the '{$key}' field.");
            }
        }

        return new self(
            (string) $row['id'],
            (string) $row['source_type'],
            (string) $row['source_id'],
            (string) $row['author'],
            (string) $row['body'],
            is_string($row['path'] ?? null) && $row['path'] !== '' ? $row['path'] : null,
            (is_int($row['line'] ?? null) || (is_string($row['line'] ?? null) && ctype_digit($row['line']))) ? (int) $row['line'] : null,
            (string) $row['commit_id'],
            (string) $row['original_commit_id'],
            (bool) ($row['outdated'] ?? false),
            (string) $row['collected_head'],
        );
    }

    private static function sha(string $value, string $field): void
    {
        if (preg_match('/^[0-9a-f]{40}$/', $value) !== 1) {
            throw new \InvalidArgumentException("A finding '{$field}' must be a lowercase 40-hex SHA.");
        }
    }
}
