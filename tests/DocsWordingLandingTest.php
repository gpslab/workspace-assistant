<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the landing page (docs/index.html) against engine-specific wording on the generic path.
 *
 * The page presents one path that any of the four engines — Claude Code, OpenCode, Kimi Code, Codex —
 * can take, so a claim that the product *is* Claude Code, that `claude -p` runs the message, or that a
 * forum topic is a Claude session is false for the other three engines. Each pair below pins one such
 * stale literal; the test asserts only the absence of the exact phrase, so any engine-neutral
 * rewording passes and reverting a fix reds the test.
 */
final class DocsWordingLandingTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stalePhrases(): iterable
    {
        yield 'title and hero name the product after Claude Code' => ['docs/index.html', 'Claude Code in your git repository'];
        yield 'meta description runs Claude Code' => ['docs/index.html', 'runs Claude Code in a git repository'];
        yield 'open graph and twitter descriptions run Claude Code' => ['docs/index.html', 'with Claude Code, and drive epics'];
        yield 'context and flow name the Claude CLI command' => ['docs/index.html', 'claude -p'];
        yield 'topics caption claims a separate Claude session' => ['docs/index.html', 'separate Claude session'];
        yield 'sessions card claims its own Claude session' => ['docs/index.html', 'own Claude session'];
    }

    #[DataProvider('stalePhrases')]
    public function testLandingPageHasNoEngineSpecificWording(string $file, string $stalePhrase): void
    {
        $content = (string) file_get_contents(dirname(__DIR__).'/'.$file);

        self::assertNotSame('', $content, 'Failed to read '.$file);
        self::assertStringNotContainsString($stalePhrase, $content);
    }
}
