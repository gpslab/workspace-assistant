<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Publication\LabelReconciler;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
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
        self::assertNotNull($this->readJob($id)['do_it_label_resolved_at'], 'The superseded job stops retrying.');
    }

    public function testRemovalIsIdempotentAndExactlyOncePerJob(): void
    {
        $id = $this->terminalJob(Store::FAILED, '9001', [['name' => PublicationController::DO_IT]], [self::labeledEvent(9001)]);

        $this->reconciler()->reconcile($this->readJob($id));
        // A repeated pass sees the marker and does not remove again.
        $this->reconciler()->reconcile($this->readJob($id));

        self::assertCount(1, $this->removals(), 'A repeated pass must not remove the label again.');
        self::assertSame([], $this->reconciler()->candidates(), 'The marked job is no longer a candidate.');
    }

    public function testCrashAfterRemovalDoesNotRemoveAgain(): void
    {
        // The label is already gone (a removal happened) but the marker was never set: the guard must
        // not re-remove, and the pass sets the marker instead.
        $id = $this->terminalJob(Store::FAILED, '9001', [], [self::labeledEvent(9001)]);

        $this->reconciler()->reconcile($this->readJob($id));

        self::assertSame([], $this->removals(), 'An already-absent label is never removed again.');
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
        return new LabelReconciler($this->store, $this->clients, fn (): int => $this->now);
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
    private function terminalJob(string $state, string $labelEventId, array $labels, array $events): int
    {
        $id = $this->store->enqueue('acme/repo', 'coder/issue-7', 7, diagnostics: [
            'prompt' => 'Implement fixture',
            'label_event_id' => $labelEventId,
        ], now: 100);
        $this->store->registerWorker(1, 100);
        $lease = $this->store->assign(1, 300, 100);
        self::assertNotNull($lease);
        if ($state === Store::FAILED) {
            self::assertTrue($this->store->fail($id, 1, $lease['lease_token'], 'crash', null, 101));
        } else {
            self::assertTrue($this->store->cancel($id, 101, 'author'));
        }
        $this->transport->issues['acme/repo#7'] = ['number' => 7, 'state' => 'open', 'labels' => $labels];
        $this->transport->issueEvents['acme/repo#7'] = $events;

        return $id;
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
