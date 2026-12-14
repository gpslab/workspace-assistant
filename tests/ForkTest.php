<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests;

use GpsLab\WorkspaceAssistant\Fork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Fork::class)]
final class ForkTest extends TestCase
{
    public function testParsesSingleBlockAndStripsIt(): void
    {
        $text = "Pick one:\n- A: ship it\n- B: wait\n\n```fork\nA\nB\n```";

        self::assertSame([
            'text' => "Pick one:\n- A: ship it\n- B: wait",
            'labels' => ['A', 'B'],
        ], Fork::parseBlock($text));
    }

    public function testTrimsLabelsAndDropsEmptyLines(): void
    {
        $text = "```fork\n  A  \n\nB\n```";

        self::assertSame(['text' => '', 'labels' => ['A', 'B']], Fork::parseBlock($text));
    }

    public function testNormalizesCrlf(): void
    {
        $text = "Pick one:\r\n\r\n```fork\r\nA\r\nB\r\n```";

        self::assertSame([
            'text' => 'Pick one:',
            'labels' => ['A', 'B'],
        ], Fork::parseBlock($text));
    }

    public function testZeroBlocksReturnsNull(): void
    {
        self::assertNull(Fork::parseBlock('just a reply'));
        self::assertNull(Fork::parseBlock("A ```fork\nA\n``` inline is not a block"));
    }

    public function testTwoBlocksReturnsNull(): void
    {
        $text = "```fork\nA\n```\n\n```fork\nB\n```";

        self::assertNull(Fork::parseBlock($text));
    }

    public function testContentAfterTheBlockIsKept(): void
    {
        self::assertSame(
            ['text' => "lead\n\ntail", 'labels' => ['A']],
            Fork::parseBlock("lead\n```fork\nA\n```\ntail"),
        );
    }

    public function testParsesCallbackData(): void
    {
        self::assertSame(['thread_id' => 0, 'label' => 'A'], Fork::parseCallbackData('fork:0:A'));
        self::assertSame(['thread_id' => 4323, 'label' => 'B'], Fork::parseCallbackData('fork:4323:B'));
    }

    public function testCallbackDataLabelMayContainColons(): void
    {
        self::assertSame(['thread_id' => 7, 'label' => 'a:b:c'], Fork::parseCallbackData('fork:7:a:b:c'));
    }

    public function testCallbackDataRejectsMalformedValues(): void
    {
        self::assertNull(Fork::parseCallbackData('commit'));
        self::assertNull(Fork::parseCallbackData('fork:0'));
        self::assertNull(Fork::parseCallbackData('fork:x:A'));
        self::assertNull(Fork::parseCallbackData('fork:0:'));
    }
}
