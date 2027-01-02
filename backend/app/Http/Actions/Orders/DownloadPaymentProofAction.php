<?php

namespace HiEvents\Http\Actions\Orders;

use HiEvents\DomainObjects\Enums\Permission;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Attributes\RequiresPermission;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[RequiresPermission(Permission::VIEW_FINANCIALS)]
class DownloadPaymentProofAction extends BaseAction
{
    public function __construct(private readonly OrderRepositoryInterface $orderRepository) {}

    public function __invoke(int $eventId, int $orderId, Request $request): StreamedResponse
    {
        $this->isActionAuthorized($eventId, EventDomainObject::class);
        $order = $this->orderRepository->findFirstWhere([
            'event_id' => $eventId,
            'id' => $orderId,
        ]);

        abort_if($order === null || $order->getPaymentProofPath() === null, 404);

        $disk = Storage::disk(config('filesystems.private'));
        abort_unless($disk->exists($order->getPaymentProofPath()), 404);
        $extension = strtolower(pathinfo($order->getPaymentProofPath(), PATHINFO_EXTENSION));
        $mimeType = match ($extension) {
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'heic' => 'image/heic',
            'heif' => 'image/heif',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };

        return response()->stream(function () use ($disk, $order) {
            $stream = $disk->readStream($order->getPaymentProofPath());
            abort_if($stream === false, 404);
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => in_array($extension, ['heic', 'heif'], true) ? 'attachment' : 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
