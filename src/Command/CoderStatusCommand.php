<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Command;

use GpsLab\WorkspaceAssistant\Coder\Status;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\TelegramClient;

/**
 * /coder_status: the read-only coder report of `bin/coder-status.php` sent as one Telegram message.
 *
 * The command name carries an underscore rather than a hyphen because Telegram's `BotCommand.command`
 * accepts only lowercase letters, digits and underscores (a hyphen makes `setMyCommands` reject the
 * whole list as `BOT_COMMAND_INVALID` and would stop the bot at startup). The command holds only the
 * coder state directory path and opens `Store::readOnly()` lazily in `execute()`, so building the Bot
 * (and the command) never touches the coder store. It consumes the shared `Coder\Status` read-model,
 * so the Telegram reply is the same report as the CLI. A missing store replies `no coder state`, an
 * unreadable one `coder state unreadable: <reason>` (the store's own failure text), and the command
 * never throws into the Bot loop.
 */
final readonly class CoderStatusCommand implements Command
{
    public function __construct(
        private string $stateDir,
        private TelegramClient $tg,
    ) {
    }

    public function name(): string
    {
        return 'coder_status';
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
        $report = null;
        try {
            $store = Store::readOnly($this->stateDir);
            try {
                $report = (new Status($store))->report();
            } finally {
                $store->disconnect();
            }
        } catch (\Throwable $e) {
            // Fail closed: relay the store's own failure text — "no coder state" or
            // "coder state unreadable: <reason>" — and never throw into the Bot loop.
            $report = $e->getMessage();
        }

        $this->tg->sendText($request->chatId, (string) $report, null, $request->threadId);
    }
}
