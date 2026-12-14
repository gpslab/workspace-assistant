<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Bot;
use GpsLab\WorkspaceAssistant\Coder\Status;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Command\CoderStatusCommand;
use GpsLab\WorkspaceAssistant\Command\CommandRequest;
use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\Database;
use GpsLab\WorkspaceAssistant\ForgeOwners;
use GpsLab\WorkspaceAssistant\GitManager;
use GpsLab\WorkspaceAssistant\SessionFiles;
use GpsLab\WorkspaceAssistant\Tests\FakeTelegram;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CoderStatusCommand::class)]
#[CoversClass(Bot::class)]
final class CoderStatusCommandTest extends TestCase
{
    /** @var list<Store> */
    private array $stores = [];

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->stores as $store) {
            $store->disconnect();
        }
        $this->stores = [];
        foreach ($this->dirs as $dir) {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        $this->dirs = [];
    }

    private function dir(): string
    {
        $dir = sys_get_temp_dir().'/coder-status-cmd-'.uniqid('', true);
        $this->dirs[] = $dir;

        return $dir;
    }

    private function seededStore(): string
    {
        $dir = $this->dir();
        $store = new Store($dir);
        $this->stores[] = $store;
        $store->registerWorker();
        $store->enqueue('example/one', 'branch', 311);
        $store->disconnect();

        return $dir;
    }

    /** Runs the command against the state dir and returns the recording Telegram double. */
    private function invoke(string $dir): FakeTelegram
    {
        $tg = new FakeTelegram();
        (new CoderStatusCommand($dir, $tg))->execute(new CommandRequest(100, 0));

        return $tg;
    }

    public function testRepliesWithTheSharedStatusReport(): void
    {
        $dir = $this->seededStore();
        $expected = (new Status(Store::readOnly($dir)))->report();

        $tg = $this->invoke($dir);

        self::assertCount(1, $tg->sent);
        self::assertSame($expected, $tg->sent[0]['text']);
        self::assertStringContainsString('Coder status', $tg->sent[0]['text']);
        self::assertStringContainsString('example/one issue 311', $tg->sent[0]['text']);
    }

    public function testMissingStoreRepliesNoCoderState(): void
    {
        $dir = $this->dir();

        $tg = $this->invoke($dir);

        self::assertCount(1, $tg->sent);
        self::assertSame('no coder state', $tg->sent[0]['text']);
        self::assertDirectoryDoesNotExist($dir);
    }

    public function testUnreadableStoreRepliesUnreadable(): void
    {
        $dir = $this->dir();
        mkdir($dir);
        file_put_contents($dir.'/coder.sqlite', 'not a database');

        $tg = $this->invoke($dir);

        self::assertCount(1, $tg->sent);
        self::assertStringStartsWith('coder state unreadable: ', $tg->sent[0]['text']);
    }

    public function testConstructsWithoutOpeningTheStore(): void
    {
        $dir = $this->dir();

        // Building the command (and therefore the Bot and LocaleCatalogTest::commandNames()) must
        // not touch the coder store: the directory stays absent and nothing throws.
        $command = new CoderStatusCommand($dir, new FakeTelegram());

        self::assertDirectoryDoesNotExist($dir);
        self::assertSame('coder_status', $command->name());
    }

    public function testCoderStatusIsGatedByTheAllowlist(): void
    {
        $stateDir = $this->seededStore();
        $tmp = sys_get_temp_dir();
        $dbDir = $this->dir();
        mkdir($dbDir);
        $tg = new FakeTelegram();
        $bot = $this->bot($dbDir, $tmp, $tg, $stateDir);

        (new \ReflectionMethod(Bot::class, 'dispatch'))->invoke($bot, ['update_id' => 1, 'message' => [
            'message_id' => 1,
            'chat' => ['id' => 100],
            'from' => ['id' => 999],
            'text' => '/coder_status',
        ]]);

        self::assertSame(['Access denied.'], array_column($tg->sent, 'text'));
    }

    public function testCoderStatusReachesAnAllowedUserThroughTheBot(): void
    {
        $stateDir = $this->seededStore();
        $tmp = sys_get_temp_dir();
        $dbDir = $this->dir();
        mkdir($dbDir);
        $tg = new FakeTelegram();
        $bot = $this->bot($dbDir, $tmp, $tg, $stateDir);

        (new \ReflectionMethod(Bot::class, 'dispatch'))->invoke($bot, ['update_id' => 1, 'message' => [
            'message_id' => 1,
            'chat' => ['id' => 100],
            'from' => ['id' => 555],
            'text' => '/coder_status',
        ]]);

        self::assertCount(1, $tg->sent);
        self::assertStringContainsString('Coder status', $tg->sent[0]['text']);
        self::assertStringContainsString('example/one issue 311', $tg->sent[0]['text']);
    }

    private function bot(string $dbDir, string $tmp, FakeTelegram $tg, string $stateDir): Bot
    {
        $config = new Config(
            botToken: 't',
            allowedUserIds: [555],
            repoPath: $tmp,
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
        );

        return new Bot($config, new Database($dbDir), $tg, new GitManager($tmp, 30), new SessionFiles($tmp), coderStateDir: $stateDir);
    }
}
