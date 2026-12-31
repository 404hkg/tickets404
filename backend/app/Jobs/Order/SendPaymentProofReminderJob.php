<?php

namespace HiEvents\Jobs\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Helper\Url;
use HiEvents\Mail\Order\PaymentProofReminderMail;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\OrderPaymentProofTokenService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendPaymentProofReminderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(
        OrderRepositoryInterface $orders,
        EventRepositoryInterface $events,
        OrderPaymentProofTokenService $tokenService,
        TransactionLockService $lockService,
        DatabaseManager $database,
        Mailer $mailer,
    ): void {
        $now = Carbon::now('UTC');
        $ordersToRemind = $orders->findWhere([
            OrderDomainObjectAbstract::STATUS => OrderStatus::AWAITING_OFFLINE_PAYMENT->name,
            ['payment_due_at', '>', $now->copy()->addHours(1)->toDateTimeString()],
            ['payment_due_at', '<=', $now->copy()->addHours(2)->toDateTimeString()],
            ['payment_proof_submitted_at', '=', null],
            ['payment_proof_reminder_sent_at', '=', null],
        ], limit: 100);

        foreach ($ordersToRemind as $order) {
            $database->transaction(function () use ($orders, $events, $tokenService, $lockService, $mailer, $order, $now) {
                $lockService->lockOrder($order->getShortId());
                $order = $orders->findById($order->getId());
                if (
                    ! $order instanceof OrderDomainObject
                    || $order->getStatus() !== OrderStatus::AWAITING_OFFLINE_PAYMENT->name
                    || $order->getPaymentProofSubmittedAt() !== null
                    || $order->getPaymentProofReminderSentAt() !== null
                    || $order->getPaymentDueAt() === null
                    || Carbon::parse($order->getPaymentDueAt())->lessThanOrEqualTo($now)
                ) {
                    return;
                }

                $orders->updateFromArray($order->getId(), [
                    'payment_proof_reminder_sent_at' => $now->toDateTimeString(),
                ]);
                if ($order->getEmail() === null) {
                    return;
                }

                $event = $events->findById($order->getEventId());
                $uploadUrl = sprintf(
                    Url::getFrontEndUrlFromConfig(
                        Url::ORDER_SUMMARY,
                        ['proof_token' => $tokenService->tokenFor($order)],
                    ),
                    $order->getEventId(),
                    $order->getShortId(),
                );
                $mailer->to($order->getEmail())->locale($order->getLocale())
                    ->send(new PaymentProofReminderMail($order, $event, $uploadUrl));
            });
        }
    }
}
