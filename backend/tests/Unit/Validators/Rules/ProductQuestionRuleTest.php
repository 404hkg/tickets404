<?php

namespace Tests\Unit\Validators\Rules;

use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\ProductPriceDomainObject;
use HiEvents\Validators\Rules\ProductQuestionRule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductQuestionRuleTest extends TestCase
{
    private function makeRule(?string $collectionMethod = null): ProductQuestionRule
    {
        $price = new ProductPriceDomainObject;
        $price->setId(100);
        $price->setProductId(1);

        $product = new ProductDomainObject;
        $product->setId(1);
        $product->setProductType(ProductType::TICKET->name);
        $product->setProductPrices(new Collection([$price]));

        return new ProductQuestionRule(
            questions: new Collection,
            products: new Collection([$product]),
            attendeeDetailsCollectionMethod: $collectionMethod,
        );
    }

    public function test_per_order_individual_details_are_validated_only_when_opted_in(): void
    {
        $data = [
            'products' => [['product_id' => 1, 'product_price_id' => 100]],
        ];
        $this->assertTrue(Validator::make($data, ['products' => $this->makeRule('PER_ORDER')])->passes());

        foreach ([true, 1, '1'] as $enabled) {
            $data['individual_attendee_details'] = $enabled;
            $validator = Validator::make($data, ['products' => $this->makeRule('PER_ORDER')]);
            $this->assertTrue($validator->fails());
            $this->assertArrayHasKey('products.0.first_name', $validator->errors()->messages());
        }

        $data['products'][0] += [
            'first_name' => 'Alex',
            'last_name' => 'Chan',
            'email' => 'buyer@example.test',
            'email_confirmation' => 'buyer@example.test',
        ];
        $this->assertTrue(Validator::make($data, ['products' => $this->makeRule('PER_ORDER')])->passes());
    }

    public function test_missing_product_price_id_throws_validation_exception_instead_of_erroring(): void
    {
        $this->expectException(ValidationException::class);

        $this->makeRule()->validate(
            attribute: 'products',
            value: [['product_id' => 1]],
            fail: static fn () => null,
        );
    }

    public function test_non_numeric_product_price_id_throws_validation_exception(): void
    {
        $this->expectException(ValidationException::class);

        $this->makeRule()->validate(
            attribute: 'products',
            value: [['product_id' => 1, 'product_price_id' => 'abc']],
            fail: static fn () => null,
        );
    }

    public function test_unknown_product_price_id_throws_validation_exception_instead_of_null_dereference(): void
    {
        $this->expectException(ValidationException::class);

        $this->makeRule()->validate(
            attribute: 'products',
            value: [['product_id' => 1, 'product_price_id' => 999]],
            fail: static fn () => null,
        );
    }
}
