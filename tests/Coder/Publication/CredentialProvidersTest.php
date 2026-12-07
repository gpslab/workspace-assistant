<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Github\CredentialProviders;
use GpsLab\WorkspaceAssistant\Env;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CredentialProviders::class)]
final class CredentialProvidersTest extends TestCase
{
    public function testCoderClientBuildsOnlyTheCoderIdentity(): void
    {
        $root = sys_get_temp_dir().'/coder-credential-providers-'.uniqid('', true);
        mkdir($root.'/state', 0700, true);
        $envFile = $root.'/coder.env';
        file_put_contents($envFile, "CODER_GITHUB_LOGIN=coder\nCODER_GITHUB_TOKEN=coder-token\n");
        $transport = new FakeGithubTransport();
        $transport->actors = ['coder-token' => 'coder'];

        try {
            $client = CredentialProviders::coderClient(Env::load($envFile, true), $root.'/state', $transport, 30);

            self::assertSame('coder', $client->selfLogin());
            self::assertSame(['self'], array_column($transport->calls, 'action'));
            self::assertSame(['coder'], array_column($transport->calls, 'actor'));
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    public function testCoderClientRejectsWorkflowScope(): void
    {
        $root = sys_get_temp_dir().'/coder-credential-providers-'.uniqid('', true);
        mkdir($root.'/state', 0700, true);
        $envFile = $root.'/coder.env';
        file_put_contents($envFile, "CODER_GITHUB_LOGIN=coder\nCODER_GITHUB_TOKEN=coder-token\nCODER_GITHUB_TOKEN_SCOPES=repo,workflow\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('workflow');

        try {
            CredentialProviders::coderClient(Env::load($envFile, true), $root.'/state', new FakeGithubTransport(), 30);
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }
}
