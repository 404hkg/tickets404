<?php

namespace Tests\Feature\Http\Actions\Orders\Public;

use HiEvents\DomainObjects\Status\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class GetOrderPublicPaymentProofTokenTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private int $orderId;

    private string $orderShortId;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Storage::fake(config('filesystems.private'));

        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        DB::table('event_settings')->insert([
            'event_id' => $this->eventId,
            'payment_providers' => json_encode(['OFFLINE']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $occurrenceId = $this->insertOccurrence(daysAhead: 10);
        $productId = $this->insertProduct();
        $priceId = $this->insertPrice($productId, null);

        $this->orderId = $this->sellTickets($productId, $priceId, $occurrenceId, 1, OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        DB::table('orders')->where('id', $this->orderId)->update([
            'session_id' => 'owner-session',
            'payment_proof_token_created_at' => now(),
            'total_gross' => 10,
        ]);
        $this->orderShortId = DB::table('orders')->where('id', $this->orderId)->value('short_id');
    }

    public function test_the_checkout_session_owner_can_upload_proof_with_the_returned_token(): void
    {
        $token = $this->getJson($this->url().'?session_identifier=owner-session')
            ->assertOk()
            ->json('data.payment_proof_token');

        $this->assertNotNull($token);

        $this->post($this->url().'/payment-proof', [
            'proof_token' => $token,
            'method' => 'FPS',
            'file' => UploadedFile::fake()->create('receipt.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertNotNull(DB::table('orders')->where('id', $this->orderId)->value('payment_proof_submitted_at'));
    }

    public function test_the_token_is_not_exposed_without_the_checkout_session(): void
    {
        $this->getJson($this->url())->assertOk()->assertJsonMissingPath('data.payment_proof_token');
        $this->getJson($this->url().'?session_identifier=someone-else')
            ->assertOk()
            ->assertJsonMissingPath('data.payment_proof_token');
    }

    public function test_the_token_is_only_exposed_while_awaiting_offline_payment(): void
    {
        DB::table('orders')->where('id', $this->orderId)->update(['status' => OrderStatus::COMPLETED->name]);

        $this->getJson($this->url().'?session_identifier=owner-session')
            ->assertOk()
            ->assertJsonMissingPath('data.payment_proof_token');
    }

    public function test_heic_and_heif_payment_proof_uploads_are_accepted_and_downloaded_as_attachments(): void
    {
        $token = $this->getJson($this->url().'?session_identifier=owner-session')
            ->assertOk()
            ->json('data.payment_proof_token');

        $files = [
            [
                'name' => 'receipt.heic',
                'content' => "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00heic",
            ],
            [
                'name' => 'receipt.heif',
                'content' => "\x00\x00\x00\x1cftypmif1\x00\x00\x00\x00heifmif1",
            ],
        ];

        foreach ($files as $file) {
            $upload = UploadedFile::fake()->createWithContent($file['name'], $file['content']);
            $detectedMime = $upload->getMimeType();
            $this->assertContains($detectedMime, ['image/heic', 'image/heic-sequence', 'image/heif', 'image/heif-sequence']);
            $extension = str_starts_with($detectedMime, 'image/heic') ? 'heic' : 'heif';
            $this->post($this->url().'/payment-proof', [
                'proof_token' => $token,
                'method' => 'FPS',
                'file' => $upload,
            ], ['Accept' => 'application/json'])->assertOk();

            $path = DB::table('orders')->where('id', $this->orderId)->value('payment_proof_path');
            $this->assertStringEndsWith('.'.$extension, $path);

            $this->get($this->url().'/payment-proof?proof_token='.$token)
                ->assertOk()
                ->assertHeader('Content-Type', 'image/'.$extension)
                ->assertHeader('Content-Disposition', 'attachment');
        }
    }

    private function url(): string
    {
        return "/public/events/{$this->eventId}/order/{$this->orderShortId}";
    }
}
