<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use PHPUnit\Framework\TestCase;

/**
 * Guards the "legacy external executor → coder" rename: none of the artifacts that #398 moved to the
 * `coder:` namespace (the HTML comment markers, the executor constant/value, or a bare legacy-name
 * text) may reappear. The machine labels (`legacy:do-it`, …) renamed by #396 and the deprecated
 * `CODER_LOGINS` alias stay out of scope, so they are deliberately not matched.
 */
final class OpenroninGoneTest extends TestCase
{
    /** The legacy name is split across two constants so the gate never matches its own source. */
    private const LEGACY_OPEN = 'open';

    private const LEGACY_RONIN = 'ronin';

    /** Files that carry the legacy name as a test fixture, not as a renamed artifact. */
    private const SKIP = [
        'tests/Coder/RoutingTest.php',
        'tests/SystemPromptPersonaTest.php',
    ];

    private const DIRS = ['src', 'bin', 'prompts', 'resources/locales', '.claude-docs', 'tests'];

    private const FILES = ['README.md', 'INSTALL.md', 'EPICS.md', 'PROMPTS.md', '.env.dist'];

    public function testNoRenamedArtifactKeepsTheLegacyName(): void
    {
        $root = dirname(__DIR__, 2);
        $hits = [];
        foreach (self::paths($root) as $path) {
            if (in_array(str_replace($root.'/', '', $path), self::SKIP, true)) {
                continue;
            }
            $content = (string) file_get_contents($path);
            if (preg_match_all(self::forbiddenPattern(), $content, $matches) > 0) {
                foreach ($matches[0] as $hit) {
                    $hits[] = str_replace($root.'/', '', $path).': '.$hit;
                }
            }
        }

        self::assertSame([], $hits, "A renamed artifact still carries the legacy name:\n".implode("\n", $hits));
    }

    /** Positive control: the gate fails on a reintroduced marker, executor or bare text. */
    public function testGateDetectsTheLegacyName(): void
    {
        $legacy = self::legacy();
        $pattern = self::forbiddenPattern();

        self::assertSame(1, preg_match($pattern, '<!-- '.$legacy.':bot -->'));
        self::assertSame(1, preg_match($pattern, 'Routing::'.strtoupper($legacy)));
        self::assertSame(1, preg_match($pattern, 'handed to '.$legacy));

        // The machine labels and the deprecated alias are not the gate's concern.
        self::assertSame(0, preg_match($pattern, $legacy.':do-it'));
        self::assertSame(0, preg_match($pattern, strtoupper($legacy).'_LOGINS'));
    }

    private static function legacy(): string
    {
        return self::LEGACY_OPEN.self::LEGACY_RONIN;
    }

    private static function forbiddenPattern(): string
    {
        $legacy = self::legacy();

        return '~'
            .'Routing::'.strtoupper($legacy)
            .'|'.$legacy.':(?:bot|review|response|pr-response|finding-response|stale-review|do-it-reconcile)'
            .'|(?<![A-Za-z0-9_/])'.$legacy.'(?![A-Za-z0-9_:%-])'
            .'~';
    }

    /**
     * @return list<string> absolute paths of every file the gate scans
     */
    private static function paths(string $root): array
    {
        $paths = array_map(static fn (string $file): string => $root.'/'.$file, self::FILES);
        foreach (self::DIRS as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root.'/'.$dir, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $paths[] = $file->getPathname();
                }
            }
        }

        return $paths;
    }
}
