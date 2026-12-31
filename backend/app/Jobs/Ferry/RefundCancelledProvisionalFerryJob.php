<?php

namespace HiEvents\Jobs\Ferry;

use HiEvents\Services\Domain\Ferry\ProvisionalFerrySailingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RefundCancelledProvisionalFerryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 12;

    public int $backoff = 300;

    public function __construct(public readonly int $tokenId) {}

    public function handle(ProvisionalFerrySailingService $sailings): void
    {
        $sailings->processAutomaticRefund($this->tokenId);
    }

    public function failed(?Throwable $exception): void
    {
        app(ProvisionalFerrySailingService::class)->finishAutomaticRefund($this->tokenId, false);
    }
}
