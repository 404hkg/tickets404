<?php

declare(strict_types=1);

namespace HiEvents\Validators;

use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\Generated\ProductDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\QuestionDomainObjectAbstract;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\ProductPriceDomainObject;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\ProductRepositoryInterface;
use HiEvents\Repository\Interfaces\QuestionRepositoryInterface;
use HiEvents\Validators\Rules\OrderQuestionRule;
use HiEvents\Validators\Rules\PersonNameRule;
use HiEvents\Validators\Rules\ProductQuestionRule;
use Illuminate\Routing\Route;

class CompleteOrderValidator extends BaseValidator
{
    public function __construct(
        private readonly QuestionRepositoryInterface $questionRepository,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly EventSettingsRepositoryInterface $eventSettingsRepository,
        private readonly Route $route
    ) {}

    public function rules(): array
    {
        $questions = $this->questionRepository
            ->loadRelation(
                new Relationship(ProductDomainObject::class, [
                    new Relationship(ProductPriceDomainObject::class),
                ])
            )
            ->findWhere(
                [QuestionDomainObjectAbstract::EVENT_ID => $this->route->parameter('event_id')]
            );

        $products = $this->productRepository
            ->loadRelation(ProductPriceDomainObject::class)
            ->findWhere(
                [ProductDomainObjectAbstract::EVENT_ID => $this->route->parameter('event_id')]
            );

        /** @var EventSettingDomainObject $eventSettings */
        $eventSettings = $this->eventSettingsRepository->findFirstWhere([
            'event_id' => $this->route->parameter('event_id'),
        ]);

        $addressRules = $eventSettings->getRequireBillingAddress() ? [
            'order.address' => 'array',
            'order.address.address_line_1' => 'required|string|max:255',
            'order.address.address_line_2' => 'nullable|string|max:255',
            'order.address.city' => 'required|string|max:85',
            'order.address.state_or_region' => 'nullable|string|max:85',
            'order.address.zip_or_postal_code' => 'nullable|string|max:85',
            'order.address.country' => 'required|string|max:2',
        ] : [];

        return [
            'order.first_name' => ['required', 'string', 'max:40', new PersonNameRule],
            'order.last_name' => ['required', 'string', 'max:40', new PersonNameRule],
            'order.questions' => new OrderQuestionRule($questions, $products),
            'order.email' => 'required|email',
            'order.email_confirmation' => 'required|email|same:order.email',
            'individual_attendee_details' => ['sometimes', 'boolean'],
            'refund_policy_acknowledged' => ['sometimes', 'boolean'],
            'products' => new ProductQuestionRule(
                $questions,
                $products,
                $eventSettings->getAttendeeDetailsCollectionMethod(),
            ),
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
            ...$addressRules,
        ];
    }

    public function messages(): array
    {
        return [
            'order.first_name.max' => 'First name must be under 40 characters',
            'order.last_name.max' => 'Last name must be under 40 characters',
            'order.first_name.required' => __('First name is required'),
            'order.last_name.required' => __('Last name is required'),
            'order.email' => __('A valid email is required'),
            'order.email_confirmation.required' => __('Please confirm your email address'),
            'order.email_confirmation.same' => __('Email addresses do not match'),
            'order.address.address_line_1.required' => __('Address line 1 is required'),
            'order.address.city.required' => __('City is required'),
            'order.address.zip_or_postal_code.required' => __('Zip or postal code is required'),
            'order.address.country.required' => __('Country is required'),
        ];
    }
}
