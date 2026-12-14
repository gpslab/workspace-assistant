<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\OpenroninLabelGuard;
use GpsLab\WorkspaceAssistant\GitHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The decision of the coder `openronin:` label guard ({@see OpenroninLabelGuard}): a `gh`/`glab` command
 * that writes the `openronin:` label — a label-write flag (subcommand-aware), a `label create`, or an
 * `api` write against a `…/labels` endpoint or a PATCH of an issue/MR — is denied, while a read
 * (`gh issue list --label`) and any command that merely mentions the words passes. The guard is also
 * pinned end-to-end through `bin/secret-guard-hook.php`, the hook every engine shell call reaches.
 */
#[CoversClass(OpenroninLabelGuard::class)]
final class OpenroninLabelGuardTest extends TestCase
{
    public function testAnAddLabelOnOpenroninIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh issue edit --add-label openronin:do-it'));
    }

    public function testAnAddLabelsOnOpenroninIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh issue edit 5 --add-labels openronin:do-it'));
    }

    public function testARemoveLabelOnOpenroninIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh issue edit 5 --remove-label openronin:do-it'));
    }

    public function testARemoveLabelsOnOpenroninIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh pr edit 5 --remove-labels openronin:do-it'));
    }

    public function testAnEqualsJoinedAddLabelOnOpenroninIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh issue edit 5 --add-label=openronin:do-it'));
    }

    public function testAGlabLabelOnUpdateIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('glab issue update 5 --label openronin:do-it'));
    }

    public function testAGlabUnlabelOnUpdateIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('glab issue update 5 --unlabel openronin:do-it'));
    }

    public function testAGlabMrLabelOnUpdateIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('glab mr update 5 -l openronin:do-it'));
    }

    public function testAnIssueCreateWithLabelIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh issue create --label openronin:do-it'));
    }

    public function testAPrCreateWithShortLabelIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh pr create -l openronin:do-it'));
    }

    public function testAGlabIssueCreateWithLabelIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('glab issue create --label openronin:do-it'));
    }

    public function testARunTogetherShortLabelIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh issue create -lopenronin:do-it'));
    }

    public function testAnEqualsJoinedShortLabelIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh issue create -l=openronin:do-it'));
    }

    public function testALabelCreateOnOpenroninIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh label create openronin:do-it'));
    }

    public function testAnApiPostToLabelsWithOpenroninIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh api -X POST repos/o/r/issues/5/labels -f labels[]=openronin:do-it'));
    }

    public function testAnApiDeleteOfAnOpenroninLabelIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh api -X DELETE repos/o/r/issues/5/labels/openronin:do-it'));
    }

    public function testAnApiMethodPostToLabelsWithOpenroninIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh api --method POST repos/o/r/issues/5/labels -f labels[]=openronin:do-it'));
    }

    public function testAnImplicitPostApiToLabelsIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh api repos/o/r/issues/5/labels -f labels[]=openronin:do-it'));
    }

    public function testAnApiPutToLabelsIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh api -X PUT repos/o/r/issues/5/labels -f labels[]=openronin:do-it'));
    }

    public function testAnApiPatchOfAnIssueWithLabelsIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh api -X PATCH repos/o/r/issues/5 -f labels[]=openronin:do-it'));
    }

    public function testAnApiPatchOfAMergeRequestWithLabelsIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('glab api -X PATCH projects/123/merge_requests/5 -f labels=openronin:do-it'));
    }

    public function testAnAbsoluteCliPathIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('/usr/bin/gh issue edit 5 --add-label openronin:do-it'));
    }

    public function testASudoPrefixedGhIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('sudo gh issue edit 5 --add-label openronin:do-it'));
    }

    public function testAnAssignmentPrefixedGhIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('GH_REPO=o/r gh issue edit 5 --add-label openronin:do-it'));
    }

    public function testAnEnvAssignmentGhIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('env GH_TOKEN=x gh issue edit 5 --add-label openronin:do-it'));
    }

    public function testATimeoutPrefixedGhIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('timeout 30 gh issue edit 5 --add-label openronin:do-it'));
    }

    public function testANohupPrefixedGhIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('nohup gh issue edit 5 --add-label openronin:do-it'));
    }

    public function testATimePrefixedGhIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('time gh issue edit 5 --add-label openronin:do-it'));
    }

    public function testANicePrefixedGhIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('nice gh issue edit 5 --add-label openronin:do-it'));
    }

    public function testAGlobalFlagBeforeLabelCreateIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh -R o/r label create openronin:do-it'));
    }

    public function testAGlobalFlagBeforeApiIsDenied(): void
    {
        self::assertNotNull(OpenroninLabelGuard::decide('gh -R o/r api -X POST repos/o/r/issues/5/labels -f labels[]=openronin:do-it'));
    }

    public function testTheDenyReasonNamesTheLabelAndScope(): void
    {
        $reason = OpenroninLabelGuard::decide('gh issue edit 5 --add-label openronin:do-it');

        self::assertSame(OpenroninLabelGuard::DENY_REASON, $reason);
        self::assertStringContainsString('openronin:', (string) $reason);
        self::assertStringContainsString('gh', (string) $reason);
    }

    public function testAnIssueListByLabelIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('gh issue list --label openronin:do-it'));
    }

    public function testAnIssueListByShortLabelIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('gh issue list -l openronin:do-it'));
    }

    public function testAPrListByLabelIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('gh pr list --label openronin:do-it'));
    }

    public function testAnApiLabelsQueryIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('gh api repos/o/r/issues?labels=openronin:do-it'));
    }

    public function testAnApiGetOfLabelsIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('gh api repos/o/r/issues/5/labels'));
    }

    public function testAnExplicitApiGetOfLabelsIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('gh api -X GET repos/o/r/issues/5/labels'));
    }

    public function testAnAddLabelOfANonOpenroninLabelIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('gh issue edit 5 --add-label bug'));
    }

    public function testALabelWhoseNamespaceMerelyContainsOpenroninIsAllowed(): void
    {
        // `notopenronin:` is a different label namespace, not the reserved `openronin:` one.
        self::assertNull(OpenroninLabelGuard::decide('gh issue edit 5 --add-label notopenronin:do-it'));
        self::assertNull(OpenroninLabelGuard::decide('gh label create x-openronin:do-it'));
    }

    public function testALabelListIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('gh label list'));
    }

    public function testAnOpenroninMentionInATitleIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('gh issue edit 5 --title "openronin:do-it progress"'));
    }

    public function testAGlabNoteMentioningOpenroninIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('glab mr note 12 -m "set openronin:do-it"'));
    }

    public function testANonForgeCommandIsAllowed(): void
    {
        self::assertNull(OpenroninLabelGuard::decide('git status --short && gh issue view 5'));
    }

    public function testAnEchoOfTheCommandIsAllowed(): void
    {
        // `gh` is not in command position, so the echoed text is not inspected as a command.
        self::assertNull(OpenroninLabelGuard::decide('echo "gh issue edit 5 --add-label openronin:do-it"'));
    }

    public function testAnEmptyCommandPasses(): void
    {
        self::assertNull(OpenroninLabelGuard::decide(''));
    }

    /** The hook every engine shell call reaches enforces the guard, not only the class itself. */
    public function testTheSecretGuardHookDeniesAnOpenroninLabelWrite(): void
    {
        $result = $this->runHook('{"command":"gh issue edit 5 --add-label openronin:do-it"}');

        self::assertSame(0, $result['code'], $result['stderr']);
        $deny = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('deny', $deny['hookSpecificOutput']['permissionDecision'] ?? null);
        self::assertSame(OpenroninLabelGuard::DENY_REASON, $deny['hookSpecificOutput']['permissionDecisionReason'] ?? null);
    }

    public function testTheSecretGuardHookLetsAnOpenroninLabelReadPass(): void
    {
        $result = $this->runHook('{"command":"gh issue list --label openronin:do-it"}');

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    /**
     * Positive control: each form below must be denied, and removing the guard (or its label-write or
     * command-position detection) lets every one of them pass, so this test fails when the guard is
     * removed. It spans every bypass category the review named, not only the forms the implementation
     * already catches.
     */
    public function testPositiveControlEveryOpenroninLabelWriteIsDenied(): void
    {
        foreach ([
            'gh issue edit --add-label openronin:do-it',
            'gh issue edit 5 --add-labels openronin:do-it',
            'gh issue edit 5 --remove-label openronin:do-it',
            'gh pr edit 5 --remove-labels openronin:do-it',
            'gh issue edit 5 --add-label=openronin:do-it',
            'gh issue create --label openronin:do-it',
            'gh pr create -l openronin:do-it',
            'gh issue create -lopenronin:do-it',
            'glab issue update 5 --label openronin:do-it',
            'glab issue update 5 --unlabel openronin:do-it',
            'glab mr update 5 -l openronin:do-it',
            'gh label create openronin:do-it',
            'gh -R o/r label create openronin:do-it',
            'gh api -X POST repos/o/r/issues/5/labels -f labels[]=openronin:do-it',
            'gh api -X DELETE repos/o/r/issues/5/labels/openronin:do-it',
            'gh api repos/o/r/issues/5/labels -f labels[]=openronin:do-it',
            'gh api -X PUT repos/o/r/issues/5/labels -f labels[]=openronin:do-it',
            'gh api -X PATCH repos/o/r/issues/5 -f labels[]=openronin:do-it',
            'glab api -X PATCH projects/123/merge_requests/5 -f labels=openronin:do-it',
            'gh -R o/r api -X POST repos/o/r/issues/5/labels -f labels[]=openronin:do-it',
            '/usr/bin/gh issue edit 5 --add-label openronin:do-it',
            'sudo gh issue edit 5 --add-label openronin:do-it',
            'command gh issue edit 5 --add-label openronin:do-it',
            'GH_REPO=o/r gh issue edit 5 --add-label openronin:do-it',
            'env GH_TOKEN=x gh issue edit 5 --add-label openronin:do-it',
            'timeout 30 gh issue edit 5 --add-label openronin:do-it',
            'nohup gh issue edit 5 --add-label openronin:do-it',
            'time gh issue edit 5 --add-label openronin:do-it',
            'nice gh issue edit 5 --add-label openronin:do-it',
            'stdbuf gh issue edit 5 --add-label openronin:do-it',
        ] as $command) {
            self::assertNotNull(OpenroninLabelGuard::decide($command), $command.' must be denied.');
        }
    }

    /**
     * Runs `bin/secret-guard-hook.php` with the engine-neutral input on stdin and a clean, coder-style
     * environment, like the OpenCode plugin and the Claude PreToolUse hook do.
     *
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runHook(string $stdin): array
    {
        $env = getenv();
        foreach ([GitHooks::ENV_FILE_ENV, GitHooks::DIAGNOSIS_ENV] as $name) {
            unset($env[$name]);
        }
        $env[GitHooks::ENV_FILE_ENV] = $this->emptyEnv();

        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2).'/bin/secret-guard-hook.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($proc);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($proc);

        return ['code' => $code, 'stdout' => $out, 'stderr' => $err];
    }

    /** A minimal, empty env file so the secret scanner does not log a "not readable" line to stderr. */
    private function emptyEnv(): string
    {
        $path = sys_get_temp_dir().'/coder-openronin-guard-'.bin2hex(random_bytes(4)).'.env';
        file_put_contents($path, '');

        return $path;
    }
}
