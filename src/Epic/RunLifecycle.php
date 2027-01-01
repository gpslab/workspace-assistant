<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Epic;

use GpsLab\WorkspaceAssistant\Callback\DirtyTreeDecision;
use GpsLab\WorkspaceAssistant\Config;
use GpsLab\WorkspaceAssistant\Database;
use GpsLab\WorkspaceAssistant\Delivery;
use GpsLab\WorkspaceAssistant\Exception\GitStatusException;
use GpsLab\WorkspaceAssistant\Exception\SecretFoundException;
use GpsLab\WorkspaceAssistant\GitManager;
use GpsLab\WorkspaceAssistant\Locale;
use GpsLab\WorkspaceAssistant\Log;
use GpsLab\WorkspaceAssistant\RunResult;
use GpsLab\WorkspaceAssistant\SecretBlocker;

/**
 * What happens when an epic run finishes or fails: the signal is applied, leftovers are committed,
 * a failure is logged and the tree is rolled back.
 */
final class RunLifecycle
{
    /** Failed hot-review runs on one head before the task is blocked. */
    public const int GATE_REVIEW_FAILURES = 2;

    /**
     * @param ?\Closure(string, string): void $block the single guarded epic block transition (block + stop jobs)
     */
    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
        private readonly GitManager $git,
        private readonly Delivery $delivery,
        private readonly Locale $locale,
        private readonly Card $card,
        private readonly EpicNotifier $notifier,
        private readonly RunResult $runResult,
        private readonly DirtyTreeDecision $dirtyTree,
        private readonly ?Orchestrator $orchestrator,
        private readonly SecretBlocker $secretBlocker,
        private readonly ?Forge $forge = null,
        private readonly ?\Closure $block = null,
    ) {
    }

    /**
     * Epic run outcome + GitHub fingerprint AFTER it (the run's own edits do not wake the tick).
     *
     * @param array{run:string, pr:?string}|null $epicRun
     */
    public function finishRemembering(int $chatId, int $threadId, string $slug, ?array $epicRun): void
    {
        try {
            $this->finish($chatId, $threadId, $slug, $epicRun);
        } finally {
            $this->orchestrator?->rememberAfterRun($slug);
        }
    }

    /**
     * Failed epic run, handled without a human: see {@see fail()}; then the fingerprint is remembered.
     *
     * @param array{run:string, pr:?string}|null $epicRun
     */
    public function failRemembering(int $chatId, int $threadId, string $slug, string $reason, ?array $epicRun = null): void
    {
        $this->fail($chatId, $threadId, $slug, $reason, $epicRun);
        $this->orchestrator?->rememberAfterRun($slug);
    }

    /**
     * Epic run finished: the reply text does not go to the topic, the bot reads
     * only the signal. An invalid or missing signal is a run failure (a message
     * to the topic, nothing from the signal is applied).
     *
     * @param array{run:string, pr:?string}|null $epicRun
     */
    private function finish(int $chatId, int $threadId, string $slug, ?array $epicRun = null): void
    {
        try {
            $path = Run::signalPath($this->config->stateDir, $slug);
            $raw = is_file($path) ? file_get_contents($path) : false;
            if ($raw === false) {
                throw new \InvalidArgumentException('signal file not created');
            }
            $epicTasks = array_column($this->db->epicTasks($slug), 'task');
            $signal = Signal::parse($raw, $this->config->forgeOwners, $epicTasks);

            $known = [...$epicTasks, ...array_column($signal->added, 'task')];
            $refs = [...($signal->hold ?? [])];
            foreach ($signal->added as $added) {
                $refs = [...$refs, ...$added['after']];
            }
            foreach ($refs as $ref) {
                if (!in_array($ref, $known, true)) {
                    throw new \InvalidArgumentException($this->locale->t('epicrun.task_not_in_epic', ['ref' => $ref]));
                }
            }
            // A wrong number (or a PR number) in a known repository fails the same way as a wrong
            // repository, so every new task is checked against the forge. Each check is one
            // synchronous `gh` call (up to the GhClient timeout), so once the forge cannot be
            // reached the rest of the tasks are stored without further calls: otherwise a hanging
            // GitHub would stall the whole Bot loop for N × timeout.
            $unchecked = false;
            foreach ($signal->added as $added) {
                if ($unchecked) {
                    continue;
                }
                $exists = $this->taskExists($slug, $added['task']);
                if ($exists === null) {
                    $unchecked = true;
                } elseif (!$exists) {
                    throw new \InvalidArgumentException("added task {$added['task']} does not exist");
                }
            }
        } catch (\InvalidArgumentException $e) {
            Log::line("epic {$slug}: run failed: ".$e->getMessage());
            $this->delivery->deliver($chatId, $threadId, $this->locale->t('epicrun.signal_invalid', ['slug' => $slug, 'error' => $e->getMessage()]));
            $this->fail($chatId, $threadId, $slug, 'invalid signal: '.$e->getMessage(), $epicRun);

            return;
        }

        if ($epicRun !== null && $epicRun['run'] === Run::REVIEW && $epicRun['pr'] !== null
            && !$this->checkColdCoverage($chatId, $threadId, $slug, $epicRun['pr'], $signal)) {
            return;
        }

        // blocked outranks done: a stopped epic is not considered completed.
        if ($this->db->epicApplySignal($slug, $signal->added, $signal->hold, $signal->done && $signal->blocked === null)) {
            $this->delivery->deliver($chatId, $threadId, $this->locale->t('epicrun.tails_ceiling', ['slug' => $slug, 'rounds' => Database::MAX_TAILS_ROUNDS]));
        }
        if ($signal->message !== null) {
            $this->delivery->deliver($chatId, $threadId, $signal->message);
        }
        if ($signal->blocked !== null) {
            $this->blockEpic($slug, $signal->blocked);
        }
        $this->card->update($slug);

        // A successful run with leftover dirt is auto-committed, like a regular request.
        // With AUTO_COMMIT=0 the leftovers stay in the tree; only the prompt-files warning is given.
        if (!$this->config->autoCommit) {
            $this->runResult->deliverPromptFilesWarning($chatId, $threadId);
        } else {
            try {
                $dirty = $this->git->hasChanges();
            } catch (GitStatusException $e) {
                Log::line("epic {$slug}: git status failed, leftovers not committed: ".$e->getMessage());
                $this->delivery->deliver($chatId, $threadId, $this->locale->t('epicrun.git_failed', ['slug' => $slug, 'error' => $e->getMessage()]));

                return;
            }
            // An epic run never starts while a secret block is active (QueueScheduler holds it back), so the
            // block state is not touched here: a finding below is a new one of this run.
            if ($dirty) {
                $this->runResult->deliverPromptFilesWarning($chatId, $threadId);
                try {
                    $this->git->commitAndPush($this->runResult->commitMessage("epic {$slug}"));
                } catch (SecretFoundException $e) {
                    // The finding goes to the epic like a `blocked` of the run signal: the epic stops.
                    $this->secretBlocker->block($chatId, $threadId, $e);
                    $this->blockEpic($slug, $this->locale->t('epicrun.secret_blocked', ['slug' => $slug, 'findings' => SecretBlocker::lines($e->findings, $this->locale)]));
                } catch (\RuntimeException $e) {
                    $this->delivery->deliver($chatId, $threadId, $this->locale->t('epicrun.git_failed', ['slug' => $slug, 'error' => $e->getMessage()]));
                    $this->dirtyTree->offerDecisionIfDirty($chatId, $threadId);
                }
            }
        }
    }

    /**
     * Whether a new task of the signal exists. "Not found" is the author's error and fails the run
     * (the caller throws); a check that could not be done (network, rate limit, token, no forge) is
     * not, so the task is stored anyway and only a warning goes to the log. Returns `null` when the
     * check could not be performed, so the caller stops checking the remaining tasks.
     */
    private function taskExists(string $slug, string $task): ?bool
    {
        try {
            return $this->forge?->taskExists($task) ?? true;
        } catch (ForgeNotFound) {
            return false;
        } catch (\RuntimeException $e) {
            Log::line("epic {$slug}: task {$task} not checked: ".$e->getMessage());

            return null;
        }
    }

    /**
     * Coverage of the cold reviewer's findings by the `review` run signal.
     * Full coverage means the task's `coverage_head` = the head from the saved
     * file. A failure is a run failure, with a repeated review of the same head
     * (`reviewed_head` is reset, `cold_retry` lets the review pipeline run on top
     * of an already published one); after the {@see ColdFindings::MAX_ATTEMPTS}-th
     * failure on a head the task is blocked.
     *
     * @param string $pr `repo#N`
     *
     * @return bool true if the coverage is full
     */
    private function checkColdCoverage(int $chatId, int $threadId, string $slug, string $pr, Signal $signal): bool
    {
        $cold = ColdFindings::load(ColdFindings::path($this->config->stateDir, $slug, $pr));
        if ($cold === null) {
            $reason = $this->locale->t('epicrun.no_cold_list', ['pr' => $pr]);
            $this->delivery->deliver($chatId, $threadId, $this->locale->t('epicrun.failed', ['slug' => $slug, 'reason' => $reason]));
            $this->fail($chatId, $threadId, $slug, $reason);

            return false;
        }
        $result = ColdFindings::check($signal, $cold['findings'], $this->locale);
        if ($result['problems'] === []) {
            // The merge gate opens only on an approval with no open findings: request_changes gives no coverage.
            if ($signal->verdict === Signal::VERDICT_APPROVE && $result['open'] === []) {
                $this->db->epicSetTaskCounter($slug, $cold['task'], 'coverage_head', $cold['head']);
            }
            // The review of this head is done: the failed-review budget starts over.
            $this->db->epicSetTaskCounter($slug, $cold['task'], 'review_failures', '');

            return true;
        }

        $reason = implode('; ', $result['problems']);
        $this->delivery->deliver($chatId, $threadId, $this->locale->t('epicrun.coverage_incomplete', ['slug' => $slug, 'pr' => $pr, 'reason' => $reason]));
        $this->fail($chatId, $threadId, $slug, "findings coverage {$pr}: {$reason}");

        $counters = [];
        foreach ($this->db->epicTasks($slug) as $task) {
            if ($task['task'] === $cold['task']) {
                $counters = $task['counters'];
            }
        }
        [$prevHead, $prevCount] = array_pad(explode(':', (string) ($counters['cold_attempts'] ?? ''), 2), 2, '');
        $attempts = ($prevHead === $cold['head'] ? (int) $prevCount : 0) + 1;
        $this->db->epicSetTaskCounter($slug, $cold['task'], 'cold_attempts', $cold['head'].':'.$attempts);

        if ($attempts >= ColdFindings::MAX_ATTEMPTS) {
            $this->db->epicSetTaskStatus($slug, $cold['task'], 'blocked');
            $ids = array_values(array_unique([...$result['missing'], ...$result['open']]));
            $list = $ids !== [] ? implode(', ', $ids) : $this->locale->t('epicrun.no_verdict');
            $this->notifier->notifyEpic($slug, $this->locale->t('epicrun.hot_review_gave_up', ['task' => $cold['task'], 'attempts' => $attempts, 'list' => $list]));
            $this->card->update($slug);

            return false;
        }
        $this->db->epicSetTaskCounter($slug, $cold['task'], 'reviewed_head', '');
        $this->db->epicSetTaskCounter($slug, $cold['task'], 'cold_retry', $cold['head']);

        return false;
    }

    /**
     * Epic run failure: with AUTO_COMMIT=1 the whole dirty tree (including
     * untracked and binary files) is saved as a patch to
     * `state/epics/<slug>/dirty-<ts>.patch`, then the tree is rolled back; with 0
     * there is no patch and the tree is left as is. A record goes to `failures.log`.
     * There are no buttons or queue pause, and the failure is not committed to the
     * repository. The epic continues.
     *
     * A failed `review` run does not leave the PR marked as reviewed for good: see
     * {@see handleFailedReview()}.
     *
     * @param array{run:string, pr:?string}|null $epicRun
     */
    private function fail(int $chatId, int $threadId, string $slug, string $reason, ?array $epicRun = null): void
    {
        if ($epicRun !== null && $epicRun['run'] === Run::REVIEW && $epicRun['pr'] !== null) {
            $this->handleFailedReview($slug, $epicRun['pr']);
        }

        $dir = $this->config->stateDir.'/epics/'.$slug;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            Log::line("epic {$slug}: cannot create {$dir}");

            return;
        }

        // AUTO_COMMIT=0: the tree is the operator's, so there is no patch and no rollback.
        $patchName = null;
        $dirty = false;
        if ($this->config->autoCommit) {
            try {
                $dirty = $this->git->hasChanges();
            } catch (GitStatusException $e) {
                // Unknown state: no patch, no rollback, and the dirty-tree owner stays.
                Log::line("epic {$slug}: git status failed, not rolling back the tree: ".$e->getMessage());
                $this->failLog($dir, $reason.' (git status failed: '.$e->getMessage().', tree not rolled back)', null);
                $this->delivery->deliver($chatId, $threadId, $this->locale->t('epicrun.status_failed', ['slug' => $slug, 'error' => $e->getMessage()]));

                return;
            }
        }
        if ($dirty) {
            try {
                $patch = $this->git->dirtyPatch();
                if ($patch === '') {
                    throw new \RuntimeException('patch is empty for a dirty tree');
                }
                $base = 'dirty-'.date('Ymd-His');
                $patchName = $base.'.patch';
                for ($i = 2; file_exists($dir.'/'.$patchName); ++$i) {
                    $patchName = "{$base}-{$i}.patch";
                }
                if (file_put_contents($dir.'/'.$patchName, $patch) !== strlen($patch)) {
                    throw new \RuntimeException("cannot write {$patchName}");
                }
            } catch (\RuntimeException $e) {
                // There is no patch, so we do not roll the tree back, or the edits would be lost.
                $this->git->unstage();
                Log::line("epic {$slug}: {$e->getMessage()}, not rolling back the tree");
                $this->failLog($dir, $reason.' (patch not saved: '.$e->getMessage().', tree not rolled back)', null);

                return;
            }
            $this->git->discardChanges();
        }
        $this->db->clearDirtyOwner();
        $this->db->clearSecretBlock();
        $this->failLog($dir, $reason, $patchName);
        Log::line("epic {$slug}: run failed: {$reason}".($patchName !== null ? " (patch {$patchName})" : ''));
    }

    /**
     * A failed `review` run left `reviewed_head` = the head of the PR: the orchestrator does not offer
     * that head for review again, so one transient failure (a quota, a network error, a CLI crash)
     * would stall the task for good. The task and the head come from the cold-findings file saved
     * before the review was enqueued; with no file (or a head that no longer matches) nothing changes.
     *
     * The counter `review_failures` (`head:N`, N restarts on a new head) gives the review a second
     * attempt: below {@see GATE_REVIEW_FAILURES} the mark is cleared, so the next poll enqueues the
     * review again. On the last attempt the task is blocked with the mark kept, and the topic is told
     * once. The message carries no error text on purpose: a provider error may quote an API key URL.
     *
     * A failed run whose review is already published on this head did publish and then died (credit
     * exhaustion, engine cut-off) before writing the signal file. Re-offering the head would publish
     * a duplicate review. An APPROVED verdict is applied instead — the coverage the signal would have
     * recorded is written, so the merge gate opens without a re-review. Any other verdict keeps the
     * head reviewed and is not re-queued: the merge gate waits for a new commit. In both cases the
     * rest of the lost signal (added tasks, hold, blocked, done) is not applied and is called out in
     * the topic message and `failures.log`.
     *
     * @param string $pr `repo#N`
     */
    private function handleFailedReview(string $slug, string $pr): void
    {
        $cold = ColdFindings::load(ColdFindings::path($this->config->stateDir, $slug, $pr));
        if ($cold === null) {
            return;
        }

        $counters = [];
        foreach ($this->db->epicTasks($slug) as $task) {
            if ($task['task'] === $cold['task']) {
                $counters = $task['counters'];
            }
        }
        if (($counters['reviewed_head'] ?? null) !== $cold['head']) {
            return;
        }

        // A failed run whose review is already published on this head did publish and then died
        // (credit exhaustion, engine cut-off) before writing the signal file. Re-offering the head
        // would publish a duplicate review. A forge that cannot answer is indistinguishable from
        // "no review": keep the current bounded retry.
        if ($this->forge !== null) {
            try {
                $state = $this->forge->taskState($cold['task'], Run::marker($slug), null);
                if ($state->epicReviewHead === $cold['head']) {
                    if ($state->epicVerdict === 'APPROVED') {
                        // An approval means the cold findings were covered: record the coverage the
                        // signal would have written, so the merge gate opens without a duplicate
                        // review. The rest of the lost signal is not applied.
                        $this->db->epicSetTaskCounter($slug, $cold['task'], 'coverage_head', $cold['head']);
                        $this->db->epicSetTaskCounter($slug, $cold['task'], 'review_failures', '');
                        $this->notifier->notifyEpic($slug, $this->locale->t('gate.review_approved_after_death', ['task' => $cold['task'], 'head' => $cold['head']]));
                        $this->failLog(
                            $this->config->stateDir.'/epics/'.$slug,
                            "approved review already published on head {$cold['head']} (task {$cold['task']}): the run published it and then died before writing the signal file, so the coverage is applied and the rest of the signal (added tasks, hold, blocked, done) is lost",
                            null,
                        );

                        return;
                    }

                    $this->notifier->notifyEpic($slug, $this->locale->t('gate.review_already_published', ['task' => $cold['task'], 'head' => $cold['head']]));
                    $this->failLog(
                        $this->config->stateDir.'/epics/'.$slug,
                        "review already published on head {$cold['head']} (task {$cold['task']}): the run published it and then died before writing the signal file, so the head is not re-queued and the rest of the signal (added tasks, hold, blocked, done) is lost",
                        null,
                    );

                    return;
                }
            } catch (\RuntimeException) {
                // ForgeNotFound and network/CLI errors: fall through to the bounded retry.
            }
        }

        [$prevHead, $prevCount] = array_pad(explode(':', (string) ($counters['review_failures'] ?? ''), 2), 2, '');
        $failures = ($prevHead === $cold['head'] ? (int) $prevCount : 0) + 1;
        $this->db->epicSetTaskCounter($slug, $cold['task'], 'review_failures', $cold['head'].':'.$failures);

        if ($failures >= self::GATE_REVIEW_FAILURES) {
            $this->db->epicSetTaskStatus($slug, $cold['task'], 'blocked');
            $this->notifier->notifyEpic($slug, $this->locale->t('gate.review_failed', ['task' => $cold['task'], 'count' => $failures]));
            $this->card->update($slug);

            return;
        }
        $this->db->epicSetTaskCounter($slug, $cold['task'], 'reviewed_head', '');
    }

    private function failLog(string $dir, string $reason, ?string $patchName): void
    {
        $line = date('c').' '.str_replace(["\r", "\n"], ' ', $reason).($patchName !== null ? ' patch='.$patchName : '')."\n";
        file_put_contents($dir.'/failures.log', $line, FILE_APPEND);
    }

    /** The single guarded block transition: record the block, then stop the epic's active coder jobs. */
    private function blockEpic(string $slug, string $reason): void
    {
        if ($this->block !== null) {
            ($this->block)($slug, $reason);

            return;
        }
        $this->notifier->blockEpic($slug, $reason);
    }
}
