<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests;

use GpsLab\WorkspaceAssistant\Bot;
use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\Database;
use GpsLab\WorkspaceAssistant\ForgeOwners;
use GpsLab\WorkspaceAssistant\GitManager;
use GpsLab\WorkspaceAssistant\SessionFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The fork tap wiring in {@see Bot}: the tapped label is enqueued in the baked topic with the
 * author's locale, and a repeated tap of the same button is deduplicated by the fork message id.
 */
#[CoversClass(Bot::class)]
final class ForkQueueTest extends TestCase
{
    private const int USER = 555;

    private string $dir;

    private Database $db;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/forkqueue_'.uniqid('', true);
        mkdir($this->dir, 0777, true);
        $this->db = new Database($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
    }

    public function testTapEnqueuesTheLabelInTheBakedTopicWithTheAuthorsLocale(): void
    {
        $bot = $this->makeBot(new FakeTelegram());
        $this->command($bot, '/lang ru');
        $this->press($bot, 'fork:7:A');

        $items = $this->db->queueWaiting();
        self::assertCount(1, $items);
        self::assertSame(7, $items[0]['thread_id']);
        self::assertSame(55, $items[0]['message_id']);
        self::assertSame('A', $items[0]['parts'][0]['text']);
        self::assertSame('ru', $items[0]['locale']);
    }

    public function testDoubleTapEnqueuesExactlyOneItem(): void
    {
        $bot = $this->makeBot(new FakeTelegram());
        $this->press($bot, 'fork:7:A');
        $this->press($bot, 'fork:7:A');

        $items = $this->db->queueWaiting();
        self::assertCount(1, $items);
        // The second tap must be deduplicated, not merged: with the messageId keying reverted the
        // two taps would merge into one item with two parts ('A\nA').
        self::assertCount(1, $items[0]['parts']);
        self::assertSame('A', $items[0]['parts'][0]['text']);
    }

    private function makeBot(FakeTelegram $tg): Bot
    {
        $tmp = sys_get_temp_dir();
        $config = new Config(
            botToken: 't',
            allowedUserIds: [self::USER],
            repoPath: $this->dir,
            forgeRepo: '',
            claudeBin: 'claude',
            claudeTimeout: 0,
            claudeStallTimeout: 900,
            claudeExtraArgs: [],
            claudeAppendSystemPrompt: '',
            stateDir: $tmp,
            outboxDir: $tmp,
            inboxDir: $tmp,
            pollTimeout: 30,
            gitTimeout: 30,
            forgeOwners: new ForgeOwners(['anime-db']),
            botLocale: 'en',
        );

        return new Bot($config, $this->db, $tg, new GitManager($tmp, 30), new SessionFiles($tmp));
    }

    private function command(Bot $bot, string $text): void
    {
        (new \ReflectionMethod(Bot::class, 'handleCommand'))->invoke($bot, 100, 0, $text, 0, self::USER);
    }

    private function press(Bot $bot, string $data): void
    {
        (new \ReflectionMethod(Bot::class, 'dispatch'))->invoke($bot, ['update_id' => 1, 'callback_query' => [
            'id' => 'cb',
            'from' => ['id' => self::USER],
            'data' => $data,
            'message' => ['message_id' => 55, 'chat' => ['id' => 100]],
        ]]);
    }
}
