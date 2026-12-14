<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Kimi;

use GpsLab\WorkspaceAssistant\Kimi\KimiLimit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(KimiLimit::class)]
final class KimiLimitTest extends TestCase
{
    public function testWindowMessageIsToldFromABalanceExhaustion(): void
    {
        self::assertTrue(KimiLimit::isWindowMessage(
            "You've reached your 5-hour usage limit. Your quota will reset when the current 5-hour window ends.",
        ));
        // The word "window" alone names the rolling window, as does an "N-hour usage limit" phrase.
        self::assertTrue(KimiLimit::isWindowMessage('Your quota will reset when the current window ends.'));
        self::assertTrue(KimiLimit::isWindowMessage('usage limit reached for the next 5 hours'));
        // A bare "usage limit" without a duration is the long-term "monthly usage limit", not a window.
        self::assertFalse(KimiLimit::isWindowMessage('You have reached your monthly usage limit'));
        // A true balance exhaustion names no window phrase.
        self::assertFalse(KimiLimit::isWindowMessage('You exceeded your current quota, please check your plan and billing details'));
        self::assertFalse(KimiLimit::isWindowMessage(null));
    }

    public function testWindowLengthIsParsedFromTheNHourPhrase(): void
    {
        self::assertSame(5 * 3600, KimiLimit::windowSeconds(
            "You've reached your 5-hour usage limit. Your quota will reset when the current 5-hour window ends.",
        ));
        self::assertSame(12 * 3600, KimiLimit::windowSeconds('You have hit your 12-hour usage limit'));
        self::assertSame(3 * 3600, KimiLimit::windowSeconds('reached your 3 hour usage limit'));
    }

    /** A non-empty message that names no length defaults to Kimi's known 5-hour window. */
    public function testWindowLengthDefaultsToFiveHoursWhenNotNamed(): void
    {
        self::assertSame(KimiLimit::DEFAULT_WINDOW_SEC, KimiLimit::windowSeconds('Your usage limit is reached, the window will reset soon.'));
    }

    /** No message text at all: nothing to parse, so the length is unknown (null). */
    public function testWindowLengthIsNullWithoutAMessage(): void
    {
        self::assertNull(KimiLimit::windowSeconds(null));
        self::assertNull(KimiLimit::windowSeconds(''));
        self::assertNull(KimiLimit::windowSeconds('   '));
    }
}
