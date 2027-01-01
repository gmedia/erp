'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    createTextFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageBanner } from '@/components/common/PageBanner';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { useTranslation } from '@/contexts/i18n-context';
import { useMemo } from 'react';
import { autoDocLinkColumns } from './AutoDocLinkColumns';
import {
    AUTO_DOC_LINKS_ENDPOINT,
    AUTO_DOC_LINKS_QUERY_KEY,
    AUTO_DOC_SOURCE_TYPES,
    AUTO_DOC_TARGET_TYPES,
    type AutoDocLink,
} from './types';

const LIST_PARAMS = {
    source_type: 'source_type',
    target_type: 'target_type',
    rule_ulid: 'rule_ulid',
} as const;

const sourceTypeOptions = translatedOptions(
    'intercompany_auto_docs.source_type.',
    AUTO_DOC_SOURCE_TYPES.map(
        (value) =>
            [
                value,
                value === 'purchase_order'
                    ? 'Purchase Order'
                    : 'Customer Invoice',
            ] as const,
    ),
);

const targetTypeOptions = translatedOptions(
    'intercompany_auto_docs.target_type.',
    AUTO_DOC_TARGET_TYPES.map(
        (value) =>
            [
                value,
                value === 'sales_order' ? 'Sales Order' : 'Supplier Bill',
            ] as const,
    ),
);

export function LinksTab() {
    const { t } = useTranslation();
    const { table, query, filters, pagination, rows, applyFilters, reset } =
        useFinanceList<AutoDocLink>({
            endpoint: AUTO_DOC_LINKS_ENDPOINT,
            queryKey: AUTO_DOC_LINKS_QUERY_KEY,
            params: LIST_PARAMS,
        });

    const columns = useMemo(() => autoDocLinkColumns, []);
    const filterFields = useMemo<FieldDescriptor[]>(
        () => [
            createSelectFilterField(
                'source_type',
                {
                    key: 'intercompany_auto_docs.filter.source_type',
                    fallback: 'Source Type',
                },
                sourceTypeOptions,
                {
                    key: 'intercompany_auto_docs.filter.all_source_types',
                    fallback: 'All source types',
                },
            ),
            createSelectFilterField(
                'target_type',
                {
                    key: 'intercompany_auto_docs.filter.target_type',
                    fallback: 'Target Type',
                },
                targetTypeOptions,
                {
                    key: 'intercompany_auto_docs.filter.all_target_types',
                    fallback: 'All target types',
                },
            ),
            createTextFilterField(
                'rule_ulid',
                {
                    key: 'intercompany_auto_docs.filter.rule_ulid',
                    fallback: 'Rule ULID',
                },
                {
                    key: 'intercompany_auto_docs.filter.rule_placeholder',
                    fallback: 'Filter by rule ULID',
                },
            ),
        ],
        [],
    );

    return (
        <>
            {query.isError ? (
                <PageBanner
                    tone="destructive"
                    title={t('intercompany_auto_docs.load_error')}
                />
            ) : null}
            <DataTable<AutoDocLink>
                columns={columns}
                data={rows}
                pagination={pagination}
                onPageChange={table.setPage}
                onPageSizeChange={table.onPageSizeChange}
                onSearchChange={table.onSearchChange}
                isLoading={query.isLoading}
                filterValue={table.search}
                filters={filters}
                onFilterChange={applyFilters}
                onResetFilters={reset}
                hideSearch
                filterFields={filterFields}
                entityName={t('intercompany_auto_docs.tab.links')}
                emptyState={t('intercompany_auto_docs.links.empty')}
            />
        </>
    );
}
