<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the entry-point docs (README.md, AGENTS.md) against engine-specific wording on the generic path.
 *
 * The generic path describes one mechanism that any of the four engines — Claude Code, OpenCode, Kimi
 * Code, Codex — can take, so a claim that the product *is* Claude Code, that `claude -p` runs the
 * message, or that a chat topic is a Claude session is false for the other three engines. Each pair
 * below pins one such
 * stale literal; the test asserts only the absence of the exact phrase, so any engine-neutral rewording
 * passes and reverting a fix reds the test.
 */
final class DocsWordingReadmeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stalePhrases(): iterable
    {
        yield 'lead names the product after Claude Code' => ['README.md', 'turns chat messages into Claude Code'];
        yield 'lead sends the message to the Claude CLI' => ['README.md', 'message goes to `claude -p`'];
        yield 'flow diagram names the Claude CLI command' => ['README.md', 'claude -p --resume <session>'];
        yield 'topics caption claims a separate Claude session' => ['README.md', 'separate Claude session'];
        yield 'sessions feature claims per-chat Claude sessions' => ['README.md', 'Per-chat Claude sessions'];
        yield 'files feature hands files to Claude' => ['README.md', 'handed to Claude (inbox)'];
        yield 'files feature names the files Claude puts in the outbox' => ['README.md', 'files Claude puts'];
        yield 'AGENTS lead runs messages through the Claude CLI' => ['AGENTS.md', 'runs them through `claude -p`'];
    }

    #[DataProvider('stalePhrases')]
    public function testEntryDocsHaveNoEngineSpecificWording(string $file, string $stalePhrase): void
    {
        $content = (string) file_get_contents(dirname(__DIR__).'/'.$file);

        self::assertNotSame('', $content, 'Failed to read '.$file);
        self::assertStringNotContainsString($stalePhrase, $content);
    }
}
