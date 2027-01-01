'use client';

import { financeColumn } from '@/components/finance/finance-columns';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateTime } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import { Link } from 'react-router-dom';
import { documentListHref, type AutoDocLink } from './types';

function DocumentCell({
    type,
    ulid,
    number,
    typeLabelPrefix,
}: Readonly<{
    type: string;
    ulid: string | null;
    number: string | null;
    typeLabelPrefix: string;
}>) {
    const { t } = useTranslation();

    return (
        <div className="max-w-60 min-w-0 space-y-0.5">
            <div className="text-xs text-muted-foreground">
                {t(`${typeLabelPrefix}.${type}`)}
            </div>
            {ulid ? (
                <>
                    <Link
                        to={documentListHref(type, ulid, number)}
                        title={t('intercompany_auto_docs.links.open_document')}
                        className="block truncate font-medium text-primary underline-offset-2 hover:underline"
                    >
                        {number ?? ulid}
                    </Link>
                    <div
                        className="truncate font-mono text-xs text-muted-foreground"
                        title={ulid}
                    >
                        {ulid}
                    </div>
                </>
            ) : (
                <span className="text-sm text-muted-foreground">
                    {t('intercompany_auto_docs.links.unknown_document')}
                </span>
            )}
        </div>
    );
}

export const autoDocLinkColumns: ColumnDef<AutoDocLink>[] = [
    financeColumn<AutoDocLink>({
        id: 'source',
        accessorFn: (link) => link.source_ulid ?? '',
        label: {
            key: 'intercompany_auto_docs.column.source',
            fallback: 'Source Document',
        },
        mobile: 'title',
        identity: true,
        cell: (link) => (
            <DocumentCell
                type={link.source_type}
                ulid={link.source_ulid}
                number={link.source_number}
                typeLabelPrefix="intercompany_auto_docs.source_type"
            />
        ),
    }),
    financeColumn<AutoDocLink>({
        id: 'target',
        accessorFn: (link) => link.target_ulid ?? '',
        label: {
            key: 'intercompany_auto_docs.column.target',
            fallback: 'Target Document',
        },
        mobile: 'subtitle',
        cell: (link) => (
            <DocumentCell
                type={link.target_type}
                ulid={link.target_ulid}
                number={link.target_number}
                typeLabelPrefix="intercompany_auto_docs.target_type"
            />
        ),
    }),
    financeColumn<AutoDocLink>({
        id: 'rule_ulid',
        accessorKey: 'rule_ulid',
        label: {
            key: 'intercompany_auto_docs.column.rule',
            fallback: 'Rule',
        },
        mobile: 'detail',
        cell: (link) => (
            <span className="font-mono text-xs text-muted-foreground">
                {link.rule_ulid ?? '���'}
            </span>
        ),
    }),
    financeColumn<AutoDocLink>({
        id: 'generated_at',
        accessorKey: 'generated_at',
        label: {
            key: 'intercompany_auto_docs.column.generated_at',
            fallback: 'Mirrored At',
        },
        mobile: 'detail',
        cell: (link) => (
            <span className="text-xs whitespace-nowrap">
                {formatDateTime(link.generated_at, { fallback: '—' })}
            </span>
        ),
    }),
];
