export const SALES_PROMOTIONS_ENDPOINT = '/api/sales-promotions';
export const SALES_PROMOTIONS_QUERY_KEY = ['sales-promotions'] as const;

export const DISCOUNT_TYPES = ['percent', 'fixed'] as const;
export const APPLIES_TO_OPTIONS = ['all', 'category', 'product'] as const;
export const TARGET_TYPES = ['category', 'product'] as const;

export type DiscountType = (typeof DISCOUNT_TYPES)[number];
export type AppliesTo = (typeof APPLIES_TO_OPTIONS)[number];
export type TargetType = (typeof TARGET_TYPES)[number];
export type PromotionStatus = 'active' | 'inactive' | 'upcoming' | 'expired';

export interface SalesPromotionTarget {
    id?: number;
    target_type: TargetType;
    target_id: number;
    target_name?: string | null;
}

export interface SalesPromotionCoupon {
    id: number;
    ulid: string;
    company_id: number;
    sales_promotion_id: number;
    code: string;
    max_uses: number | null;
    used_count: number;
    expires_at: string | null;
    is_active: boolean;
    created_at: string | null;
    updated_at: string | null;
}

export interface SalesPromotion {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    code: string;
    name: string;
    description: string | null;
    discount_type: DiscountType;
    discount_value: string;
    max_discount_amount: string | null;
    min_subtotal: string;
    applies_to: AppliesTo;
    starts_at: string | null;
    ends_at: string | null;
    max_total_uses: number | null;
    max_uses_per_customer: number | null;
    used_count: number;
    is_stackable: boolean;
    priority: number;
    is_active: boolean;
    requires_coupon: boolean;
    targets: SalesPromotionTarget[] | null;
    targets_count: number | null;
    coupons_count: number | null;
    redemptions_count: number | null;
    coupons: SalesPromotionCoupon[] | null;
    creator: { id: number; name: string } | null;
    updater: { id: number; name: string } | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface SalesPromotionRedemption {
    id: number;
    company_id: number;
    sales_promotion_id: number;
    sales_promotion_coupon_id: number | null;
    customer_id: number | null;
    reference_type: string;
    reference_code: string | null;
    reference_id: number | null;
    discount_amount: string;
    redeemed_at: string | null;
    redeemed_by: number | null;
    coupon?: { id: number; ulid: string; code: string } | null;
    customer?: { id: number; name: string } | null;
    redeemer?: { id: number; name: string } | null;
    created_at: string | null;
}

export interface PromotionEvaluationApplied {
    promotion_id: number;
    promotion_ulid?: string;
    promotion_code: string;
    promotion_name: string;
    discount_type: DiscountType;
    discount_value: string;
    eligible_subtotal: string;
    discount_amount: string;
    is_stackable: boolean;
    priority: number;
    coupon_id: number | null;
    coupon_code: string | null;
}

export interface PromotionEvaluationRejected {
    promotion_id: number;
    promotion_code: string;
    reason: string;
}

export interface PromotionEvaluationResult {
    subtotal: string;
    total_discount: string;
    final_total: string;
    applied_promotions: PromotionEvaluationApplied[];
    rejected: PromotionEvaluationRejected[];
}

export interface PromotionListMeta {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from?: number;
    to?: number;
}

export interface PromotionListResponse {
    data: SalesPromotion[];
    meta?: PromotionListMeta;
}

export interface RedemptionListResponse {
    data: SalesPromotionRedemption[];
    meta?: PromotionListMeta;
}

export interface PromotionFormPayload {
    branch_id?: number | null;
    code: string;
    name: string;
    description?: string | null;
    discount_type: DiscountType;
    discount_value: string;
    max_discount_amount?: string | null;
    min_subtotal?: string | null;
    applies_to: AppliesTo;
    starts_at?: string | null;
    ends_at?: string | null;
    max_total_uses?: number | null;
    max_uses_per_customer?: number | null;
    is_stackable?: boolean;
    priority?: number;
    is_active?: boolean;
    requires_coupon?: boolean;
    targets?: Array<{ target_type: TargetType; target_id: number }>;
}

export interface CouponPayload {
    code?: string;
    max_uses?: number | null;
    expires_at?: string | null;
    is_active?: boolean;
}

export interface EvaluationPayload {
    subtotal?: string;
    coupon_code?: string | null;
    customer_id?: number | null;
}

export interface RedemptionPayload {
    coupon_code?: string | null;
    customer_id?: number | null;
    subtotal?: string;
    reference_type?: string | null;
    reference_code?: string | null;
    reference_id?: number | null;
}

export function promotionStatus(
    promotion: Pick<SalesPromotion, 'is_active' | 'starts_at' | 'ends_at'>,
): PromotionStatus {
    if (!promotion.is_active) {
        return 'inactive';
    }

    const now = Date.now();

    if (promotion.starts_at && new Date(promotion.starts_at).getTime() > now) {
        return 'upcoming';
    }

    if (promotion.ends_at && new Date(promotion.ends_at).getTime() < now) {
        return 'expired';
    }

    return 'active';
}
