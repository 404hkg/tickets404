<?php

namespace HiEvents\Http\Actions\Orders\Public;

use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\OrderPaymentProofTokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadPaymentProofPublicAction extends BaseAction
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderPaymentProofTokenService $tokenService,
    ) {}

    public function __invoke(int $eventId, string $orderShortId, Request $request): StreamedResponse
    {
        $order = $this->orderRepository->findFirstWhere([
            OrderDomainObjectAbstract::EVENT_ID => $eventId,
            OrderDomainObjectAbstract::SHORT_ID => $orderShortId,
        ]);
        if (
            $order === null
            || ! $this->tokenService->isValid($order, $request->query('proof_token'))
            || $order->getPaymentProofPath() === null
        ) {
            throw new UnauthorizedException(__('Order not found'));
        }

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
