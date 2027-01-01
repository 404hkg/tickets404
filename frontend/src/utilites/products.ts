import {Attendee, Product, ProductPriceType} from "../types.ts";

export const isGuestProduct = (product?: Pick<Product, 'product_type' | 'is_addon_only' | 'type'>): boolean =>
    !!product && product.product_type === 'TICKET' && !product.is_addon_only && product.type !== ProductPriceType.Donation;

export const getAttendeeProductTitle = (attendee: Attendee, product: Product): string => {
    if (product.type !== ProductPriceType.Tiered) {
        return product.title;
    }

    const productPrice = product.prices
        ?.find(price => price.id === attendee.product_price_id);

    return product.title + (productPrice?.label ? ` - ${productPrice.label}` : '');
}

export const getAttendeeProductPrice = (attendee: Attendee, product: Product): number => {
    const productPrice = product.prices
        ?.find(price => price.id === attendee.product_price_id);

    return productPrice?.price ?? 0;
}
