<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests;

use GpsLab\WorkspaceAssistant\Callback\ForkHandler;
use GpsLab\WorkspaceAssistant\Keyboards;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ForkHandler::class)]
final class ForkHandlerTest extends TestCase
{
    public function testSupportsOnlyForkData(): void
    {
        $handler = $this->handler();

        self::assertTrue($handler->supports('fork:0:A'));
        self::assertFalse($handler->supports('commit'));
        self::assertFalse($handler->supports('mode:pm:0'));
    }

    public function testTapEnqueuesLabelAndPassesMessageAndUserIds(): void
    {
        $tg = new FakeTelegram();
        $enqueued = [];
        $handler = new ForkHandler($tg, function (int $chatId, int $threadId, int $messageId, int $userId, string $text) use (&$enqueued): void {
            $enqueued[] = [$chatId, $threadId, $messageId, $userId, $text];
        });

        $handler->handle('cb1', 42, 100, ['message_id' => 555], 'fork:7:A');

        self::assertSame([[100, 7, 555, 42, 'A']], $enqueued);
        self::assertSame([['chat' => 100, 'message_id' => 555, 'markup' => Keyboards::remove()->markup]], $tg->markupEdits);
        self::assertSame([''], $tg->answers);
    }

    public function testLabelWithColonsRoundTrips(): void
    {
        $enqueued = [];
        $handler = new ForkHandler(new FakeTelegram(), function (int $chatId, int $threadId, int $messageId, int $userId, string $text) use (&$enqueued): void {
            $enqueued[] = $text;
        });

        $handler->handle('cb1', 1, 2, ['message_id' => 3], 'fork:0:a:b:c');

        self::assertSame(['a:b:c'], $enqueued);
    }

    public function testMalformedDataAnswersWithoutEnqueueingOrEditing(): void
    {
        $tg = new FakeTelegram();
        $enqueued = [];
        $handler = new ForkHandler($tg, function (int $chatId, int $threadId, int $messageId, int $userId, string $text) use (&$enqueued): void {
            $enqueued[] = $text;
        });

        $handler->handle('cb1', 42, 100, ['message_id' => 555], 'fork:not-a-thread:A');

        self::assertSame([], $enqueued);
        self::assertSame([], $tg->markupEdits);
        self::assertSame([''], $tg->answers);
    }

    private function handler(): ForkHandler
    {
        return new ForkHandler(new FakeTelegram(), static function (): void {});
    }
}
