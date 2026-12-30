<?php

namespace HiEvents\Jobs\Ferry;

use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessFerryWaitlistOffersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(FerryWaitlistService $waitlist): void
    {
        $waitlist->processExpiredOffers();
    }
}
