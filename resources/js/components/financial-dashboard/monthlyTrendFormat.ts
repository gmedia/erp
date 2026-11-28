/**
 * Pure formatting helpers for the monthly trend chart (V8-16 / V8-17).
 * Kept free of React so the sign and scale rules can be unit-tested.
 */

/**
 * Signed bar height in px. Negative values keep their sign so they can be
 * drawn below the zero baseline; magnitude scales against the shared maxAbs.
 */
export function barHeightPx(
    value: number,
    maxAbs: number,
    maxPx = 160,
): number {
    if (value === 0 || maxAbs <= 0) return 0;
    return (Math.abs(value) / maxAbs) * maxPx;
}

/** Shared scale across revenue and expenses, counting negatives by magnitude. */
export function trendMaxAbs(
    rows: ReadonlyArray<{ revenue: number; expenses: number }>,
): number {
    return Math.max(
        1,
        ...rows.map((d) => Math.max(Math.abs(d.revenue), Math.abs(d.expenses))),
    );
}
