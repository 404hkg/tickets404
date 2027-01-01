<?php

namespace HiEvents\Jobs\Ferry;

use HiEvents\Services\Domain\Ferry\FerryGuestReminderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendFerryGuestRemindersJob implements ShouldQueue
{
    use Queueable;

    public function handle(FerryGuestReminderService $reminders): void
    {
        $reminders->sendDueReminders();
    }
}
