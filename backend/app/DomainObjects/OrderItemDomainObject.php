<?php

namespace HiEvents\DomainObjects;

use HiEvents\Helper\Currency;

class OrderItemDomainObject extends Generated\OrderItemDomainObjectAbstract
{
    private ?ProductPriceDomainObject $productPrice = null;

    public ?ProductDomainObject $product = null;

    public ?OrderDomainObject $order = null;

    private ?EventOccurrenceDomainObject $eventOccurrence = null;

    private ?int $activeAttendeesCount = null;

    private ?int $cancelledAttendeesCount = null;

    private ?int $activeItemCount = null;

    public function getTotalBeforeDiscount(): float
    {
        return Currency::round($this->getPriceBeforeDiscount() * $this->getQuantity());
    }

    public function getProductPrice(): ?ProductPriceDomainObject
    {
        return $this->productPrice;
    }

    public function setProductPrice(?ProductPriceDomainObject $tier): self
    {
        $this->productPrice = $tier;

        return $this;
    }

    public function getProduct(): ?ProductDomainObject
    {
        return $this->product;
    }

    public function setProduct(?ProductDomainObject $product): self
    {
        $this->product = $product;

        return $this;
    }

    public function getOrder(): ?OrderDomainObject
    {
        return $this->order;
    }

    public function setOrder(?OrderDomainObject $order): self
    {
        $this->order = $order;

        return $this;
    }

    public function getEventOccurrence(): ?EventOccurrenceDomainObject
    {
        return $this->eventOccurrence;
    }

    public function setEventOccurrence(?EventOccurrenceDomainObject $eventOccurrence): self
    {
        $this->eventOccurrence = $eventOccurrence;

        return $this;
    }

    public function setAttendeeCounts(?int $active, ?int $cancelled, ?int $activeItemCount): self
    {
        $this->activeAttendeesCount = $active;
        $this->cancelledAttendeesCount = $cancelled;
        $this->activeItemCount = $activeItemCount;

        return $this;
    }

    public function getActiveAttendeesCount(): ?int
    {
        return $this->activeAttendeesCount;
    }

    public function getCancelledAttendeesCount(): ?int
    {
        return $this->cancelledAttendeesCount;
    }

    public function getActiveItemCount(): ?int
    {
        return $this->activeItemCount;
    }
}
