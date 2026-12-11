<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\TelegramClient;

/**
 * The controller-side sender of the worker's durable Telegram notification requests.
 *
 * The worker is credential-free and only records a request in `coder_notifications`; this dispatcher
 * is the single place that reads unsent requests, sends them through the credential-bearing
 * {@see TelegramClient} and marks each `sent` only after the send succeeds, so a failed send is
 * retried on the next controller pass and a re-run never duplicates a sent request.
 */
final readonly class NotificationDispatcher
{
    /** @var \Closure():int */
    private \Closure $clock;

    /** @param \Closure():int|null $clock */
    public function __construct(
        private Store $store,
        private TelegramClient $telegram,
        private int $chatId,
        ?\Closure $clock = null,
    ) {
        if ($chatId < 1) {
            throw new \InvalidArgumentException('A coder Telegram notification needs a positive chat id.');
        }
        $this->clock = $clock ?? time(...);
    }

    /** @return list<array{id:int, job_id:int, kind:string, text:string, created_at:int, sent_at:?int}> */
    public function unsent(): array
    {
        return $this->store->unsentNotifications();
    }

    /**
     * Send one unsent notification and mark it sent only after the Telegram send succeeds.
     *
     * @param array<string, mixed> $notification
     */
    public function dispatch(array $notification): void
    {
        // TelegramClient::call() masks the text again at the API boundary; the body here is fixed text
        // recorded by the credential-free worker.
        $this->telegram->sendText($this->chatId, (string) $notification['text']);
        $this->store->markNotificationSent($notification['id'], ($this->clock)());
    }
}
