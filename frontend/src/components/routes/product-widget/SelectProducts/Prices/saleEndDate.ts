import dayjs from "dayjs";
import utc from "dayjs/plugin/utc.js";
import type {Product, ProductPrice} from "../../../../../types.ts";

dayjs.extend(utc);

const COUNTDOWN_WINDOW_MS = 7 * 24 * 60 * 60 * 1000;
const MAX_TIMEOUT_DELAY_MS = 2_147_000_000;

export type SaleEndDateSource = 'product' | 'price';

export interface UpcomingSaleEnd {
    date: string;
    source: SaleEndDateSource;
    expired: boolean;
}

export const isSaleStartDateInFuture = (
    saleStartDate?: string | Date,
    now: number = Date.now(),
): boolean => {
    if (saleStartDate == null) {
        return false;
    }

    const startDate = dayjs.utc(saleStartDate);
    return startDate.isValid() && startDate.valueOf() > now;
};

export const isBeforeSaleStart = (
    product: Product,
    price: ProductPrice,
    now: number = Date.now(),
    checkDate = true,
): boolean => {
    if (product.is_before_sale_start_date || price.is_before_sale_start_date) {
        return true;
    }

    return checkDate && (
        isSaleStartDateInFuture(product.sale_start_date, now)
        || isSaleStartDateInFuture(price.sale_start_date, now)
    );
};

export const getSaleEnd = (
    product: Product,
    price: ProductPrice,
    displayMode: 'header' | 'list',
    now: number = Date.now(),
    checkStartDate = true,
): UpcomingSaleEnd | undefined => {
    const primarySource: SaleEndDateSource = displayMode === 'header' ? 'product' : 'price';
    const primaryDate = primarySource === 'product' ? product.sale_end_date : price.sale_end_date;
    const secondarySource: SaleEndDateSource = primarySource === 'product' ? 'price' : 'product';
    const secondaryDate = secondarySource === 'product' ? product.sale_end_date : price.sale_end_date;
    const selectedDate = primaryDate ?? secondaryDate;
    const source = primaryDate != null ? primarySource : secondarySource;
    if (selectedDate == null) {
        return undefined;
    }

    const date = dayjs.utc(selectedDate);
    if (!date.isValid()) {
        return undefined;
    }

    if (
        product.is_after_sale_end_date
        || price.is_after_sale_end_date
        || isBeforeSaleStart(product, price, now, checkStartDate)
        || product.is_available === false
        || price.is_available === false
        || product.is_sold_out
        || price.is_sold_out
        || price.is_locked_behind_earlier_tier
    ) {
        return undefined;
    }

    return {
        date: date.toISOString(),
        source,
        expired: date.valueOf() <= now,
    };
};

export const getActualSaleEndDeadline = (
    product: Product,
    price: ProductPrice,
    now: number = Date.now(),
    checkStartDate = true,
): UpcomingSaleEnd | undefined => {
    if (
        isBeforeSaleStart(product, price, now, checkStartDate)
        || product.is_available === false
        || price.is_available === false
        || product.is_sold_out
        || price.is_sold_out
        || price.is_locked_behind_earlier_tier
    ) {
        return undefined;
    }

    return [
        {source: 'product' as const, value: product.sale_end_date},
        {source: 'price' as const, value: price.sale_end_date},
    ]
        .filter(({value}) => value != null)
        .map(({source, value}) => ({source, date: dayjs.utc(value)}))
        .filter(({date}) => date.isValid())
        .sort((a, b) => a.date.valueOf() - b.date.valueOf())
        .map(({source, date}) => ({
            source,
            date: date.toISOString(),
            expired: date.valueOf() <= now,
        }))[0];
};

export const shouldShowSaleEndCountdown = (saleEndDate: string, now: number = Date.now()): boolean => {
    const remaining = dayjs.utc(saleEndDate).valueOf() - now;
    return remaining > 0 && remaining < COUNTDOWN_WINDOW_MS;
};

export const isSaleEndCountdownUrgent = (saleEndDate: string, now: number = Date.now()): boolean => {
    const remaining = dayjs.utc(saleEndDate).valueOf() - now;
    return remaining > 0 && remaining < 5 * 60 * 1000;
};

export const getSaleEndCountdownStartTime = (saleEndDate: string): number =>
    dayjs.utc(saleEndDate).valueOf() - COUNTDOWN_WINDOW_MS + 1;

export const getSaleEndCountdownTimeoutDelay = (saleEndDate: string, now: number = Date.now()): number =>
    Math.min(MAX_TIMEOUT_DELAY_MS, Math.max(0, getSaleEndCountdownStartTime(saleEndDate) - now));

export const getSaleEndExpiryTimeoutDelay = (saleEndDate: string, now: number = Date.now()): number =>
    Math.min(MAX_TIMEOUT_DELAY_MS, Math.max(0, dayjs.utc(saleEndDate).valueOf() - now));

export type SaleEndCountdownParts =
    | {unit: 'days'; value: number}
    | {unit: 'hours'; value: number}
    | {unit: 'timer'; minutes: string; seconds: string};

export const getSaleEndCountdownParts = (remainingMilliseconds: number): SaleEndCountdownParts => {
    const remainingSeconds = Math.max(0, Math.floor(remainingMilliseconds / 1000));
    const days = Math.floor(remainingSeconds / 86_400);

    if (days > 0) {
        return {unit: 'days', value: days};
    }

    const hours = Math.floor(remainingSeconds / 3_600);
    if (hours > 0) {
        return {unit: 'hours', value: hours};
    }

    return {
        unit: 'timer',
        minutes: String(Math.floor(remainingSeconds / 60)).padStart(2, '0'),
        seconds: String(remainingSeconds % 60).padStart(2, '0'),
    };
};
