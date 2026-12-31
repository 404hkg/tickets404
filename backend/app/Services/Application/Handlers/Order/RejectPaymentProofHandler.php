<?php

namespace HiEvents\Services\Application\Handlers\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\ProductDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\ProductPriceDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Helper\Url;
use HiEvents\Mail\Order\PaymentProofRejectedMail;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\OfflinePaymentDeadlineService;
use HiEvents\Services\Domain\Order\OrderPaymentProofTokenService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class RejectPaymentProofHandler
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly EventRepositoryInterface $eventRepository,
        private readonly OfflinePaymentDeadlineService $deadlineService,
        private readonly OrderPaymentProofTokenService $tokenService,
        private readonly TransactionLockService $transactionLockService,
        private readonly DatabaseManager $databaseManager,
        private readonly Mailer $mailer,
    ) {}

    public function handle(int $eventId, int $orderId, ?string $reason): OrderDomainObject
    {
        return $this->databaseManager->transaction(function () use ($eventId, $orderId, $reason) {
            $order = $this->orderRepository->findFirstWhere([
                OrderDomainObjectAbstract::EVENT_ID => $eventId,
                OrderDomainObjectAbstract::ID => $orderId,
            ]);

            if ($order === null) {
                throw new ResourceNotFoundException(__('Order not found'));
            }

            $this->transactionLockService->lockOrder($order->getShortId());
            $order = $this->orderRepository->findFirstWhere([
                OrderDomainObjectAbstract::EVENT_ID => $eventId,
                OrderDomainObjectAbstract::ID => $orderId,
            ]);

            if (
                $order->getStatus() !== OrderStatus::AWAITING_OFFLINE_PAYMENT->name
                || $order->getPaymentProofPath() === null
                || $order->getPaymentProofSubmittedAt() === null
            ) {
                throw new ResourceConflictException(__('There is no payment proof to reject'));
            }

            $order = $this->orderRepository
                ->loadRelation(new Relationship(
                    domainObject: OrderItemDomainObject::class,
                    nested: [
                        new Relationship(ProductDomainObject::class, name: ProductDomainObjectAbstract::SINGULAR_NAME),
                        new Relationship(ProductPriceDomainObject::class, name: ProductPriceDomainObject::SINGULAR_NAME),
                    ],
                ))
                ->findById($orderId);
            $tierDeadlines = [];
            foreach ($order->getOrderItems() ?? [] as $orderItem) {
                $tierDeadlines[] = $orderItem->getProduct()?->getSaleEndDate();
                $tierDeadlines[] = $orderItem->getProductPrice()?->getSaleEndDate();
            }

            $event = $this->eventRepository
                ->loadRelation(EventSettingDomainObject::class)
                ->findById($eventId);
            $now = Carbon::now('UTC');
            $dueAt = $this->deadlineService->calculate(
                createdAt: $now,
                tierDeadlines: $tierDeadlines,
                holdHours: $event->getEventSettings()->getOfflinePaymentReuploadHours(),
            );
            $oldPath = $order->getPaymentProofPath();
            $order = $this->orderRepository->updateFromArray($orderId, [
                'payment_due_at' => $dueAt->toDateTimeString(),
                'payment_proof_path' => null,
                'payment_proof_method' => null,
                'payment_proof_reference' => null,
                'payment_proof_note' => null,
                'payment_proof_submitted_at' => null,
                'payment_proof_reminder_sent_at' => null,
                'payment_proof_rejected_reason' => $reason,
            ]);

            $disk = Storage::disk(config('filesystems.private'));
            $this->databaseManager->connection()->afterCommit(static fn () => $disk->delete($oldPath));

            if ($order->getEmail() !== null) {
                $proofToken = $this->tokenService->tokenFor($order);
                $uploadUrl = sprintf(
                    Url::getFrontEndUrlFromConfig(
                        Url::ORDER_SUMMARY,
                        ['proof_token' => $proofToken],
                    ),
                    $eventId,
                    $order->getShortId(),
                );
                $this->mailer->to($order->getEmail())->locale($order->getLocale())
                    ->send(new PaymentProofRejectedMail($order, $event, $reason, $uploadUrl));
            }

            return $order;
        });
    }
}
