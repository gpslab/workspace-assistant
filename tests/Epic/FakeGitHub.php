<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Epic;

use GpsLab\WorkspaceAssistant\Epic\Forge;
use GpsLab\WorkspaceAssistant\Epic\ForgeNotFound;
use GpsLab\WorkspaceAssistant\Epic\TaskState;

final class FakeGitHub implements Forge
{
    /** @var array<string, TaskState> */
    public array $states = [];
    /** @var array<string, ?string> task => coverage_head passed to the last taskState() */
    public array $coverageHeads = [];
    /** @var array<string, string> */
    public array $master = [];
    /** @var array<string, string> repo => default branch head SHA */
    public array $masterOid = [];
    /** @var array<string, string> */
    public array $masterBranch = [];
    /** @var array<string, list<array{id: int, url: string, workflow: string}>> */
    public array $failedRuns = [];
    public bool $rerunFails = false;
    /** @var list<string> repo id */
    public array $reran = [];
    /** @var list<string> */
    public array $labelled = [];
    /** @var list<string> */
    public array $unlabelled = [];
    /** @var list<string> */
    public array $readied = [];

    /** @var list<string> */
    public array $merged = [];
    /** @var list<string> */
    public array $updated = [];
    /** @var list<string> */
    public array $commented = [];
    /** @var list<string> */
    public array $commentBodies = [];
    /** @var list<string> */
    public array $released = [];
    /** @var array<string, string> repo => CHANGELOG.md text */
    public array $changelogs = [];
    /** @var list<string> repo@version */
    public array $tags = [];

    /** @var array<string, list<array{id: string, source: string, path: ?string, line: ?int, body: string}>> pr => cold reviewer findings */
    public array $cold = [];

    public bool $fail = false;
    public bool $mergeFails = false;

    /** @var list<string> tasks whose taskState() reports "not found" */
    public array $notFoundTasks = [];
    /** @var list<string> repositories whose masterCi() reports "not found" */
    public array $notFoundRepos = [];
    /** @var list<string> tasks whose existence check is "not found" */
    public array $missing = [];
    /** @var list<string> tasks whose existence check could not be done */
    public array $unchecked = [];

    /** @var list<string> */
    public array $failCold = [];
    /** @var list<string> */
    public array $coldAsked = [];

    /** @var array<int, list<string>> number => repositories with an open PR */
    public array $openPrs = [];
    public bool $failOpenPrs = false;
    /** @var list<list<int>> */
    public array $openPrCalls = [];

    /** @var array<string, array{title:string, body:string, lastEditedAt:?string}> repository#N => issue content */
    public array $contents = [];
    /** @var array<string, string> repository#N => raw failure message whose content must not leak */
    public array $failContent = [];

    public function openPrRepos(array $numbers): array
    {
        $this->openPrCalls[] = $numbers;
        if ($this->failOpenPrs) {
            throw new \RuntimeException('gh: network');
        }
        $out = [];
        foreach ($numbers as $n) {
            $out[$n] = $this->openPrs[$n] ?? [];
        }

        return $out;
    }

    /** @var array<string, string> */
    public array $heads = [];
    /** @var list<string> PRs whose head re-read fails */
    public array $failHeads = [];

    public function prHeadOid(string $pr): string
    {
        if (in_array($pr, $this->failHeads, true)) {
            throw new \RuntimeException('gh: network');
        }

        return $this->heads[$pr] ?? str_repeat('a', 40);
    }

    public function coldFindings(string $pr): array
    {
        $this->coldAsked[] = $pr;
        if (in_array($pr, $this->failCold, true)) {
            throw new \RuntimeException('gh: not found');
        }

        return $this->cold[$pr] ?? [];
    }

    public function taskExists(string $task): bool
    {
        if (in_array($task, $this->unchecked, true)) {
            throw new \RuntimeException('gh: network');
        }

        return !in_array($task, $this->missing, true);
    }

    public function taskState(string $task, string $marker, ?string $coverageHead = null): TaskState
    {
        $this->coverageHeads[$task] = $coverageHead;
        if ($this->fail) {
            throw new \RuntimeException('gh: bad credentials');
        }
        if (in_array($task, $this->notFoundTasks, true)) {
            throw new ForgeNotFound($task, $task, "issue {$task} not found");
        }

        return $this->states[$task] ?? new TaskState($task);
    }

    public function masterCi(string $repo): array
    {
        if (in_array($repo, $this->notFoundRepos, true)) {
            throw new ForgeNotFound($repo, $repo, "repository {$repo} not found");
        }

        return ['state' => $this->master[$repo] ?? 'SUCCESS', 'oid' => $this->masterOid[$repo] ?? sha1($repo), 'branch' => $this->masterBranch[$repo] ?? 'master'];
    }

    public function issueContent(string $repository, int $issueNumber, int $timeoutSeconds): array
    {
        $key = $repository.'#'.$issueNumber;
        if (isset($this->failContent[$key])) {
            throw new \RuntimeException($this->failContent[$key]);
        }

        return $this->contents[$key] ?? ['title' => "Issue #{$issueNumber}", 'body' => '', 'lastEditedAt' => null];
    }

    public function failedRuns(string $repo, string $branch, string $sha): array
    {
        return $this->failedRuns[$repo] ?? [['id' => 11, 'url' => "https://github.com/anime-db/{$repo}/actions/runs/11", 'workflow' => 'CI']];
    }

    public function rerunFailed(string $repo, int $id): void
    {
        if ($this->rerunFails) {
            throw new \RuntimeException('gh run rerun failed');
        }
        $this->reran[] = $repo.' '.$id;
    }

    /** @var \Closure(string, string): void|null invoked before an added label is recorded; a throw simulates a failed write */
    public ?\Closure $onAddLabel = null;

    public function addLabel(string $task, string $label): void
    {
        if ($this->onAddLabel !== null) {
            ($this->onAddLabel)($task, $label);
        }
        $this->labelled[] = $task.' '.$label;
        $s = $this->states[$task] ?? new TaskState($task);
        $this->states[$task] = $s->withLabel($label);
    }

    public function removeLabel(string $task, string $label): void
    {
        $this->unlabelled[] = $task.' '.$label;
        $s = $this->states[$task] ?? new TaskState($task);
        $this->states[$task] = $s->withoutLabel($label);
    }

    public function merge(string $task, int $pr): void
    {
        if ($this->mergeFails) {
            throw new \RuntimeException('gh pr merge: protected branch');
        }
        $this->merged[] = $task.' '.$pr;
    }

    public function updateBranch(string $task, int $pr): void
    {
        $this->updated[] = $task.' '.$pr;
    }

    public function commentPr(string $task, int $pr, string $body): void
    {
        $this->commented[] = $task.' '.$pr;
        $this->commentBodies[] = $body;
    }

    public function changelog(string $repo): ?string
    {
        return $this->changelogs[$repo] ?? null;
    }

    public function tagExists(string $repo, string $version): bool
    {
        return in_array($repo.'@'.$version, $this->tags, true);
    }

    public function createRelease(string $repo, string $version): void
    {
        $this->released[] = $repo.'@'.$version;
    }

    public function markReady(string $task, int $pr): void
    {
        $this->readied[] = $task.' '.$pr;
        $this->states[$task] = ($this->states[$task] ?? new TaskState($task))->withPrState(TaskState::OPEN);
    }
}
