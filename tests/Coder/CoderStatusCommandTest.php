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

/**
 * `/coder-status`: the Telegram surface of the shared `Coder\Status` read-model. It replies with the
 * exact report the CLI prints, fails closed on a missing/unreadable store, opens the store lazily in
 * `execute()` and is gated by the inherited `Config::isAllowed` allowlist, not by a gate of its own.
 */
#[CoversClass(CoderStatusCommand::class)]
#[CoversClass(Status::class)]
#[CoversClass(Store::class)]
final class CoderStatusCommandTest extends TestCase
{
    private const int ALLOWED_USER = 555;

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
        // An idle worker and a queued job render a report with no time-dependent values (no lease,
        // no heartbeat), so the exact `assertSame` below compares two reports generated at slightly
        // different times without a second-boundary race. Leased liveness is covered in StatusTest.
        $store->registerWorker();
        $store->enqueue('example/one', 'branch', 312);
        $store->disconnect();

        return $dir;
    }

    private function execute(string $dir): FakeTelegram
    {
        $tg = new FakeTelegram();
        (new CoderStatusCommand($tg, $dir))->execute(new CommandRequest(100, 0));

        return $tg;
    }

    /** @return list<string> the texts of everything sent so far */
    private function sent(FakeTelegram $tg): array
    {
        return array_map(static fn (array $m): string => $m['text'], $tg->sent);
    }

    public function testRepliesWithTheSharedStatusReport(): void
    {
        $dir = $this->seededStore();

        $tg = $this->execute($dir);

        $store = Store::readOnly($dir);
        $this->stores[] = $store;
        $expected = (new Status($store))->report();
        self::assertSame([$expected], $this->sent($tg), 'the Telegram reply is the single `Coder\Status` read-model, not a second formatting path');
    }

    public function testMissingStoreRepliesNoCoderState(): void
    {
        $dir = $this->dir();

        $tg = $this->execute($dir);

        self::assertSame(['no coder state'], $this->sent($tg));
        self::assertDirectoryDoesNotExist($dir, 'a status peek must not create a missing store');
    }

    public function testUnreadableStoreRepliesUnreadableReason(): void
    {
        $dir = $this->dir();
        mkdir($dir);
        file_put_contents($dir.'/coder.sqlite', 'not a database');

        $tg = $this->execute($dir);

        self::assertCount(1, $this->sent($tg));
        self::assertStringStartsWith('coder state unreadable: ', $this->sent($tg)[0]);
    }

    public function testConstructionIsLazyAndNeverTouchesTheStore(): void
    {
        $dir = $this->dir();

        $command = new CoderStatusCommand(new FakeTelegram(), $dir);

        self::assertSame('coder-status', $command->name());
        self::assertDirectoryDoesNotExist($dir, 'constructing the command must not open or create the store');
    }

    public function testWithoutACoderStateDirRepliesNoCoderState(): void
    {
        $tg = new FakeTelegram();

        (new CoderStatusCommand($tg, null))->execute(new CommandRequest(100, 0));

        self::assertSame(['no coder state'], $this->sent($tg));
    }

    public function testDispatchFromAnAllowedUserRepliesWithTheReport(): void
    {
        $tg = new FakeTelegram();
        $bot = $this->makeBot($tg, $this->seededStore());

        $this->dispatch($bot, self::ALLOWED_USER, '/coder-status');

        self::assertCount(1, $this->sent($tg));
        self::assertStringStartsWith('Coder status', $this->sent($tg)[0]);
    }

    public function testDispatchFromADisallowedUserIsDenied(): void
    {
        $tg = new FakeTelegram();
        $bot = $this->makeBot($tg, $this->seededStore());

        $this->dispatch($bot, self::ALLOWED_USER + 1, '/coder-status');

        self::assertSame(['Access denied.'], $this->sent($tg), '/coder-status is gated by the inherited allowlist, not by a gate of its own');
    }

    private function makeBot(FakeTelegram $tg, string $coderStateDir): Bot
    {
        $dir = $this->dir();
        mkdir($dir, 0777, true);
        $config = new Config(
            botToken: 't',
            allowedUserIds: [self::ALLOWED_USER],
            repoPath: $dir,
            forgeRepo: '',
            claudeBin: 'claude',
            claudeTimeout: 0,
            claudeStallTimeout: 900,
            claudeExtraArgs: [],
            claudeAppendSystemPrompt: '',
            stateDir: $dir,
            outboxDir: $dir,
            inboxDir: $dir,
            pollTimeout: 30,
            gitTimeout: 30,
            forgeOwners: new ForgeOwners(['example']),
        );

        return new Bot($config, new Database($dir), $tg, new GitManager($dir, 30), new SessionFiles($dir), coderStateDir: $coderStateDir);
    }

    private function dispatch(Bot $bot, int $userId, string $text): void
    {
        (new \ReflectionMethod(Bot::class, 'dispatch'))->invoke($bot, ['update_id' => 1, 'message' => [
            'message_id' => 1,
            'chat' => ['id' => 100],
            'from' => ['id' => $userId],
            'text' => $text,
        ]]);
    }
}
