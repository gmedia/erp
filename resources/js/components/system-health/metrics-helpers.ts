export type MetricTone = 'success' | 'warning' | 'destructive-soft' | 'outline';

export function clampPercent(value: number | null | undefined): number {
    if (value === null || value === undefined || !Number.isFinite(value)) {
        return 0;
    }

    return Math.max(0, Math.min(100, value));
}

export function usageTone(
    value: number | null | undefined,
    warnAt = 75,
    critAt = 90,
): MetricTone {
    if (value === null || value === undefined || !Number.isFinite(value)) {
        return 'outline';
    }
    if (value >= critAt) {
        return 'destructive-soft';
    }
    if (value >= warnAt) {
        return 'warning';
    }

    return 'success';
}

export function ratioQualityTone(
    value: number | null | undefined,
    warnBelow = 95,
    critBelow = 90,
): MetricTone {
    if (value === null || value === undefined || !Number.isFinite(value)) {
        return 'outline';
    }
    if (value < critBelow) {
        return 'destructive-soft';
    }
    if (value < warnBelow) {
        return 'warning';
    }

    return 'success';
}

export function toneTextClass(tone: MetricTone): string {
    switch (tone) {
        case 'success':
            return 'text-success';
        case 'warning':
            return 'text-warning';
        case 'destructive-soft':
            return 'text-destructive-foreground';
        default:
            return 'text-muted-foreground';
    }
}

export function formatMetricNumber(
    value: number | null | undefined,
    locale: string,
    digits = 1,
): string {
    if (value === null || value === undefined || !Number.isFinite(value)) {
        return '-';
    }

    return new Intl.NumberFormat(locale === 'id' ? 'id-ID' : 'en-US', {
        minimumFractionDigits: 0,
        maximumFractionDigits: digits,
    }).format(value);
}
