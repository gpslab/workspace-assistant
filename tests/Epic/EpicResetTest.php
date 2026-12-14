<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Epic;

use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\Database;
use GpsLab\WorkspaceAssistant\Epic\EpicReset;
use GpsLab\WorkspaceAssistant\Epic\EpicResetRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The maintainer reset tool over a fixture DB and a fixture managed repository.
 */
#[CoversClass(EpicReset::class)]
final class EpicResetTest extends TestCase
{
    private const string SLUG = 'demo';

    private string $root;
    private string $work;
    private string $remote;
    private Database $db;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/epicreset_'.uniqid('', true);
        $this->work = $this->root.'/work';
        $this->remote = $this->root.'/remote.git';
        mkdir($this->work.'/context/epics', 0777, true);
        mkdir($this->root.'/state');

        exec('git init -q --bare '.escapeshellarg($this->remote));
        exec('git init -q -b master '.escapeshellarg($this->work));
        exec('git -C '.escapeshellarg($this->work).' config user.email t@t.t');
        exec('git -C '.escapeshellarg($this->work).' config user.name test');
        exec('git -C '.escapeshellarg($this->work).' remote add origin '.escapeshellarg($this->remote));

        $this->db = new Database($this->root.'/state');
        $this->config = new Config(
            botToken: 't',
            allowedUserIds: [555],
            repoPath: $this->work,
            forgeRepo: '',
            claudeBin: 'claude',
            claudeTimeout: 0,
            claudeStallTimeout: 900,
            claudeExtraArgs: [],
            claudeAppendSystemPrompt: '',
            stateDir: $this->root.'/state',
            outboxDir: $this->root.'/state',
            inboxDir: $this->root.'/state',
            pollTimeout: 30,
            gitTimeout: 30,
            epicsDir: 'context/epics',
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    private function reset(): EpicReset
    {
        return new EpicReset($this->config, $this->db);
    }

    /** A done epic with a committed journal and state files. */
    private function doneEpic(string $slug = self::SLUG): void
    {
        $dir = $this->work.'/context/epics';
        file_put_contents($dir.'/'.$slug.'.md', "# Plan\n\n```json\n{\"tasks\":[{\"task\":\"a#1\"}]}\n```\n");
        file_put_contents($dir.'/'.$slug.'.journal.md', "# Journal\n\n## Timeline\n\n- done\n");
        exec('git -C '.escapeshellarg($this->work).' add -A');
        exec('git -C '.escapeshellarg($this->work).' commit -qm '.escapeshellarg('epic '.$slug));
        exec('git -C '.escapeshellarg($this->work).' push -q -u origin master 2>&1');

        $this->db->epicCreate($slug, 1, 1, [['task' => 'a#1', 'after' => []]], [['repo' => 'a', 'version' => 'v1.0.0', 'after' => ['a#1']]]);
        $this->db->epicSetStatus($slug, 'done');

        mkdir($this->root.'/state/epics/'.$slug, 0777, true);
        file_put_contents($this->root.'/state/epics/'.$slug.'/failures.log', "some failure\n");
        file_put_contents($this->root.'/state/epics/'.$slug.'/signal.json', '{}');
        file_put_contents($this->root.'/state/epics/'.$slug.'/cold-a-1.json', '{"task":"a#1","pr":"a#1","head":"abc","findings":[]}');
    }

    public function testRefusesWhenTheEpicIsNotDone(): void
    {
        $this->doneEpic();
        $this->db->epicSetStatus(self::SLUG, 'running');

        try {
            $this->reset()->run(self::SLUG);
            self::fail('expected a refusal');
        } catch (EpicResetRefusal $e) {
            self::assertStringContainsString('not done', $e->getMessage());
        }

        // Nothing changed: the record, journal and state are untouched.
        self::assertSame('running', $this->db->epicGet(self::SLUG)['status'] ?? null);
        self::assertCount(1, $this->db->epicTasks(self::SLUG));
        self::assertFileExists($this->work.'/context/epics/'.self::SLUG.'.journal.md');
        self::assertFileDoesNotExist($this->work.'/context/epics/'.self::SLUG.'.journal.md.round-1');
    }

    public function testDryRunPrintsThePlanAndChangesNothing(): void
    {
        $this->doneEpic();

        $output = $this->reset()->run(self::SLUG, dryRun: true);

        self::assertStringContainsString('dry-run', implode("\n", $output));
        self::assertStringContainsString('round-1', implode("\n", $output));
        self::assertSame('done', $this->db->epicGet(self::SLUG)['status'] ?? null);
        self::assertFileExists($this->work.'/context/epics/'.self::SLUG.'.journal.md');
        self::assertFileDoesNotExist($this->work.'/context/epics/'.self::SLUG.'.journal.md.round-1');
        self::assertSame('', trim((string) shell_exec('git -C '.escapeshellarg($this->work).' status --porcelain')));
    }

    public function testFullResetRotatesCommitsPushesDeletesAndCleansState(): void
    {
        $this->doneEpic();

        $output = $this->reset()->run(self::SLUG);

        self::assertStringContainsString('/epic start '.self::SLUG, implode("\n", $output));
        // Journal rotated out of the candidates' *.md glob.
        self::assertFileDoesNotExist($this->work.'/context/epics/'.self::SLUG.'.journal.md');
        self::assertFileExists($this->work.'/context/epics/'.self::SLUG.'.journal.md.round-1');
        // DB rows gone.
        self::assertNull($this->db->epicGet(self::SLUG));
        self::assertSame([], $this->db->epicTasks(self::SLUG));
        self::assertSame([], $this->db->epicReleases(self::SLUG));
        // State: failures truncated, signal deleted, cold kept.
        self::assertSame('', file_get_contents($this->root.'/state/epics/'.self::SLUG.'/failures.log'));
        self::assertFileDoesNotExist($this->root.'/state/epics/'.self::SLUG.'/signal.json');
        self::assertFileExists($this->root.'/state/epics/'.self::SLUG.'/cold-a-1.json');
        // Pushed: the rotation is on the remote and the journal is not.
        $files = (string) shell_exec('git -C '.escapeshellarg($this->remote).' ls-tree -r --name-only master');
        self::assertStringContainsString('context/epics/'.self::SLUG.'.journal.md.round-1', $files);
        self::assertStringNotContainsString('context/epics/'.self::SLUG.'.journal.md'."\n", $files);
    }

    public function testUnrelatedDirtyFileDoesNotEnterTheResetCommit(): void
    {
        $this->doneEpic();
        // Dirt outside the arcs dir passes the pre-flight, but the path-scoped commit must not sweep it in.
        file_put_contents($this->work.'/unrelated.txt', "unrelated\n");

        $this->reset()->run(self::SLUG);

        $paths = trim((string) shell_exec('git -C '.escapeshellarg($this->work).' show --format= --name-only HEAD'));
        self::assertStringContainsString('context/epics/'.self::SLUG.'.journal.md', $paths);
        self::assertStringContainsString('context/epics/'.self::SLUG.'.journal.md.round-1', $paths);
        self::assertStringNotContainsString('unrelated.txt', $paths);
        self::assertFileExists($this->work.'/unrelated.txt');
    }

    public function testStagedUnrelatedFileDoesNotEnterTheResetCommit(): void
    {
        $this->doneEpic();
        // A change staged elsewhere must not be swept into the reset commit: the commit carries an
        // explicit pathspec, so the unrelated change stays staged and uncommitted.
        file_put_contents($this->work.'/unrelated.txt', "unrelated\n");
        exec('git -C '.escapeshellarg($this->work).' add unrelated.txt');

        $this->reset()->run(self::SLUG);

        $headFiles = trim((string) shell_exec('git -C '.escapeshellarg($this->work).' show --format= --name-only HEAD'));
        self::assertStringContainsString('context/epics/'.self::SLUG.'.journal.md.round-1', $headFiles);
        self::assertStringNotContainsString('unrelated.txt', $headFiles);
        $staged = trim((string) shell_exec('git -C '.escapeshellarg($this->work).' diff --cached --name-only'));
        self::assertStringContainsString('unrelated.txt', $staged);
        self::assertNull($this->db->epicGet(self::SLUG));
    }

    public function testRefusesWhenTheTreeHasUnexpectedChanges(): void
    {
        $this->doneEpic();
        file_put_contents($this->work.'/context/epics/dirty.md', "dirty\n");

        try {
            $this->reset()->run(self::SLUG);
            self::fail('expected a refusal');
        } catch (EpicResetRefusal $e) {
            self::assertStringContainsString('unexpected changes', $e->getMessage());
            self::assertStringContainsString('dirty.md', $e->getMessage());
        }

        self::assertSame('done', $this->db->epicGet(self::SLUG)['status'] ?? null);
        self::assertFileExists($this->work.'/context/epics/'.self::SLUG.'.journal.md');
        self::assertFileDoesNotExist($this->work.'/context/epics/'.self::SLUG.'.journal.md.round-1');
    }

    public function testRerunAfterAnInterruptedRotationSkipsTheRenameAndResets(): void
    {
        $this->doneEpic();
        // Simulate an interrupted run: the journal was rotated and committed, but the DB phase never ran.
        exec('git -C '.escapeshellarg($this->work).' mv context/epics/'.self::SLUG.'.journal.md context/epics/'.self::SLUG.'.journal.md.round-1');
        exec('git -C '.escapeshellarg($this->work).' commit -qm "interrupted rotation"');
        exec('git -C '.escapeshellarg($this->work).' push -q 2>&1');

        $output = $this->reset()->run(self::SLUG);

        self::assertStringContainsString('already rotated', implode("\n", $output));
        self::assertFileExists($this->work.'/context/epics/'.self::SLUG.'.journal.md.round-1');
        self::assertFileDoesNotExist($this->work.'/context/epics/'.self::SLUG.'.journal.md');
        self::assertNull($this->db->epicGet(self::SLUG));
        self::assertSame([], $this->db->epicTasks(self::SLUG));
    }

    public function testRerunAfterAFullResetReportsAlreadyReset(): void
    {
        $this->doneEpic();
        $this->reset()->run(self::SLUG);

        $output = $this->reset()->run(self::SLUG);

        self::assertStringContainsString('already reset', implode("\n", $output));
    }

    public function testRerunFinishesAnInterruptedStatePhase(): void
    {
        $this->doneEpic();
        $this->reset()->run(self::SLUG);
        // The git and DB phases finished, but the state phase was interrupted: the record is gone and
        // the failure log still holds the previous round's failures.
        file_put_contents($this->root.'/state/epics/'.self::SLUG.'/failures.log', "leftover\n");
        file_put_contents($this->root.'/state/epics/'.self::SLUG.'/signal.json', '{}');

        $output = $this->reset()->run(self::SLUG);

        self::assertStringContainsString('already reset', implode("\n", $output));
        self::assertSame('', file_get_contents($this->root.'/state/epics/'.self::SLUG.'/failures.log'));
        self::assertFileDoesNotExist($this->root.'/state/epics/'.self::SLUG.'/signal.json');
    }

    public function testRefusesAnUnknownEpic(): void
    {
        $this->doneEpic();

        try {
            $this->reset()->run('unknown');
            self::fail('expected a refusal');
        } catch (EpicResetRefusal $e) {
            self::assertStringContainsString('unknown epic', $e->getMessage());
        }
    }

    public function testRefusesAMalformedSlug(): void
    {
        try {
            $this->reset()->run('../evil');
            self::fail('expected a refusal');
        } catch (EpicResetRefusal $e) {
            self::assertStringContainsString('invalid epic slug', $e->getMessage());
        }
    }

    public function testRefusesWhenTheEuidDoesNotOwnStateSqlite(): void
    {
        $this->doneEpic();

        try {
            (new EpicReset($this->config, $this->db, euid: 999_999_999))->run(self::SLUG);
            self::fail('expected a refusal');
        } catch (EpicResetRefusal $e) {
            self::assertStringContainsString('owned by uid', $e->getMessage());
        }

        self::assertSame('done', $this->db->epicGet(self::SLUG)['status'] ?? null);
    }

    public function testOwnerCheckRefusesWhenStateSqliteDoesNotExist(): void
    {
        $stateDir = $this->root.'/empty-state';
        mkdir($stateDir);

        try {
            EpicReset::assertStateSqliteOwner($stateDir, 999_999_999);
            self::fail('expected a refusal');
        } catch (EpicResetRefusal $e) {
            self::assertStringContainsString('does not exist', $e->getMessage());
        }

        self::assertFileDoesNotExist($stateDir.'/state.sqlite');
    }
}
