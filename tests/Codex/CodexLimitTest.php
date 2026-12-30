<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\ClaudeErrorText;
use GpsLab\WorkspaceAssistant\Codex\CodexLimit;
use GpsLab\WorkspaceAssistant\Locale;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodexLimit::class)]
final class CodexLimitTest extends TestCase
{
    private function classifier(): ClaudeErrorText
    {
        return new ClaudeErrorText(new Locale());
    }

    /**
     * The plan/quota-limit error is non-retryable: waiting does not refill a plan quota, so it must
     * never be classified as a retryable `rate` limit — even when the message carries "rate limit".
     */
    public function testThePlanQuotaLimitErrorIsNotRetryable(): void
    {
        self::assertSame('quota', CodexLimit::classify('You have reached the rate limit of your plan.', $this->classifier()));
        self::assertSame('quota', CodexLimit::classify('Your plan has reached its usage limit.', $this->classifier()));
        self::assertSame('quota', CodexLimit::classify('Plan quota exhausted.', $this->classifier()));
    }

    public function testATransientRateLimitIsRetryable(): void
    {
        self::assertSame('rate', CodexLimit::classify('HTTP 429 Too Many Requests', $this->classifier()));
        self::assertSame('rate', CodexLimit::classify('You are being rate limited.', $this->classifier()));
    }

    public function testABalanceErrorIsNonRetryable(): void
    {
        self::assertSame('quota', CodexLimit::classify('Account balance is exhausted.', $this->classifier()));
        self::assertSame('quota', CodexLimit::classify('Insufficient credits.', $this->classifier()));
    }

    public function testNoErrorIsNotALimit(): void
    {
        self::assertNull(CodexLimit::classify(null, $this->classifier()));
        self::assertNull(CodexLimit::classify('', $this->classifier()));
        self::assertNull(CodexLimit::classify('some unrelated failure', $this->classifier()));
    }
}
