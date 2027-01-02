<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests;

use GpsLab\WorkspaceAssistant\Coder\Review\ReviewMarker;
use GpsLab\WorkspaceAssistant\Opencode\OpencodeNdjsonParser;
use GpsLab\WorkspaceAssistant\ReviewCommitHook;
use GpsLab\WorkspaceAssistant\ReviewStatusHook;
use GpsLab\WorkspaceAssistant\TurnRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewStatusHook::class)]
final class ReviewStatusHookTest extends TestCase
{
    private static function user(string $text): string
    {
        return (string) json_encode(['type' => 'user', 'message' => ['role' => 'user', 'content' => $text]]);
    }

    private static function bash(string $id, string $command): string
    {
        return (string) json_encode(['type' => 'assistant', 'message' => ['content' => [
            ['type' => 'tool_use', 'id' => $id, 'name' => 'Bash', 'input' => ['command' => $command]],
        ]]]);
    }

    private static function toolResult(string $id, bool $isError = false): string
    {
        return (string) json_encode(['type' => 'user', 'message' => ['content' => [
            ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => 'ok', 'is_error' => $isError],
        ]]]);
    }

    /**
     * NDJSON events of successful shell calls, the first half of an OpenCode turn.
     *
     * @return list<string>
     */
    private static function opencodeEvents(string ...$commands): array
    {
        $lines = [];
        foreach ($commands as $command) {
            $lines[] = (string) json_encode(['type' => 'tool_use', 'sessionID' => 'ses-1', 'part' => [
                'tool' => 'shell',
                'state' => ['status' => 'completed', 'input' => ['command' => $command]],
            ]]);
        }

        return $lines;
    }

    /** The event with the final text of an OpenCode turn; the parser keeps the last text it sees. */
    private static function opencodeText(string $text): string
    {
        return (string) json_encode(['type' => 'text', 'sessionID' => 'ses-1', 'part' => ['text' => $text]]);
    }

    /**
     * The turn record the Bot builds after an OpenCode run: the parser turns the events into the neutral
     * tool calls, the record keeps the shell calls of the run and its final text.
     *
     * @param list<string> $lines
     */
    private static function opencodeRecord(array $lines): TurnRecord
    {
        $turn = OpencodeNdjsonParser::parse($lines);

        return TurnRecord::fromToolCalls($turn->toolCalls, $turn->finalText);
    }

    /** A Codex `item.completed` shell call, one line of the bot's captured `--json` stdout. */
    private static function codexShell(string $command): string
    {
        return (string) json_encode(['type' => 'item.completed', 'item' => ['type' => 'command_execution', 'command' => $command, 'exit_code' => 0]]);
    }

    /** The final answer of a Codex `--json` stream. */
    private static function codexText(string $text): string
    {
        return (string) json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'phase' => 'final_answer', 'text' => $text]]);
    }

    /**
     * The turn record the review Stop hook builds from the bot's captured `--json` stdout and the
     * hook input's `last_assistant_message` (never from Codex's `transcript_path`).
     *
     * @param list<string> $lines
     */
    private static function codexRecord(array $lines, string $reply = '🟢 Merge — a#1'): TurnRecord
    {
        return ReviewStatusHook::codexTurnRecord($lines, $reply);
    }

    /** The command that publishes a review status on PR 1, the one the check counts. */
    private static function publishCommand(string $event = 'APPROVE', string $body = 'ok'): string
    {
        return 'gh api repos/o/r/pulls/1/reviews -f commit_id='.self::SHA." -f event={$event} -f body=\"{$body}\"";
    }

    /**
     * @param list<string> $lines
     */
    private static function decide(array $lines, string $reply = '🟢 Merge — desktop#1005', bool $active = false): string
    {
        return ReviewStatusHook::decide(['last_assistant_message' => $reply, 'stop_hook_active' => $active], $lines);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function verdictProvider(): iterable
    {
        yield 'plain green' => ['🟢 Merge — desktop#1004', true];
        // Deliberately Cyrillic: the verdict is decided by the emoji, not by the language of the reply
        yield 'bold red' => ['**🔴 Нельзя** — 2 замечания', true];
        yield 'prefixed' => ["PR #1004: 🟢 can merge\ndetails", true];
        yield 'second line' => ["Done.\n\n🔴 Blocked — 1 finding", true];
        yield 'emoji deep in text' => ["Service status\nall fine\none more line\n🟢 green", false];
        yield 'emoji far in line' => ['I checked all the services and here is what came out: 🟢', false];
        yield 'no emoji' => ['Plain reply without a verdict', false];
    }

    #[DataProvider('verdictProvider')]
    public function testIsVerdict(string $text, bool $expected): void
    {
        self::assertSame($expected, ReviewStatusHook::isVerdict($text));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function verdictSideProvider(): iterable
    {
        yield 'green only' => ['🟢 Merge — desktop#1005', ReviewStatusHook::APPROVE];
        yield 'red only' => ['🔴 Blocked — 1 finding', ReviewStatusHook::REQUEST_CHANGES];
        yield 'green before red in line' => ['🟢 Merge, 🔴 removed', ReviewStatusHook::APPROVE];
        yield 'red before green in line' => ['🔴 Blocked, although 🟢 CI', ReviewStatusHook::REQUEST_CHANGES];
        yield 'red line before green line' => ["🔴 Blocked — 1 finding\n🟢 tests are green", ReviewStatusHook::REQUEST_CHANGES];
        yield 'green line before red line' => ["🟢 Merge\n🔴 was: 2 findings, closed", ReviewStatusHook::APPROVE];
        yield 'none' => ['Plain reply', null];
    }

    #[DataProvider('verdictSideProvider')]
    public function testVerdictFirstEmojiWins(string $text, ?string $expected): void
    {
        self::assertSame($expected, ReviewStatusHook::verdict($text));
    }

    public function testOppositeStatusBlocks(): void
    {
        $lines = [self::user('Review PR #1005'), self::bash('t1', 'gh pr review 1005 --approve'), self::toolResult('t1')];
        $reply = "🔴 Blocked — 1 finding\n🟢 CI is green";

        self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines, $reply));
        $reason = ReviewStatusHook::reason(['last_assistant_message' => $reply], $lines);
        self::assertStringContainsString('Request changes', $reason);
        self::assertStringContainsString('opposite', $reason);
    }

    public function testLastStatusInTurnWins(): void
    {
        $lines = [
            self::user('Review PR #1005'),
            self::bash('t1', 'gh pr review 1005 --approve'),
            self::toolResult('t1'),
            self::bash('t2', 'gh pr review 1005 --request-changes --body-file r.md'),
            self::toolResult('t2'),
        ];

        self::assertSame(ReviewStatusHook::PASS, self::decide($lines, '🔴 Blocked — 1 finding'));
        self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines, '🟢 Merge'));
    }

    public function testReasonWithoutStatusNamesRequiredState(): void
    {
        $reason = ReviewStatusHook::reason(['last_assistant_message' => '🟢 Merge'], [self::user('Review PR #1005')]);

        self::assertStringContainsString('Approve', $reason);
        self::assertStringContainsString('no successful review publication', $reason);
        // A repeated 🟢 on the same head was judged a "retelling" by the reviewer
        // and no status was set — reason must not leave such a loophole.
        self::assertStringContainsString('in an earlier one, it does not matter', $reason);
        self::assertStringContainsString('do not ask for permission', $reason);
    }

    public function testNonVerdictWithoutPrActivityPasses(): void
    {
        $lines = [self::user('what is new?'), self::bash('t1', 'git log -1')];

        self::assertSame(ReviewStatusHook::PASS, self::decide($lines, 'Plain reply'));
    }

    public function testPlainTextVerdictWithoutStatusBlocks(): void
    {
        // The review was done, the verdict is written in prose ("Did not
        // approve: …") without 🟢/🔴 and without a status — the hook used to let such a turn through.
        $lines = [self::user('Review pr #1055'), self::bash('t1', 'gh pr view 1055 --json files'), self::toolResult('t1')];

        self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines, 'Did not approve PR #1055: it does not implement the task.'));
        self::assertSame(ReviewStatusHook::MISSING, self::decide($lines, 'Did not approve.', active: true));
    }

    public function testNonVerdictWithStatusSetPasses(): void
    {
        $lines = [
            self::user('Review PR #1055'),
            self::bash('t1', 'gh pr view 1055'),
            self::toolResult('t1'),
            self::bash('t2', 'gh pr review 1055 --request-changes --body-file /tmp/r.md'),
            self::toolResult('t2'),
        ];

        self::assertSame(ReviewStatusHook::PASS, self::decide($lines, 'Requested changes.'));
    }

    public function testReasonWithoutVerdictDemandsOneOfTwoStates(): void
    {
        $reason = ReviewStatusHook::reason(['last_assistant_message' => 'Did not approve.'], [self::user('Review PR #1055')]);

        self::assertStringContainsString('no 🟢/🔴 verdict', $reason);
        self::assertStringContainsString('only part of its task is 🔴', $reason);
        self::assertStringContainsString('--request-changes', $reason);
        self::assertStringContainsString('first line starting with 🟢 or 🔴', $reason);
    }

    public function testVerdictWithoutPrActivityPasses(): void
    {
        // A retelling of a past verdict: there was no work with the PR in the turn — we do not
        // require a status, otherwise the hook would force approving an unchecked head.
        $lines = [self::user('remind me, what about #1004?')];

        self::assertSame(ReviewStatusHook::PASS, self::decide($lines));
    }

    public function testVerdictAfterCommentOnlyBlocks(): void
    {
        $lines = [
            self::user('Review PR #1005'),
            self::bash('t1', 'gh pr view 1005 -R anime-db/anime-db-desktop --json files'),
            self::toolResult('t1'),
            self::bash('t2', 'gh pr comment 1005 -R anime-db/anime-db-desktop --body-file /tmp/r.md'),
            self::toolResult('t2'),
        ];

        self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines, '🔴 Blocked — 1 finding'));
    }

    public function testSecondPassWithoutStatusIsMissing(): void
    {
        $lines = [self::user('Review PR #1005'), self::bash('t1', 'gh pr diff 1005'), self::toolResult('t1')];

        self::assertSame(ReviewStatusHook::MISSING, self::decide($lines, active: true));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statusCommandProvider(): iterable
    {
        yield 'approve' => ['gh pr review 1005 -R anime-db/anime-db-desktop --approve'];
        yield 'approve after multiline body' => ["gh pr review 1005 --body \"line\nline\" --approve"];
        yield 'api' => ['gh api -X POST repos/anime-db/x/pulls/1005/reviews -f event=APPROVE'];
    }

    #[DataProvider('statusCommandProvider')]
    public function testSuccessfulStatusPasses(string $command): void
    {
        $lines = [self::user('Review PR #1005'), self::bash('t1', $command), self::toolResult('t1')];

        self::assertSame(ReviewStatusHook::PASS, self::decide($lines));
    }

    public function testFailedStatusCallDoesNotCount(): void
    {
        $lines = [
            self::user('Review PR #1005'),
            self::bash('t1', 'gh pr review 1005 --approve'),
            self::toolResult('t1', isError: true),
        ];

        self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines));
    }

    public function testHelpOrCommentMentionDoesNotCount(): void
    {
        $lines = [
            self::user('Review PR #1005'),
            self::bash('t1', 'gh pr review --help'),
            self::toolResult('t1'),
            self::bash('t2', 'gh pr comment 1005 --body "will run gh pr review later"'),
            self::toolResult('t2'),
        ];

        self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines));
    }

    public function testStatusFromPreviousTurnDoesNotCount(): void
    {
        $lines = [
            self::user('Review PR #1004'),
            self::bash('t1', 'gh pr review 1004 --approve'),
            self::toolResult('t1'),
            self::user('Review PR #1005'),
            self::bash('t2', 'gh pr view 1005'),
            self::toolResult('t2'),
        ];

        self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines));
    }

    public function testHookFeedbackAndTaskNotificationDoNotSplitTurn(): void
    {
        $lines = [
            self::user('Review PR #1005'),
            self::bash('t1', 'gh pr review 1005 --approve'),
            self::toolResult('t1'),
            (string) json_encode(['type' => 'user', 'isMeta' => true, 'message' => ['content' => 'Stop hook feedback: …']]),
            self::user('<task-notification>background task finished</task-notification>'),
        ];

        self::assertSame(ReviewStatusHook::PASS, self::decide($lines));
    }

    public function testSettingsJsonPointsAtHookScriptWithStateDir(): void
    {
        $settings = json_decode(ReviewStatusHook::settingsJson('/srv/state', 'github'), true);
        self::assertIsArray($settings);
        $command = $settings['hooks']['Stop'][0]['hooks'][0]['command'];

        self::assertStringContainsString(dirname(__DIR__).'/bin/review-stop-hook.php', $command);
        self::assertStringEndsWith("'/srv/state' '--forge=github'", $command);
    }

    public function testSettingsJsonPassesTheForgeAfterTheStateDir(): void
    {
        $settings = json_decode(ReviewStatusHook::settingsJson('/srv/state', 'gitlab'), true);
        self::assertIsArray($settings);

        self::assertStringEndsWith("'/srv/state' '--forge=gitlab'", $settings['hooks']['Stop'][0]['hooks'][0]['command']);
    }

    public function testCodexStopHookCommandPointsTheStopHookAtTheJsonStdout(): void
    {
        $command = ReviewStatusHook::codexStopHookCommand('/srv/state', 'github', '/srv/state/runs/x.out');

        self::assertStringContainsString(dirname(__DIR__).'/bin/review-stop-hook.php', $command);
        self::assertStringEndsWith("'/srv/state' '--forge=github' '--json-stdout=/srv/state/runs/x.out'", $command);
    }

    /** The Codex turn record is built from the bot's `--json` stdout, not from `transcript_path`. */
    public function testCodexTurnRecordIsBuiltFromTheJsonStdout(): void
    {
        $lines = [self::codexShell('gh pr view 1'), self::codexText('the last answer')];

        $turn = self::codexRecord($lines, '🟢 Merge — a#1');

        self::assertSame(['gh pr view 1'], $turn->commands());
        self::assertSame('🟢 Merge — a#1', $turn->finalText);
    }

    public function testCodexTurnBlocksAndIsReleasedOnlyOnTheRepeat(): void
    {
        $turn = self::codexRecord([self::codexShell('gh pr view 1')]);

        self::assertSame(ReviewStatusHook::BLOCK, ReviewStatusHook::decideTurn($turn, false), 'the first pass asks for the status');
        self::assertSame(ReviewStatusHook::MISSING, ReviewStatusHook::decideTurn($turn, true), 'the repeat releases the run');
    }

    public function testCodexTurnWithThePublishedStatusPasses(): void
    {
        $publish = 'gh api repos/o/r/pulls/1/reviews -f commit_id='.self::SHA.' -f event=APPROVE -f body="C1 — fixed"';
        $turn = self::codexRecord([self::codexShell('gh pr view 1'), self::codexShell($publish)]);

        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decideTurn($turn, false));
    }

    /** The real path: the Codex Stop hook blocks until the status is set and releases on the repeat. */
    public function testCodexStopHookBlocksUntilTheStatusIsSet(): void
    {
        $dir = sys_get_temp_dir().'/rsh-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $json = $dir.'/run.out';
        // PR activity without a published status: the turn must be blocked, then released on the repeat.
        file_put_contents($json, implode("\n", [self::codexShell('gh pr view 1')])."\n");
        $run = static function (bool $active) use ($dir, $json): array {
            $stdin = (string) json_encode(['session_id' => 's1', 'last_assistant_message' => '🟢 Merge — a#1', 'stop_hook_active' => $active]);
            $proc = proc_open(
                [PHP_BINARY, dirname(__DIR__).'/bin/review-stop-hook.php', $dir, '--json-stdout='.$json],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($proc);
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            proc_close($proc);

            return [$out, json_decode($out, true)];
        };

        [$out, $first] = $run(false);
        self::assertSame('block', $first['decision'], 'the first stop blocks while the status is unset');
        self::assertStringContainsString('no successful review publication', $first['reason']);
        // The anti-loop: the continued turn's stop returns no block and leaves the missing marker.
        self::assertSame('', $run(true)[0]);
        self::assertFileExists(ReviewStatusHook::markerPath($dir, 's1'));

        exec('rm -rf '.escapeshellarg($dir));
    }

    private static function glabNote(string $marker, string $text = 'C1 — fixed: src/A.php'): string
    {
        return "glab mr note 12 -m \"{$text}\n\n{$marker}\"";
    }

    /**
     * @return iterable<string, array{string, string, string}> command, reply, expected decision
     */
    public static function gitlabProvider(): iterable
    {
        $ok = ReviewStatusHook::PASS;
        $no = ReviewStatusHook::BLOCK;
        yield 'approve note' => [self::glabNote('<!-- verdict:approve sha='.self::SHA.' -->'), '🟢 Merge', $ok];
        yield 'changes note' => [self::glabNote('<!-- verdict:changes sha='.self::SHA.' -->'), '🔴 Blocked', $ok];
        yield 'changes note, approve reply' => [self::glabNote('<!-- verdict:changes sha='.self::SHA.' -->'), '🟢 Merge', $no];
        yield 'note without marker' => ['glab mr note 12 -m "looks good"', '🟢 Merge', $no];
        yield 'short sha' => [self::glabNote('<!-- verdict:approve sha=0123abc -->'), '🟢 Merge', $no];
        yield 'non-hex sha' => [self::glabNote('<!-- verdict:approve sha='.str_repeat('g', 40).' -->'), '🟢 Merge', $no];
        yield 'conflicting markers' => [self::glabNote('<!-- verdict:approve sha='.self::SHA.' --> <!-- verdict:changes sha='.self::SHA.' -->'), '🟢 Merge', $no];
        yield 'valid plus malformed marker' => [self::glabNote('<!-- verdict:approve sha='.self::SHA.' --> <!-- verdict:approve sha=abc -->'), '🟢 Merge', $no];
        yield 'approve alone' => ['glab mr approve 12 --sha '.self::SHA, '🟢 Merge', $no];
        yield 'revoke alone' => ['glab mr revoke 12', '🔴 Blocked', $no];
        yield 'note with approve side effect' => [self::glabNote('<!-- verdict:approve sha='.self::SHA.' -->').' && glab mr approve 12 --sha '.self::SHA, '🟢 Merge', $ok];
        yield 'heredoc body' => ["glab mr note 12 -m \"\$(cat <<'EOF'\nC1 — fixed\n<!-- verdict:approve sha=".self::SHA." -->\nEOF\n)\"", '🟢 Merge', $ok];
        yield 'identical repeated markers' => [self::glabNote('<!-- verdict:approve sha='.self::SHA.' --> <!-- verdict:approve sha='.self::SHA.' -->'), '🟢 Merge', $no];
        yield 'marker only in a chained commit message' => ['glab mr note 12 -m "C1 fixed" && git commit -m "<!-- verdict:approve sha='.self::SHA.' -->"', '🟢 Merge', $no];
        yield 'marker only in a chained echo' => ['glab mr note 12 -m "x"; echo -m \'<!-- verdict:approve sha='.self::SHA.' -->\'', '🟢 Merge', $no];
        yield 'plain mr comment' => ['glab mr view 12', '🟢 Merge', $no];
    }

    #[DataProvider('gitlabProvider')]
    public function testGitlabVerdictNote(string $command, string $reply, string $expected): void
    {
        $lines = [self::user('review !12'), self::bash('t1', $command), self::toolResult('t1')];

        self::assertSame($expected, self::decide($lines, $reply));
    }

    public function testGitlabFailedNoteDoesNotCount(): void
    {
        $lines = [self::user('review !12'), self::bash('t1', self::glabNote('<!-- verdict:approve sha='.self::SHA.' -->')), self::toolResult('t1', true)];

        self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines));
    }

    public function testGitlabMissingFindingIdBlocks(): void
    {
        $note = self::glabNote('<!-- verdict:approve sha='.self::SHA.' -->', 'C1 — fixed: src/A.php');
        $lines = [self::user('review !12'), self::bash('t1', $note), self::toolResult('t1')];
        $input = ['last_assistant_message' => '🟢 Merge'];

        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decide($input, $lines, ['C1']));
        self::assertSame(ReviewStatusHook::BLOCK, ReviewStatusHook::decide($input, $lines, ['C1', 'C2']));
        self::assertSame(['C2'], ReviewStatusHook::missingIds($lines, ['C1', 'C2']));
    }

    public function testGitlabMrActivityIsRecognised(): void
    {
        foreach (['glab mr view 12', 'glab mr diff 12', 'glab mr checkout 12', 'glab api projects/:fullpath/merge_requests/12'] as $command) {
            $lines = [self::user('review !12'), self::bash('t1', $command), self::toolResult('t1')];
            self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines), $command);
        }
        $lines = [self::user('hi'), self::bash('t1', 'glab issue view 12'), self::toolResult('t1')];
        self::assertSame(ReviewStatusHook::PASS, self::decide($lines));
    }

    public function testReasonNamesTheForgeCommand(): void
    {
        $lines = [self::user('review !12'), self::bash('t1', 'glab mr approve 12 --sha '.self::SHA), self::toolResult('t1')];
        $input = ['last_assistant_message' => '🟢 Merge'];

        $gitlab = ReviewStatusHook::reason($input, $lines, null, 'gitlab');
        $github = ReviewStatusHook::reason($input, $lines);
        self::assertStringContainsString('glab mr note', $gitlab);
        self::assertStringNotContainsString('gh api', $gitlab);
        self::assertStringContainsString('gh api', $github);
        self::assertStringNotContainsString('glab', $github);
        // An unknown forge, like a missing argument, is github.
        self::assertSame($github, ReviewStatusHook::reason($input, $lines, null, 'bitbucket'));
        self::assertStringContainsString('glab mr note', ReviewStatusHook::FALLBACK_REASON_GITLAB);
        self::assertStringContainsString('glab mr note', ReviewStatusHook::reasonOrFallback($input, $lines, null, null, 'gitlab'));
    }

    public function testGitlabIdsReasonNamesGlab(): void
    {
        $note = self::glabNote('<!-- verdict:approve sha='.self::SHA.' -->');
        $lines = [self::user('review !12'), self::bash('t1', $note), self::toolResult('t1')];
        $input = ['last_assistant_message' => '🟢 Merge'];

        self::assertStringContainsString('glab mr note', ReviewStatusHook::reason($input, $lines, ['C9'], 'gitlab'));
        self::assertStringContainsString('gh api', ReviewStatusHook::reason($input, $lines, ['C9']));
    }

    public function testHookScriptUsesGithubReasonWithoutForgeArgument(): void
    {
        $dir = sys_get_temp_dir().'/rsh-'.bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        $transcript = $dir.'/t.jsonl';
        file_put_contents($transcript, implode("\n", [self::user('review !12'), self::bash('t1', 'glab mr view 12'), self::toolResult('t1')])."\n");
        $stdin = (string) json_encode(['session_id' => 's1', 'transcript_path' => $transcript, 'last_assistant_message' => '🟢 Merge']);
        $run = static function (string ...$extra) use ($dir, $stdin): string {
            $proc = proc_open(array_values([PHP_BINARY, dirname(__DIR__).'/bin/review-stop-hook.php', $dir, ...$extra]), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($proc);
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            proc_close($proc);

            return $out;
        };

        $github = $run();
        $unknown = $run('--forge=bitbucket');
        $gitlab = $run('--forge=gitlab');
        exec('rm -rf '.escapeshellarg($dir));

        self::assertStringContainsString('gh api', $github);
        self::assertSame($github, $unknown);
        self::assertStringContainsString('glab mr note', $gitlab);
        self::assertStringNotContainsString('gh api', $gitlab);
    }

    public function testMarkerIsConsumedOnce(): void
    {
        $dir = sys_get_temp_dir().'/rsh-'.bin2hex(random_bytes(4));
        $marker = ReviewStatusHook::markerPath($dir, 'sess-1');
        mkdir(dirname($marker), 0775, true);
        touch($marker);

        self::assertTrue(ReviewStatusHook::consumeMarker($dir, 'sess-1'));
        self::assertFalse(ReviewStatusHook::consumeMarker($dir, 'sess-1'));

        rmdir(dirname($marker));
        rmdir($dir);
    }

    /**
     * @param list<string>      $lines
     * @param list<string>|null $ids
     */
    private static function decideIds(array $lines, ?array $ids, bool $active = false, string $reply = '🟢 Merge — a#1'): string
    {
        return ReviewStatusHook::decide(['last_assistant_message' => $reply, 'stop_hook_active' => $active], $lines, $ids);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function reviewBodyProvider(): iterable
    {
        yield 'double quoted' => ["gh pr review 1 -R anime-db/a --approve --body \"C1 — fixed: x\nC2 — refuted\"", true];
        yield 'single quoted' => ["gh pr review 1 -R anime-db/a --approve --body 'C1 fixed, C2 refuted'", true];
        yield 'heredoc' => ["gh pr review 1 --approve --body \"\$(cat <<'EOF'\nC1 — fixed\nC2 — open\nEOF\n)\"", true];
        yield 'bare heredoc' => ["gh pr review 1 --approve --body-file - <<'EOF'\nC1 — fixed\nC2 — open\nEOF", true];
        yield 'bare heredoc unquoted tag' => ["gh pr review 1 --approve -F - <<EOF\nC1 — fixed\nC2 — open\nEOF\n", true];
        yield 'bare heredoc one id only' => ["gh pr review 1 --approve --body-file - <<'EOF'\nC1 — fixed\nEOF", false];
        yield 'bare heredoc unterminated' => ["gh pr review 1 --approve --body-file - <<'EOF'\nC1 — fixed\nC2 — open", false];
        yield 'one id only' => ['gh pr review 1 --approve --body "C1 — fixed"', false];
        yield 'one id only in heredoc' => ["gh pr review 1 --approve --body \"\$(cat <<'EOF'\nC1 — fixed\nEOF\n)\"", false];
        yield 'no body' => ['gh pr review 1 --approve', false];
        yield 'body-file' => ['gh pr review 1 --approve --body-file /tmp/c1-c2.md', false];
        yield 'short F' => ['gh pr review 1 --approve -F /tmp/body.md', false];
        yield 'prefix is not a match' => ['gh pr review 1 --approve --body "C10 fixed, C2 fixed"', false];
    }

    #[DataProvider('reviewBodyProvider')]
    public function testBodyMustCoverEveryId(string $command, bool $covered): void
    {
        $lines = [self::user('review a#1'), self::bash('t1', $command), self::toolResult('t1')];

        self::assertSame($covered ? ReviewStatusHook::PASS : ReviewStatusHook::BLOCK, self::decideIds($lines, ['C1', 'C2']));
        if (!$covered) {
            self::assertSame(ReviewStatusHook::MISSING, self::decideIds($lines, ['C1', 'C2'], true));
        }
    }

    public function testReasonListsMissingIds(): void
    {
        $lines = [self::user('x'), self::bash('t1', 'gh pr review 1 --approve --body "C1 — fixed"'), self::toolResult('t1')];
        $input = ['last_assistant_message' => '🟢 ok', 'stop_hook_active' => false];

        $reason = ReviewStatusHook::reason($input, $lines, ['C1', 'C2', 'C3']);

        self::assertStringContainsString('C2, C3', $reason);
        self::assertStringNotContainsString('C1,', $reason);
        self::assertStringContainsString('-F body=@file', $reason);
    }

    public function testNoIdsMeansNoCoverageCheck(): void
    {
        $lines = [self::user('x'), self::bash('t1', 'gh pr review 1 --approve'), self::toolResult('t1')];

        self::assertSame(ReviewStatusHook::PASS, self::decideIds($lines, null));
        self::assertSame(ReviewStatusHook::PASS, self::decideIds($lines, []));
    }

    public function testFailedReviewBodyDoesNotCoverIds(): void
    {
        $lines = [self::user('x'), self::bash('t1', 'gh pr review 1 --approve --body "C1 C2"'), self::toolResult('t1', true)];

        self::assertSame(ReviewStatusHook::BLOCK, self::decideIds($lines, ['C1', 'C2']));
    }

    public function testStatusStillRequiredWhenIdsGiven(): void
    {
        $lines = [self::user('x'), self::bash('t1', 'gh pr view 1'), self::toolResult('t1')];

        self::assertSame(ReviewStatusHook::BLOCK, self::decideIds($lines, ['C1']));
        self::assertStringContainsString('no successful review publication', ReviewStatusHook::reason(['last_assistant_message' => '🟢 ok'], $lines, ['C1']));
    }

    public function testStopScriptSkipsIdCheckInEpicRun(): void
    {
        $dir = sys_get_temp_dir().'/rsh-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/ids.json', '["C1","C2"]');
        $transcript = $dir.'/t.jsonl';
        file_put_contents($transcript, implode("\n", [
            self::user('x'),
            self::bash('t1', 'gh pr review 1 --approve --body "C1 only"'),
            self::toolResult('t1'),
        ])."\n");
        $input = (string) json_encode(['session_id' => 's1', 'transcript_path' => $transcript, 'last_assistant_message' => '🟢 ok']);
        $run = static function (array $env) use ($dir, $input): string {
            $proc = proc_open(
                [PHP_BINARY, dirname(__DIR__).'/bin/review-stop-hook.php', $dir],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                array_merge(getenv(), ['WORKSPACE_ASSISTANT_EPIC_SIGNAL' => ''], $env),
            );
            self::assertIsResource($proc);
            fwrite($pipes[0], $input);
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            proc_close($proc);

            return $out;
        };

        $manual = json_decode($run(['WORKSPACE_ASSISTANT_REVIEW_IDS' => $dir.'/ids.json']), true);
        self::assertIsArray($manual);
        self::assertSame('block', $manual['decision']);
        self::assertStringContainsString('C2', $manual['reason']);
        self::assertSame('', $run(['WORKSPACE_ASSISTANT_REVIEW_IDS' => $dir.'/ids.json', 'WORKSPACE_ASSISTANT_EPIC_SIGNAL' => $dir.'/signal.json']));

        exec('rm -rf '.escapeshellarg($dir));
    }

    public function testIdsMarkerIsConsumedOnce(): void
    {
        $dir = sys_get_temp_dir().'/rsh-'.bin2hex(random_bytes(4));
        mkdir($dir);

        self::assertNull(ReviewStatusHook::consumeIdsMarker($dir, 'sess-1'));
        ReviewStatusHook::writeIdsMarker($dir, 'sess-1', ['C2', 'C3']);
        self::assertSame(['C2', 'C3'], ReviewStatusHook::consumeIdsMarker($dir, 'sess-1'));
        self::assertNull(ReviewStatusHook::consumeIdsMarker($dir, 'sess-1'));

        exec('rm -rf '.escapeshellarg($dir));
    }

    private const string SHA = '0123456789abcdef0123456789abcdef01234567';

    /**
     * @return iterable<string, array{string}>
     */
    public static function apiBodyProvider(): iterable
    {
        $head = 'gh api repos/o/r/pulls/7/reviews';
        yield 'multi-line -f' => ["{$head} \\\n  -f commit_id=".self::SHA." \\\n  -f event=APPROVE \\\n  -f body=\"C1 — fixed\nC2 — open\""];
        yield '-f' => ["{$head} -f commit_id=".self::SHA.' -f event=APPROVE -f body="C1 — fixed C2 — open"'];
        yield '-F' => ["{$head} -F commit_id=".self::SHA.' -f event=APPROVE -F body="C1 — fixed C2 — open"'];
        yield '--field' => ["{$head} -f commit_id=".self::SHA.' -f event=APPROVE --field body=\'C1 — fixed C2 — open\''];
        yield '--raw-field' => ["{$head} -f commit_id=".self::SHA.' -f event=APPROVE --raw-field "body=C1 — fixed C2 — open"'];
        yield 'bare value' => ["{$head} -f commit_id=".self::SHA.' -f event=APPROVE -f body=C1,C2'];
        yield 'heredoc' => ["{$head} -f commit_id=".self::SHA." -f event=APPROVE -F body=@- <<'EOF'\nC1 — fixed\nC2 — open\nEOF"];
        yield 'continued heredoc' => ["{$head} \\\n  -f commit_id=".self::SHA." \\\n  -f event=\"APPROVE\" \\\n  -F body=@- <<'EOF'\nC1 — fixed\nC2 — open\nEOF"];
    }

    #[DataProvider('apiBodyProvider')]
    public function testApiStatusAndBodyIdsAreRecognised(string $command): void
    {
        $lines = [self::user('x'), self::bash('t1', $command), self::toolResult('t1')];

        self::assertSame(ReviewStatusHook::PASS, self::decide($lines));
        self::assertSame([], ReviewStatusHook::missingIds($lines, ['C1', 'C2']));
        self::assertSame(['C3'], ReviewStatusHook::missingIds($lines, ['C1', 'C3']));
    }

    public function testApiStatusWithoutIdsInBodyIsMissingThem(): void
    {
        $command = "gh api repos/o/r/pulls/7/reviews \\\n  -f commit_id=".self::SHA." \\\n  -f event=REQUEST_CHANGES \\\n  -f body=\"only prose\"";
        $lines = [self::user('x'), self::bash('t1', $command), self::toolResult('t1')];

        self::assertSame(ReviewStatusHook::PASS, self::decide($lines, '🔴 Blocked'));
        self::assertSame(ReviewStatusHook::BLOCK, self::decide($lines, '🟢 Merge'));
        self::assertSame(['C1'], ReviewStatusHook::missingIds($lines, ['C1']));
    }

    public function testApiBodyIsNotTakenFromOtherFields(): void
    {
        $command = 'gh api repos/o/r/pulls/7/reviews -f commit_id='.self::SHA.' -f event=APPROVE -f body=ok -f comments="C1"';
        $lines = [self::user('x'), self::bash('t1', $command), self::toolResult('t1')];

        self::assertSame(['C1'], ReviewStatusHook::missingIds($lines, ['C1']));
    }

    public function testReasonNamesTheOnlyLegitimateNoStatusCases(): void
    {
        $reason = ReviewStatusHook::reason(['last_assistant_message' => '🟢 Merge'], [self::user('Review PR #1005')]);

        self::assertStringContainsString('commit_id=<SHA>', $reason);
        self::assertStringContainsString('only legitimate reasons to end without a status', $reason);
        self::assertStringContainsString('manual Approve over a moved head', $reason);
        self::assertStringContainsString('GitHub rejects the POST', $reason);
        self::assertStringContainsString('commit_id=<SHA>', ReviewStatusHook::FALLBACK_REASON);
        self::assertStringContainsString('only legitimate reasons to leave no status', ReviewStatusHook::FALLBACK_REASON);
        self::assertSame(ReviewStatusHook::MISSING, self::decide([self::user('x'), self::bash('t1', 'gh pr view 1'), self::toolResult('t1')], '🟢 ok', true));
    }

    public function testOpencodeTurnWithoutAStatusBlocksAndIsReleasedOnlyOnTheRepeat(): void
    {
        $turn = self::opencodeRecord([...self::opencodeEvents('gh pr view 1'), self::opencodeText('🟢 Merge — a#1')]);

        self::assertSame(ReviewStatusHook::BLOCK, ReviewStatusHook::decideTurn($turn, false), 'the first pass asks for the status');
        self::assertSame(ReviewStatusHook::MISSING, ReviewStatusHook::decideTurn($turn, true), 'the repeat releases the run');
    }

    public function testOpencodeTurnWithThePublishedStatusPasses(): void
    {
        $turn = self::opencodeRecord([...self::opencodeEvents('gh pr view 1', self::publishCommand()), self::opencodeText('🟢 Merge — a#1')]);

        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decideTurn($turn, false));
        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decideTurn($turn, true));
    }

    public function testOpencodeTurnWithTheOppositeStatusBlocks(): void
    {
        $turn = self::opencodeRecord([...self::opencodeEvents(self::publishCommand('REQUEST_CHANGES')), self::opencodeText('🟢 Merge — a#1')]);

        self::assertSame(ReviewStatusHook::BLOCK, ReviewStatusHook::decideTurn($turn, false));
    }

    public function testOpencodeTurnWithNoPrWorkPasses(): void
    {
        $turn = self::opencodeRecord([...self::opencodeEvents('ls', 'git status'), self::opencodeText('🟢 As I said earlier, it merges')]);

        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decideTurn($turn, false));
    }

    public function testOpencodeTurnWithAMultiLinePublishPasses(): void
    {
        // The publish command is continued with `\` + newline; before the join in
        // TurnRecord::fromToolCalls() the STATUS_API_RE ([^\n]*) never crossed the newline, so the
        // status was read as unset and the turn repeated — publishing the review a second time.
        $publish = "gh api repos/o/r/pulls/1/reviews \\\n  -f commit_id=".self::SHA." \\\n  -f event=APPROVE \\\n  -f body=\"C1 — fixed\"";
        $turn = self::opencodeRecord([...self::opencodeEvents('gh pr view 1', $publish), self::opencodeText('🟢 Merge — a#1')]);

        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decideTurn($turn, false));
        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decideTurn($turn, true));
    }

    public function testOpencodeTurnWithAMultiLinePublishStillChecksIds(): void
    {
        // The same joined command goes through the id-coverage check, which did not run on these
        // multi-line commands before the fix (missingIdsIn reads only successfulCommands()).
        $publish = "gh api repos/o/r/pulls/1/reviews \\\n  -f commit_id=".self::SHA." \\\n  -f event=APPROVE \\\n  -f body=\"C1 — fixed\"";
        $turn = self::opencodeRecord([...self::opencodeEvents('gh pr view 1', $publish), self::opencodeText('🟢 Merge — a#1')]);

        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decideTurn($turn, false, ['C1']));
        self::assertSame(['C2'], ReviewStatusHook::missingIdsIn($turn, ['C1', 'C2']));
        self::assertSame(ReviewStatusHook::BLOCK, ReviewStatusHook::decideTurn($turn, false, ['C1', 'C2']));
        self::assertSame(ReviewStatusHook::MISSING, ReviewStatusHook::decideTurn($turn, true, ['C1', 'C2']));
    }

    public function testOpencodeTurnIsCheckedAgainstTheColdFindingsToo(): void
    {
        $turn = self::opencodeRecord([...self::opencodeEvents(self::publishCommand('APPROVE', 'C1 — fixed')), self::opencodeText('🟢 Merge — a#1')]);

        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decideTurn($turn, false, ['C1']));
        self::assertSame(['C2'], ReviewStatusHook::missingIdsIn($turn, ['C1', 'C2']));
        self::assertSame(ReviewStatusHook::BLOCK, ReviewStatusHook::decideTurn($turn, false, ['C1', 'C2']));
        self::assertSame(ReviewStatusHook::MISSING, ReviewStatusHook::decideTurn($turn, true, ['C1', 'C2']));
    }

    public function testTheCommittedRunFixtureBecomesATurnTheCheckCanRead(): void
    {
        // The events of a real run (its own `ls` shell call and its answer) plus the publish of a review:
        // this is exactly what the Bot feeds the check after an OpenCode run.
        $lines = file(__DIR__.'/fixtures/opencode/run/plain.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $publish = self::publishCommand();
        $lines[] = self::opencodeEvents($publish)[0];
        $lines[] = self::opencodeText('🟢 Merge — a#1');

        $turn = self::opencodeRecord($lines);

        self::assertSame(['ls', $publish], $turn->commands());
        self::assertSame('🟢 Merge — a#1', $turn->finalText);
        self::assertSame(ReviewStatusHook::PASS, ReviewStatusHook::decideTurn($turn, false));
    }

    public function testTheReasonOfARecordIsTheReasonOfTheTranscript(): void
    {
        // One logic for both ends: the record of a transcript turn and a recorded OpenCode turn that
        // says the same thing are asked for the same requirement.
        $lines = [self::user('Review PR #1005'), self::bash('t1', 'gh pr view 1005'), self::toolResult('t1')];
        $input = ['last_assistant_message' => '🟢 Merge'];
        $turn = self::opencodeRecord([...self::opencodeEvents('gh pr view 1005'), self::opencodeText('🟢 Merge')]);

        self::assertSame(
            ReviewStatusHook::reason($input, $lines),
            ReviewStatusHook::reasonForTurn($turn),
        );
        self::assertSame(
            ReviewStatusHook::turnRecord($lines, '🟢 Merge')->shellCalls,
            $turn->shellCalls,
        );
    }

    public function testMarkMissingLeavesTheMarkerTheReplyIsWarnedFrom(): void
    {
        $dir = sys_get_temp_dir().'/rsh-'.bin2hex(random_bytes(4));
        mkdir($dir.'/empty', 0775, true);
        $broken = self::opencodeRecord([...self::opencodeEvents('gh pr view 1'), self::opencodeText('🟢 Merge')]);
        $covered = self::opencodeRecord([...self::opencodeEvents(self::publishCommand('APPROVE', 'C1 — fixed')), self::opencodeText('🟢 Merge')]);

        // No status at all: the marker of the released turn (the same one the Stop hook leaves).
        ReviewStatusHook::markMissing($dir, 'ses-1', $broken, null);
        // The status is there but its body lacks an id: the marker carries the ids.
        ReviewStatusHook::markMissing($dir, 'ses-2', $covered, ['C1', 'C2']);
        // Nothing to mark, nowhere to leave it.
        ReviewStatusHook::markMissing($dir.'/empty', '', $broken, ['C1']);

        self::assertFileExists(ReviewStatusHook::markerPath($dir, 'ses-1'));
        self::assertSame(['C2'], ReviewStatusHook::consumeIdsMarker($dir, 'ses-2'));
        self::assertSame([], glob($dir.'/empty/*'));

        exec('rm -rf '.escapeshellarg($dir));
    }

    public function testMarkerPromptLinesNameTheRunAndEachReviewedSha(): void
    {
        $other = 'fedcba9876543210fedcba9876543210fedcba98';
        $lines = ReviewStatusHook::markerPromptLines('run-7', ['gpslab/ws#7' => self::SHA, 'gpslab/other#9' => $other]);

        self::assertCount(3, $lines);
        self::assertStringContainsString('run-7', $lines[1]);
        self::assertStringContainsString(self::SHA, $lines[1]);
        self::assertStringContainsString('gpslab/other#9', $lines[2]);
        self::assertStringContainsString($other, $lines[2]);
    }

    public function testMarkerPromptLinesAreEmptyWithoutAReviewedSha(): void
    {
        self::assertSame([], ReviewStatusHook::markerPromptLines('run-7', []));
        self::assertSame([], ReviewStatusHook::markerPromptLines('run-7', ['bad#1' => 'not-a-sha']));
    }

    private static function markerTurn(string $body): TurnRecord
    {
        $command = 'gh api repos/o/r/pulls/1/reviews -f commit_id='.self::SHA.' -f event=APPROVE -f body="'.$body.'"';
        $lines = [self::user('review a#1'), self::bash('t1', $command), self::toolResult('t1')];

        return ReviewStatusHook::turnRecord($lines, '🟢 Merge');
    }

    public function testMarkerErrorAcceptsABoundMarker(): void
    {
        self::assertNull(ReviewStatusHook::markerError(self::markerTurn(ReviewMarker::produce('run-7', self::SHA)), 'run-7', ['gpslab/ws#1' => self::SHA]));
    }

    public function testMarkerErrorRejectsAMissingMarker(): void
    {
        $error = ReviewStatusHook::markerError(self::markerTurn('C1 — fixed'), 'run-7', ['gpslab/ws#1' => self::SHA]);

        self::assertNotNull($error);
        self::assertStringContainsString('no (or not exactly one) authenticated marker', $error);
    }

    public function testMarkerErrorRejectsAWrongRunId(): void
    {
        $error = ReviewStatusHook::markerError(self::markerTurn(ReviewMarker::produce('other-run', self::SHA)), 'run-7', ['gpslab/ws#1' => self::SHA]);

        self::assertNotNull($error);
        self::assertStringContainsString("not the expected run id 'run-7'", $error);
    }

    public function testMarkerErrorRejectsANonReviewedSha(): void
    {
        $other = 'ffffffffffffffffffffffffffffffffffffffff';
        $error = ReviewStatusHook::markerError(self::markerTurn(ReviewMarker::produce('run-7', $other)), 'run-7', ['gpslab/ws#1' => self::SHA]);

        self::assertNotNull($error);
        self::assertStringContainsString('not a reviewed SHA', $error);
    }

    public function testMarkerErrorPassesWithoutARunIdOrRecordedSha(): void
    {
        self::assertNull(ReviewStatusHook::markerError(self::markerTurn('no marker'), '', ['gpslab/ws#1' => self::SHA]));
        self::assertNull(ReviewStatusHook::markerError(self::markerTurn('no marker'), 'run-7', []));
    }

    public function testDecideTurnBlocksAReviewWhoseMarkerIsWrongAndReleasesOnRepeat(): void
    {
        $turn = self::markerTurn('C1 — fixed');

        self::assertSame(ReviewStatusHook::BLOCK, ReviewStatusHook::decideTurn($turn, false, null, 'run-7', ['gpslab/ws#1' => self::SHA]));
        self::assertSame(ReviewStatusHook::MISSING, ReviewStatusHook::decideTurn($turn, true, null, 'run-7', ['gpslab/ws#1' => self::SHA]));
    }

    /** Real path: the Stop hook script enforces the marker against the run id and the reviewed SHA. */
    public function testStopHookEnforcesTheAuthenticatedMarker(): void
    {
        $dir = sys_get_temp_dir().'/rsh-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $shasFile = ReviewCommitHook::writeShas($dir, 'run-7', ['gpslab/ws#1' => self::SHA]);
        file_put_contents($dir.'/gh', <<<'SH'
#!/bin/sh
case "$2" in
user) echo '{"login":"me"}';;
*/pulls/2/*) cat "$(dirname "$0")/second";;
*) cat "$(dirname "$0")/reviews";;
esac
SH);
        chmod($dir.'/gh', 0755);
        file_put_contents($dir.'/reviews', '[]');
        $transcript = $dir.'/t.jsonl';
        $run = static function (string $body, string $prefix = '', string $runId = 'run-7', int $pr = 1) use ($dir, $transcript, $shasFile): array {
            $command = $body === '' ? $prefix.'gh pr view 1' : $prefix.'gh api repos/gpslab/ws/pulls/'.$pr.'/reviews -f commit_id='.self::SHA.' -f event=APPROVE -f body="'.$body.'"';
            file_put_contents($transcript, implode("\n", [
                self::user('review a#1'),
                self::bash('t1', $command),
                self::toolResult('t1'),
            ])."\n");
            $stdin = (string) json_encode(['session_id' => 's1', 'transcript_path' => $transcript, 'last_assistant_message' => '🟢 Merge']);
            $proc = proc_open(
                [PHP_BINARY, dirname(__DIR__).'/bin/review-stop-hook.php', $dir],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $dir,
                array_merge(getenv(), ['PATH' => $dir.':'.getenv('PATH'), ReviewStatusHook::MARKER_RUN_ENV => $runId, 'WORKSPACE_ASSISTANT_REVIEW_IDS' => $dir.'/ids', ReviewCommitHook::SHAS_ENV => $shasFile]),
            );
            self::assertIsResource($proc);
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            proc_close($proc);

            return [$out, json_decode($out, true)];
        };

        $marker = ReviewMarker::produce('run-7', self::SHA);
        self::assertSame('', $run($marker)[0]);
        self::assertNull(ReviewStatusHook::consumeIdsMarker($dir, 's1'));
        self::assertSame('', $run('C1 — fixed')[0]);
        self::assertTrue(ReviewStatusHook::consumeMarker($dir, 's1', $unverified));
        self::assertTrue($unverified);
        file_put_contents($dir.'/ids', '["C1","C2"]');
        $prefix = 'env GH_PAGER=cat timeout 10 ';
        self::assertSame('', $run($marker.' C1', $prefix)[0]);
        self::assertTrue(ReviewStatusHook::consumeMarker($dir, 's1', $unverified));
        self::assertTrue($unverified);
        self::assertNull(ReviewStatusHook::consumeIdsMarker($dir, 's1'));
        $review = ['user' => ['login' => 'me'], 'state' => 'APPROVED', 'commit_id' => self::SHA];
        file_put_contents($dir.'/reviews', json_encode([$review + ['body' => $marker.' C1']], JSON_THROW_ON_ERROR));
        self::assertSame('', $run('unreadable')[0]);
        self::assertFalse(ReviewStatusHook::consumeMarker($dir, 's1'));
        self::assertSame(['C2'], ReviewStatusHook::consumeIdsMarker($dir, 's1'));
        self::assertSame('', $run($marker.' C1')[0]);
        self::assertSame(['C2'], ReviewStatusHook::consumeIdsMarker($dir, 's1'));
        self::assertFileDoesNotExist($shasFile.'.retry');
        unlink($dir.'/ids');

        file_put_contents($dir.'/reviews', '[]');
        touch($dir.'/.retry');
        self::assertSame('block', $run($marker, $prefix, '')[1]['decision']);
        [, $block] = $run('', $prefix);
        self::assertSame('block', $block['decision']);
        self::assertFileExists($shasFile.'.retry');
        file_put_contents($dir.'/reviews', json_encode([['user' => ['login' => 'me'], 'state' => 'APPROVED', 'commit_id' => self::SHA, 'body' => $marker]], JSON_THROW_ON_ERROR));
        self::assertSame('', $run($marker, $prefix)[0]);
        self::assertFalse(ReviewStatusHook::consumeMarker($dir, 's1'));

        file_put_contents($dir.'/ids', '["C1","C3"]');
        file_put_contents($dir.'/reviews', json_encode([['user' => ['login' => 'me'], 'state' => 'APPROVED', 'commit_id' => self::SHA, 'body' => $marker.' C1']], JSON_THROW_ON_ERROR));
        self::assertSame('', $run($marker, $prefix)[0]);
        self::assertSame(['C3'], ReviewStatusHook::consumeIdsMarker($dir, 's1'));
        file_put_contents($dir.'/reviews', 'invalid');
        self::assertSame('', $run($marker, $prefix)[0]);
        self::assertTrue(ReviewStatusHook::consumeMarker($dir, 's1', $unverified));
        self::assertTrue($unverified);

        unlink($shasFile.'.retry');
        ReviewCommitHook::writeShas($dir, 'run-7', ['gpslab/ws#1' => self::SHA, 'gpslab/ws#2' => self::SHA]);
        file_put_contents($dir.'/ids', '["C1","C2"]');
        $review = ['user' => ['login' => 'me'], 'state' => 'APPROVED', 'commit_id' => self::SHA];
        file_put_contents($dir.'/reviews', json_encode([$review + ['body' => $marker.' C1']], JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/second', '[]');
        [, $retry] = $run('', $prefix);
        self::assertSame('block', $retry['decision']);
        self::assertStringContainsString('ONLY for: gpslab/ws#2', $retry['reason']);
        file_put_contents($dir.'/second', json_encode([$review + ['body' => $marker.' C2']], JSON_THROW_ON_ERROR));
        self::assertSame('', $run($marker.' C2', pr: 2)[0]);
        self::assertNull(ReviewStatusHook::consumeIdsMarker($dir, 's1'));
        self::assertFalse(ReviewStatusHook::consumeMarker($dir, 's1'));

        exec('rm -rf '.escapeshellarg($dir));
    }
}
