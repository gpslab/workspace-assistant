<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Command;

use GpsLab\WorkspaceAssistant\Coder\Status;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\TelegramClient;

/**
 * /coder-status: the read-only coder report, the same `Coder\Status` text the CLI prints.
 *
 * The command is constructed with the coder state directory (a path string), not a live store, and
 * opens `Store::readOnly()` lazily in `execute()`, so `Bot` construction never touches the coder store
 * and never throws. The report body is English and data-driven — the shared `Coder\Status` read-model,
 * no second formatting path. A missing store replies `no coder state`, an unreadable one replies
 * `coder state unreadable: <reason>`, and no failure ever throws into the Bot loop.
 */
final readonly class CoderStatusCommand implements Command
{
    public function __construct(
        private TelegramClient $tg,
        private ?string $coderStateDir,
    ) {
    }

    public function name(): string
    {
        return 'coder-status';
    }

    public function emoji(): string
    {
        return '🩺';
    }

    public function aliases(): array
    {
        return [];
    }

    public function execute(CommandRequest $request): void
    {
        $this->tg->sendText($request->chatId, $this->report(), null, $request->threadId);
    }

    /**
     * The report, or the store's own failure message — never an exception into the Bot loop. Without a
     * configured coder state directory there is no store to read, which is the same `no coder state`
     * reply a missing store produces.
     */
    private function report(): string
    {
        if ($this->coderStateDir === null) {
            return 'no coder state';
        }

        try {
            return (new Status(Store::readOnly($this->coderStateDir)))->report();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }
}
