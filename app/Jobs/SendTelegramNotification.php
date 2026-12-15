<?php

namespace App\Jobs;

use App\Services\TelegramNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendTelegramNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60, 300];

    public function __construct(
        public readonly string $eventType,
        public readonly string $referenceType,
        public readonly string $referenceId,
        public readonly string $dedupKey,
        public readonly string $message,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(TelegramNotifier $notifier): void
    {
        $notifier->send($this->eventType, $this->referenceType, $this->referenceId, $this->dedupKey, $this->message);
    }
}
