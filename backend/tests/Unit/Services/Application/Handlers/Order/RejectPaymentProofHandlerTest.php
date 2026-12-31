<?php

namespace Tests\Unit\Services\Application\Handlers\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Mail\Order\PaymentProofRejectedMail;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\RejectPaymentProofHandler;
use HiEvents\Services\Domain\Order\OfflinePaymentDeadlineService;
use HiEvents\Services\Domain\Order\OrderPaymentProofTokenService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Storage;
use Mockery as m;
use Tests\TestCase;

class RejectPaymentProofHandlerTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_rejection_resets_deadline_and_emails_reupload_link_with_reason(): void
    {
        Carbon::setTestNow('2026-01-02 12:00:00 UTC');
        config([
            'app.frontend_url' => 'https://tickets.example',
            'app.frontend_urls.order_summary' => '/checkout/%d/%s/summary',
        ]);
        $order = (new OrderDomainObject)
            ->setId(2)
            ->setEventId(3)
            ->setShortId('order-short')
            ->setPublicId('order-public')
            ->setEmail('buyer@example.com')
            ->setLocale('en')
            ->setStatus(OrderStatus::AWAITING_OFFLINE_PAYMENT->name)
            ->setPaymentProofPath('payment-proofs/3/2/proof.png')
            ->setPaymentProofSubmittedAt('2026-01-02 11:00:00')
            ->setPaymentProofTokenCreatedAt('2026-01-02 10:00:00')
            ->setOrderItems(collect());
        $settings = (new EventSettingDomainObject)->setOfflinePaymentReuploadHours(12);
        $event = (new EventDomainObject)
            ->setId(3)
            ->setTitle('Test event')
            ->setTimezone('Asia/Hong_Kong')
            ->setEventSettings($settings);
        $orders = m::mock(OrderRepositoryInterface::class);
        $orders->shouldReceive('findFirstWhere')->twice()->andReturn($order);
        $orders->shouldReceive('loadRelation')->once()->andReturnSelf();
        $orders->shouldReceive('findById')->once()->with(2)->andReturn($order);
        $orders->shouldReceive('updateFromArray')->once()->with(2, [
            'payment_due_at' => '2026-01-03 00:00:00',
            'payment_proof_path' => null,
            'payment_proof_method' => null,
            'payment_proof_reference' => null,
            'payment_proof_note' => null,
            'payment_proof_submitted_at' => null,
            'payment_proof_reminder_sent_at' => null,
            'payment_proof_rejected_reason' => 'Transfer reference did not match',
        ])->andReturnUsing(fn (int $orderId, array $attributes) => $order->setPaymentDueAt($attributes['payment_due_at']));
        $events = m::mock(EventRepositoryInterface::class);
        $events->shouldReceive('loadRelation')->once()->andReturnSelf();
        $events->shouldReceive('findById')->once()->with(3)->andReturn($event);
        $lock = m::mock(TransactionLockService::class);
        $lock->shouldReceive('lockOrder')->once()->with('order-short');
        $connection = m::mock(Connection::class);
        $connection->shouldReceive('afterCommit')->once()->with(m::type(\Closure::class));
        $database = m::mock(DatabaseManager::class);
        $database->shouldReceive('transaction')->once()
            ->andReturnUsing(fn (callable $callback) => $callback());
        $database->shouldReceive('connection')->once()->andReturn($connection);
        $disk = new \stdClass;
        Storage::shouldReceive('disk')->once()->with(config('filesystems.private'))->andReturn($disk);
        $tokenService = m::mock(OrderPaymentProofTokenService::class);
        $tokenService->shouldReceive('tokenFor')->once()->with($order)->andReturn(str_repeat('a', 64));
        $mailer = m::mock(Mailer::class);
        $mailer->shouldReceive('to')->once()->with('buyer@example.com')->andReturnSelf();
        $mailer->shouldReceive('locale')->once()->with('en')->andReturnSelf();
        $mailer->shouldReceive('send')->once()
            ->with(m::on(function (PaymentProofRejectedMail $mail): bool {
                $content = $mail->content();

                $this->assertSame('Transfer reference did not match', $content->with['reason']);
                $this->assertSame('January 3, 2026 08:00 HKT', $content->with['dueAt']);
                $this->assertStringContainsString('proof_token='.str_repeat('a', 64), $content->with['uploadUrl']);

                return true;
            }));

        $handler = new RejectPaymentProofHandler(
            $orders,
            $events,
            new OfflinePaymentDeadlineService,
            $tokenService,
            $lock,
            $database,
            $mailer,
        );

        $handler->handle(3, 2, 'Transfer reference did not match');
    }
}
