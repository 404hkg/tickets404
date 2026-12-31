<?php

namespace HiEvents\Services\Application\Handlers\Order\DTO;

use HiEvents\DataTransferObjects\Attributes\CollectionOf;
use HiEvents\DataTransferObjects\BaseDTO;
use Illuminate\Support\Collection;

class CompleteOrderDTO extends BaseDTO
{
    /**
     * @param  Collection<CompleteOrderProductDataDTO>  $products
     */
    public function __construct(
        public CompleteOrderOrderDTO $order,
        #[CollectionOf(CompleteOrderProductDataDTO::class)]
        public Collection $products,
        public int $event_id,
        public ?array $community_rules = null,
        public bool $individual_attendee_details = false,
        public bool $refund_policy_acknowledged = false,
    ) {}
}
