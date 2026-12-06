'use client';

import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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

import {
    type CrmLead,
    type CrmNamedOption,
    namedOptionLabel,
    namedOptionValue,
} from './crm-helpers';

type CrmLeadConvertDialogProps = {
    lead: CrmLead;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onConverted: () => Promise<unknown>;
};

/**
 * Konversi Prospek: buat pelanggan baru atau tautkan pelanggan lama, opsional sekaligus membuat peluang.
 * Hanya `existing_customer_id` (FK numerik) yang dikirim; ULID dipakai untuk URL.
 */
export function CrmLeadConvertDialog({
    lead,
    open,
    onOpenChange,
    onConverted,
}: Readonly<CrmLeadConvertDialogProps>) {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [linkExisting, setLinkExisting] = useState(false);
    const [existingCustomerId, setExistingCustomerId] = useState('');
    const [createOpportunity, setCreateOpportunity] = useState(true);
    const [opportunityTitle, setOpportunityTitle] = useState(lead.company_name);
    const [expectedAmount, setExpectedAmount] = useState(
        String(lead.estimated_value),
    );

    const convertMutation = useMutation({
        mutationFn: async () => {
            const { data } = await axios.post<{
                data: CrmLead & {
                    converted_opportunity: {
                        id: number;
                        ulid: string;
                        opportunity_number: string | null;
                    } | null;
                };
            }>(`/api/crm-leads/${lead.ulid}/convert`, {
                existing_customer_id:
                    linkExisting && existingCustomerId
                        ? Number(existingCustomerId)
                        : null,
                create_opportunity: createOpportunity,
                opportunity_title: createOpportunity
                    ? opportunityTitle || null
                    : null,
                expected_amount: createOpportunity ? expectedAmount : null,
            });

            return data;
        },
        onSuccess: (response) => {
            const opportunity = response.data.converted_opportunity;

            toast.success(t('page.crm_leads.converted_success'), {
                action: opportunity
                    ? {
                          label: t('page.crm_leads.open_opportunity'),
                          onClick: () => navigate('/crm-opportunities'),
                      }
                    : undefined,
            });
            void queryClient.invalidateQueries({ queryKey: ['crm-leads'] });
            void onConverted();
            onOpenChange(false);
        },
        onError: (error) => {
            handleApiError(error, t('page.crm_leads.convert_failed'));
        },
    });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[560px]">
                <DialogHeader>
                    <DialogTitle>
                        <LabelText
                            label={{
                                key: 'page.crm_leads.convert_title',
                                fallback: 'Convert Lead',
                            }}
                        />
                    </DialogTitle>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="crm-link-existing"
                            checked={linkExisting}
                            onCheckedChange={(checked) =>
                                setLinkExisting(checked === true)
                            }
                        />
                        <Label htmlFor="crm-link-existing">
                            <LabelText
                                label={{
                                    key: 'page.crm_leads.link_existing_customer',
                                    fallback: 'Link to an existing customer',
                                }}
                            />
                        </Label>
                    </div>

                    {linkExisting ? (
                        <div className="space-y-2">
                            <Label>
                                <LabelText
                                    label={{
                                        key: 'form_fields.crm_leads.existing_customer',
                                        fallback: 'Existing Customer',
                                    }}
                                />
                            </Label>
                            <AsyncSelect<CrmNamedOption>
                                value={existingCustomerId}
                                onValueChange={setExistingCustomerId}
                                url="/api/customers"
                                label={t(
                                    'form_fields.crm_leads.existing_customer',
                                )}
                                labelFn={namedOptionLabel}
                                valueFn={namedOptionValue}
                            />
                        </div>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            <LabelText
                                label={{
                                    key: 'page.crm_leads.convert_new_customer_hint',
                                    fallback:
                                        'A new customer will be created from the lead data.',
                                }}
                            />
                        </p>
                    )}

                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="crm-create-opportunity"
                            checked={createOpportunity}
                            onCheckedChange={(checked) =>
                                setCreateOpportunity(checked === true)
                            }
                        />
                        <Label htmlFor="crm-create-opportunity">
                            <LabelText
                                label={{
                                    key: 'page.crm_leads.create_opportunity',
                                    fallback: 'Also create an opportunity',
                                }}
                            />
                        </Label>
                    </div>

                    {createOpportunity && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="crm-opportunity-title">
                                    <LabelText
                                        label={{
                                            key: 'form_fields.crm_leads.opportunity_title',
                                            fallback: 'Opportunity Title',
                                        }}
                                    />
                                </Label>
                                <Input
                                    id="crm-opportunity-title"
                                    value={opportunityTitle}
                                    onChange={(event) =>
                                        setOpportunityTitle(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="crm-expected-amount">
                                    <LabelText
                                        label={{
                                            key: 'form_fields.crm_leads.expected_amount',
                                            fallback: 'Expected Amount',
                                        }}
                                    />
                                </Label>
                                <Input
                                    id="crm-expected-amount"
                                    type="number"
                                    step="0.01"
                                    min={0}
                                    value={expectedAmount}
                                    onChange={(event) =>
                                        setExpectedAmount(event.target.value)
                                    }
                                />
                            </div>
                        </div>
                    )}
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
                            (linkExisting && !existingCustomerId)
                        }
                        onClick={() => convertMutation.mutate()}
                    >
                        <LabelText
                            label={{
                                key: 'page.crm_leads.convert',
                                fallback: 'Convert Lead',
                            }}
                        />
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
