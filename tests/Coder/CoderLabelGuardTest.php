<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\Coder\CoderLabelGuard;
use GpsLab\WorkspaceAssistant\GitHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The decision of the coder `coder:` label guard ({@see CoderLabelGuard}): a `gh`/`glab` command
 * that writes the `coder:` label — a label-write flag (subcommand-aware), a `label create`, or an
 * `api` write against a `…/labels` endpoint or a PATCH of an issue/MR — is denied, while a read
 * (`gh issue list --label`) and any command that merely mentions the words passes. The guard is also
 * pinned end-to-end through `bin/secret-guard-hook.php`, the hook every engine shell call reaches.
 */
#[CoversClass(CoderLabelGuard::class)]
final class CoderLabelGuardTest extends TestCase
{
    public function testAnAddLabelOnCoderIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh issue edit --add-label coder:do-it'));
    }

    public function testAnAddLabelsOnCoderIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh issue edit 5 --add-labels coder:do-it'));
    }

    public function testARemoveLabelOnCoderIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh issue edit 5 --remove-label coder:do-it'));
    }

    public function testARemoveLabelsOnCoderIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh pr edit 5 --remove-labels coder:do-it'));
    }

    public function testAnEqualsJoinedAddLabelOnCoderIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh issue edit 5 --add-label=coder:do-it'));
    }

    public function testAGlabLabelOnUpdateIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('glab issue update 5 --label coder:do-it'));
    }

    public function testAGlabUnlabelOnUpdateIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('glab issue update 5 --unlabel coder:do-it'));
    }

    public function testAGlabMrLabelOnUpdateIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('glab mr update 5 -l coder:do-it'));
    }

    public function testAnIssueCreateWithLabelIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh issue create --label coder:do-it'));
    }

    public function testAPrCreateWithShortLabelIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh pr create -l coder:do-it'));
    }

    public function testAGlabIssueCreateWithLabelIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('glab issue create --label coder:do-it'));
    }

    public function testARunTogetherShortLabelIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh issue create -lcoder:do-it'));
    }

    public function testAnEqualsJoinedShortLabelIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh issue create -l=coder:do-it'));
    }

    public function testALabelCreateOnCoderIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh label create coder:do-it'));
    }

    public function testAnApiPostToLabelsWithCoderIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh api -X POST repos/o/r/issues/5/labels -f labels[]=coder:do-it'));
    }

    public function testAnApiDeleteOfACoderLabelIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh api -X DELETE repos/o/r/issues/5/labels/coder:do-it'));
    }

    public function testAnApiMethodPostToLabelsWithCoderIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh api --method POST repos/o/r/issues/5/labels -f labels[]=coder:do-it'));
    }

    public function testAnImplicitPostApiToLabelsIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh api repos/o/r/issues/5/labels -f labels[]=coder:do-it'));
    }

    public function testAnApiPutToLabelsIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh api -X PUT repos/o/r/issues/5/labels -f labels[]=coder:do-it'));
    }

    public function testAnApiPatchOfAnIssueWithLabelsIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh api -X PATCH repos/o/r/issues/5 -f labels[]=coder:do-it'));
    }

    public function testAnApiPatchOfAMergeRequestWithLabelsIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('glab api -X PATCH projects/123/merge_requests/5 -f labels=coder:do-it'));
    }

    public function testAnAbsoluteCliPathIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('/usr/bin/gh issue edit 5 --add-label coder:do-it'));
    }

    public function testASudoPrefixedGhIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('sudo gh issue edit 5 --add-label coder:do-it'));
    }

    public function testAnAssignmentPrefixedGhIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('GH_REPO=o/r gh issue edit 5 --add-label coder:do-it'));
    }

    public function testAnEnvAssignmentGhIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('env GH_TOKEN=x gh issue edit 5 --add-label coder:do-it'));
    }

    public function testATimeoutPrefixedGhIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('timeout 30 gh issue edit 5 --add-label coder:do-it'));
    }

    public function testANohupPrefixedGhIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('nohup gh issue edit 5 --add-label coder:do-it'));
    }

    public function testATimePrefixedGhIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('time gh issue edit 5 --add-label coder:do-it'));
    }

    public function testANicePrefixedGhIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('nice gh issue edit 5 --add-label coder:do-it'));
    }

    public function testAGlobalFlagBeforeLabelCreateIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh -R o/r label create coder:do-it'));
    }

    public function testAGlobalFlagBeforeApiIsDenied(): void
    {
        self::assertNotNull(CoderLabelGuard::decide('gh -R o/r api -X POST repos/o/r/issues/5/labels -f labels[]=coder:do-it'));
    }

    public function testTheDenyReasonNamesTheLabelAndScope(): void
    {
        $reason = CoderLabelGuard::decide('gh issue edit 5 --add-label coder:do-it');

        self::assertSame(CoderLabelGuard::DENY_REASON, $reason);
        self::assertStringContainsString('coder:', (string) $reason);
        self::assertStringContainsString('gh', (string) $reason);
    }

    public function testAnIssueListByLabelIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh issue list --label coder:do-it'));
    }

    public function testAnIssueListByShortLabelIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh issue list -l coder:do-it'));
    }

    public function testAPrListByLabelIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh pr list --label coder:do-it'));
    }

    public function testAnApiLabelsQueryIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh api repos/o/r/issues?labels=coder:do-it'));
    }

    public function testAnApiGetOfLabelsIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh api repos/o/r/issues/5/labels'));
    }

    public function testAnExplicitApiGetOfLabelsIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh api -X GET repos/o/r/issues/5/labels'));
    }

    public function testAnAddLabelOfANonCoderLabelIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh issue edit 5 --add-label bug'));
    }

    public function testALabelWhoseNamespaceMerelyContainsCoderIsAllowed(): void
    {
        // `notcoder:` is a different label namespace, not the reserved `coder:` one.
        self::assertNull(CoderLabelGuard::decide('gh issue edit 5 --add-label notcoder:do-it'));
        self::assertNull(CoderLabelGuard::decide('gh label create x-coder:do-it'));
    }

    public function testALabelListIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh label list'));
    }

    public function testACoderMentionInATitleIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh issue edit 5 --title "coder:do-it progress"'));
    }

    public function testAGlabNoteMentioningCoderIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('glab mr note 12 -m "set coder:do-it"'));
    }

    public function testAProseCoderMentionInAnApiPatchBodyIsAllowed(): void
    {
        // `coder:` followed by a space is prose, not a label value; the PATCH carries no label.
        self::assertNull(CoderLabelGuard::decide('gh api -X PATCH repos/o/r/issues/5 -f body="Note for the coder: …"'));
    }

    public function testAProseCoderMentionInALabelCreateDescriptionIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('gh label create needs-info --description "Ask the coder: …"'));
    }

    public function testANonForgeCommandIsAllowed(): void
    {
        self::assertNull(CoderLabelGuard::decide('git status --short && gh issue view 5'));
    }

    public function testAnEchoOfTheCommandIsAllowed(): void
    {
        // `gh` is not in command position, so the echoed text is not inspected as a command.
        self::assertNull(CoderLabelGuard::decide('echo "gh issue edit 5 --add-label coder:do-it"'));
    }

    public function testAnEmptyCommandPasses(): void
    {
        self::assertNull(CoderLabelGuard::decide(''));
    }

    /** The hook every engine shell call reaches enforces the guard, not only the class itself. */
    public function testTheSecretGuardHookDeniesACoderLabelWrite(): void
    {
        $result = $this->runHook('{"command":"gh issue edit 5 --add-label coder:do-it"}');

        self::assertSame(0, $result['code'], $result['stderr']);
        $deny = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('deny', $deny['hookSpecificOutput']['permissionDecision'] ?? null);
        self::assertSame(CoderLabelGuard::DENY_REASON, $deny['hookSpecificOutput']['permissionDecisionReason'] ?? null);
    }

    public function testTheSecretGuardHookLetsACoderLabelReadPass(): void
    {
        $result = $this->runHook('{"command":"gh issue list --label coder:do-it"}');

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    /**
     * Positive control: each form below must be denied, and removing the guard (or its label-write or
     * command-position detection) lets every one of them pass, so this test fails when the guard is
     * removed. It spans every bypass category the review named, not only the forms the implementation
     * already catches.
     */
    public function testPositiveControlEveryCoderLabelWriteIsDenied(): void
    {
        foreach ([
            'gh issue edit --add-label coder:do-it',
            'gh issue edit 5 --add-labels coder:do-it',
            'gh issue edit 5 --remove-label coder:do-it',
            'gh pr edit 5 --remove-labels coder:do-it',
            'gh issue edit 5 --add-label=coder:do-it',
            'gh issue create --label coder:do-it',
            'gh pr create -l coder:do-it',
            'gh issue create -lcoder:do-it',
            'glab issue update 5 --label coder:do-it',
            'glab issue update 5 --unlabel coder:do-it',
            'glab mr update 5 -l coder:do-it',
            'gh label create coder:do-it',
            'gh -R o/r label create coder:do-it',
            'gh api -X POST repos/o/r/issues/5/labels -f labels[]=coder:do-it',
            'gh api -X DELETE repos/o/r/issues/5/labels/coder:do-it',
            'gh api repos/o/r/issues/5/labels -f labels[]=coder:do-it',
            'gh api -X PUT repos/o/r/issues/5/labels -f labels[]=coder:do-it',
            'gh api -X PATCH repos/o/r/issues/5 -f labels[]=coder:do-it',
            'glab api -X PATCH projects/123/merge_requests/5 -f labels=coder:do-it',
            'gh -R o/r api -X POST repos/o/r/issues/5/labels -f labels[]=coder:do-it',
            '/usr/bin/gh issue edit 5 --add-label coder:do-it',
            'sudo gh issue edit 5 --add-label coder:do-it',
            'command gh issue edit 5 --add-label coder:do-it',
            'GH_REPO=o/r gh issue edit 5 --add-label coder:do-it',
            'env GH_TOKEN=x gh issue edit 5 --add-label coder:do-it',
            'timeout 30 gh issue edit 5 --add-label coder:do-it',
            'nohup gh issue edit 5 --add-label coder:do-it',
            'time gh issue edit 5 --add-label coder:do-it',
            'nice gh issue edit 5 --add-label coder:do-it',
            'stdbuf gh issue edit 5 --add-label coder:do-it',
        ] as $command) {
            self::assertNotNull(CoderLabelGuard::decide($command), $command.' must be denied.');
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
        $path = sys_get_temp_dir().'/coder-label-guard-'.bin2hex(random_bytes(4)).'.env';
        file_put_contents($path, '');

        return $path;
    }
}
