'use client';

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { PageBanner } from '@/components/common/PageBanner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { formatDate } from '@/lib/utils';
import { toDateInputValue } from '@/utils/date-format';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { ProjectMoney } from './ProjectMoney';
import {
    PROJECTS_ENDPOINT,
    PROJECTS_QUERY_KEY,
    useBillableItems,
    useTaxGroups,
} from './project-api';
import { extractApiErrorMessage } from './project-mutations';
import type { BilledInvoice } from './project-types';

const NO_TAX_GROUP = 'auto';
const TODAY = () => toDateInputValue(new Date());

/** Jumlah BCMath-aman untuk tampilan: dijumlah sebagai sen (bilangan bulat) lalu dibentuk ulang. */
function sumAmounts(values: string[]): string {
    const cents = values.reduce((total, value) => {
        const [whole = '0', fraction = ''] = value.split('.');

        return (
            total +
            BigInt(whole) * 100n +
            BigInt(fraction.padEnd(2, '0').slice(0, 2))
        );
    }, 0n);

    return `${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`;
}

/**
 * Wizard penagihan proyek: pilih item layak tagih (jam timesheet atau milestone `achieved`), tanggal faktur,
 * grup pajak, lalu buat CustomerInvoice draft secara atomik. Mode ditentukan backend dari jenis penagihan proyek.
 */
export function ProjectBillingWizard({
    projectUlid,
    currency,
    open,
    onOpenChange,
}: Readonly<{
    projectUlid: string;
    currency?: string | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const items = useBillableItems(projectUlid, open);
    // GET /api/tax-groups wajib izin tax_master; tanpa itu hanya opsi "otomatis" (tidak memicu 403 + banner galat).
    const { can } = usePermissions();
    const taxGroups = useTaxGroups(open && can('tax_master'));
    const [selected, setSelected] = useState<Set<number>>(new Set());
    const [invoiceDate, setInvoiceDate] = useState(TODAY());
    const [taxGroupId, setTaxGroupId] = useState(NO_TAX_GROUP);
    const [notes, setNotes] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [invoice, setInvoice] = useState<BilledInvoice | null>(null);

    const mode = items.data?.mode ?? 'milestone';
    const isTimeAndMaterial = mode === 'time_and_material';
    const rows = useMemo(
        () =>
            isTimeAndMaterial
                ? (items.data?.entries ?? []).map((entry) => ({
                      id: entry.id,
                      amount: entry.billable_amount,
                  }))
                : (items.data?.milestones ?? []).map((milestone) => ({
                      id: milestone.id,
                      amount: milestone.amount,
                  })),
        [items.data, isTimeAndMaterial],
    );

    useEffect(() => {
        if (open) {
            setSelected(new Set());
            setInvoiceDate(TODAY());
            setTaxGroupId(NO_TAX_GROUP);
            setNotes('');
            setError(null);
            setInvoice(null);
        }
    }, [open]);

    useEffect(() => {
        setSelected(new Set(rows.map((row) => row.id)));
    }, [rows]);

    const toggle = (id: number, checked: boolean) =>
        setSelected((previous) => {
            const next = new Set(previous);
            if (checked) next.add(id);
            else next.delete(id);

            return next;
        });

    const total = sumAmounts(
        rows.filter((row) => selected.has(row.id)).map((row) => row.amount),
    );

    const submit = async () => {
        setSubmitting(true);
        setError(null);
        try {
            const ids = [...selected];
            const response = await axios.post<{ data: BilledInvoice }>(
                `${PROJECTS_ENDPOINT}/${projectUlid}/bill`,
                {
                    invoice_date: invoiceDate,
                    ...(taxGroupId === NO_TAX_GROUP
                        ? {}
                        : { tax_group_id: Number(taxGroupId) }),
                    ...(notes.trim() === '' ? {} : { notes: notes.trim() }),
                    ...(isTimeAndMaterial
                        ? { entry_ids: ids }
                        : { milestone_ids: ids }),
                },
            );
            setInvoice(response.data.data);
            await queryClient.invalidateQueries({
                queryKey: [...PROJECTS_QUERY_KEY],
            });
        } catch (caught: unknown) {
            setError(
                extractApiErrorMessage(caught) ??
                    t('page.projects.billing_wizard.failed'),
            );
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                className="flex max-h-[calc(100dvh-4rem)] flex-col overflow-hidden sm:max-w-[640px]"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('page.projects.billing_wizard.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.projects.billing_wizard.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto">
                    {invoice ? (
                        <div
                            role="status"
                            data-testid="billing-wizard-result"
                            className="space-y-2 rounded-lg border border-border bg-muted/40 p-4"
                        >
                            <p className="font-medium">
                                {t('page.projects.billing_wizard.created')}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {t('page.projects.billing_wizard.due_date')}:{' '}
                                {formatDate(invoice.due_date)}
                            </p>
                            <p className="text-sm">
                                {t('page.projects.billing_wizard.grand_total')}:{' '}
                                <ProjectMoney
                                    value={invoice.grand_total}
                                    currency={currency}
                                />
                            </p>
                            <Link
                                to={`/customer-invoices?search=${encodeURIComponent(invoice.invoice_number)}`}
                                className="inline-block font-medium text-primary hover:underline"
                                data-testid="billing-wizard-invoice-link"
                            >
                                {invoice.invoice_number}
                            </Link>
                        </div>
                    ) : (
                        <>
                            {error ? (
                                <PageBanner
                                    tone="destructive"
                                    title={t(
                                        'page.projects.billing_wizard.error_title',
                                    )}
                                >
                                    {error}
                                </PageBanner>
                            ) : null}
                            {items.isError || taxGroups.isError ? (
                                <PageBanner
                                    tone="destructive"
                                    title={t(
                                        'page.projects.billing_wizard.load_error_title',
                                    )}
                                >
                                    <span data-testid="billing-wizard-load-error">
                                        {t(
                                            'page.projects.billing_wizard.load_error',
                                        )}
                                    </span>
                                </PageBanner>
                            ) : null}
                            <div className="flex items-center gap-2 text-sm">
                                <span className="text-muted-foreground">
                                    {t('page.projects.billing_wizard.mode')}
                                </span>
                                <Badge
                                    variant="info"
                                    data-testid="billing-wizard-mode"
                                >
                                    {t(
                                        `page.projects.billing_wizard.mode_${mode}`,
                                    )}
                                </Badge>
                            </div>

                            {items.data && !items.data.billable ? (
                                <PageBanner
                                    tone="warning"
                                    title={t(
                                        'page.projects.billing_wizard.not_billable',
                                    )}
                                >
                                    {t(
                                        'page.projects.billing_wizard.not_billable_hint',
                                    )}
                                </PageBanner>
                            ) : null}

                            <div
                                className="space-y-2"
                                data-testid="billing-wizard-items"
                            >
                                {rows.length === 0 &&
                                !items.isLoading &&
                                !items.isError ? (
                                    <p className="py-6 text-center text-sm text-muted-foreground">
                                        {t(
                                            isTimeAndMaterial
                                                ? 'page.projects.billing_wizard.empty_entries'
                                                : 'page.projects.billing_wizard.empty_milestones',
                                        )}
                                    </p>
                                ) : null}
                                {isTimeAndMaterial
                                    ? (items.data?.entries ?? []).map(
                                          (entry) => (
                                              <Label
                                                  key={entry.id}
                                                  className="flex cursor-pointer items-start gap-3 rounded-lg border border-border bg-card p-3 font-normal"
                                              >
                                                  <Checkbox
                                                      checked={selected.has(
                                                          entry.id,
                                                      )}
                                                      onCheckedChange={(
                                                          checked,
                                                      ) =>
                                                          toggle(
                                                              entry.id,
                                                              checked === true,
                                                          )
                                                      }
                                                      aria-label={`${entry.timesheet_number ?? ''} ${entry.work_date}`}
                                                  />
                                                  <span className="min-w-0 flex-1 space-y-0.5">
                                                      <span className="block font-medium">
                                                          {entry.task_name ??
                                                              t(
                                                                  'page.projects.billing_wizard.no_task',
                                                              )}
                                                      </span>
                                                      <span className="block text-xs text-muted-foreground">
                                                          {formatDate(
                                                              entry.work_date,
                                                          )}{' '}
                                                          ·{' '}
                                                          {entry.timesheet_number ??
                                                              '-'}{' '}
                                                          ·{' '}
                                                          {formatNumberByRegionalSettings(
                                                              entry.hours,
                                                              {
                                                                  maximumFractionDigits: 2,
                                                              },
                                                          )}{' '}
                                                          {t(
                                                              'page.projects.task.hours_unit',
                                                          )}
                                                      </span>
                                                  </span>
                                                  <ProjectMoney
                                                      value={
                                                          entry.billable_amount
                                                      }
                                                      currency={currency}
                                                  />
                                              </Label>
                                          ),
                                      )
                                    : (items.data?.milestones ?? []).map(
                                          (milestone) => (
                                              <Label
                                                  key={milestone.id}
                                                  className="flex cursor-pointer items-start gap-3 rounded-lg border border-border bg-card p-3 font-normal"
                                              >
                                                  <Checkbox
                                                      checked={selected.has(
                                                          milestone.id,
                                                      )}
                                                      onCheckedChange={(
                                                          checked,
                                                      ) =>
                                                          toggle(
                                                              milestone.id,
                                                              checked === true,
                                                          )
                                                      }
                                                      aria-label={
                                                          milestone.name
                                                      }
                                                  />
                                                  <span className="min-w-0 flex-1 space-y-0.5">
                                                      <span className="block font-medium">
                                                          {milestone.sequence}.{' '}
                                                          {milestone.name}
                                                      </span>
                                                      {milestone.due_date ? (
                                                          <span className="block text-xs text-muted-foreground">
                                                              {formatDate(
                                                                  milestone.due_date,
                                                              )}
                                                          </span>
                                                      ) : null}
                                                  </span>
                                                  <ProjectMoney
                                                      value={milestone.amount}
                                                      currency={currency}
                                                  />
                                              </Label>
                                          ),
                                      )}
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label>
                                        {t(
                                            'page.projects.billing_wizard.invoice_date',
                                        )}
                                    </Label>
                                    <FilterDatePicker
                                        value={invoiceDate}
                                        placeholder={t(
                                            'page.projects.billing_wizard.invoice_date',
                                        )}
                                        onChange={(event) =>
                                            setInvoiceDate(event.target.value)
                                        }
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label>
                                        {t(
                                            'page.projects.billing_wizard.tax_group',
                                        )}
                                    </Label>
                                    <Select
                                        value={taxGroupId}
                                        onValueChange={setTaxGroupId}
                                    >
                                        <SelectTrigger
                                            aria-label={t(
                                                'page.projects.billing_wizard.tax_group',
                                            )}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value={NO_TAX_GROUP}>
                                                {t(
                                                    'page.projects.billing_wizard.tax_auto',
                                                )}
                                            </SelectItem>
                                            {(taxGroups.data ?? []).map(
                                                (group) => (
                                                    <SelectItem
                                                        key={group.id}
                                                        value={String(group.id)}
                                                    >
                                                        {group.code} -{' '}
                                                        {group.name}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="billing-notes">
                                    {t('page.projects.billing_wizard.notes')}
                                </Label>
                                <Textarea
                                    id="billing-notes"
                                    value={notes}
                                    maxLength={2000}
                                    onChange={(event) =>
                                        setNotes(event.target.value)
                                    }
                                />
                            </div>
                            <p
                                className="text-sm"
                                data-testid="billing-wizard-total"
                            >
                                {t(
                                    'page.projects.billing_wizard.selected_total',
                                )}
                                :{' '}
                                <ProjectMoney
                                    value={total}
                                    currency={currency}
                                />
                            </p>
                        </>
                    )}
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        {invoice ? t('common.close') : t('common.cancel')}
                    </Button>
                    {invoice ? null : (
                        <Button
                            type="button"
                            disabled={
                                submitting ||
                                selected.size === 0 ||
                                !items.data?.billable
                            }
                            onClick={() => void submit()}
                            data-testid="billing-wizard-submit"
                        >
                            {submitting
                                ? t('common.saving')
                                : t('page.projects.billing_wizard.submit')}
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
