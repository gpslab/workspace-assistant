<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\EngineSession;
use GpsLab\WorkspaceAssistant\Config;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EngineSession::class)]
final class EngineSessionTest extends TestCase
{
    public function testACodexNativeIdIsMarkedWhenPersistedAndStrippedWhenReadBack(): void
    {
        $persisted = EngineSession::persisted(Config::ENGINE_CODEX, 'thread-1');

        self::assertSame('codex:thread-1', $persisted);
        self::assertSame('thread-1', EngineSession::native(Config::ENGINE_CODEX, $persisted));
    }

    public function testANonCodexIdIsPersistedUnmarked(): void
    {
        self::assertSame('thread-1', EngineSession::persisted(Config::ENGINE_KIMI, 'thread-1'));
        self::assertSame('thread-1', EngineSession::native(Config::ENGINE_KIMI, 'thread-1'));
    }

    public function testACodexRunNeverResumesAnUnmarkedLegacyId(): void
    {
        self::assertNull(EngineSession::native(Config::ENGINE_CODEX, 'legacy-claude-session'));
    }

    public function testANonCodexRunNeverResumesAMarkedCodexId(): void
    {
        self::assertNull(EngineSession::native(Config::ENGINE_OPENCODE, 'codex:thread-1'));
    }

    public function testAnEmptyOrNullStoredIdNeverResumes(): void
    {
        self::assertNull(EngineSession::native(Config::ENGINE_CODEX, null));
        self::assertNull(EngineSession::native(Config::ENGINE_CODEX, ''));
        self::assertNull(EngineSession::native(Config::ENGINE_OPENCODE, null));
        self::assertNull(EngineSession::native(Config::ENGINE_OPENCODE, ''));
    }

    public function testPersistingAnEmptyNativeIdIsNullForEveryEngine(): void
    {
        self::assertNull(EngineSession::persisted(Config::ENGINE_CODEX, null));
        self::assertNull(EngineSession::persisted(Config::ENGINE_CODEX, ''));
        self::assertNull(EngineSession::persisted(Config::ENGINE_OPENCODE, null));
    }
}
