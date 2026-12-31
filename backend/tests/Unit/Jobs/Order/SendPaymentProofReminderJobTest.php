<?php

namespace Tests\Unit\Jobs\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Jobs\Order\SendPaymentProofReminderJob;
use HiEvents\Mail\Order\PaymentProofReminderMail;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\OrderPaymentProofTokenService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Mockery as m;
use Tests\TestCase;

class SendPaymentProofReminderJobTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sends_reminder_once_for_an_order_in_the_two_hour_window(): void
    {
        Carbon::setTestNow('2026-01-02 12:00:00 UTC');
        $order = $this->awaitingOrder();
        $orders = m::mock(OrderRepositoryInterface::class);
        $orders->shouldReceive('findWhere')->twice()
            ->andReturn(new Collection([$order]), new Collection);
        $orders->shouldReceive('findById')->once()->with(2)->andReturn($order);
        $orders->shouldReceive('updateFromArray')->once()->with(2, [
            'payment_proof_reminder_sent_at' => '2026-01-02 12:00:00',
        ]);
        $events = m::mock(EventRepositoryInterface::class);
        $events->shouldReceive('findById')->once()->with(3)->andReturn(new EventDomainObject);
        $tokenService = m::mock(OrderPaymentProofTokenService::class);
        $tokenService->shouldReceive('tokenFor')->once()->with($order)->andReturn(str_repeat('a', 64));
        $lock = m::mock(TransactionLockService::class);
        $lock->shouldReceive('lockOrder')->once()->with('order-short');
        $database = m::mock(DatabaseManager::class);
        $database->shouldReceive('transaction')->once()
            ->andReturnUsing(fn (callable $callback) => $callback());
        $mailer = m::mock(Mailer::class);
        $mailer->shouldReceive('to')->once()->with('buyer@example.com')->andReturnSelf();
        $mailer->shouldReceive('locale')->once()->with('en')->andReturnSelf();
        $mailer->shouldReceive('send')->once()->with(m::type(PaymentProofReminderMail::class));

        $job = new SendPaymentProofReminderJob;
        $job->handle($orders, $events, $tokenService, $lock, $database, $mailer);
        $job->handle($orders, $events, $tokenService, $lock, $database, $mailer);
    }

    public function test_skips_reminder_after_proof_submission_or_order_completion_or_cancellation(): void
    {
        foreach ([
            [OrderStatus::AWAITING_OFFLINE_PAYMENT->name, '2026-01-02 11:00:00'],
            [OrderStatus::COMPLETED->name, null],
            [OrderStatus::CANCELLED->name, null],
        ] as [$status, $proofSubmittedAt]) {
            $order = $this->awaitingOrder()
                ->setStatus($status)
                ->setPaymentProofSubmittedAt($proofSubmittedAt);
            $orders = m::mock(OrderRepositoryInterface::class);
            $orders->shouldReceive('findWhere')->once()->andReturn(new Collection([$order]));
            $orders->shouldReceive('findById')->once()->with(2)->andReturn($order);
            $lock = m::mock(TransactionLockService::class);
            $lock->shouldReceive('lockOrder')->once()->with('order-short');
            $database = m::mock(DatabaseManager::class);
            $database->shouldReceive('transaction')->once()
                ->andReturnUsing(fn (callable $callback) => $callback());

            (new SendPaymentProofReminderJob)->handle(
                $orders,
                m::mock(EventRepositoryInterface::class)->shouldNotReceive('findById')->getMock(),
                m::mock(OrderPaymentProofTokenService::class)->shouldNotReceive('tokenFor')->getMock(),
                $lock,
                $database,
                m::mock(Mailer::class)->shouldNotReceive('to')->getMock(),
            );
        }
    }

    private function awaitingOrder(): OrderDomainObject
    {
        return (new OrderDomainObject)
            ->setId(2)
            ->setEventId(3)
            ->setShortId('order-short')
            ->setEmail('buyer@example.com')
            ->setLocale('en')
            ->setStatus(OrderStatus::AWAITING_OFFLINE_PAYMENT->name)
            ->setPaymentDueAt('2026-01-02 13:30:00')
            ->setPaymentProofSubmittedAt(null)
            ->setPaymentProofReminderSentAt(null);
    }
}
