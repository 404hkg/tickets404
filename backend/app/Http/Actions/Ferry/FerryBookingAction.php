<?php

namespace HiEvents\Http\Actions\Ferry;

use Carbon\Carbon;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Attributes\RequiresPermission;
use HiEvents\Resources\Ferry\FerrySailingResource;
use HiEvents\Services\Application\Handlers\Ferry\FerryBookingHandler;
use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use HiEvents\Services\Infrastructure\Export\SpreadsheetFormulaEscaper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[RequiresPermission(Permission::EDIT)]
class FerryBookingAction extends BaseAction
{
    public function __construct(
        private readonly FerryBookingHandler $handler,
        private readonly SpreadsheetFormulaEscaper $escaper,
        private readonly FerryWaitlistService $waitlist,
    ) {}

    #[QueryParameter('search', description: 'Search attendee name, email or permitted order reference.', type: 'string')]
    public function index(int $eventId, int $sailingId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse($this->handler->bookings($eventId, $sailingId, $request->query(), $this->canSeeOrderReference())->all(), wrapInData: true);
    }

    #[QueryParameter('search', description: 'Search attendee name, email or permitted order reference.', type: 'string')]
    public function export(int $eventId, int $sailingId, Request $request): StreamedResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $bookings = $this->handler->bookings($eventId, $sailingId, $request->query(), $this->canSeeOrderReference());
        $sailing = $this->handler->sailing($eventId, $sailingId);
        $filename = 'ferry-'.strtolower($sailing['direction']).'-'.Carbon::parse($sailing['departs_at'])->format('Y-m-d-Hi').'.csv';

        $backups = $bookings->pluck('backup_sailing_id')->filter()->unique()
            ->mapWithKeys(fn (int $id) => [$id => $this->handler->sailing($eventId, $id)]);

        return new StreamedResponse(function () use ($bookings, $sailing, $backups) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Attendee Name', 'Email', 'Order Short ID', 'Order Status', 'Booking Status', 'Ticket Name', 'Direction', 'Pier', 'Departure Time', 'Boat Name', 'Booked At', 'Provisional Status', 'Pending Sailing', 'Fallback']);
            foreach ($bookings as $booking) {
                $booking = [
                    $booking['attendee_name'], $booking['email'], $booking['order_short_id'], $booking['order_status'],
                    $booking['booking_status'], $booking['ticket_name'], $booking['direction'], $sailing['departure_pier']['name'],
                    $sailing['departs_at'], $sailing['boat_name'], $booking['created_at'],
                    match ($booking['provisional_status']) {
                        'OPTED_IN' => __('Opted in (provisional)'),
                        'PENDING_CONFIRMATION' => __('Pending confirmation'),
                        'CANCELLED_NOT_MET' => __('Pending sailing cancelled'),
                        default => null,
                    },
                    $booking['pending_sailing'] === null ? null : __('Pending sailing: :sailing', [
                        'sailing' => implode(' · ', array_filter([
                            $booking['pending_sailing']['pier_name'],
                            Carbon::parse($booking['pending_sailing']['departs_at'])->format('Y-m-d H:i'),
                        ])),
                    ]),
                    $booking['booking_status'] === 'RELEASED' && $booking['refund_if_not_running']
                        ? __('Refund fallback selected at checkout')
                        : $this->fallbackLabel($booking, $backups->get($booking['backup_sailing_id'])),
                ];
                $row = array_map(function ($value) {
                    if (is_string($value) && preg_match('/^[\x00-\x20\x7f]*[=+\-@]/', $value)) {
                        return "'".$value;
                    }

                    return $this->escaper->escape($value);
                }, $booking);
                fputcsv($handle, $row);
            }
            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function fallbackLabel(array $booking, ?array $backup): ?string
    {
        if ($backup !== null) {
            return __('Backup sailing: :sailing', [
                'sailing' => implode(' · ', array_filter([
                    $backup['departs_at'],
                    $backup['departure_pier']['name'],
                    $backup['boat_name'],
                ])),
            ]);
        }

        return $booking['provisional_status'] !== null && $booking['refund_if_not_running']
            ? __('Refund if cancelled')
            : null;
    }

    public function waitlist(int $eventId, int $sailingId): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);

        return $this->jsonResponse(
            $this->waitlist->adminQueue($eventId, $sailingId, $this->canSeeOrderReference()),
            wrapInData: true,
        );
    }

    public function updateWaitlist(int $eventId, int $entryId, Request $request): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $data = $this->validate($request, ['status' => ['required', 'in:LEFT,WAITING']]);
        $this->waitlist->updateAdminEntry($eventId, $entryId, $data['status']);

        return $this->noContentResponse();
    }

    #[BodyParameter('target_sailing_id', required: true, type: 'int')]
    #[BodyParameter('allow_overbook', type: 'bool')]
    #[BodyParameter('notify_guest', description: 'Queue an updated ferry email after the move commits. Defaults to false.', type: 'bool')]
    public function move(int $eventId, int $bookingId, Request $request): JsonResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $result = $this->handler->move($eventId, $bookingId, $request->all(), $this->canSeeOrderReference());
        $result['source_sailing'] = (new FerrySailingResource($result['source_sailing']))->resolve();
        $result['target_sailing'] = (new FerrySailingResource($result['target_sailing']))->resolve();

        return $this->jsonResponse($result, wrapInData: true);
    }

    #[BodyParameter('backup_sailing_id', description: 'Confirmed backup sailing ID, or null to request a refund if the pending sailing is cancelled.', required: true, type: 'int|null')]
    public function updateBackupChoice(int $eventId, int $bookingId, Request $request): Response
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $this->handler->updateBackupChoice($eventId, $bookingId, $request->all());

        return $this->noContentResponse();
    }

    private function canSeeOrderReference(): bool
    {
        return ! $this->isWithheldFromCurrentUser(Permission::VIEW_FINANCIALS);
    }
}
