'use client';

import type { TranslatableLabel } from '@/components/common/TranslatedText';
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
 * Kolom daftar Proses Penyusutan untuk kartu ponsel. Tahun fiskal menjadi
 * judul kartu, periode menjadi subjudul, status dan jumlah baris menjadi badge,
 * jurnal serta pembuat menjadi detail. Desktop tetap memakai tabel di halaman.
 */
export function createAssetDepreciationRunColumns(
    t: Translate,
): ColumnDef<AssetDepreciationRun>[] {
    return [
        {
            id: 'fiscal_year',
            meta: mobileCardMeta('title', FISCAL_YEAR_LABEL),
            cell: ({ row }) => row.original.fiscal_year?.name || '-',
        },
        {
            id: 'period',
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
            meta: mobileCardMeta('detail', CREATED_BY_LABEL),
            cell: ({ row }) => row.original.created_by_user?.name || '-',
        },
    ];
}
