<?php

namespace HiEvents\Http\Request\Order;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\Http\Request\BaseRequest;
use Illuminate\Validation\Rule;

class SelectOrderPaymentMethodRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'payment_provider' => ['required', Rule::enum(PaymentProviders::class)],
        ];
    }
}
