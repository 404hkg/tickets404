import {PaymentMethodFeeScope, Product, ProductPrice, TaxAndFeeType} from "../types.ts";

export const getApplicableFeeNames = (product: Product, price: ProductPrice): string[] => {
    const provider = price.price_display_payment_provider;

    return (product.taxes ?? [])
        .filter(fee => {
            if (fee.type !== TaxAndFeeType.Fee || provider === undefined || provider === null) {
                return fee.type === TaxAndFeeType.Fee;
            }

            const scope = fee.payment_method_scope ?? PaymentMethodFeeScope.All;

            return scope === PaymentMethodFeeScope.All
                || (scope === PaymentMethodFeeScope.StripeOnly && provider === 'STRIPE')
                || (scope === PaymentMethodFeeScope.OfflineOnly && provider === 'OFFLINE');
        })
        .map(fee => fee.name);
};
