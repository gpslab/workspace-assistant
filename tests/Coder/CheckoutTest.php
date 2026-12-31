<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Checkout;
use GpsLab\WorkspaceAssistant\Coder\Process;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Checkout::class)]
#[CoversClass(Process::class)]
final class CheckoutTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/coder-checkout-'.uniqid('', true);
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    public function testPathMapsOwnerAndRepoUnderTheCheckoutsDir(): void
    {
        $checkout = new Checkout($this->root.'/checkouts');

        self::assertSame($this->root.'/checkouts/acme/widget', $checkout->path('acme/widget'));
    }

    public function testPathRejectsARepositoryWithoutASlash(): void
    {
        $checkout = new Checkout($this->root.'/checkouts');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid coder repository 'widget'.");
        $checkout->path('widget');
    }

    public function testResolveReturnsAnExistingCheckoutPath(): void
    {
        $checkout = new Checkout($this->root.'/checkouts');
        $path = $this->root.'/checkouts/acme/widget';
        mkdir($path, 0700, true);
        $this->git($path, ['init', '-q']);
        $this->git($path, ['config', 'user.name', 'Fixture']);
        $this->git($path, ['config', 'user.email', 'fixture@example.test']);
        file_put_contents($path.'/README.md', "fixture\n");
        $this->git($path, ['add', '-A']);
        $this->git($path, ['commit', '-q', '-m', 'Initial']);

        // The checkout already exists: no clone happens, and the best-effort fetch (no origin) logs
        // a warning without failing. The resolved path is the deterministic checkout.
        self::assertSame($path, $checkout->resolve('acme/widget'));
    }

    /** @param list<string> $arguments */
    private function git(string $cwd, array $arguments): string
    {
        /** @var array<string, string> $environment */
        $environment = getenv();
        $result = Process::run(['git', ...$arguments], $cwd, 30, $environment);
        self::assertSame(0, $result['exit'], $result['stderr'].$result['stdout']);

        return trim($result['stdout']);
    }
}
