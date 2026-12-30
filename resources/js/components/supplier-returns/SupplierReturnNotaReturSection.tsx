'use client';

import { useState } from 'react';
import { Link } from 'react-router-dom';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import { PurchaseNotaReturDialog } from '@/components/supplier-returns/PurchaseNotaReturDialog';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { useSupplierReturnNotaRetur } from '@/hooks/useSupplierReturnNotaRetur';
import { type SupplierReturn } from '@/types/supplier-return';
import { type TaxInvoice } from '@/types/tax';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { formatCurrency } from '@/utils/formatters';

function NotaReturSummary({ note }: Readonly<{ note: TaxInvoice }>) {
    const { t } = useTranslation();

    return (
        <div
            className="grid grid-cols-2 gap-4 sm:grid-cols-3"
            data-testid="nota-retur-summary"
        >
            <ViewField
                label={t('purchase_nota_retur.number')}
                value={note.tax_invoice_number}
            />
            <ViewField
                label={t('purchase_nota_retur.date')}
                value={formatDateByRegionalSettings(note.tax_date)}
            />
            <ViewField
                label={t('column.status')}
                value={<StatusBadgeLabel status={note.status} />}
            />
            <ViewField
                label={t('tax_invoices.dpp')}
                value={formatCurrency(note.dpp_idr)}
                className="tabular-nums"
            />
            <ViewField
                label={t('tax_invoices.ppn')}
                value={formatCurrency(note.ppn_idr)}
                className="tabular-nums"
            />
            <ViewField
                label={t('purchase_nota_retur.journal')}
                value={
                    note.journal_entry_id === null
                        ? t('purchase_nota_retur.journal_none')
                        : t('purchase_nota_retur.journal_posted')
                }
            />
        </div>
    );
}

export function SupplierReturnNotaReturSection({
    item,
}: Readonly<{ item: SupplierReturn }>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { data, isError } = useSupplierReturnNotaRetur(item.ulid);
    const [isCreateOpen, setIsCreateOpen] = useState(false);

    if (!isError && !data?.note && !data?.can_create) return null;

    const canCreate =
        can('tax_report.create') && (data?.originals.length ?? 0) > 0;

    return (
        <section
            className="space-y-3 rounded-xl bg-card p-4"
            data-testid="supplier-return-nota-retur"
        >
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h4 className="text-sm font-semibold">
                        {t('purchase_nota_retur.title')}
                    </h4>
                    <p className="text-xs text-muted-foreground">
                        {t('purchase_nota_retur.description')}
                    </p>
                </div>
                {data?.note && (
                    <Button variant="secondary" asChild>
                        <Link to="/tax-invoices">
                            {t('page.tax_invoices.title')}
                        </Link>
                    </Button>
                )}
                {!data?.note && canCreate && (
                    <Button
                        type="button"
                        data-testid="open-create-nota-retur"
                        onClick={() => setIsCreateOpen(true)}
                    >
                        {t('purchase_nota_retur.action')}
                    </Button>
                )}
            </div>

            {isError && (
                <p className="text-sm text-destructive-foreground">
                    {t('purchase_nota_retur.load_failed')}
                </p>
            )}
            {data?.note && <NotaReturSummary note={data.note} />}
            {data?.can_create && data.originals.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    {t('purchase_nota_retur.no_original')}
                </p>
            )}

            {isCreateOpen && data?.can_create && (
                <PurchaseNotaReturDialog
                    open
                    onOpenChange={setIsCreateOpen}
                    entity={item}
                    originals={data.originals}
                />
            )}
        </section>
    );
}
