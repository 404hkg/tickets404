<?php

namespace HiEvents\Http\Request\Order;

use Illuminate\Foundation\Http\FormRequest;

class RefundOrderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'amount' => 'required_without:refund_type|nullable|numeric|gt:0',
            'notify_buyer' => 'sometimes|boolean',
            'notify' => 'sometimes|boolean',
            'cancel_order' => 'required_without:refund_type|boolean',
            'refund_type' => 'sometimes|required|in:FULL,PARTIAL',
            'ticket_action' => 'required_with:refund_type|in:KEEP_VALID,VOID_SELECTED,VOID_ALL',
            'attendee_ids' => 'required_if:ticket_action,VOID_SELECTED|array|min:1',
            'attendee_ids.*' => 'integer|min:1',
            'request_id' => 'required_with:refund_type|uuid',
            'include_processing_fee' => 'sometimes|boolean',
        ];
    }
}
