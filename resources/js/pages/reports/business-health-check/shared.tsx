import { Badge, type BadgeVariant } from '@/components/ui/badge';
import type { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import {
    formatNumber,
    formatPercent as formatPercentValue,
} from '@/utils/formatters';

export interface BhcBranchRef {
    id: number;
    name: string;
}

export interface BhcListItem {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch: BhcBranchRef | null;
    fiscal_year_id: number;
    title: string;
    period_start: string;
    period_end: string;
    comparison_start: string | null;
    comparison_end: string | null;
    overall_score: string;
    previous_overall_score: string | null;
    health_grade: string;
    data_completeness_pct: string;
    narrative_source: string;
    llm_model_used: string | null;
    industry_benchmark_profile: string;
    generated_by: number;
    generated_at: string;
}

export interface BhcIndicator {
    code: string;
    label: string;
    weight_pct: number | string;
    status: string;
    status_label: string;
    score: number | string | null;
    raw_value: number | string | null;
    unit: string | null;
    value_label: string;
    target_benchmark: string;
    metadata: Record<string, unknown>;
}

export interface BhcDimension {
    key: string;
    label: string;
    summary: string;
    profile_note: string;
    base_weight: number | string;
    effective_weight: number | string;
    included_in_overall: boolean;
    score: number | string | null;
    grade: string | null;
    active_weight_coverage_pct: number | string;
    measurable_indicators: number;
    total_indicators: number;
    narrative: string;
    indicators: BhcIndicator[];
}

export interface BhcRecommendation {
    priority_level: string;
    dimension_key: string;
    indicator_code: string;
    current_value: string;
    score: number | string | null;
    title: string;
    action_detail: string;
    target_benchmark: string;
}

export interface BhcExecutiveSummary {
    narrative: string;
    positive_highlights: string[];
    warning_highlights: string[];
}

export interface BhcDetail extends BhcListItem {
    executive_summary: BhcExecutiveSummary;
    dimensions_payload: BhcDimension[];
    priority_recommendations: BhcRecommendation[];
}

export const BHC_GRADE_VARIANTS: Record<string, BadgeVariant> = {
    very_healthy: 'success',
    healthy: 'success',
    fair: 'info',
    watch: 'warning',
    critical: 'destructive-soft',
};

export const BHC_STATUS_VARIANTS: Record<string, BadgeVariant> = {
    very_healthy: 'success',
    healthy: 'success',
    needs_attention: 'warning',
    watch: 'warning',
    critical: 'destructive-soft',
    not_applicable: 'neutral',
};

export const BHC_PRIORITY_VARIANTS: Record<string, BadgeVariant> = {
    high: 'destructive-soft',
    medium: 'warning',
    low: 'neutral',
};

export function formatScore(value: number | string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    const numeric = Number(value);

    return Number.isFinite(numeric)
        ? formatNumber(numeric, {
              minimumFractionDigits: 1,
              maximumFractionDigits: 1,
          })
        : '—';
}

export function formatPercent(
    value: number | string | null | undefined,
): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    const numeric = Number(value);

    return Number.isFinite(numeric)
        ? formatPercentValue(numeric, {
              minimumFractionDigits: 1,
              maximumFractionDigits: 1,
          })
        : '—';
}

export function formatSignedDelta(value: number): string {
    const formatted = formatNumber(Math.abs(value), {
        minimumFractionDigits: 1,
        maximumFractionDigits: 1,
    });

    if (value > 0) {
        return `+${formatted}`;
    }

    if (value < 0) {
        return `-${formatted}`;
    }

    return formatted;
}

export async function downloadBusinessHealthCheckPdf(
    ulid: string,
    locale: string,
): Promise<void> {
    const response = await axios.get(
        `/api/business-health-checks/${ulid}/pdf`,
        { responseType: 'blob', params: { locale } },
    );
    const url = URL.createObjectURL(
        new Blob([response.data], { type: 'application/pdf' }),
    );
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = `business-health-check-${ulid}.pdf`;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    URL.revokeObjectURL(url);
}

export function scoreDelta(item: BhcListItem): number | null {
    if (item.previous_overall_score === null) {
        return null;
    }

    const current = Number(item.overall_score);
    const previous = Number(item.previous_overall_score);

    if (!Number.isFinite(current) || !Number.isFinite(previous)) {
        return null;
    }

    return current - previous;
}

export function gradeLabel(
    t: ReturnType<typeof useTranslation>['t'],
    grade: string | null | undefined,
): string {
    if (!grade) {
        return '—';
    }

    const key = `business_health_check.grades.${grade}`;
    const translated = t(key);

    return translated === key ? grade : translated;
}

export function profileLabel(
    t: ReturnType<typeof useTranslation>['t'],
    profile: string | null | undefined,
): string {
    if (!profile) {
        return '—';
    }

    const key = `business_health_check.profiles.${profile}.name`;
    const translated = t(key);

    return translated === key ? profile : translated;
}

export function narrativeSourceLabel(
    t: ReturnType<typeof useTranslation>['t'],
    source: string | null | undefined,
): string {
    if (!source) {
        return '—';
    }

    const key = `business_health_check.narrative_sources.${source}`;
    const translated = t(key);

    return translated === key ? source : translated;
}

export function GradeBadge({
    grade,
    label,
    testId,
}: Readonly<{
    grade: string | null | undefined;
    label: string;
    testId?: string;
}>) {
    return (
        <Badge
            variant={BHC_GRADE_VARIANTS[grade ?? ''] ?? 'outline'}
            data-testid={testId}
        >
            {label}
        </Badge>
    );
}

export function StatusBadge({
    status,
    label,
}: Readonly<{ status: string; label: string }>) {
    return (
        <Badge variant={BHC_STATUS_VARIANTS[status] ?? 'outline'}>
            {label}
        </Badge>
    );
}

export function PriorityBadge({
    priority,
    label,
}: Readonly<{ priority: string; label: string }>) {
    return (
        <Badge variant={BHC_PRIORITY_VARIANTS[priority] ?? 'outline'}>
            {label}
        </Badge>
    );
}

export function scopeLabel(
    t: ReturnType<typeof useTranslation>['t'],
    branch: BhcBranchRef | null,
): string {
    return branch
        ? t('business_health_check.scope.branch', { branch: branch.name })
        : t('business_health_check.scope.consolidated');
}
