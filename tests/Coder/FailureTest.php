<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\ClaudeErrorText;
use GpsLab\WorkspaceAssistant\Coder\Failure;
use GpsLab\WorkspaceAssistant\Kimi\KimiErrorClass;
use GpsLab\WorkspaceAssistant\Kimi\KimiLimit;
use GpsLab\WorkspaceAssistant\Locale;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Failure::class)]
final class FailureTest extends TestCase
{
    private function text(): ClaudeErrorText
    {
        return new ClaudeErrorText(new Locale());
    }

    private function classify(?string $limitClass = null, ?string $errorClass = null, ?string $errorText = null, string $engine = 'claude'): Failure
    {
        return Failure::classify($engine, $limitClass, $errorClass, $errorText, $this->text());
    }

    public function testOpencodeRateLimitClassIsRate(): void
    {
        self::assertSame(Failure::RATE, $this->classify('rate', null, 'Rate limited', 'opencode')->class);
    }

    public function testOpencodeQuotaLimitClassIsQuota(): void
    {
        self::assertSame(Failure::QUOTA, $this->classify('quota', null, null, 'opencode')->class);
    }

    public function testOpencodeErrorTextFallsBackToForeignLimit(): void
    {
        self::assertSame(Failure::QUOTA, $this->classify(null, null, 'insufficient credits', 'opencode')->class);
    }

    public function testOpencodeHasNoWindowSignal(): void
    {
        // "window ends" is a Kimi/Claude signal; opencode never reports it.
        self::assertSame(Failure::CODE, $this->classify(null, null, 'window ends', 'opencode')->class);
    }

    public function testClaudeSessionLimitIsWindow(): void
    {
        self::assertSame(
            Failure::WINDOW,
            $this->classify(null, null, "You've hit your session limit · resets 5:20pm (Europe/Moscow)")->class,
        );
    }

    public function testClaudeWeeklyLimitIsLongLimit(): void
    {
        self::assertSame(
            Failure::LONG_LIMIT,
            $this->classify(null, null, "You've hit your weekly limit · resets Jun 30, 10pm (Europe/Moscow)")->class,
        );
    }

    public function testClaudeForeignQuotaTextIsQuota(): void
    {
        self::assertSame(Failure::QUOTA, $this->classify(null, null, 'Your quota has been exceeded.')->class);
    }

    public function testKimiWindowPhraseWinsOverTheQuotaWord(): void
    {
        // The verbatim Kimi message carries both "window ends" and the word "quota": the window-phrase
        // check must run first, or this would classify as quota.
        $failure = $this->classify(
            'quota', KimiErrorClass::Quota->value,
            '5-hour usage limit reached: your quota window ends in a few hours',
            'kimi',
        );

        self::assertSame(Failure::WINDOW, $failure->class);
        self::assertSame(5 * 3600, $failure->windowSeconds);
    }

    public function testKimiMonthlyIsLongLimit(): void
    {
        self::assertSame(
            Failure::LONG_LIMIT,
            $this->classify(null, null, 'You have reached your monthly usage limit', 'kimi')->class,
        );
    }

    /** "window ends" names the rolling window even without an "N-hour usage limit" phrase. */
    public function testKimiWindowEndsAloneIsWindow(): void
    {
        $failure = $this->classify(null, null, 'Your quota will reset when the current window ends.', 'kimi');

        self::assertSame(Failure::WINDOW, $failure->class);
        self::assertSame(KimiLimit::DEFAULT_WINDOW_SEC, $failure->windowSeconds);
    }

    /** The engine's own `limit_class = window` maps to `WINDOW` even when the text names no phrase. */
    public function testKimiWindowLimitClassMapsToWindow(): void
    {
        $failure = $this->classify('window', KimiErrorClass::Window->value, null, 'kimi');

        self::assertSame(Failure::WINDOW, $failure->class);
    }

    public function testKimiLimitClassRateIsRate(): void
    {
        self::assertSame(Failure::RATE, $this->classify('rate', KimiErrorClass::Rate->value, null, 'kimi')->class);
    }

    public function testKimiQuotaClassIsQuota(): void
    {
        self::assertSame(Failure::QUOTA, $this->classify('quota', KimiErrorClass::Quota->value, null, 'kimi')->class);
    }

    public function testPermissionDeniedIsEnvironmental(): void
    {
        self::assertSame(Failure::ENVIRONMENTAL, $this->classify(null, null, '.git/config: Permission denied')->class);
    }

    public function testSshPermissionDeniedIsForgeNotEnvironmental(): void
    {
        $failure = $this->classify(null, null, 'git@github.com: Permission denied (publickey).');

        self::assertSame(Failure::FORGE, $failure->class);
    }

    public function testPublickeyPermissionDeniedWithoutGitAtIsForge(): void
    {
        $failure = $this->classify(null, null, 'Permission denied (publickey).');

        self::assertSame(Failure::FORGE, $failure->class);
    }

    public function testGitAtWithoutPublickeyIsNotForge(): void
    {
        // A `git@` address in unrelated error text (a clone URL in a code/test failure) is not an SSH
        // authentication failure and must still reach the ordinary code diagnosis.
        $failure = $this->classify(null, null, 'Failed to clone git@github.com:owner/repo.git.');

        self::assertSame(Failure::CODE, $failure->class);
    }

    public function testRateLimitCarriesTheRetryAfterValue(): void
    {
        $failure = $this->classify(null, null, 'Rate limited: Retry-After: 42 seconds');

        self::assertSame(Failure::RATE, $failure->class);
        self::assertSame(42, $failure->retryAfterSeconds);
    }

    public function testCodeFailureHasErrorText(): void
    {
        self::assertSame(Failure::CODE, $this->classify(null, null, 'Local check failed: composer stan (exit 2)')->class);
    }

    public function testEmptyErrorTextIsUnknown(): void
    {
        self::assertSame(Failure::UNKNOWN, $this->classify(null, null, null)->class);
    }

    public function testKimiFailedClassWithoutTextIsCode(): void
    {
        self::assertSame(Failure::CODE, $this->classify(null, KimiErrorClass::Failed->value, null, 'kimi')->class);
    }

    public function testClosedClassSetRejectsAnUnknownClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Failure('not-a-class');
    }
}
