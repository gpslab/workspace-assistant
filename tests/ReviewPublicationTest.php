<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests;

use GpsLab\WorkspaceAssistant\Coder\Review\ReviewMarker;
use GpsLab\WorkspaceAssistant\GhClient;
use GpsLab\WorkspaceAssistant\ReviewCommitHook;
use GpsLab\WorkspaceAssistant\ReviewPublication;
use GpsLab\WorkspaceAssistant\TurnRecord;
use PHPUnit\Framework\TestCase;

final class ReviewPublicationTest extends TestCase
{
    public function testPublicationRecoveryAndRetryInterlock(): void
    {
        $sha = str_repeat('a', 40);
        $targets = ['o/r#1' => $sha, 'o/r#2' => $sha];
        $marker = ReviewMarker::produce('run', $sha);
        $row = ['user' => ['login' => 'Me'], 'state' => 'APPROVED', 'body' => $marker.' C1', 'commit_id' => $sha];
        $other = ['body' => ReviewMarker::produce('other', $sha)] + $row;
        $first = array_fill(0, 100, $other);
        $first[0] = ['state' => 'CHANGES_REQUESTED'] + $row;
        /** @var array<string,array<mixed>|\Throwable> $pages */
        $pages = ['1:1' => $first, '1:2' => [$row], '2:1' => [$other, ['user' => ['login' => 'outsider']] + $row]];
        $reads = 0;
        $gh = new GhClient(runner: static function (array $cmd, int $timeout) use (&$pages, &$reads): array {
            ++$reads;
            if ($timeout <= 0 || $timeout > 8) {
                throw new \RuntimeException('Unbounded');
            }
            $data = ['login' => 'me'];
            if ($cmd[2] !== 'user') {
                if (!preg_match('~/pulls/(\d+)/reviews.*&page=(\d+)~', $cmd[2], $m)) {
                    throw new \RuntimeException('Unexpected endpoint');
                }
                $data = $pages[$m[1].':'.$m[2]];
                if ($data instanceof \Throwable) {
                    throw $data;
                }
            }

            return ['exit' => 0, 'stdout' => json_encode($data, JSON_THROW_ON_ERROR), 'stderr' => ''];
        });
        $check = new ReviewPublication($gh, 'run', 1700000000);
        $post = "env GH_PAGER=cat timeout 10 gh api repos/o/r/pulls/2/reviews -f event=APPROVE -f commit_id=$sha";
        $turn = new TurnRecord([['command' => $post, 'status' => 'error']], '🟢 Merge');
        self::assertSame('block', $check->decide($turn, false, null, 'github', $targets));
        $scope = $check->missing;
        self::assertSame(['o/r#2' => $sha], $scope);
        self::assertNull(ReviewCommitHook::check($post, $targets, $check, $scope));
        self::assertNotNull(ReviewCommitHook::check(str_replace('/2/', '/1/', $post), $targets, $check, $scope));
        $pages['2:1'] = [['body' => $marker.' C2'] + $row];
        self::assertNotNull(ReviewCommitHook::check($post, $targets, $check, $scope));
        self::assertSame('pass', $check->decide($turn, true, ['C1', 'C2'], 'github', $targets));
        self::assertSame('missing', $check->decide($turn, false, ['C3'], 'github', $targets));
        self::assertSame('missing', $check->decide(new TurnRecord($turn->shellCalls, ''), false, null, 'github', $targets));
        self::assertSame('block', $check->decide($turn, false, null, 'gitlab', $targets));
        self::assertSame('block', $check->decide($turn, false, null, 'github', []));
        self::assertSame('missing', $check->decide(new TurnRecord($turn->shellCalls, '🔴 Changes'), false, null, 'github', $targets));
        self::assertSame('missing', $check->decide(new TurnRecord($turn->shellCalls, '🟢 Merge / 🔴 Changes'), false, null, 'github', $targets));
        $invalid = new TurnRecord([['command' => 'gh api repos/o/r/pulls/2/reviews -f event=APPROVE -f body=invalid', 'status' => 'completed']], '🟢 Merge');
        self::assertSame('pass', $check->decide($invalid, false, null, 'github', $targets));
        $success = new TurnRecord([['command' => $post, 'status' => 'completed']], '🟢 Merge');
        self::assertSame('pass', $check->decide($success, false, ['C1', 'C2'], 'github', $targets));
        $corrected = new TurnRecord([
            ['command' => "gh api repos/o/r/pulls/2/reviews -f event=REQUEST_CHANGES -f commit_id=$sha", 'status' => 'completed'],
            ['command' => $post, 'status' => 'completed'],
        ], '🟢 Merge');
        self::assertSame('pass', $check->decide($corrected, false, ['C2'], 'github', ['o/r#2' => $sha]));
        $conflict = new TurnRecord([['command' => str_replace('APPROVE', 'REQUEST_CHANGES', $post), 'status' => 'completed']], '🟢 Merge');
        $before = $reads;
        $valid = new TurnRecord([['command' => "gh api repos/o/r/pulls/2/reviews -f event=APPROVE -f body='$marker C1'", 'status' => 'completed']], '🟢 Merge');
        self::assertSame('pass', $check->decide($valid, false, ['C1'], 'github', $targets));
        self::assertSame('block', $check->decide($success, false, null, 'gitlab', $targets));
        self::assertSame('block', $check->decide($success, false, null, 'github', []));
        foreach (['', '🟢 Merge / 🔴 Changes'] as $reply) {
            self::assertSame('missing', $check->decide(new TurnRecord($success->shellCalls, $reply), false, null, 'github', $targets));
        }
        self::assertSame('missing', $check->decide($conflict, false, null, 'github', $targets));
        self::assertSame($before, $reads);
        $independent = new ReviewPublication($gh, 'new-run', 1700000000);
        self::assertSame('block', $independent->decide($turn, false, null, 'github', $targets));
        self::assertSame($targets, $independent->missing);
        foreach ([
            ['state' => 'CHANGES_REQUESTED'], ['commit_id' => str_repeat('b', 40)],
            ['body' => ReviewMarker::produce('run', str_repeat('b', 40))],
            ['body' => $marker.$marker], ['body' => ''], ['body' => '', 'submitted_at' => '2025-01-01T00:00:00Z'],
        ] as $change) {
            $pages['2:1'] = [$change + $row];
            self::assertSame('missing', $check->decide($turn, false, null, 'github', $targets));
            self::assertSame('missing', $check->decide($success, false, null, 'github', $targets));
            self::assertNotNull(ReviewCommitHook::check($post, $targets, $check, $scope));
        }
        $pages['2:1'] = [['body' => '', 'submitted_at' => '2020-01-01T00:00:00Z'] + $row];
        self::assertSame('block', $check->decide($turn, false, null, 'github', $targets));
        foreach ([new \RuntimeException('timeout'), ['message' => 'error']] as $failure) {
            $pages['2:1'] = $failure;
            self::assertSame('missing', $check->decide($turn, false, null, 'github', $targets));
            self::assertSame('missing', $check->decide($success, false, null, 'github', $targets));
            self::assertNotNull(ReviewCommitHook::check($post, $targets, $check, $scope));
        }
    }
}
