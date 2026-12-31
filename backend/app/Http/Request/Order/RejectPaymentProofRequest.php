<?php

namespace HiEvents\Http\Request\Order;

use HiEvents\Validators\Rules\PersonNameRule;
use Illuminate\Foundation\Http\FormRequest;

class RejectPaymentProofRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'reason' => [
                'nullable',
                'string',
                'max:500',
                'not_regex:/[<>]/',
                'not_regex:/(https?:|www\.)/i',
                'not_regex:'.PersonNameRule::LINKABLE_DOMAIN_PATTERN,
            ],
        ];
    }
}
