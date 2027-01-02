<?php

namespace HiEvents\Http\Request\Order;

use Illuminate\Foundation\Http\FormRequest;

class MarkOrderAsRefundedRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
