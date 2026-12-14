<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests;

use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\Database;
use GpsLab\WorkspaceAssistant\Delivery;
use GpsLab\WorkspaceAssistant\GitManager;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\RunAnswer;
use GpsLab\WorkspaceAssistant\RunResult;
use GpsLab\WorkspaceAssistant\RunState;
use GpsLab\WorkspaceAssistant\SecretBlocker;
use GpsLab\WorkspaceAssistant\SubRepoSync;
use GpsLab\WorkspaceAssistant\SystemPrompt;
use GpsLab\WorkspaceAssistant\TelegramClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The fork wiring of {@see RunResult::sendResult()}: only a PM reply strips the `fork` block and
 * turns it into buttons, and the buttons survive a reply that goes out as a document (table/too long).
 */
#[CoversClass(RunResult::class)]
final class RunResultForkTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/runresult-fork-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function testPmReplyStripsTheBlockAndPassesTheKeyboard(): void
    {
        $tg = new FakeTelegram();

        $this->send($tg, SystemPrompt::MODE_PM, "Pick one:\n- A: ship it\n- B: wait\n\n```fork\nA\nB\n```");

        self::assertSame("Pick one:\n- A: ship it\n- B: wait", $tg->sent[0]['text']);
        $markup = $tg->sent[0]['markup'];
        self::assertIsArray($markup);
        self::assertSame(['A', 'B'], array_column($markup['inline_keyboard'][0], 'text'));
        self::assertSame(['fork:7:A', 'fork:7:B'], array_column($markup['inline_keyboard'][0], 'callback_data'));
    }

    public function testNonPmReplyKeepsTheBlockAsTextWithoutButtons(): void
    {
        $tg = new FakeTelegram();

        $this->send($tg, SystemPrompt::MODE_ARCH, "Here is how forks work:\n```fork\nA\nB\n```");

        self::assertSame("Here is how forks work:\n```fork\nA\nB\n```", $tg->sent[0]['text']);
        self::assertNull($tg->sent[0]['markup']);
    }

    public function testPmReplyWithATableStillDeliversTheButtonsOnTheDocument(): void
    {
        $tg = new SendRecordingTelegram();

        $this->send($tg, SystemPrompt::MODE_PM, "Pick one:\n\n| label | option |\n|---|---|\n| A | ship it |\n| B | wait |\n\n```fork\nA\nB\n```");

        self::assertSame('sendDocument', $tg->requests[0]['method']);
        $markup = $tg->requests[0]['params']['reply_markup'];
        self::assertSame(['A', 'B'], array_column($markup['inline_keyboard'][0], 'text'));
        self::assertSame(['fork:7:A', 'fork:7:B'], array_column($markup['inline_keyboard'][0], 'callback_data'));
    }

    private function send(TelegramClient $tg, string $mode, string $text): void
    {
        $config = new Config(
            botToken: 'test-token',
            allowedUserIds: [1],
            repoPath: $this->dir,
            forgeRepo: '',
            claudeBin: 'claude',
            claudeTimeout: 0,
            claudeStallTimeout: 900,
            claudeExtraArgs: [],
            claudeAppendSystemPrompt: '',
            stateDir: $this->dir,
            outboxDir: $this->dir,
            inboxDir: $this->dir,
            pollTimeout: 30,
            gitTimeout: 30,
            autoCommit: false,
        );
        $locale = new Locale();
        $db = new Database($this->dir);
        $delivery = new Delivery($tg, $config, $locale);
        $runResult = new RunResult(
            $config,
            $db,
            new GitManager($this->dir, 30),
            new SubRepoSync($config, $locale),
            $delivery,
            $locale,
            new RunState(),
            new SecretBlocker($db, $delivery, $locale),
        );

        $runResult->sendResult(1, 7, new RunAnswer(false, $text, null), 'prompt', $mode);
    }
}

/** Real sendText (table → document) with the transport replaced by a recording. */
final class SendRecordingTelegram extends TelegramClient
{
    /** @var list<array{method: string, params: array<string, mixed>}> */
    public array $requests = [];

    public function __construct()
    {
        parent::__construct('test-token', new Locale());
    }

    protected function request(string $method, array $params, ?int $timeout): array
    {
        $this->requests[] = ['method' => $method, 'params' => $params];

        return ['message_id' => 1];
    }
}
