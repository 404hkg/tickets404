<?php

namespace HiEvents\Jobs\Ferry;

use HiEvents\Services\Domain\Ferry\ProvisionalFerrySailingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EvaluateProvisionalFerrySailingsJob implements ShouldQueue
{
    use Queueable;

    public function handle(ProvisionalFerrySailingService $sailings): void
    {
        $sailings->evaluateDeadlines();
    }
}
