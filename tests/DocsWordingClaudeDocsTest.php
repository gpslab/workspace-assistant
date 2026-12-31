<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the internal docs (.claude-docs/*) and the package description against engine-specific
 * wording on the generic path.
 *
 * The generic path describes one mechanism that any of the four engines — Claude Code, OpenCode, Kimi
 * Code, Codex — can take, so a claim that the mechanism is `claude -p`, that a session is a Claude Code
 * session, or that the product runs Claude Code is false for the other three engines. Each pair below
 * pins one such stale literal; the test asserts only the absence of the exact phrase, so any
 * engine-neutral rewording passes and reverting a fix reds the test.
 *
 * Claude-specific prose that stays (config keys such as `CLAUDE_EXTRA_ARGS`, the `ClaudeRunner` class
 * and its gotchas, and the per-engine sections) is out of scope here and is deliberately not pinned.
 */
final class DocsWordingClaudeDocsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stalePhrases(): iterable
    {
        yield 'context flow sends the message to the Claude CLI' => ['.claude-docs/context.md', 'to `claude -p` in the context'];
        yield 'tick is defined as an isolated claude -p run' => ['.claude-docs/glossary.md', 'an isolated `claude -p` run'];
        yield 'session is defined as a Claude Code session' => ['.claude-docs/glossary.md', 'A **Claude Code** session'];
        yield 'flow diagram names ClaudeRunner::start with the Claude CLI' => ['.claude-docs/internals.md', 'ClaudeRunner::start (claude -p --resume <session>)'];
        yield 'epic run is queued as a claude -p run' => ['.claude-docs/internals.md', 'isolated `claude -p` run (`kind = epic`'];
        yield 'gh is called by the Claude CLI' => ['.claude-docs/operations.md', '`claude -p` calls it'];
        yield 'gh is invoked anew by every claude -p run' => ['.claude-docs/operations.md', 'every `claude -p` run'];
        yield 'subagents run inside the claude -p process' => ['.claude-docs/operations.md', 'the same `claude -p` process'];
        yield 'package description names Claude Code as the product' => ['composer.json', 'runs Claude Code CLI against'];
    }

    #[DataProvider('stalePhrases')]
    public function testClaudeDocsHaveNoEngineSpecificWording(string $file, string $stalePhrase): void
    {
        $content = (string) file_get_contents(dirname(__DIR__).'/'.$file);

        self::assertNotSame('', $content, 'Failed to read '.$file);
        self::assertStringNotContainsString($stalePhrase, $content);
    }
}
