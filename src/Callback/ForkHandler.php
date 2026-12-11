<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Callback;

use GpsLab\WorkspaceAssistant\Fork;
use GpsLab\WorkspaceAssistant\Keyboards;
use GpsLab\WorkspaceAssistant\TelegramClient;

/**
 * The `fork:` keyboard of a PM reply. Stateless: the topic and the label are carried in the
 * callback_data, the decision record is not touched. A tap enqueues the label as a plain text
 * message in that topic — exactly as if the author had typed it — through the injected closure.
 */
final readonly class ForkHandler implements Handler
{
    /**
     * @param \Closure(int, int, int, string): void $enqueue enqueues the tapped label: (chatId, threadId, userId, text)
     */
    public function __construct(
        private TelegramClient $tg,
        private \Closure $enqueue,
    ) {
    }

    public function supports(string $data): bool
    {
        return str_starts_with($data, 'fork:');
    }

    public function handle(string $callbackId, int $userId, int $chatId, array $message, string $data): void
    {
        $parsed = Fork::parseCallbackData($data);
        if ($parsed === null) {
            $this->tg->answerCallback($callbackId);

            return;
        }

        // The synthetic message_id (<= 0) is not deduplicated by the queue, so a repeat tap would
        // enqueue a second run: remove the keyboard before answering, then enqueue the label.
        $this->tg->editMessageReplyMarkup($chatId, (int) ($message['message_id'] ?? 0), Keyboards::remove()->markup);
        $this->tg->answerCallback($callbackId);
        ($this->enqueue)($chatId, $parsed['thread_id'], $userId, $parsed['label']);
    }
}
