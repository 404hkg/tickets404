import {Currency, getExclusiveFeeNote, getInclusiveFeeNote, ProductPriceDisplay} from "../../../../../common/Currency";
import {Event, IdParam, Product, ProductPrice, TaxAndFeeType} from "../../../../../../types.ts";
import {TextInput} from "@mantine/core";
import {NumberSelector} from "../../../../../common/NumberSelector";
import {UseFormReturnType} from "@mantine/form";
import {t} from "@lingui/macro";
import {IconClock} from "@tabler/icons-react";
import {useCallback, useEffect, useRef, useState} from "react";
import {ProductPriceAvailability} from "../../../../../common/ProductPriceAvailability";
import {formatCurrency, getCurrencySymbol} from "../../../../../../utilites/currency.ts";
import {FeeBreakdown, FeeBreakdownRow} from "../FeeBreakdown";
import {getBeforeDiscountDisplayPrice} from "../../priceTotals.ts";
import {getApplicableFeeNames} from "../../../../../../utilites/productPricing.ts";
import {SaleEndCountdown} from "../SaleEndCountdown";
import {
    getActualSaleEndDeadline,
    getSaleEnd,
    isBeforeSaleStart,
    isSaleStartDateInFuture,
} from "../saleEndDate";
import type {SaleEndDateSource} from "../saleEndDate";

const LIMIT_MESSAGE_TIMEOUT_MS = 4000;

interface TieredPricingProps {
    event: Event;
    product: Product;
    form: UseFormReturnType<any>;
    productIndex: number;
    eventOccurrenceId?: IdParam;
    displayMode?: 'header' | 'list';
}

const getFeesAndTaxTotal = (price: ProductPrice): number => (price.tax_total || 0) + (price.fee_total || 0);

const getAvailabilityReason = (product: Product, price: ProductPrice): string => {
    if (price.is_sold_out || product.is_sold_out) {
        return 'sold-out';
    }
    if (price.is_after_sale_end_date || product.is_after_sale_end_date) {
        return 'ended';
    }
    if (price.is_before_sale_start_date || product.is_before_sale_start_date) {
        return 'upcoming';
    }
    if (price.is_locked_behind_earlier_tier) {
        return 'locked';
    }
    return 'unavailable';
};

export const TieredPricing = ({
                                  product,
                                  event,
                                  form,
                                  productIndex,
                                  eventOccurrenceId,
                                  displayMode = 'list',
                              }: TieredPricingProps) => {
    const [limitMessages, setLimitMessages] = useState<{ [priceIndex: number]: string }>({});
    const limitTimeoutsRef = useRef<{ [priceIndex: number]: ReturnType<typeof setTimeout> }>({});
    const [hasHydrated, setHasHydrated] = useState(false);
    const [, setExpiryRevision] = useState(0);

    useEffect(() => {
        setHasHydrated(true);
    }, []);

    useEffect(() => () => {
        Object.values(limitTimeoutsRef.current).forEach(clearTimeout);
    }, []);

    const priceDisplayMode = event?.settings?.price_display_mode;
    const isInclusive = priceDisplayMode === 'INCLUSIVE';
    const hasConditionalFees = (product.taxes ?? []).some(item =>
        item.type === TaxAndFeeType.Fee
        && item.payment_method_scope !== undefined
        && item.payment_method_scope !== 'ALL',
    );
    const hasBothPaymentMethods = event.settings?.payment_providers?.includes('STRIPE')
        && event.settings?.payment_providers?.includes('OFFLINE');
    const showPaymentMethodFeeNote = !!hasConditionalFees && !!hasBothPaymentMethods;

    const getQuantityCap = (price: ProductPrice): number =>
        Math.min(price.quantity_remaining ?? 50, product.max_per_order ?? 50);

    const flashLimitMessage = (price: ProductPrice, index: number) => {
        const cap = getQuantityCap(price);
        const limitedByStock = (price.quantity_remaining ?? Infinity) < (product.max_per_order ?? 50);
        const message = limitedByStock ? t`Only ${cap} available` : t`Maximum ${cap} per order`;

        setLimitMessages(previous => ({...previous, [index]: message}));
        clearTimeout(limitTimeoutsRef.current[index]);
        limitTimeoutsRef.current[index] = setTimeout(() => {
            setLimitMessages(previous => {
                const next = {...previous};
                delete next[index];
                return next;
            });
        }, LIMIT_MESSAGE_TIMEOUT_MS);
    };

    const exclusiveFootnote = isInclusive ? undefined : t`Added at checkout`;

    const buildSinglePriceRows = (price: ProductPrice): FeeBreakdownRow[] => {
        const feeNames = getApplicableFeeNames(product, price).join(', ');
        const taxNames = (product.taxes || []).filter(item => item.type === TaxAndFeeType.Tax).map(item => item.name).join(', ');

        const rows: FeeBreakdownRow[] = [{label: t`Base price`, amount: Number(price.price)}];
        if ((price.fee_total || 0) > 0) {
            rows.push({label: feeNames || t`Fees`, amount: price.fee_total || 0});
        }
        if ((price.tax_total || 0) > 0) {
            rows.push({label: taxNames || t`Tax`, amount: price.tax_total || 0});
        }
        rows.push({label: t`Total`, amount: Number(price.price) + getFeesAndTaxTotal(price), isTotal: true});

        return rows;
    };

    const isPriceExpired = useCallback((price: ProductPrice) =>
        !!product.is_after_sale_end_date
        || !!price.is_after_sale_end_date
        || (hasHydrated && !!getActualSaleEndDeadline(product, price)?.expired), [hasHydrated, product]);

    useEffect(() => {
        if (!hasHydrated) {
            return;
        }

        const quantities = form.values.products?.[productIndex]?.quantities ?? [];
        product.prices?.forEach((price, index) => {
            if (isPriceExpired(price) && Number(quantities[index]?.quantity) > 0) {
                form.setFieldValue(`products.${productIndex}.quantities.${index}.quantity`, 0);
            }
        });
    }, [form, form.values.products, hasHydrated, isPriceExpired, product.prices, productIndex]);

    const renderQuantityControl = (price: ProductPrice, index: number) => {
        const expired = isPriceExpired(price);
        const beforeSaleStart = isBeforeSaleStart(product, price, Date.now(), hasHydrated);
        const productBeforeSaleStart = product.is_before_sale_start_date
            || (hasHydrated && isSaleStartDateInFuture(product.sale_start_date));
        const priceBeforeSaleStart = price.is_before_sale_start_date
            || (hasHydrated && isSaleStartDateInFuture(price.sale_start_date));
        const availabilityProduct = expired
            ? {...product, is_after_sale_end_date: true}
            : productBeforeSaleStart
                ? {...product, is_before_sale_start_date: true}
                : priceBeforeSaleStart
                    ? {...product, sale_start_date: price.sale_start_date, is_before_sale_start_date: true}
                : product;
        const availabilityPrice = expired
            ? {...price, is_after_sale_end_date: true}
            : priceBeforeSaleStart
                ? {...price, is_before_sale_start_date: true}
                : price;

        return (
        <div className={'hi-product-quantity-selector'}>
            {(product.is_available && price.is_available && !expired && !beforeSaleStart) && (
                <NumberSelector
                    min={product.min_per_order ?? 0}
                    max={getQuantityCap(price)}
                    fieldName={`products.${productIndex}.quantities.${index}.quantity`}
                    formInstance={form}
                    selectorSize={displayMode === 'list' ? 'compact' : 'default'}
                    onLimitReached={() => flashLimitMessage(price, index)}
                />
            )}
            {(!product.is_available || !price.is_available || expired || beforeSaleStart) && (
                <div className={'hi-product-availability'} data-reason={getAvailabilityReason(availabilityProduct, availabilityPrice)}>
                    {['upcoming', 'ended'].includes(getAvailabilityReason(availabilityProduct, availabilityPrice)) && (
                        <IconClock size={14} stroke={2}/>
                    )}
                    <ProductPriceAvailability product={availabilityProduct} price={availabilityPrice} event={event}
                                              eventOccurrenceId={eventOccurrenceId}/>
                </div>
            )}
        </div>
        );
    };

    const handleSaleEndExpiry = useCallback((source: SaleEndDateSource, index: number) => {
        setExpiryRevision(revision => revision + 1);
        if (source === 'product') {
            product.prices?.forEach((_, priceIndex) => {
                form.setFieldValue(`products.${productIndex}.quantities.${priceIndex}.quantity`, 0);
            });
            return;
        }

        form.setFieldValue(`products.${productIndex}.quantities.${index}.quantity`, 0);
    }, [form, product.prices, productIndex]);

    const renderRowMessages = (index: number) => (
        <>
            {form.errors[`products.${productIndex}.quantities.${index}.quantity`] && (
                <div className={'hi-product-quantity-error'}>
                    {form.errors[`products.${productIndex}.quantities.${index}.quantity`]}
                </div>
            )}
            {limitMessages[index] && (
                <div className={'hi-product-quantity-error'}>
                    {limitMessages[index]}
                </div>
            )}
        </>
    );

    const renderSaleEndCountdown = (price: ProductPrice, index: number, mode: 'header' | 'list' = 'list') => {
        const saleEnd = getSaleEnd(product, price, mode, Date.now(), hasHydrated);
        const expiry = getActualSaleEndDeadline(product, price, Date.now(), hasHydrated);
        return saleEnd && expiry
            ? <SaleEndCountdown
                key={`${saleEnd.date}-${saleEnd.source}-${expiry.date}-${expiry.source}-${price.id ?? index}-${index}`}
                saleEndDate={saleEnd.date}
                expiryDate={expiry.date}
                expirySource={expiry.source}
                expired={hasHydrated && (saleEnd.expired || expiry.expired)}
                timezone={event.timezone}
                priceIndex={index}
                onExpiry={handleSaleEndExpiry}
            />
            : null;
    };

    if (displayMode === 'header') {
        const price = product.prices?.[0];
        if (!price) {
            return null;
        }
        const feesAndTax = getFeesAndTaxTotal(price);
        const isPriceAvailable = product.is_available && price.is_available && !isPriceExpired(price) && !isBeforeSaleStart(product, price, Date.now(), hasHydrated);
        const beforeDiscountPrice = getBeforeDiscountDisplayPrice(price, priceDisplayMode);

        return (
            <div className={'hi-product-header-pricing'}
                 data-unavailable={!isPriceAvailable ? getAvailabilityReason(product, price) : undefined}>
                <div className={'hi-price-tier-row'}>
                    <div className={'hi-price-tier'}>
                        <div className={'hi-price-tier-price'}>
                            <ProductPriceDisplay
                                price={price}
                                product={product}
                                currency={event?.currency}
                                className={'hi-price-tier-price-amount'}
                                freeLabel={t`Free`}
                                taxAndServiceFeeDisplayType={priceDisplayMode}
                                feeDisplay={'none'}
                            />
                            {renderSaleEndCountdown(price, 0, 'header')}
                            {beforeDiscountPrice !== null && (
                                <div className={'hi-price-strike'}>
                                    <Currency
                                        price={beforeDiscountPrice}
                                        currency={event?.currency}
                                        className={'hi-price-tier-price-amount'}
                                    />
                                </div>
                            )}
                        </div>
                    </div>
                    {renderQuantityControl(price, 0)}
                </div>
                {feesAndTax > 0 && isPriceAvailable && (
                    <FeeBreakdown
                        toggleLabel={isInclusive
                            ? getInclusiveFeeNote((price.fee_total || 0) > 0, (price.tax_total || 0) > 0)
                            : getExclusiveFeeNote(formatCurrency(feesAndTax, event?.currency), (price.fee_total || 0) > 0, (price.tax_total || 0) > 0)}
                        rows={buildSinglePriceRows(price)}
                        currency={event?.currency}
                        footnote={exclusiveFootnote}
                    />
                )}
                {showPaymentMethodFeeNote && isPriceAvailable && (
                    <div className={'hi-fee-breakdown-footnote'}>
                        {t`This price uses the lower available total. It may change if you switch between card and offline payment.`}
                    </div>
                )}
                {renderRowMessages(0)}
            </div>
        );
    }

    return (
        <>
            {product?.prices?.map((price, index) => {
                const feesAndTax = getFeesAndTaxTotal(price);
                const isPriceAvailable = product.is_available && price.is_available && !isPriceExpired(price) && !isBeforeSaleStart(product, price, Date.now(), hasHydrated);
                const beforeDiscountPrice = getBeforeDiscountDisplayPrice(price, priceDisplayMode);

                return (
                    <div key={index} className={'hi-price-tier-row'}
                         data-unavailable={!isPriceAvailable ? getAvailabilityReason(product, price) : undefined}>
                        <div className={'hi-price-tier-main'}>
                            <div className={'hi-price-tier'}>
                                {price.label && (
                                    <div className={'hi-price-tier-label'}>{price.label}</div>
                                )}
                                <div className={'hi-price-tier-price'}>
                                    {product.type === 'DONATION' && (
                                        <div className={'hi-donation-input-wrapper'}>
                                            <TextInput
                                                {...form.getInputProps(`products.${productIndex}.quantities.${index}.price`)}
                                                type={'number'}
                                                min={product.price}
                                                step={0.01}
                                                placeholder={t`Pay what you want`}
                                                aria-label={t`Amount`}
                                                required={true}
                                                mb={0}
                                                leftSection={getCurrencySymbol(event?.currency)}
                                                classNames={{
                                                    input: 'hi-donation-input',
                                                }}
                                            />
                                        </div>
                                    )}
                                    {product.type !== 'DONATION' && (
                                        <ProductPriceDisplay
                                            price={price}
                                            product={product}
                                            currency={event?.currency}
                                            className={'hi-price-tier-price-amount'}
                                            freeLabel={t`Free`}
                                            taxAndServiceFeeDisplayType={priceDisplayMode}
                                            feeDisplay={'none'}
                                        />
                                    )}
                                    {renderSaleEndCountdown(price, index)}
                                </div>
                            </div>
                            {renderQuantityControl(price, index)}
                        </div>

                        {product.type !== 'DONATION' && feesAndTax > 0 && isPriceAvailable && (
                            <FeeBreakdown
                                toggleLabel={isInclusive
                                    ? getInclusiveFeeNote((price.fee_total || 0) > 0, (price.tax_total || 0) > 0)
                                    : getExclusiveFeeNote(formatCurrency(feesAndTax, event?.currency), (price.fee_total || 0) > 0, (price.tax_total || 0) > 0)}
                                rows={buildSinglePriceRows(price)}
                                currency={event?.currency}
                                footnote={exclusiveFootnote}
                            />
                        )}
                        {product.type !== 'DONATION' && showPaymentMethodFeeNote && isPriceAvailable && (
                            <div className={'hi-fee-breakdown-footnote'}>
                                {t`This price uses the lower available total. It may change if you switch between card and offline payment.`}
                            </div>
                        )}

                        {beforeDiscountPrice !== null && (
                            <div className={'hi-price-strike'}>
                                <Currency
                                    price={beforeDiscountPrice}
                                    currency={event?.currency}
                                    className={'hi-price-tier-price-amount'}
                                />
                            </div>
                        )}

                        {renderRowMessages(index)}
                    </div>
                );
            })}
        </>
    );
}
