<?php

namespace HiEvents\Services\Application\Handlers\Order\Public;

use Carbon\Carbon;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Mail\Order\PaymentProofReceivedMail;
use HiEvents\Mail\Organizer\OfflinePaymentReportedMail;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\OrderPaymentProofTokenService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class SubmitPaymentProofPublicHandler
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly EventRepositoryInterface $eventRepository,
        private readonly OrderPaymentProofTokenService $tokenService,
        private readonly TransactionLockService $transactionLockService,
        private readonly DatabaseManager $databaseManager,
        private readonly Mailer $mailer,
    ) {}

    public function handle(
        int $eventId,
        string $orderShortId,
        string $proofToken,
        string $method,
        UploadedFile $file,
        ?string $reference,
        ?string $note,
    ): OrderDomainObject {
        return $this->databaseManager->transaction(function () use ($eventId, $orderShortId, $proofToken, $method, $file, $reference, $note) {
            $this->transactionLockService->lockOrder($orderShortId);
            $order = $this->orderRepository->findFirstWhere([
                OrderDomainObjectAbstract::EVENT_ID => $eventId,
                OrderDomainObjectAbstract::SHORT_ID => $orderShortId,
            ]);

            if ($order === null) {
                throw new ResourceNotFoundException(__('Order not found'));
            }

            if (! $this->tokenService->isValid($order, $proofToken)) {
                throw new ResourceNotFoundException(__('Order not found'));
            }

            if ($order->getStatus() !== OrderStatus::AWAITING_OFFLINE_PAYMENT->name) {
                throw new ResourceConflictException(__('This order is not awaiting payment'));
            }

            if (
                $order->getPaymentDueAt() !== null
                && $order->getPaymentProofSubmittedAt() === null
                && Carbon::parse($order->getPaymentDueAt())->lessThanOrEqualTo(Carbon::now('UTC'))
            ) {
                throw new ResourceConflictException(__('The payment deadline has passed'));
            }

            $event = $this->eventRepository
                ->loadRelation(new Relationship(OrganizerDomainObject::class, name: 'organizer'))
                ->loadRelation(EventSettingDomainObject::class)
                ->findById($eventId);
            $mimeType = $file->getMimeType();
            $extension = match ($mimeType) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/heic', 'image/heic-sequence' => 'heic',
                'image/heif', 'image/heif-sequence' => 'heif',
                'application/pdf' => 'pdf',
                default => throw new ResourceConflictException(__('Unsupported payment proof file type')),
            };
            $path = sprintf(
                'payment-proofs/%s/%s/%s.%s',
                $eventId,
                $order->getId(),
                Str::uuid(),
                $extension,
            );
            $disk = Storage::disk(config('filesystems.private'));
            $storedPath = $disk->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'private']);

            if ($storedPath === false) {
                throw new ResourceConflictException(__('The payment proof could not be saved'));
            }

            $oldPath = $order->getPaymentProofPath();
            if ($oldPath !== null) {
                $this->databaseManager->connection()->afterCommit(static fn () => $disk->delete($oldPath));
            }
            try {
                $order = $this->orderRepository->updateFromArray($order->getId(), [
                    'payment_proof_path' => $storedPath,
                    'payment_proof_method' => $method,
                    'payment_proof_reference' => $reference,
                    'payment_proof_note' => $note,
                    'payment_proof_submitted_at' => Carbon::now('UTC')->toDateTimeString(),
                    'payment_proof_reminder_sent_at' => null,
                    'payment_proof_rejected_reason' => null,
                ]);
            } catch (\Throwable $exception) {
                $disk->delete($storedPath);
                throw $exception;
            }

            if ($order->getEmail() !== null) {
                $this->mailer->to($order->getEmail())->locale($order->getLocale())
                    ->send(new PaymentProofReceivedMail($order, $event));
            }

            if ($event->getEventSettings()->getNotifyOrganizerOfNewOrders()) {
                $this->mailer->to($event->getOrganizer()->getEmail())
                    ->send(new OfflinePaymentReportedMail($order, $event));
            }

            return $order;
        });
    }
}
