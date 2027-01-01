import type { BadgeVariant } from '@/components/ui/badge';
import { formatCurrency, formatDate, formatNumber } from '@/utils/formatters';
import type { PromotionStatus, SalesPromotion } from './types';

export const PROMOTION_STATUS_VARIANT: Record<PromotionStatus, BadgeVariant> = {
    active: 'success',
    inactive: 'neutral',
    upcoming: 'warning',
    expired: 'destructive-soft',
};

export function promotionDiscountText(promotion: SalesPromotion): string {
    if (promotion.discount_type === 'percent') {
        const percent = `${formatNumber(promotion.discount_value, {
            maximumFractionDigits: 2,
        })}%`;

        return promotion.max_discount_amount
            ? `${percent} (max ${formatCurrency(promotion.max_discount_amount)})`
            : percent;
    }

    return formatCurrency(promotion.discount_value);
}

export function promotionWindowText(
    promotion: Pick<SalesPromotion, 'starts_at' | 'ends_at'>,
    noWindowLabel: string,
): string {
    if (!promotion.starts_at && !promotion.ends_at) {
        return noWindowLabel;
    }

    const start = promotion.starts_at
        ? formatDate(promotion.starts_at, { fallback: '-' })
        : '-';
    const end = promotion.ends_at
        ? formatDate(promotion.ends_at, { fallback: '-' })
        : '-';

    return `${start} - ${end}`;
}
