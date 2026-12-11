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
     * @param \Closure(int, int, int, int, string): void $enqueue enqueues the tapped label: (chatId, threadId, messageId, userId, text)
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

        $messageId = (int) ($message['message_id'] ?? 0);
        // Remove the keyboard before answering so a repeat tap cannot trigger a second run; the
        // enqueue below additionally keys the item by this message_id, so two taps that land in the
        // same getUpdates batch (before the edit takes effect) still dedupe in the queue.
        $this->tg->editMessageReplyMarkup($chatId, $messageId, Keyboards::remove()->markup);
        $this->tg->answerCallback($callbackId);
        ($this->enqueue)($chatId, $parsed['thread_id'], $messageId, $userId, $parsed['label']);
    }
}
