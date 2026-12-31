<?php

declare(strict_types=1);

namespace HiEvents\Services\Domain\Order;

use Brick\Math\BigInteger;

class ResaleRefundCalculator
{
    /**
     * @param  array<int, int>  $grossAmountsByItemId
     * @return array<int, int>
     */
    public function allocateProcessingFee(int $processingFeeMinor, array $grossAmountsByItemId): array
    {
        $allItemIds = array_keys($grossAmountsByItemId);
        $grossAmountsByItemId = array_filter($grossAmountsByItemId, fn (int $gross): bool => $gross > 0);
        ksort($grossAmountsByItemId, SORT_NUMERIC);

        if ($processingFeeMinor <= 0 || $grossAmountsByItemId === []) {
            return array_fill_keys($allItemIds, 0);
        }

        $totalGross = array_reduce(
            $grossAmountsByItemId,
            fn (BigInteger $total, int $gross): BigInteger => $total->plus($gross),
            BigInteger::zero(),
        );
        $feeToAllocate = BigInteger::min(BigInteger::of($processingFeeMinor), $totalGross)->toInt();
        $totalFee = BigInteger::of($feeToAllocate);
        $shares = [];
        $allocated = 0;

        foreach ($grossAmountsByItemId as $itemId => $gross) {
            [$share, $remainder] = $totalFee
                ->multipliedBy($gross)
                ->quotientAndRemainder($totalGross);

            $amount = $share->toInt();
            $shares[] = [
                'id' => $itemId,
                'amount' => $amount,
                'remainder' => $remainder,
                'gross' => $gross,
            ];
            $allocated += $amount;
        }

        usort($shares, static function (array $left, array $right): int {
            $remainderComparison = $right['remainder']->compareTo($left['remainder']);

            return $remainderComparison !== 0
                ? $remainderComparison
                : $left['id'] <=> $right['id'];
        });

        $remaining = $feeToAllocate - $allocated;

        foreach ($shares as &$share) {
            if ($remaining === 0) {
                break;
            }

            if ($share['amount'] < $share['gross']) {
                $share['amount']++;
                $remaining--;
            }
        }
        unset($share);

        $allocations = array_fill_keys($allItemIds, 0);
        foreach ($shares as $share) {
            $allocations[$share['id']] = $share['amount'];
        }
        ksort($allocations, SORT_NUMERIC);

        return $allocations;
    }

    public function calculateRefundAmount(
        int $ticketPricePaidMinor,
        int $allocatedTaxMinor,
        int $allocatedProcessingFeeMinor,
        bool $includeProcessingFee,
        int $remainingUnrefundedMinor,
    ): int {
        $refundAmount = BigInteger::of(max(0, $ticketPricePaidMinor))
            ->plus(max(0, $allocatedTaxMinor));

        if (! $includeProcessingFee) {
            $refundAmount = $refundAmount->minus(max(0, $allocatedProcessingFeeMinor));
        }

        return BigInteger::min(
            BigInteger::max($refundAmount, 0),
            max(0, $remainingUnrefundedMinor),
        )->toInt();
    }
}
