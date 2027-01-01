<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Coder\Review\ReviewMarker;

/** Only for recovering missing transcript evidence, never for expanding ordinary PASS coverage. */
final class ReviewPublication
{
    public const string START_ENV = 'WORKSPACE_ASSISTANT_REVIEW_STARTED';

    /** @var array<string,string> */
    public array $missing = [];

    public bool $checked = false;

    public function __construct(
        private readonly GhClient $gh,
        private readonly string $run,
        private readonly int $started,
    ) {
    }

    /**
     * @param list<string>|null    $ids
     * @param array<string,string> $targets
     */
    public function decide(TurnRecord $turn, bool $repeated, ?array $ids, string $forge, array $targets): string
    {
        $this->checked = false;
        $this->missing = [];
        $local = ReviewStatusHook::decideTurn($turn, $repeated, $ids, $this->run, $targets);
        $targets = ReviewCommitHook::normalize($targets);
        if ($local === ReviewStatusHook::PASS || $forge !== Config::FORGE_GITHUB || $this->run === '' || $targets === []) {
            return $local;
        }
        $this->checked = true;
        try {
            [$missing, $bodies, $states] = $this->lookup($targets);
        } catch (\Throwable) {
            return ReviewStatusHook::MISSING;
        }
        $reply = ReviewStatusHook::verdict($turn->finalText);
        if (ReviewStatusHook::statusSet($turn) !== null || ReviewStatusHook::markerError($turn, $this->run, $targets) !== null
            || count($states) > 1 || ($states !== [] && !isset($states[$reply ?? '']))
            || (str_contains($turn->finalText, '🟢') && str_contains($turn->finalText, '🔴'))) {
            return ReviewStatusHook::MISSING;
        }
        if ($missing !== []) {
            $this->missing = $missing;

            return $local;
        }

        return $reply !== null && ReviewStatusHook::missingInBody(implode("\n", $bodies), $ids ?? []) === []
            ? ReviewStatusHook::PASS : ReviewStatusHook::MISSING;
    }

    public function scope(): string
    {
        return $this->missing === [] ? '' : "\nRetry publication ONLY for: ".implode(', ', array_keys($this->missing)).'.';
    }

    /** @param array<string,string> $targets */
    public function absent(array $targets): bool
    {
        try {
            return $targets !== [] && $this->lookup($targets)[0] === $targets;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * GitHub lists reviews in chronological order. Ignore other runs, not earlier pages.
     *
     * @param array<string,string> $targets
     *
     * @return array{array<string,string>, list<string>, array<string,true>}
     */
    private function lookup(array $targets): array
    {
        $deadline = microtime(true) + 8;
        $login = $this->gh->reviewRead('user', $deadline)->login ?? null;
        if (!is_string($login) || trim($login) === '') {
            throw new \RuntimeException('Unknown reviewer');
        }
        $missing = $targets;
        $states = $bodies = [];
        $unsafe = false;
        foreach ($targets as $key => $sha) {
            if (!preg_match('~^([\w.-]+/[\w.-]+)#([1-9]\d*)$~D', $key, $m)) {
                throw new \RuntimeException('Invalid review target');
            }
            $latest = null;
            $page = 1;
            do {
                $rows = $this->gh->reviewRead("repos/$m[1]/pulls/$m[2]/reviews?per_page=100&page=".$page++, $deadline);
                if (!is_array($rows) || count($rows) > 100) {
                    throw new \RuntimeException('Invalid review page');
                }
                foreach ($rows as $row) {
                    if (!in_array($row->state ?? null, ['APPROVED', 'CHANGES_REQUESTED', 'DISMISSED', 'COMMENTED', 'PENDING'], true) || !is_string($row->user->login ?? null) || $row->user->login === '') {
                        throw new \RuntimeException('Invalid review');
                    }
                    if (strcasecmp($login, $row->user->login) !== 0 || !in_array($row->state, ['APPROVED', 'CHANGES_REQUESTED'], true)) {
                        continue;
                    }
                    $body = $row->body ?? '';
                    $marker = ReviewMarker::parse($body);
                    if ($marker === null) {
                        $submitted = $row->submitted_at ?? '';
                        $old = preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $submitted) && strtotime($submitted) !== false && strtotime($submitted) < $this->started;
                        if (!is_string($row->commit_id ?? null) || !preg_match('/^[a-f0-9]{40}$/D', $row->commit_id) || ($row->commit_id === $sha && !$old) || str_contains($body, 'run='.$this->run.' ')) {
                            $unsafe = true;
                        }
                    } elseif ($marker['run'] === $this->run) {
                        $latest = $row;
                    }
                }
            } while (count($rows) === 100);
            if ($latest !== null) {
                if (($latest->commit_id ?? null) !== $sha || ReviewMarker::validate($latest->body, $this->run, $sha) !== null) {
                    $unsafe = true;
                }
                unset($missing[$key]);
                $states[$latest->state === 'APPROVED' ? ReviewStatusHook::APPROVE : ReviewStatusHook::REQUEST_CHANGES] = true;
                $bodies[] = $latest->body;
            }
        }
        if ($unsafe) {
            throw new \RuntimeException('Ambiguous review publication');
        }

        return [$missing, $bodies, $states];
    }
}
