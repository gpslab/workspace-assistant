<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Epic;

use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\Database;
use GpsLab\WorkspaceAssistant\Delivery;
use GpsLab\WorkspaceAssistant\Epic\Card;
use GpsLab\WorkspaceAssistant\Epic\ChatSurface;
use GpsLab\WorkspaceAssistant\GitManager;
use GpsLab\WorkspaceAssistant\Inbox;
use GpsLab\WorkspaceAssistant\JobRunner;
use GpsLab\WorkspaceAssistant\Kimi\KimiGateGuard;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Memory\MemorySync;
use GpsLab\WorkspaceAssistant\Queue\QueueTexts;
use GpsLab\WorkspaceAssistant\RunnerFactory;
use GpsLab\WorkspaceAssistant\RunState;
use GpsLab\WorkspaceAssistant\SubRepoSync;
use GpsLab\WorkspaceAssistant\Tests\FakeTelegram;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The pause/cancel seams stop the epic's active coder jobs: {@see ChatSurface} and
 * {@see JobRunner} both invoke the `stopJobs` closure the bot wires to
 * {@see \GpsLab\WorkspaceAssistant\Epic\Orchestrator::stopEpicJobs()}.
 */
#[CoversClass(ChatSurface::class)]
#[CoversClass(JobRunner::class)]
final class EpicStopWiringTest extends TestCase
{
    private string $root;
    private Database $db;
    private FakeTelegram $tg;
    private Config $config;
    private Locale $locale;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/epic-stop-'.uniqid('', true);
        foreach (['state', 'outbox', 'inbox'] as $dir) {
            mkdir($this->root.'/'.$dir, 0777, true);
        }
        $this->db = new Database($this->root.'/state');
        $this->tg = new FakeTelegram();
        $this->locale = new Locale();
        $this->config = new Config(
            botToken: 't',
            allowedUserIds: [555],
            repoPath: $this->root,
            forgeRepo: '',
            claudeBin: 'claude',
            claudeTimeout: 30,
            claudeStallTimeout: 900,
            claudeExtraArgs: [],
            claudeAppendSystemPrompt: '',
            stateDir: $this->root.'/state',
            outboxDir: $this->root.'/outbox',
            inboxDir: $this->root.'/inbox',
            pollTimeout: 30,
            gitTimeout: 30,
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    private function card(): Card
    {
        return new Card($this->db, $this->tg, $this->root, '.workspace-assistant/epics', 1800, $this->locale);
    }

    public function testPausingAnEpicStopsItsCoderJobs(): void
    {
        $stopped = [];
        $chat = new ChatSurface(
            $this->db,
            $this->tg,
            $this->config,
            new GitManager($this->root),
            $this->card(),
            $this->locale,
            new KimiGateGuard($this->config, $this->locale),
            function (string $slug) use (&$stopped): void {
                $stopped[] = $slug;
            },
        );
        $this->db->epicCreate('demo', 1, 0, [['task' => 'a#1', 'after' => []]], []);

        $chat->cmdEpic(1, 0, 'pause');

        self::assertSame(['demo'], $stopped, '/epic pause must stop the epic\'s active coder jobs.');
        self::assertSame('paused', $this->db->epicGet('demo')['status'] ?? null);
    }

    public function testCancellingATopicPausesItsEpicAndStopsItsCoderJobs(): void
    {
        $stopped = [];
        $runner = new JobRunner(
            $this->config,
            $this->db,
            $this->tg,
            new GitManager($this->root),
            new Delivery($this->tg, $this->config, $this->locale),
            $this->locale,
            new Inbox($this->tg, $this->config, $this->locale),
            new SubRepoSync($this->config, $this->locale),
            new QueueTexts($this->locale),
            $this->card(),
            new RunState(),
            new RunnerFactory($this->config, $this->locale),
            new MemorySync('', $this->config->stateDir, $this->root),
            stopJobs: function (string $slug) use (&$stopped): void {
                $stopped[] = $slug;
            },
        );
        $this->db->epicCreate('demo', 1, 0, [['task' => 'a#1', 'after' => []]], []);

        $runner->cancelTopic(1, 0);

        self::assertSame(['demo'], $stopped, '/cancel must stop the paused epic\'s active coder jobs.');
        self::assertSame('paused', $this->db->epicGet('demo')['status'] ?? null);
    }
}
