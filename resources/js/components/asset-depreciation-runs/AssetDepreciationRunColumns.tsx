'use client';

import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { financeActionsColumn } from '@/components/finance/finance-columns';
import { Badge } from '@/components/ui/badge';
import { statusBadgeVariant } from '@/lib/status-badge';
import type { AssetDepreciationRun } from '@/types/asset-depreciation-run';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';

type Translate = (key: string, params?: Record<string, string>) => string;

const FISCAL_YEAR_LABEL: TranslatableLabel = {
    key: 'page.asset_depreciation_runs.col_fiscal_year',
    fallback: 'Fiscal Year',
};
const PERIOD_LABEL: TranslatableLabel = {
    key: 'page.asset_depreciation_runs.col_period',
    fallback: 'Period',
};
const LINES_LABEL: TranslatableLabel = {
    key: 'page.asset_depreciation_runs.col_lines',
    fallback: 'Lines',
};
const STATUS_LABEL: TranslatableLabel = {
    key: 'page.asset_depreciation_runs.col_status',
    fallback: 'Status',
};
const JOURNAL_LABEL: TranslatableLabel = {
    key: 'page.asset_depreciation_runs.col_journal',
    fallback: 'Journal',
};
const CREATED_BY_LABEL: TranslatableLabel = {
    key: 'page.asset_depreciation_runs.col_created_by',
    fallback: 'Created By',
};

function translateOr(t: Translate, key: string, fallback: string): string {
    const translated = t(key);
    return translated === key ? fallback : translated;
}

/**
 * Kolom daftar Proses Penyusutan untuk tabel desktop dan kartu ponsel. Di kartu,
 * tahun fiskal menjadi judul, periode menjadi subjudul, status dan jumlah baris
 * menjadi badge, jurnal serta pembuat menjadi detail.
 */
export function createAssetDepreciationRunColumns(
    t: Translate,
): ColumnDef<AssetDepreciationRun>[] {
    return [
        {
            id: 'fiscal_year',
            header: () => <LabelText label={FISCAL_YEAR_LABEL} />,
            meta: mobileCardMeta('title', FISCAL_YEAR_LABEL),
            cell: ({ row }) => (
                <span className="font-medium">
                    {row.original.fiscal_year?.name || '-'}
                </span>
            ),
        },
        {
            id: 'period',
            header: () => <LabelText label={PERIOD_LABEL} />,
            meta: mobileCardMeta('subtitle', PERIOD_LABEL),
            cell: ({ row }) =>
                `${formatDateByRegionalSettings(row.original.period_start)} ${translateOr(
                    t,
                    'page.asset_depreciation_runs.period_to',
                    'to',
                )} ${formatDateByRegionalSettings(row.original.period_end)}`,
        },
        {
            id: 'status',
            header: () => <LabelText label={STATUS_LABEL} />,
            meta: mobileCardMeta('badge', STATUS_LABEL),
            cell: ({ row }) => (
                <Badge
                    variant={statusBadgeVariant(row.original.status)}
                    className="capitalize"
                >
                    {translateOr(
                        t,
                        `page.asset_depreciation_runs.status_${row.original.status}`,
                        row.original.status,
                    )}
                </Badge>
            ),
        },
        {
            id: 'lines_count',
            header: () => <LabelText label={LINES_LABEL} />,
            meta: mobileCardMeta('badge', LINES_LABEL),
            cell: ({ row }) => (
                <Badge variant="outline">
                    {translateOr(
                        t,
                        'page.asset_depreciation_runs.lines_count',
                        '{count} Assets',
                    ).replace('{count}', String(row.original.lines_count || 0))}
                </Badge>
            ),
        },
        {
            id: 'journal_entry',
            header: () => <LabelText label={JOURNAL_LABEL} />,
            meta: mobileCardMeta('detail', JOURNAL_LABEL),
            cell: ({ row }) =>
                row.original.journal_entry ? (
                    <span className="font-mono">
                        {row.original.journal_entry.entry_number}
                    </span>
                ) : (
                    '-'
                ),
        },
        {
            id: 'created_by_user',
            header: () => <LabelText label={CREATED_BY_LABEL} />,
            meta: mobileCardMeta('detail', CREATED_BY_LABEL),
            cell: ({ row }) => row.original.created_by_user?.name || '-',
        },
        financeActionsColumn<AssetDepreciationRun>(),
    ];
}
