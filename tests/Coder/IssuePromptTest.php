<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\IssuePrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IssuePrompt::class)]
final class IssuePromptTest extends TestCase
{
    public function testSuppliedUrlIsPreserved(): void
    {
        $prompt = IssuePrompt::format('acme/repo', 7, 'Title', 'Body', 'https://example.test/issue/7');

        self::assertStringContainsString('Issue URL: https://example.test/issue/7', $prompt);
        self::assertStringNotContainsString('github.com/acme/repo/issues/7', $prompt);
    }

    public function testMissingUrlUsesTheCanonicalFallback(): void
    {
        $prompt = IssuePrompt::format('acme/repo', 7, 'Title', 'Body');

        self::assertStringContainsString('Issue URL: https://github.com/acme/repo/issues/7', $prompt);
    }

    public function testFormatCarriesTitleBodyAndCommitRules(): void
    {
        self::assertSame(
            "Implement GitHub issue acme/repo#7: Title\n\nBody\n\nIssue URL: https://github.com/acme/repo/issues/7\n"
            .'Work in the isolated local checkout. Do not push, open a pull request, mutate labels, or comment on GitHub.'."\n"
            .'Commit each change with the subject "#7: <short description of what this commit does>" (the issue number is 7).',
            IssuePrompt::format('acme/repo', 7, 'Title', 'Body'),
        );
    }
}
