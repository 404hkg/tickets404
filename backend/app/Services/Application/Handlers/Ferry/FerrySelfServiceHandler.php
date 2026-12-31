<?php

namespace HiEvents\Services\Application\Handlers\Ferry;

use HiEvents\Exceptions\InvalidTicketLookupTokenException;
use HiEvents\Repository\Interfaces\TicketLookupTokenRepositoryInterface;
use HiEvents\Services\Domain\Ferry\FerrySelfServiceChangeService;
use Illuminate\Support\Carbon;

class FerrySelfServiceHandler
{
    public function __construct(
        private readonly TicketLookupTokenRepositoryInterface $tokens,
        private readonly FerrySelfServiceChangeService $changes,
    ) {}

    /**
     * @throws InvalidTicketLookupTokenException
     */
    public function options(string $token, string $orderShortId): array
    {
        return $this->changes->options($this->emailForToken($token), $orderShortId);
    }

    /**
     * @throws InvalidTicketLookupTokenException
     */
    public function change(string $token, string $orderShortId, int $sailingId, array $attendeeShortIds): array
    {
        return $this->changes->change($this->emailForToken($token), $orderShortId, $sailingId, $attendeeShortIds);
    }

    /**
     * @throws InvalidTicketLookupTokenException
     */
    private function emailForToken(string $token): string
    {
        $record = $this->tokens->findFirstWhere(['token' => $token]);
        if ($record === null) {
            throw new InvalidTicketLookupTokenException(__('Invalid or expired link. Please request a new one.'));
        }
        if (Carbon::parse($record->getExpiresAt())->isPast()) {
            throw new InvalidTicketLookupTokenException(__('This link has expired. Please request a new one.'));
        }

        return $record->getEmail();
    }
}
