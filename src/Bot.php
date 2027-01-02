<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant;

use GpsLab\WorkspaceAssistant\Callback\DirtyTreeDecision;
use GpsLab\WorkspaceAssistant\Callback\EpicHandler;
use GpsLab\WorkspaceAssistant\Callback\ForkHandler;
use GpsLab\WorkspaceAssistant\Callback\Handler;
use GpsLab\WorkspaceAssistant\Callback\LangHandler;
use GpsLab\WorkspaceAssistant\Callback\ModeHandler;
use GpsLab\WorkspaceAssistant\Callback\ModelHandler;
use GpsLab\WorkspaceAssistant\Coder\ControllerDriver;
use GpsLab\WorkspaceAssistant\Coder\IntakeApi;
use GpsLab\WorkspaceAssistant\Coder\IntakeController;
use GpsLab\WorkspaceAssistant\Coder\Store as CoderStore;
use GpsLab\WorkspaceAssistant\Codex\CodexRunner;
use GpsLab\WorkspaceAssistant\Command\CancelCommand;
use GpsLab\WorkspaceAssistant\Command\CoderStatusCommand;
use GpsLab\WorkspaceAssistant\Command\CompactCommand;
use GpsLab\WorkspaceAssistant\Command\EpicCommand;
use GpsLab\WorkspaceAssistant\Command\HelpCommand;
use GpsLab\WorkspaceAssistant\Command\LangCommand;
use GpsLab\WorkspaceAssistant\Command\Locales;
use GpsLab\WorkspaceAssistant\Command\LoopControl;
use GpsLab\WorkspaceAssistant\Command\Menu;
use GpsLab\WorkspaceAssistant\Command\ModeCommand;
use GpsLab\WorkspaceAssistant\Command\ModelCommand;
use GpsLab\WorkspaceAssistant\Command\NewCommand;
use GpsLab\WorkspaceAssistant\Command\QueueCommand;
use GpsLab\WorkspaceAssistant\Command\RestartCommand;
use GpsLab\WorkspaceAssistant\Command\Router;
use GpsLab\WorkspaceAssistant\Command\StatsCommand;
use GpsLab\WorkspaceAssistant\Command\VerboseCommand;
use GpsLab\WorkspaceAssistant\Epic\Card;
use GpsLab\WorkspaceAssistant\Epic\ChatSurface;
use GpsLab\WorkspaceAssistant\Epic\EpicNotifier;
use GpsLab\WorkspaceAssistant\Epic\Forge;
use GpsLab\WorkspaceAssistant\Epic\Orchestrator;
use GpsLab\WorkspaceAssistant\Epic\PollSchedule;
use GpsLab\WorkspaceAssistant\Epic\Run;
use GpsLab\WorkspaceAssistant\Epic\RunLifecycle;
use GpsLab\WorkspaceAssistant\Epic\RunPrompt;
use GpsLab\WorkspaceAssistant\Exception\TelegramTransportException;
use GpsLab\WorkspaceAssistant\Kimi\DeferredRunHome;
use GpsLab\WorkspaceAssistant\Kimi\KimiGateGuard;
use GpsLab\WorkspaceAssistant\Memory\MemorySync;
use GpsLab\WorkspaceAssistant\Queue\QueueScheduler;
use GpsLab\WorkspaceAssistant\Queue\QueueTexts;

/**
 * Main loop: Telegram polling, Claude launch, git operations.
 *
 * One task at a time. While Claude is working, the loop keeps accepting updates
 * (short poll) so that /cancel can interrupt the process. A request that arrives
 * while the bot is busy is not rejected but joins the single FIFO queue (SQLite, see
 * Database::queue*); the queue head is started in {@see startQueueHead()}.
 *
 * Multi-session (forum topics). A session is keyed by the pair (chat_id, thread_id):
 * thread_id = 0 — a 1:1 chat and the General topic of a group (the chat's default session),
 * thread_id > 0 — a separate forum topic = an isolated Claude session. Isolation is
 * at the Claude context level only; the git tree and the task queue are shared by the whole
 * bot — at most one task is active at a time (see RunState::$activeJob), which
 * serializes everything by construction.
 */
final class Bot implements LoopControl
{
    /** Album debounce: how many seconds without new frames of the group to wait before starting the task. */
    private const float ALBUM_DEBOUNCE_SEC = 1.5;

    private int $offset = 0;
    private readonly Card $epicCard;
    private int $lastEpicPollAt = 0;
    private bool $running = true;

    /** Album frame buffer between maturations (see ALBUM_DEBOUNCE_SEC). */
    private readonly AlbumBuffer $albumBuffer;

    private readonly Locale $locale;
    private readonly SubRepoSync $subRepoSync;
    private readonly Delivery $delivery;
    private readonly Inbox $inbox;
    private readonly ChatSurface $epicChat;
    private readonly ModeAndLang $modeAndLang;
    private readonly ModelSwitcher $modelSwitcher;
    private readonly Router $commandRouter;
    private readonly Menu $commandMenu;
    private readonly QueueTexts $queueTexts;
    private readonly DirtyTreeDecision $dirtyTree;
    private readonly RunState $runState;
    private readonly RunResult $runResult;
    private readonly SecretBlocker $secretBlocker;
    private readonly JobRunner $jobRunner;
    private readonly MemorySync $memorySync;
    private readonly KimiGateGuard $kimiGate;
    private ?Orchestrator $orchestrator;
    private readonly Locales $locales;
    private readonly QueueScheduler $queueScheduler;
    private readonly RunLifecycle $runLifecycle;
    private readonly CompactFlow $compactFlow;
    private readonly ?IntakeController $coderIntake;
    private readonly ?ControllerDriver $coderController;

    /**
     * Callback handlers in the order they are tried: the stateless `mode:`, `model:`, `lang:`, `epic:` first,
     * the decision handler (it takes everything left) last.
     *
     * @var list<Handler>
     */
    private readonly array $callbackHandlers;

    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
        private readonly TelegramClient $tg,
        private readonly GitManager $git,
        private readonly SessionFiles $sessionFiles,
        private readonly ?Forge $github = null,
        ?Locale $locale = null,
        private readonly ?string $selfRepoPath = null,
        ?RunnerFactory $runnerFactory = null,
        ?KimiGateGuard $kimiGate = null,
        ?IntakeController $coderIntake = null,
        ?ControllerDriver $coderController = null,
        private readonly string $coderStateDir = '',
    ) {
        $this->locale = $locale ?? Locale::fromConfig($config);
        $this->locales = new Locales($this->locale, $db);
        $this->subRepoSync = new SubRepoSync($config, $this->locale);
        $this->runState = new RunState();
        $this->delivery = new Delivery($tg, $config, $this->locale);
        $this->secretBlocker = new SecretBlocker($db, $this->delivery, $this->locale);
        $this->runResult = new RunResult($config, $db, $git, $this->subRepoSync, $this->delivery, $this->locale, $this->runState, $this->secretBlocker);
        $this->inbox = new Inbox($tg, $config, $this->locale);
        // The refusal predicate of the gated modes and the epics on Kimi: one instance for the whole
        // bot, so a passing self-test of the gate shim is cached for the process (see KimiGateGuard).
        // The parameter is the seam of the tests, which run the bot under a home of their own.
        $this->kimiGate = $kimiGate ?? new KimiGateGuard($config, $this->locale);
        $this->albumBuffer = new AlbumBuffer();
        $this->epicCard = new Card($db, $tg, $config->repoPath, $config->epicsDir, $config->epicTickMinutes * 60, $this->locale);
        // The epic pause/cancel seams stop the epic's active coder jobs. The orchestrator is built later
        // in this constructor, so the closure dereferences it lazily at invocation time.
        $stopEpicJobs = function (string $slug): void {
            $this->orchestrator?->stopEpicJobs($slug);
        };
        $this->epicChat = new ChatSurface($db, $tg, $config, $git, $this->epicCard, $this->locale, $this->kimiGate, $stopEpicJobs);
        $this->queueTexts = new QueueTexts($this->locale);
        // Memory of the instance: off unless MEMORY_3LAYER_BIN is set, and off on Claude Code whatever the
        // setting says, because that engine reads the user scope itself (Config::memoryBin()) — OpenCode
        // and Kimi read none, so both get it. JobRunner starts a pull before a run and a push after it;
        // the loop reaps them here, outside the job.
        $this->memorySync = new MemorySync($config->memoryBin(), $config->stateDir, $config->repoPath);
        $this->jobRunner = new JobRunner($config, $db, $tg, $git, $this->delivery, $this->locale, $this->inbox, $this->subRepoSync, $this->queueTexts, $this->epicCard, $this->runState, $runnerFactory ?? new RunnerFactory($config, $this->locale), $this->memorySync, stopJobs: $stopEpicJobs);
        $this->modeAndLang = new ModeAndLang($db, $tg, $this->locale, $this->jobRunner, $this->locales);
        $this->modelSwitcher = new ModelSwitcher($config, $db, $tg, $this->locale, $this->jobRunner);
        $this->dirtyTree = new DirtyTreeDecision($config, $db, $tg, $git, $this->delivery, $this->locale, $this->queueTexts, $this->runResult, $this->secretBlocker);
        // The fork handler enqueues the tapped label through a closure bound to enqueueMessage: the
        // queue scheduler is created after this list, so the handler cannot hold it directly. The
        // item is keyed by the fork message's own message_id, so two taps of the same button in one
        // batch dedupe in the queue (queueHasMessage) even before the keyboard is removed.
        $this->callbackHandlers = [
            new ModeHandler($this->modeAndLang),
            new ModelHandler($this->modelSwitcher),
            new LangHandler($this->modeAndLang),
            new EpicHandler($this->epicChat),
            new ForkHandler($tg, function (int $chatId, int $threadId, int $messageId, int $userId, string $text): void {
                $this->enqueueMessage($chatId, $threadId, $messageId, [['message_id' => $messageId, 'text' => $text, 'files' => []]], $userId);
            }),
            $this->dirtyTree,
        ];
        $notifier = new EpicNotifier($db, $this->delivery, $this->epicCard, $this->locale);
        // Every block transition routes through this closure: record the block, then stop the epic's
        // active coder jobs. The orchestrator is built later in this constructor, so stopEpicJobs is
        // dereferenced lazily; a failed job stop must never swallow the already-recorded block reason.
        $blockEpic = function (string $slug, string $reason) use ($notifier): void {
            $notifier->blockEpic($slug, $reason);
            try {
                $this->orchestrator?->stopEpicJobs($slug);
            } catch (\Throwable $e) {
                Log::line("epic {$slug}: failed to stop coder jobs: ".$e->getMessage());
            }
        };
        $runPrompt = new RunPrompt($db, $config, $github);
        $this->queueScheduler = new QueueScheduler($config, $db, $tg, $git, $sessionFiles, $this->delivery, $this->locale, $this->locales, $this->queueTexts, $this->dirtyTree, $this->runState, $runPrompt, $this->inbox, $this->subRepoSync, $this->jobRunner, $this->kimiGate, $blockEpic);
        $this->commandRouter = $this->buildCommandRouter();
        $this->commandMenu = new Menu($this->commandRouter, $tg, $this->locale);
        // The Orchestrator connects wherever epics do, Kimi included: what a gated epic run needs is
        // decided per run — the /epic surface and the queue refuse one whose gate does not hold — and
        // not by the engine of the instance.
        $this->orchestrator = $github === null || !$config->epicsAvailable() ? null : new Orchestrator(
            $db,
            $github,
            $this->queueScheduler->enqueueEpicRun(...),
            $blockEpic,
            $config->epicTickMinutes * 60,
            $config->epicStallTicks,
            $config->epicQuietMinutes * 60,
            $config->epicAnswerTimeoutMinutes * 60,
            notify: $notifier->notifyEpic(...),
            card: $this->epicCard,
            stateDir: $config->stateDir,
            masterRedHours: $config->epicMasterRedHours,
            owners: $config->forgeOwners,
            locale: $this->locale,
            coderRouting: $config->coderIntake->routing,
            coderStore: $this->coderStateDir !== '' && $config->coderIntake->routing->coderRepositories() !== []
                ? new CoderStore($this->coderStateDir)
                : null,
            multiRepoReady: $config->coderMultiRepoReady,
            coderBaseBranch: $config->coderBaseBranch,
        );
        $this->runLifecycle = new RunLifecycle($config, $db, $git, $this->delivery, $this->locale, $this->epicCard, $notifier, $this->runResult, $this->dirtyTree, $this->orchestrator, $this->secretBlocker, $github, block: $blockEpic);
        $this->compactFlow = new CompactFlow($config, $db, $tg, $git, $sessionFiles, $this->delivery, $this->locale, $this->dirtyTree, $this->runState, $this->jobRunner, $this->kimiGate);
        $this->coderIntake = $coderIntake ?? ($github instanceof IntakeApi && $config->coderIntake->routing->coderRepositories() !== []
            ? new IntakeController(
                $config->coderIntake,
                new CoderStore($config->stateDir),
                $github,
                git: $this->git,
                managedRepository: $config->forgeRepo,
                refreshAllowed: fn (): bool => $this->config->autoCommit && $this->db->queueRunning() === [] && $this->db->queueHead() === null,
            )
            : null);
        // The controller pass is composed by the entry point (bin/bot.php), where the Env with the
        // coder/reviewer credentials is available, and injected here; the Bot loop only drives it.
        $this->coderController = $coderController;
    }

    /** Menu order = registration order. */
    private function buildCommandRouter(): Router
    {
        $router = new Router($this->tg, $this->locale);
        $router->register(new NewCommand($this->db, $this->queueScheduler, $this->locales));
        $router->register(new CompactCommand($this->queueScheduler, $this->locales));
        $router->register(new CancelCommand($this->db, $this->tg, $this->delivery, $this->locale, $this->jobRunner, $this->queueTexts, $this->dirtyTree));
        $router->register(new QueueCommand($this->tg, $this->locale, $this->queueScheduler, $this->jobRunner, $this->queueTexts));
        $router->register(new StatsCommand($this->db, $this->tg, $this->locale, $this->queueScheduler, $this->jobRunner, new ModelChoice($this->config, $this->db)));
        $router->register(new CoderStatusCommand($this->coderStateDir, $this->tg));
        $router->register(new VerboseCommand($this->db, $this->tg, $this->locale));
        $router->register(new ModeCommand($this->modeAndLang));
        $router->register(new ModelCommand($this->modelSwitcher));
        $router->register(new LangCommand($this->modeAndLang));
        $router->register(new EpicCommand($this->epicChat));
        $router->register(new RestartCommand($this->config, $this->tg, $this->locale, $this, $this->selfRepoPath ?? dirname(__DIR__)));
        $router->register(new HelpCommand($this->tg, $this->locale));

        return $router;
    }

    /**
     * Interface text of the selected locale by key, with named `{placeholders}` substituted.
     *
     * @param array<string, scalar> $params
     */
    private function t(string $key, array $params = []): string
    {
        return $this->locale->t($key, $params);
    }

    public function run(): void
    {
        $this->db->clearStalePids();
        if (!$this->config->autoCommit) {
            // A button issued before the switch to AUTO_COMMIT=0 must never reset or commit the tree.
            $this->db->clearDecision();
            $this->db->clearDirtyOwner();
        }
        foreach ($this->locale->warnings() as $warning) {
            Log::line('locale: '.$warning);
        }
        ClaudeRunner::purgeRunFiles($this->config->stateDir);
        OpencodeRunner::purgeRunDirs($this->config->stateDir);
        KimiRunner::purgeRunHomes($this->config->stateDir);
        CodexRunner::purgeRunHomes($this->config->stateDir);
        $this->commandMenu->register();
        $this->recoverQueueOnStart();
        Log::line('started, listening to Telegram...');

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function (): void {
            Log::line('SIGTERM received, shutting down...');
            $this->running = false;
        });

        while ($this->running) {
            try {
                $this->tick();
            } catch (TelegramTransportException $e) {
                // The network dropped (DNS, connection reset, request timeout). The error is not ours
                // and heals itself — kept separate from the rest so that an hours-long
                // network outage does not look like a bot failure in the log.
                Log::line('network unavailable: '.$e->getMessage());
                sleep(1);
            } catch (\Throwable $e) {
                Log::line('loop error: '.$e->getMessage());
                // Do not bring the bot down over a single failure.
                sleep(1);
            }
        }

        // Telegram considers an update handled only when its offset is
        // passed in the NEXT getUpdates call. $this->offset is already advanced
        // (see tick()), but if the process exits right now, that call
        // never happens — on the next start the offset is 0 again, and Telegram
        // resends the same update (including /restart, which caused
        // the stop) → an endless restart loop. We send a final
        // getUpdates with a zero timeout to explicitly acknowledge the offset.
        try {
            $this->tg->getUpdates($this->offset, 0);
        } catch (\Throwable) {
            // best-effort on shutdown
        }

        // If a task was running at stop time (for example, Claude itself ran
        // `ctl.sh restart`) — there is no one left to deliver the answer to. We do not leave a dangling
        // "Thinking…" but warn: the session is saved, the request can be repeated.
        if ($this->runState->activeJob !== null && $this->runState->jobContext !== null) {
            // A job killed by the restart is removed from the queue and not
            // started again: a rerun would duplicate the prompt in the transcript.
            if ($this->runState->jobContext['queue_id'] > 0) {
                $this->db->queueRemove($this->runState->jobContext['queue_id']);
            }
            try {
                $this->tg->deleteMessage($this->runState->jobContext['chat_id'], $this->runState->jobContext['thinking_id']);
                $this->delivery->deliver(
                    $this->runState->jobContext['chat_id'],
                    $this->runState->jobContext['thread_id'],
                    $this->locales->localeFor($this->runState->jobContext['locale'])->t('restart.job_interrupted_now'),
                );
            } catch (\Throwable) {
                // best-effort on shutdown
            }
        }

        $this->runState->activeJob?->kill();
        if ($this->runState->activeJob instanceof DeferredRunHome) {
            if ($this->config->isKimi() && $this->runState->activeJob instanceof KimiRunner) {
                Log::line('kimi gate audit skipped: the bot stopped with the run in progress');
            }
            $this->runState->activeJob->purgeRunHome();
        }
        Log::line('stopped.');
    }

    private function tick(): void
    {
        $timeout = $this->pollTimeoutNow();

        foreach ($this->tg->getUpdates($this->offset, $timeout) as $update) {
            $this->offset = (int) $update['update_id'] + 1;
            $this->dispatch($update);
        }

        $this->flushReadyAlbums();
        $this->pollEpics();
        $this->pollCoderIntake();
        $this->pollCoderController();
        // The memory sync of the instance runs outside the job: its client is reaped (and killed at its
        // timeout) here, whatever the state of the job and the queue.
        $this->memorySync->poll();

        if ($this->runState->activeJob !== null) {
            $this->pollJob();
        } elseif ($this->running) {
            // After /restart from this same batch of updates we do not start the head: it
            // would be killed right away by the bot shutting down. Transition points: job end/cancel/button decision/pause
            // expiry — all of them lead here on the nearest tick. While the tree
            // is paused the check repeats once per long-poll cycle (≤30 s), so
            // a manual cleanup lifts the pause without the bot's involvement.
            $this->startQueueHead();
        }

        // Branches with $timeout = 0 (active task, immature album, queue head ready to
        // start) do not block in getUpdates — without a sleep here the
        // loop turns into a busy-loop flooding the Telegram API with requests.
        if ($timeout === 0) {
            usleep(200000);
        }
    }

    /** The epic orchestrator polls GitHub — EPIC_POLL_SECONDS after the previous pass ends, errors do not bring the loop down. */
    private function pollEpics(): void
    {
        if ($this->orchestrator === null || !$this->running || time() < $this->epicPollDueAt()) {
            return;
        }
        $started = microtime(true);
        try {
            $polled = $this->orchestrator->poll();
        } finally {
            // Also on a failure: otherwise the pass would repeat on every tick and starve the job and the queue.
            $this->lastEpicPollAt = time();
        }
        $message = PollSchedule::slowPassMessage(microtime(true) - $started, $polled);
        if ($message !== null) {
            Log::line($message);
        }
    }

    /** Standalone intake has its own bounded pass and never starts a worker. */
    private function pollCoderIntake(): void
    {
        if ($this->coderIntake === null || !$this->running) {
            return;
        }
        try {
            $this->coderIntake->poll();
        } catch (\Throwable $e) {
            Log::line('coder intake poll failed: '.$e->getMessage());
        }
    }

    /** The controller pass drives publication, lifecycle and CI for controller-owned jobs. */
    private function pollCoderController(): void
    {
        if ($this->coderController === null || !$this->running) {
            return;
        }
        try {
            $this->coderController->poll();
        } catch (\Throwable $e) {
            Log::line('coder controller poll failed: '.$e->getMessage());
        }
    }

    /**
     * getUpdates timeout: 0 if there is something to do without waiting (active job,
     * immature album, queue head not on pause); otherwise a long-poll,
     * shortened to the nearest timer (limit pause / retry).
     */
    private function pollTimeoutNow(): int
    {
        $busy = $this->runState->activeJob !== null || !$this->albumBuffer->isEmpty();
        $queueEmpty = !$busy && $this->db->queueHead() === null;
        $epicDue = !$busy && $this->orchestrator !== null && $this->running && $this->db->epicsRunningExist()
            ? $this->epicPollDueAt()
            : null;
        $coderDue = !$busy && $this->running ? $this->coderIntake?->pollDueAt() : null;
        $controllerDue = !$busy && $this->running ? $this->coderController?->pollDueAt() : null;
        $forgeDue = min(array_values(array_filter([$epicDue, $coderDue, $controllerDue], static fn (?int $due): bool => $due !== null)) ?: [null]);

        return PollSchedule::longPollTimeout(
            $busy,
            $queueEmpty,
            $busy || $queueEmpty ? 0 : $this->queueScheduler->queueBlockedUntil(),
            $this->queueScheduler->isTreePaused(),
            $this->config->pollTimeout,
            $forgeDue,
            time(),
        );
    }

    private function epicPollDueAt(): int
    {
        return $this->lastEpicPollAt + $this->config->epicPollSeconds;
    }

    /**
     * Hands matured albums (see AlbumBuffer) to the queue. Called on
     * every tick — a single-threaded bot has no separate timer.
     */
    private function flushReadyAlbums(): void
    {
        foreach ($this->albumBuffer->collectReady(time(), self::ALBUM_DEBOUNCE_SEC) as $group) {
            $this->enqueueFiles($group['chat_id'], $group['thread_id'], $group['message_ids'][0] ?? 0, $group['caption'], $group['files'], $group['message_ids'], $group['user_id']);
        }
    }

    /**
     * The forum topic of an incoming message. A real topic is flagged is_topic_message
     * AND carries message_thread_id. The General topic and a 1:1 chat arrive without that flag
     * → session 0 (the chat's default session). Replies outside topics may also carry
     * message_thread_id, so we check precisely is_topic_message.
     *
     * @param array<string, mixed> $message
     */
    private function threadIdOf(array $message): int
    {
        return TelegramMessage::threadIdOf($message);
    }

    /**
     * @param array<string, mixed> $update
     */
    private function dispatch(array $update): void
    {
        if (isset($update['callback_query'])) {
            $this->handleCallback($update['callback_query']);

            return;
        }

        if (!isset($update['message']) || !is_array($update['message'])) {
            return;
        }

        $message = $update['message'];

        if ($this->dispatchFileMessage($message)) {
            return;
        }

        if (!isset($message['text'])) {
            return;
        }

        $userId = (int) ($message['from']['id'] ?? 0);
        $chatId = (int) ($message['chat']['id'] ?? 0);
        $threadId = $this->threadIdOf($message);

        if (!$this->config->isAllowed($userId)) {
            $this->tg->sendText($chatId, $this->t('access.denied'), null, $threadId);

            return;
        }

        $text = trim((string) $message['text']);
        if (str_starts_with($text, '/')) {
            $this->handleCommand($chatId, $threadId, $text, (int) ($message['message_id'] ?? 0), $userId);

            return;
        }

        $messageId = (int) ($message['message_id'] ?? 0);
        $this->enqueueMessage($chatId, $threadId, $messageId, [['message_id' => $messageId, 'text' => $text, 'files' => []]], $userId);
    }

    /**
     * Routing of an incoming file (photo/document/audio/video/voice/
     * video_note/animation, single or an album item) and of a sticker.
     * Returns true if the message belongs to this branch (handled or
     * rejected with a message to the user) — then dispatch() goes no further
     * to text/command parsing. Returns false for messages without a file and without a
     * sticker (text and the like).
     *
     * @param array<string, mixed> $message
     */
    private function dispatchFileMessage(array $message): bool
    {
        $file = IncomingFile::extractFrom($message);
        if ($file === null && !IncomingFile::isSticker($message)) {
            return false;
        }

        $chatId = (int) ($message['chat']['id'] ?? 0);
        $threadId = $this->threadIdOf($message);
        $userId = (int) ($message['from']['id'] ?? 0);

        if (!$this->config->isAllowed($userId)) {
            $this->tg->sendText($chatId, $this->t('access.denied'), null, $threadId);

            return true;
        }

        if ($file === null) {
            $this->tg->sendText($chatId, $this->t('sticker.unsupported'), null, $threadId);

            return true;
        }

        $caption = IncomingFile::captionOf($message);
        $mediaGroupId = IncomingFile::mediaGroupId($message);

        if ($mediaGroupId !== null) {
            // Album: we accumulate items, flushReadyAlbums() queues them after the debounce.
            $this->albumBuffer->add($mediaGroupId, $chatId, $threadId, $caption, $file, time(), (int) ($message['message_id'] ?? 0), $userId);

            return true;
        }

        $messageId = (int) ($message['message_id'] ?? 0);
        $this->enqueueFiles($chatId, $threadId, $messageId, $caption, [$file], [$messageId], $userId);

        return true;
    }

    /**
     * @param list<array<string, mixed>> $parts
     */
    private function enqueueMessage(int $chatId, int $threadId, int $messageId, array $parts, int $userId = 0): void
    {
        $this->queueScheduler->enqueueMessage($chatId, $threadId, $messageId, $parts, $userId);
    }

    /**
     * @param list<array{file_id: string, extension: string|null, name: string|null, file_size: int|null}> $files
     * @param list<int>                                                                                    $messageIds
     */
    private function enqueueFiles(int $chatId, int $threadId, int $messageId, ?string $caption, array $files, array $messageIds = [], int $userId = 0): void
    {
        $this->queueScheduler->enqueueFiles($chatId, $threadId, $messageId, $caption, $files, $messageIds, $userId);
    }

    private function startQueueHead(): void
    {
        $this->queueScheduler->startQueueHead();
    }

    private function recoverQueueOnStart(): void
    {
        $this->queueScheduler->recoverQueueOnStart();
    }

    private function handleCommand(int $chatId, int $threadId, string $text, int $messageId = 0, int $userId = 0): void
    {
        $this->commandRouter->handle($chatId, $threadId, $text, $messageId, $userId);
    }

    public function requestStop(): void
    {
        $this->running = false;
    }

    /**
     * Whether a run of this kind gets the built-in sub-agents: the two `/compact` phases do not.
     */
    public static function runsWithAgents(string $kind): bool
    {
        return RunKind::runsWithAgents($kind);
    }

    /**
     * Polls the job in progress and routes the outcome of a finished run to the finisher of its kind. Once the
     * run is over (also when routing throws) its queue item is removed, unless the item went back to the head of
     * the queue or the job goes on (phase 2 of `/compact` keeps the item).
     */
    private function pollJob(): void
    {
        if ($this->runState->activeJob === null || $this->runState->jobContext === null) {
            return;
        }
        $queueId = $this->runState->jobContext['queue_id'];
        $requeued = false;
        // The run home of an engine that defers its purge is removed after the post-run checks
        // (the gate shim task reads the hook records first), not by the runner itself.
        $runner = $this->runState->activeJob;

        try {
            $outcome = $this->jobRunner->poll();
            if ($outcome === null) {
                return;
            }
            $requeued = $outcome->requeued;
            $this->routeOutcome($outcome);
        } finally {
            $this->afterRun($queueId, $requeued);
            // Only a job that is no longer active has finished: a running one (or one replaced by a
            // rerun) must keep its run home until its own checks are done.
            if ($runner instanceof DeferredRunHome && $runner !== $this->runState->activeJob) {
                $runner->purgeRunHome();
            }
        }
    }

    private function routeOutcome(RunOutcome $outcome): void
    {
        if ($outcome->notice !== null) {
            $this->delivery->deliver($outcome->chatId, $outcome->threadId, $outcome->notice);
        }
        if ($outcome->failure !== null || $outcome->result === null) {
            // A requeued run will be repeated: its failure must not touch the epic review counters.
            $this->afterFailedRun($outcome->chatId, $outcome->threadId, $outcome->epicSlug, (string) $outcome->failure, $outcome->requeued ? null : $outcome->epicRun);

            return;
        }

        match ($outcome->kind) {
            RunKind::KIND_COMPACT_SUMMARIZE => $this->compactFlow->finishSummarize($outcome->chatId, $outcome->threadId, $outcome->result, $outcome->compactOld, $outcome->queueId, $outcome->locale),
            RunKind::KIND_COMPACT_RESEED => $this->compactFlow->finishReseed($outcome->chatId, $outcome->threadId, $outcome->result, $outcome->compactOld, $outcome->promptHash),
            RunKind::KIND_EPIC => $this->runLifecycle->finishRemembering($outcome->chatId, $outcome->threadId, (string) $outcome->epicSlug, $outcome->epicRun),
            default => $this->runResult->sendResult($outcome->chatId, $outcome->threadId, $outcome->result, $outcome->prompt, $outcome->mode, $outcome->promptWarnings),
        };
    }

    private function afterRun(int $queueId, bool $requeued): void
    {
        if ($this->runState->activeJob !== null) {
            return;
        }
        // The item is removed when the run finishes. Exceptions: a return to the head because of the limit
        // and the compact summarize -> reseed transition (the job is alive, handled above).
        if (!$requeued && $queueId > 0) {
            $this->db->queueRemove($queueId);
        }
        // The run ended with a clean tree (including via auto-commit), so there is no dirt owner; otherwise
        // external dirt would later be attributed to this topic.
        try {
            if (!$this->git->hasChanges()) {
                $this->db->clearDirtyOwner();
            }
        } catch (\RuntimeException $e) {
            // Unknown state: the owner stays, and this must not replace an exception in flight.
            Log::line('git status failed after the run, dirty owner kept: '.$e->getMessage());
        }
        $this->runState->runTreeSnapshot = null;
        $this->runState->runTreeSnapshotError = null;
        $this->runState->repoSnapshot = null;
    }

    /**
     * With AUTO_COMMIT=1 a failed regular request gets the commit/discard buttons and a queue
     * pause (with 0 it gets neither); an epic run failure is handled without a human, see
     * {@see RunLifecycle::failRemembering()}.
     *
     * @param array{run:string, pr:?string}|null $epicRun
     */
    private function afterFailedRun(int $chatId, int $threadId, ?string $epicSlug, string $reason, ?array $epicRun = null): void
    {
        if ($epicSlug === null) {
            $this->dirtyTree->offerDecisionIfDirty($chatId, $threadId);

            return;
        }
        $this->runLifecycle->failRemembering($chatId, $threadId, $epicSlug, $reason, $epicRun);
    }

    /**
     * @param array<string, mixed> $callback
     */
    private function handleCallback(array $callback): void
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $userId = (int) ($callback['from']['id'] ?? 0);
        $message = $callback['message'] ?? [];
        $chatId = (int) ($message['chat']['id'] ?? 0);
        $data = (string) ($callback['data'] ?? '');

        if (!$this->config->isAllowed($userId)) {
            $this->tg->answerCallback($callbackId, $this->t('access.denied'));

            return;
        }

        // The order of $callbackHandlers is a safety rule (.claude-docs/gotchas.md): the stateless
        // handlers go before the decision handler, which is the last one and takes everything left.
        foreach ($this->callbackHandlers as $handler) {
            if ($handler->supports($data)) {
                $handler->handle($callbackId, $userId, $chatId, is_array($message) ? $message : [], $data);

                return;
            }
        }
    }
}
