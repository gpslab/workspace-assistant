<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\Checkout;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Checkout::class)]
final class CheckoutTest extends TestCase
{
    public function testPathMapsOwnerAndRepoUnderTheCheckoutsDir(): void
    {
        $checkout = new Checkout('/var/lib/coder-checkouts');

        self::assertSame('/var/lib/coder-checkouts/acme/widget', $checkout->path('acme/widget'));
    }

    public function testPathRejectsARepositoryWithoutASlash(): void
    {
        $checkout = new Checkout('/var/lib/coder-checkouts');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid coder repository 'widget'.");
        $checkout->path('widget');
    }

    public function testPathRejectsARepositoryWithInvalidCharacters(): void
    {
        $checkout = new Checkout('/var/lib/coder-checkouts');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid coder repository 'acme/../widget'.");
        $checkout->path('acme/../widget');
    }
}
