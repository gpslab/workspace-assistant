<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Github;

use GpsLab\WorkspaceAssistant\Coder\Github\GhCliTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GhCliTransport::class)]
final class GhCliTransportTest extends TestCase
{
    private string $root;
    private string $worktree;
    private string $fakeBin;
    private string $log;
    private string $originalPath;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-gh-cli-'.uniqid('', true);
        $this->worktree = $this->root.'/worktree';
        $this->fakeBin = $this->root.'/bin';
        $this->log = $this->root.'/git-calls.log';
        mkdir($this->worktree, 0700, true);
        mkdir($this->fakeBin, 0700, true);
        $this->writeFakeGit();
        $this->originalPath = (string) getenv('PATH');
        putenv('PATH='.$this->fakeBin.':'.$this->originalPath);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->originalPath);
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testFetchUsesAForcedFullyQualifiedHttpsRefspecWithoutAHeadCheck(): void
    {
        $transport = new GhCliTransport($this->worktree);

        $result = $transport->call('fetch', 'example/repo', ['base_ref' => 'master', 'worktree' => $this->worktree], [], 30);

        self::assertSame([], $result, 'The fetch transport action returns no API body.');
        $calls = $this->calls();
        $fetches = array_values(array_filter($calls, static fn (array $args): bool => ($args[0] ?? null) === 'fetch'));
        self::assertCount(1, $fetches, 'Exactly one git fetch is run.');
        self::assertSame(
            ['fetch', 'https://github.com/example/repo.git', '+refs/heads/master:refs/remotes/origin/master'],
            $fetches[0],
            'The fetch must use the HTTPS URL and a forced, fully qualified refspec.',
        );
        foreach ($calls as $args) {
            self::assertNotSame('rev-parse', $args[0] ?? null, 'The fetch action must not run the push-only HEAD check.');
        }
    }

    /** @return list<list<string>> every git invocation the fake recorded, in order */
    private function calls(): array
    {
        $calls = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded) && array_is_list($decoded)) {
                $calls[] = $decoded;
            }
        }

        return $calls;
    }

    /** A fake `git` that records its argv and answers `config` reads with "no matches" (exit 1). */
    private function writeFakeGit(): void
    {
        $script = "#!/usr/bin/env php\n<?php\n"
            .'$log = '.var_export($this->log, true).";\n"
            .'$args = array_slice($argv, 1);'."\n"
            .'file_put_contents($log, json_encode($args, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);'."\n"
            .'exit(($args[0] ?? null) === "config" ? 1 : 0);'."\n";
        file_put_contents($this->fakeBin.'/git', $script);
        chmod($this->fakeBin.'/git', 0755);
    }
}
