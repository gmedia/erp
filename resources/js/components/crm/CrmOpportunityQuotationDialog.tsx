'use client';

import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { formatCurrency } from '@/utils/formatters';

import {
    namedOptionLabel,
    namedOptionValue,
    type CrmOpportunity,
} from './crm-helpers';

type CrmOpportunityQuotationDialogProps = {
    opportunity: CrmOpportunity;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

const todayIso = () => new Date().toISOString().slice(0, 10);

/**
 * 1-Klik penawaran penjualan. Kontrak API mewajibkan minimal satu item: baris tunggal
 * dibentuk dari nilai peluang; penyesuaian item dilakukan di modul Penawaran Penjualan.
 * Peluang tanpa pelanggan wajib memilih pelanggan dulu (customer_id).
 */
export function CrmOpportunityQuotationDialog({
    opportunity,
    open,
    onOpenChange,
}: Readonly<CrmOpportunityQuotationDialogProps>) {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [quotationDate, setQuotationDate] = useState(todayIso);
    const [validUntil, setValidUntil] = useState('');
    const [customerId, setCustomerId] = useState('');

    const needsCustomer = opportunity.customer_id === null;
    const missingCustomer = needsCustomer && !customerId;

    const convertMutation = useMutation({
        mutationFn: async () => {
            const { data } = await axios.post(
                `/api/crm-opportunities/${opportunity.ulid}/convert-to-quotation`,
                {
                    ...(needsCustomer
                        ? { customer_id: Number(customerId) }
                        : {}),
                    quotation_date: quotationDate,
                    valid_until: validUntil || null,
                    items: [
                        {
                            item_type: 'service',
                            description: opportunity.title,
                            quantity: 1,
                            unit_price: opportunity.expected_amount,
                        },
                    ],
                },
            );

            return data;
        },
        onSuccess: (response) => {
            const quotation = response.data.sales_quotation as {
                quotation_number: string;
            };

            toast.success(
                t('page.crm_opportunities.quotation_created', {
                    number: quotation.quotation_number,
                }),
                {
                    action: {
                        label: t('page.crm_opportunities.open_quotations'),
                        onClick: () => navigate('/sales-quotations'),
                    },
                },
            );
            void queryClient.invalidateQueries({
                queryKey: ['crm-opportunities'],
            });
            onOpenChange(false);
        },
        onError: (error) => {
            handleApiError(error, t('page.crm_opportunities.quotation_failed'));
        },
    });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[480px]">
                <DialogHeader>
                    <DialogTitle>
                        <LabelText
                            label={{
                                key: 'page.crm_opportunities.quotation_title',
                                fallback: 'Create Sales Quotation',
                            }}
                        />
                    </DialogTitle>
                </DialogHeader>

                <div className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {opportunity.title} ·{' '}
                        {formatCurrency(opportunity.expected_amount, {
                            currency: opportunity.currency,
                        })}
                    </p>
                    {needsCustomer && (
                        <div className="space-y-2">
                            <Label>
                                <LabelText
                                    label={{
                                        key: 'form_fields.crm_opportunities.customer',
                                        fallback: 'Customer',
                                    }}
                                />
                            </Label>
                            <AsyncSelect
                                value={customerId || undefined}
                                onValueChange={setCustomerId}
                                url="/api/customers"
                                label={t(
                                    'form_fields.crm_opportunities.customer',
                                )}
                                labelFn={namedOptionLabel}
                                valueFn={namedOptionValue}
                            />
                        </div>
                    )}
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="crm-quotation-date">
                                <LabelText
                                    label={{
                                        key: 'form_fields.crm_opportunities.quotation_date',
                                        fallback: 'Quotation Date',
                                    }}
                                />
                            </Label>
                            <Input
                                id="crm-quotation-date"
                                type="date"
                                value={quotationDate}
                                onChange={(event) =>
                                    setQuotationDate(event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="crm-valid-until">
                                <LabelText
                                    label={{
                                        key: 'form_fields.crm_opportunities.valid_until',
                                        fallback: 'Valid Until',
                                    }}
                                />
                            </Label>
                            <Input
                                id="crm-valid-until"
                                type="date"
                                min={quotationDate}
                                value={validUntil}
                                onChange={(event) =>
                                    setValidUntil(event.target.value)
                                }
                            />
                        </div>
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        <LabelText
                            label={{ key: 'common.cancel', fallback: 'Cancel' }}
                        />
                    </Button>
                    <Button
                        disabled={
                            convertMutation.isPending ||
                            !quotationDate ||
                            missingCustomer
                        }
                        onClick={() => convertMutation.mutate()}
                    >
                        <LabelText
                            label={{
                                key: 'page.crm_opportunities.create_quotation',
                                fallback: 'Create Sales Quotation',
                            }}
                        />
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
