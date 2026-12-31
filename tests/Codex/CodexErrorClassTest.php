<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Codex;

use GpsLab\WorkspaceAssistant\Codex\CodexErrorClass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodexErrorClass::class)]
final class CodexErrorClassTest extends TestCase
{
    public function testAMissingRolloutIsSessionNotFound(): void
    {
        self::assertSame(CodexErrorClass::SessionNotFound, CodexErrorClass::classify('No rollout found for thread id abc-123'));
        self::assertSame(CodexErrorClass::SessionNotFound, CodexErrorClass::classify('no rollout found for thread "abc-123"'));
    }

    public function testAnythingElseIsNotClassified(): void
    {
        self::assertNull(CodexErrorClass::classify(null));
        self::assertNull(CodexErrorClass::classify(''));
        self::assertNull(CodexErrorClass::classify('Your plan has reached its usage limit.'));
        self::assertNull(CodexErrorClass::classify('HTTP 429 Too Many Requests'));
    }
}
