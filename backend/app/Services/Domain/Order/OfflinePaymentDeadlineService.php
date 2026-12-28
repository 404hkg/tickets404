<?php

namespace HiEvents\Services\Domain\Order;

use Carbon\CarbonImmutable;
use DateTimeInterface;

class OfflinePaymentDeadlineService
{
    /**
     * @param  array<int, DateTimeInterface|string|null>  $tierDeadlines
     */
    public function calculate(
        DateTimeInterface|string $createdAt,
        array $tierDeadlines = [],
        int $holdHours = 24,
    ): CarbonImmutable {
        $dueAt = CarbonImmutable::parse($createdAt)->addHours($holdHours);

        foreach ($tierDeadlines as $tierDeadline) {
            if ($tierDeadline === null) {
                continue;
            }

            $deadline = CarbonImmutable::parse($tierDeadline);
            if ($deadline->lessThan($dueAt)) {
                $dueAt = $deadline;
            }
        }

        return $dueAt;
    }
}
