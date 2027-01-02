<?php

declare(strict_types=1);

namespace HiEvents\Http\Request\Order;

use HiEvents\Http\Request\BaseRequest;
use HiEvents\Validators\CompleteOrderValidator;
use HiEvents\Validators\Rules\PersonNameRule;

class CompleteOrderRequest extends BaseRequest
{
    public function rules(): array
    {
        if ($this->route() === null) {
            return [
                'order.first_name' => ['required', 'string', 'max:40', new PersonNameRule],
                'order.last_name' => ['required', 'string', 'max:40', new PersonNameRule],
                'order.email' => ['required', 'email'],
                'order.email_confirmation' => ['required', 'email', 'same:order.email'],
                'individual_attendee_details' => ['sometimes', 'boolean'],
                'refund_policy_acknowledged' => ['sometimes', 'boolean'],
                'order.questions' => ['array'],
                'order.address' => ['array'],
                'order.address.address_line_1' => ['nullable', 'string', 'max:255'],
                'order.address.address_line_2' => ['nullable', 'string', 'max:255'],
                'order.address.city' => ['nullable', 'string', 'max:85'],
                'order.address.state_or_region' => ['nullable', 'string', 'max:85'],
                'order.address.zip_or_postal_code' => ['nullable', 'string', 'max:85'],
                'order.address.country' => ['nullable', 'string', 'max:2'],
                'products' => ['array'],
                'products.*.seat_uid' => ['nullable', 'string', 'max:24'],
                'products.*.ferry_sailings' => ['nullable', 'array'],
                'products.*.ferry_sailings.OUTBOUND' => ['nullable', 'integer', 'min:1'],
                'products.*.ferry_sailings.RETURN' => ['nullable', 'integer', 'min:1'],
                'products.*.ferry_backup_sailings' => ['nullable', 'array'],
                'products.*.ferry_backup_sailings.OUTBOUND' => ['nullable', 'integer', 'min:1'],
                'products.*.ferry_backup_sailings.RETURN' => ['nullable', 'integer', 'min:1'],
                'products.*.ferry_refund_if_not_running' => ['nullable', 'array'],
                'products.*.ferry_refund_if_not_running.OUTBOUND' => ['nullable', 'boolean'],
                'products.*.ferry_refund_if_not_running.RETURN' => ['nullable', 'boolean'],
                'products.*.ferry_waitlist' => ['nullable', 'array'],
                'products.*.ferry_waitlist.OUTBOUND.sailing_id' => ['required_with:products.*.ferry_waitlist.OUTBOUND', 'integer', 'min:1'],
                'products.*.ferry_waitlist.OUTBOUND.preference' => ['required_with:products.*.ferry_waitlist.OUTBOUND', 'in:ANY_SINGLE_SEAT,WHOLE_GROUP'],
                'products.*.ferry_waitlist.RETURN.sailing_id' => ['required_with:products.*.ferry_waitlist.RETURN', 'integer', 'min:1'],
                'products.*.ferry_waitlist.RETURN.preference' => ['required_with:products.*.ferry_waitlist.RETURN', 'in:ANY_SINGLE_SEAT,WHOLE_GROUP'],
                'community_rules' => ['nullable', 'array'],
                'community_rules.agreed_rule_ids' => ['nullable', 'array'],
                'community_rules.agreed_rule_ids.*' => ['integer', 'min:1'],
                'community_rules.confirmation_phrase' => ['nullable', 'string', 'max:120'],
                'community_rules.rule_confirmation_phrases' => ['nullable', 'array'],
                'community_rules.rule_confirmation_phrases.*' => ['string', 'max:120'],
                'community_rules.quiz_answers' => ['nullable', 'array'],
                'community_rules.quiz_answers.*' => ['integer', 'min:0', 'max:3'],
            ];
        }

        return app(CompleteOrderValidator::class)->rules();
    }

    public function messages(): array
    {
        return app(CompleteOrderValidator::class)->messages();
    }
}
