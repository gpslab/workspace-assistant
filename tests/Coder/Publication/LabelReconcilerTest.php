<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Publication\LabelReconciler;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(LabelReconciler::class)]
final class LabelReconcilerTest extends PublicationTestCase
{
    /** @return iterable<string, array{string}> */
    public static function workerTerminalStates(): iterable
    {
        yield 'failed' => [Store::FAILED];
        yield 'worker cancelled' => [Store::CANCELLED];
    }

    #[DataProvider('workerTerminalStates')]
    public function testTerminalJobWithoutPrRemovesDoItLabel(string $state): void
    {
        $id = $this->terminalJob($state, '9001', [
            ['name' => PublicationController::DO_IT],
            ['name' => 'documentation'],
        ], [self::labeledEvent(9001)]);

        $this->reconciler()->reconcile($this->readJob($id));

        $labels = array_map(static fn (array $label): string => (string) $label['name'], $this->transport->issues['acme/repo#7']['labels']);
        self::assertNotContains(PublicationController::DO_IT, $labels, 'The stale do-it label must be removed.');
        self::assertSame(['documentation'], $labels, 'Unrelated labels are left untouched.');
        self::assertCount(1, $this->removals(), 'The label is removed exactly once through the coder identity.');
        self::assertNotNull($this->readJob($id)['do_it_label_resolved_at'], 'The once-per-job marker is set.');

        $comments = $this->comments();
        self::assertCount(1, $comments, 'The drop reason is posted exactly once through the coder identity.');
        self::assertSame('coder', $comments[0]['user']['login'], 'The comment is posted by the coder identity.');
        $body = (string) $comments[0]['body'];
        self::assertStringContainsString('<!-- openronin:do-it-reconcile:'.$id.' -->', $body, 'The comment carries the deterministic per-job marker.');
        self::assertStringContainsString(PublicationController::BOT_MARKER, $body, 'The comment carries the coder compatibility marker.');
    }

    #[DataProvider('workerTerminalStates')]
    public function testFreshRetryLabelIsNotRemoved(string $state): void
    {
        $id = $this->terminalJob($state, '9001', [
            ['name' => PublicationController::DO_IT],
        ], [self::labeledEvent(9001), self::labeledEvent(9002)]);

        $this->reconciler()->reconcile($this->readJob($id));

        $labels = array_map(static fn (array $label): string => (string) $label['name'], $this->transport->issues['acme/repo#7']['labels']);
        self::assertSame([PublicationController::DO_IT], $labels, 'A fresh retry label must never be removed.');
        self::assertSame([], $this->removals());
        self::assertSame([], $this->comments(), 'A fresh retry label must not post a drop reason (the human is retrying).');
        self::assertNotNull($this->readJob($id)['do_it_label_resolved_at'], 'The superseded job stops retrying.');
    }

    public function testRemovalIsIdempotentAndExactlyOncePerJob(): void
    {
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)]);

        $this->reconciler()->reconcile($this->readJob($id));
        // A repeated pass sees the marker and does not remove again.
        $this->reconciler()->reconcile($this->readJob($id));

        self::assertCount(1, $this->removals(), 'A repeated pass must not remove the label again.');
        self::assertCount(1, $this->comments(), 'A repeated pass must not duplicate the drop-reason comment.');
        self::assertSame([], $this->reconciler()->candidates(), 'The marked job is no longer a candidate.');
    }

    public function testCrashAfterRemovalDoesNotRemoveAgain(): void
    {
        // The label is already gone (a removal happened) but the marker was never set: the guard must
        // not re-remove, and the pass sets the marker instead.
        $id = $this->terminalJob(Store::FAILED, '9001', [], [self::labeledEvent(9001)]);

        $this->reconciler()->reconcile($this->readJob($id));

        self::assertSame([], $this->removals(), 'An already-absent label is never removed again.');
        self::assertCount(1, $this->comments(), 'The already-absent label still surfaces the drop reason.');
        self::assertNotNull($this->readJob($id)['do_it_label_resolved_at']);
    }

    public function testDropReasonCommentStatesTheFailureError(): void
    {
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)], error: 'the engine crashed');

        $this->reconciler()->reconcile($this->readJob($id));

        $body = (string) $this->comments()[0]['body'];
        self::assertStringContainsString('The `openronin:do-it` task failed:', $body, 'The sentence states the outcome.');
        self::assertStringContainsString("\n```\nthe engine crashed\n```", $body, 'The raw reason is fenced so it cannot render markdown.');
    }

    public function testDropReasonCommentStatesTheCancellationReason(): void
    {
        $id = $this->terminalJob(Store::CANCELLED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)], cancelReason: 'pause');

        $this->reconciler()->reconcile($this->readJob($id));

        $body = (string) $this->comments()[0]['body'];
        self::assertStringContainsString('The `openronin:do-it` task was cancelled:', $body);
        self::assertStringContainsString("\n```\npause\n```", $body);
    }

    public function testDropReasonCommentFallsBackToTheReconciliationError(): void
    {
        $id = $this->terminalJob(Store::CANCELLED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)], cancelReason: null, reconciliationError: 'process cleanup failed');

        $this->reconciler()->reconcile($this->readJob($id));

        $body = (string) $this->comments()[0]['body'];
        self::assertStringContainsString('The `openronin:do-it` task was cancelled:', $body);
        self::assertStringContainsString("\n```\nprocess cleanup failed\n```", $body);
    }

    public function testCrashBetweenCommentAndRemovalDoesNotDuplicateTheComment(): void
    {
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)]);
        // A prior pass already posted the comment but crashed before removing the label.
        $this->transport->comments['acme/repo#7'] = [[
            'id' => 1,
            'body' => PublicationController::BOT_MARKER."\n<!-- openronin:do-it-reconcile:{$id} -->\nThe `openronin:do-it` task failed: crash",
            'user' => ['login' => 'coder'],
        ]];

        $this->reconciler()->reconcile($this->readJob($id));

        self::assertCount(1, $this->comments(), 'The reconcile must not duplicate the already-posted comment.');
        $labels = array_map(static fn (array $label): string => (string) $label['name'], $this->transport->issues['acme/repo#7']['labels']);
        self::assertNotContains(PublicationController::DO_IT, $labels, 'The label is still removed after the comment is deduplicated.');
    }

    public function testAForgedMarkerFromANonCoderAuthorIsIgnored(): void
    {
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)]);
        // An attacker pre-posts the predictable marker; it must not suppress the coder's real comment.
        $this->transport->comments['acme/repo#7'] = [[
            'id' => 999, 'body' => "forged\n<!-- openronin:do-it-reconcile:{$id} -->", 'user' => ['login' => 'attacker'],
        ]];

        $this->reconciler()->reconcile($this->readJob($id));

        $comments = $this->comments();
        self::assertCount(2, $comments, 'A forged marker must not suppress the coder comment.');
        self::assertSame('coder', $comments[1]['user']['login'], 'The real comment is posted by the coder identity.');
        self::assertStringContainsString('The `openronin:do-it` task failed:', (string) $comments[1]['body']);
    }

    public function testTransientCommentFailureStaysCandidate(): void
    {
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)]);
        $this->transport->httpErrors['comment'] = 500;

        try {
            $this->reconciler()->reconcile($this->readJob($id));
            self::fail('A transient comment failure must surface.');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $this->removals(), 'A failed comment must not remove the label.');
        self::assertNull($this->readJob($id)['do_it_label_resolved_at'], 'A failed comment must not set the marker.');
        self::assertSame([$id], array_column($this->reconciler()->candidates(), 'id'), 'The job retries on the next pass.');
    }

    public function testCommentBodyIsMasked(): void
    {
        $secret = 'ghp_'.str_repeat('aB3dE5gH7jK9', 4);
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)], error: 'leaked token '.$secret);

        $this->reconciler()->reconcile($this->readJob($id));

        $body = (string) $this->comments()[0]['body'];
        self::assertStringNotContainsString($secret, $body, 'A raw secret must not reach the public issue.');
        self::assertStringContainsString('[REDACTED]', $body, 'The secret is masked in place.');
    }

    public function testOversizedErrorIsCappedAndTheJobStillResolves(): void
    {
        $huge = str_repeat('x', 70000);
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)], error: $huge);

        $this->reconciler()->reconcile($this->readJob($id));

        $comments = $this->comments();
        self::assertCount(1, $comments, 'The drop reason is still posted.');
        $body = (string) $comments[0]['body'];
        self::assertLessThanOrEqual(65536, strlen($body), 'The posted body fits within the GitHub body limit.');
        self::assertStringContainsString('…[truncated]', $body, 'The oversized reason is truncated with a sentinel.');
        self::assertStringNotContainsString($huge, $body, 'The full oversized reason is never posted.');
        self::assertCount(1, $this->removals(), 'The label is still removed.');
        self::assertNotNull($this->readJob($id)['do_it_label_resolved_at'], 'The job is resolved, not starved.');
        self::assertSame([], $this->reconciler()->candidates(), 'The job is no longer a candidate.');
    }

    public function testControllerTerminatedJobPostsNoDropReason(): void
    {
        // A controller-terminated job (refusal, author cancellation, merge or close) already told the
        // author; the reconciler only marks it resolved and posts nothing further.
        $id = $this->store->enqueue('acme/repo', 'coder/issue-7', 7, diagnostics: [
            'prompt' => 'Implement fixture',
            'label_event_id' => '9001',
            'terminal' => ['state' => Store::CANCELLED, 'reason' => 'refused', 'at' => 100],
        ], now: 100);
        $this->store->registerWorker(1, 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->cancel($id, 101, 'refused'));
        $this->transport->issues['acme/repo#7'] = ['number' => 7, 'state' => 'open', 'labels' => []];
        $this->transport->issueEvents['acme/repo#7'] = [self::labeledEvent(9001)];

        $this->reconciler()->reconcile($this->readJob($id));

        self::assertSame([], $this->comments(), 'A controller-terminated job posts no drop reason.');
        self::assertNotNull($this->readJob($id)['do_it_label_resolved_at']);
    }

    /** @return iterable<string, array{string}> */
    public static function readFailures(): iterable
    {
        yield 'issue labels' => ['issue'];
        yield 'issue events' => ['issue_events'];
    }

    #[DataProvider('readFailures')]
    public function testReadErrorFailsClosed(string $action): void
    {
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)]);
        $this->transport->httpErrors[$action] = 500;

        try {
            $this->reconciler()->reconcile($this->readJob($id));
            self::fail('A read failure must surface.');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $this->removals(), 'A failed read must not remove the label.');
        self::assertNull($this->readJob($id)['do_it_label_resolved_at'], 'A failed read must not set the marker.');
        self::assertSame([$id], array_column($this->reconciler()->candidates(), 'id'), 'The job retries on the next pass.');
    }

    /** @return iterable<string, array{int}> */
    public static function permanentStatuses(): iterable
    {
        yield 'not found' => [404];
        yield 'gone' => [410];
        yield 'forbidden' => [403];
    }

    #[DataProvider('permanentStatuses')]
    public function testPermanentHttpErrorResolvesTheJob(int $status): void
    {
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)]);
        $this->transport->httpErrors['issue'] = $status;

        $this->reconciler()->reconcile($this->readJob($id));

        self::assertSame([], $this->removals(), 'A permanent refusal must not remove the label.');
        self::assertNotNull($this->readJob($id)['do_it_label_resolved_at'], 'A permanent refusal resolves the job so it stops retrying.');
        self::assertSame([], $this->reconciler()->candidates(), 'The resolved job is no longer a candidate.');
    }

    /** @return iterable<string, array{?string, list<array<string, mixed>>}> */
    public static function unknownProvenance(): iterable
    {
        yield 'no label_event_id' => [null, [self::labeledEvent(9001)]];
        yield 'empty label_event_id' => ['', [self::labeledEvent(9001)]];
        yield 'no labeled do-it event' => ['9001', [['id' => 9001, 'event' => 'mentioned', 'actor' => ['login' => 'peter']]]];
    }

    /** @param list<array<string, mixed>> $events */
    #[DataProvider('unknownProvenance')]
    public function testUnknownProvenanceNeverRemovesTheLabel(?string $labelEventId, array $events): void
    {
        $id = $this->terminalJob(Store::FAILED, $labelEventId, [['name' => PublicationController::DO_IT]], $events);

        $this->reconciler()->reconcile($this->readJob($id));

        $labels = array_map(static fn (array $label): string => (string) $label['name'], $this->transport->issues['acme/repo#7']['labels']);
        self::assertSame([PublicationController::DO_IT], $labels, 'An unknown-provenance label must never be removed.');
        self::assertSame([], $this->removals());
        self::assertNotNull($this->readJob($id)['do_it_label_resolved_at'], 'The job still resolves (stops retrying).');
    }

    public function testNonAllowlistedRepositoryIsSkipped(): void
    {
        $id = $this->store->enqueue('other/repo', 'coder/issue-1', 1, diagnostics: ['prompt' => 'x', 'label_event_id' => '9001'], now: 100);
        $this->store->registerWorker(1, 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'crash', null, 101));

        self::assertSame([], $this->reconciler()->candidates(), 'A repository no longer routed to the coder is skipped.');
        self::assertNull($this->readJob($id)['do_it_label_resolved_at'], 'A skipped job is not marked resolved.');
    }

    public function testDoneAndPublishedJobsAreNotCandidates(): void
    {
        $this->store->registerWorker(1, 100);

        $done = $this->store->enqueue('acme/repo', 'coder/issue-8', 8, diagnostics: ['prompt' => 'x'], now: 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        self::assertTrue($this->store->complete($done, 1, $lease['lease_token'], null, 101));

        $cancelled = $this->store->enqueue('acme/repo', 'coder/issue-9', 9, diagnostics: ['prompt' => 'x', 'label_event_id' => '9001'], now: 100);
        $lease = $this->store->assign(1, 300, 102);
        self::assertNotNull($lease);
        self::assertTrue($this->store->cancel($cancelled, 103, 'author'));

        $published = $this->store->enqueue('acme/repo', 'coder/issue-10', 10, pullRequestNumber: 70, diagnostics: ['prompt' => 'x', 'label_event_id' => '9001'], now: 100);
        $lease = $this->store->assign(1, 300, 104);
        self::assertNotNull($lease);
        self::assertTrue($this->store->cancel($published, 105, 'author'));

        self::assertSame([$cancelled], array_column($this->reconciler()->candidates(), 'id'));
    }

    private function reconciler(): LabelReconciler
    {
        return new LabelReconciler($this->store, $this->clients, new Routing(['acme/repo' => 'coder']), fn (): int => $this->now);
    }

    /** @return array<string, mixed> */
    private function readJob(int $id): array
    {
        $job = $this->store->job($id);
        self::assertNotNull($job);

        return $job;
    }

    /**
     * @param list<array<string, mixed>> $labels
     * @param list<array<string, mixed>> $events
     */
    private function terminalJob(
        string $state,
        ?string $labelEventId,
        array $labels,
        array $events,
        int $issue = 7,
        string $error = 'crash',
        ?string $cancelReason = 'author',
        ?string $reconciliationError = null,
    ): int {
        $diagnostics = ['prompt' => 'Implement fixture'];
        if ($labelEventId !== null) {
            $diagnostics['label_event_id'] = $labelEventId;
        }
        $id = $this->store->enqueue('acme/repo', 'coder/issue-'.$issue, $issue, diagnostics: $diagnostics, now: 100);
        $this->store->registerWorker(1, 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        if ($state === Store::FAILED) {
            self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], $error, null, 101));
        } else {
            self::assertTrue($this->store->cancel($id, 101, $cancelReason));
            if ($reconciliationError !== null) {
                self::assertTrue($this->store->recordCancellationError($id, $reconciliationError, 101));
            }
        }
        $this->transport->issues['acme/repo#'.$issue] = ['number' => $issue, 'state' => 'open', 'labels' => $labels];
        $this->transport->issueEvents['acme/repo#'.$issue] = $events;

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function comments(int $issue = 7): array
    {
        return $this->transport->comments['acme/repo#'.$issue] ?? [];
    }

    /** @return array<string, mixed> */
    private static function labeledEvent(int $id): array
    {
        return ['id' => $id, 'event' => 'labeled', 'actor' => ['login' => 'peter'], 'label' => ['name' => PublicationController::DO_IT]];
    }

    /** @return list<array{actor:string,action:string,repository:string,parameters:array<string, mixed>,push:bool}> */
    private function removals(): array
    {
        return array_values(array_filter(
            $this->transport->writes('remove_label'),
            static fn (array $call): bool => $call['parameters']['label'] === PublicationController::DO_IT,
        ));
    }
}
