import {IconClock} from "@tabler/icons-react";
import {t} from "@lingui/macro";
import {useCallback, useEffect, useRef, useState} from "react";
import {prettyDate} from "../../../../../utilites/dates.ts";
import {Countdown} from "../../../../common/Countdown";
import {
    getSaleEndCountdownStartTime,
    getSaleEndCountdownParts,
    getSaleEndCountdownTimeoutDelay,
    getSaleEndExpiryTimeoutDelay,
    isSaleEndCountdownUrgent,
    shouldShowSaleEndCountdown,
} from "./saleEndDate";
import type {SaleEndDateSource} from "./saleEndDate";

interface SaleEndCountdownProps {
    saleEndDate: string;
    expiryDate: string;
    expirySource: SaleEndDateSource;
    expired: boolean;
    timezone: string;
    priceIndex: number;
    onExpiry: (source: SaleEndDateSource, priceIndex: number) => void;
}

const formatSaleEndCountdown = (remainingMilliseconds: number): string => {
    const parts = getSaleEndCountdownParts(remainingMilliseconds);

    if (parts.unit === 'days') {
        const days = parts.value;
        return days === 1 ? t`1 day left` : t`${days} days left`;
    }

    if (parts.unit === 'hours') {
        const hours = parts.value;
        return hours === 1 ? t`1 hr left` : t`${hours} hrs left`;
    }

    const timer = `${parts.minutes}:${parts.seconds}`;
    return t`${timer} left`;
};

export const SaleEndCountdown = ({
                                     saleEndDate,
                                     expiryDate,
                                     expirySource,
                                     expired: isAlreadyExpired,
                                     timezone,
                                     priceIndex,
                                     onExpiry,
                                 }: SaleEndCountdownProps) => {
    const [expired, setExpired] = useState(false);
    const [hasHydrated, setHasHydrated] = useState(false);
    const [now, setNow] = useState(() => Date.now());
    const expiryNotified = useRef(false);
    const isExpired = expired || (hasHydrated && isAlreadyExpired);
    const showCountdown = hasHydrated && !isExpired && shouldShowSaleEndCountdown(saleEndDate, now);
    const handleExpiry = useCallback((endedSource: SaleEndDateSource, endedPriceIndex: number) => {
        if (expiryNotified.current) {
            return;
        }

        expiryNotified.current = true;
        setExpired(true);
        onExpiry(endedSource, endedPriceIndex);
    }, [onExpiry]);
    const handleCountdownExpiry = useCallback(
        () => handleExpiry(expirySource, priceIndex),
        [expirySource, handleExpiry, priceIndex],
    );

    useEffect(() => {
        setHasHydrated(true);
    }, []);

    useEffect(() => {
        if (hasHydrated && isAlreadyExpired) {
            handleExpiry(expirySource, priceIndex);
        }
    }, [expirySource, handleExpiry, hasHydrated, isAlreadyExpired, priceIndex]);

    useEffect(() => {
        const startsAt = getSaleEndCountdownStartTime(saleEndDate);
        let timeout: ReturnType<typeof setTimeout>;
        const scheduleThresholdUpdate = () => {
            const delay = getSaleEndCountdownTimeoutDelay(saleEndDate);
            if (delay === 0 || Date.now() >= startsAt) {
                setNow(Date.now());
                return;
            }

            timeout = setTimeout(scheduleThresholdUpdate, delay);
        };

        scheduleThresholdUpdate();
        return () => clearTimeout(timeout);
    }, [saleEndDate]);

    useEffect(() => {
        const target = Date.parse(expiryDate);
        let timeout: ReturnType<typeof setTimeout>;
        const scheduleExpiry = () => {
            const delay = getSaleEndExpiryTimeoutDelay(expiryDate);
            if (delay === 0 || Date.now() >= target) {
                handleExpiry(expirySource, priceIndex);
                return;
            }

            timeout = setTimeout(scheduleExpiry, delay);
        };

        scheduleExpiry();
        return () => clearTimeout(timeout);
    }, [expiryDate, expirySource, handleExpiry, priceIndex]);

    if (isExpired) {
        return null;
    }

    return (
        <div className="hi-sale-end-countdown">
            <div className="hi-sale-end-date">
                {t`Sales end`}: <time dateTime={saleEndDate}>{prettyDate(saleEndDate, timezone)}</time>
            </div>
            {showCountdown && (
                <div className="hi-sale-end-timer">
                    <IconClock size={12} aria-hidden="true"/>
                    <Countdown
                        targetDate={saleEndDate}
                        displayType="short"
                        initialTimeLeft={formatSaleEndCountdown(Date.parse(saleEndDate) - now)}
                        initialCloseToExpiry={isSaleEndCountdownUrgent(saleEndDate, now)}
                        formatRemaining={formatSaleEndCountdown}
                        className="hi-sale-end-timer-value"
                        closeToExpiryClassName="hi-sale-end-timer-urgent"
                        onExpiry={handleCountdownExpiry}
                        suppressHydrationWarning
                    />
                </div>
            )}
        </div>
    );
};
