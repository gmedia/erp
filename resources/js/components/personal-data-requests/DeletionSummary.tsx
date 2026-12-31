'use client';

import { useTranslation } from '@/contexts/i18n-context';
import type { ReactNode } from 'react';
import type { DeletionSummaryData } from './types';

function SummaryList({
    title,
    children,
}: Readonly<{ title: string; children: ReactNode }>) {
    return (
        <section className="space-y-2">
            <h3 className="text-xs font-medium text-muted-foreground">
                {title}
            </h3>
            <ul className="space-y-2">{children}</ul>
        </section>
    );
}

function SummaryItem({
    table,
    rows,
    detail,
}: Readonly<{ table: string; rows: number; detail: string }>) {
    const { t } = useTranslation();

    return (
        <li className="rounded-md bg-secondary/40 px-3 py-2 text-sm">
            <div className="flex flex-wrap justify-between gap-x-4">
                <span className="font-medium">
                    {t(`personal_data.table.${table}`)}
                </span>
                <span className="text-xs text-muted-foreground tabular-nums">
                    {t('personal_data.preview.rows', { count: String(rows) })}
                </span>
            </div>
            <p className="text-xs text-muted-foreground">{detail}</p>
        </li>
    );
}

/** Dipakai untuk pratinjau sebelum penghapusan dan ringkasan sesudahnya. */
export function DeletionSummary({
    summary,
    done,
}: Readonly<{ summary: DeletionSummaryData; done: boolean }>) {
    const { t } = useTranslation();
    const columnNames = (columns: string[]) =>
        [
            ...new Set(
                columns.map((column) => t(`personal_data.column.${column}`)),
            ),
        ].join(', ');

    return (
        <div className="space-y-4" data-testid="deletion-summary">
            <SummaryList
                title={t(
                    done
                        ? 'personal_data.preview.anonymised_done'
                        : 'personal_data.preview.anonymised',
                )}
            >
                {summary.anonymised.map((item) => (
                    <SummaryItem
                        key={item.table}
                        table={item.table}
                        rows={item.rows}
                        detail={
                            item.deleted
                                ? t('personal_data.preview.removed')
                                : columnNames(item.columns)
                        }
                    />
                ))}
            </SummaryList>
            <p className="text-xs text-muted-foreground">
                {t('personal_data.preview.extra', {
                    files: String(summary.files),
                    logs: String(summary.audit_log_rows),
                })}
            </p>
            <SummaryList title={t('personal_data.preview.kept')}>
                {summary.kept.map((item) => (
                    <SummaryItem
                        key={item.table}
                        table={item.table}
                        rows={item.rows}
                        detail={t(`personal_data.keep_reason.${item.reason}`)}
                    />
                ))}
            </SummaryList>
        </div>
    );
}
