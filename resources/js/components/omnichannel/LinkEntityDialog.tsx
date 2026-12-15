'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';

import type { OmnichannelConversation } from './omnichannel-helpers';

const NONE_VALUE = 'none';

const linkSchema = z.object({
    crm_lead_id: z.string(),
    crm_opportunity_id: z.string(),
    customer_id: z.string(),
});

export type LinkEntityFormValues = z.infer<typeof linkSchema>;

type LinkEntityDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    conversation: OmnichannelConversation;
    isLoading?: boolean;
    onSubmit: (payload: {
        crm_lead_id: number | null;
        crm_opportunity_id: number | null;
        customer_id: number | null;
    }) => void;
};

type NamedOption = { id: number; name: string };

type LeadOption = {
    id: number;
    lead_number: string | null;
    company_name: string;
};

type OpportunityOption = {
    id: number;
    opportunity_number: string | null;
    title: string;
};

function toNullableId(value: string): number | null {
    if (!value || value === NONE_VALUE) {
        return null;
    }

    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : null;
}

function getDefaults(
    conversation: OmnichannelConversation,
): LinkEntityFormValues {
    return {
        crm_lead_id: conversation.crm_lead_id
            ? String(conversation.crm_lead_id)
            : NONE_VALUE,
        crm_opportunity_id: conversation.crm_opportunity_id
            ? String(conversation.crm_opportunity_id)
            : NONE_VALUE,
        customer_id: conversation.customer_id
            ? String(conversation.customer_id)
            : NONE_VALUE,
    };
}

export function LinkEntityDialog({
    open,
    onOpenChange,
    conversation,
    isLoading = false,
    onSubmit,
}: Readonly<LinkEntityDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const defaults = useMemo(() => getDefaults(conversation), [conversation]);
    const form = useForm<LinkEntityFormValues>({
        resolver: zodResolver(linkSchema),
        defaultValues: defaults,
    });

    useEffect(() => {
        if (open) {
            form.reset(defaults);
        }
    }, [defaults, form, open]);

    const noLinkLabel = t('page.omnichannel_inbox.no_link');
    const leadingOption = { value: NONE_VALUE, label: noLinkLabel };

    const handleSubmit = (values: LinkEntityFormValues) => {
        onSubmit({
            crm_lead_id: toNullableId(values.crm_lead_id),
            crm_opportunity_id: toNullableId(values.crm_opportunity_id),
            customer_id: toNullableId(values.customer_id),
        });
    };

    const canLinkLead = can('crm_lead');
    const canLinkOpportunity = can('crm_opportunity');
    const canLinkCustomer = can('customer');

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-[560px]">
                <DialogHeader>
                    <DialogTitle>
                        {t('page.omnichannel_inbox.link_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.omnichannel_inbox.link_description')}
                    </DialogDescription>
                </DialogHeader>
                <Form {...form}>
                    <form
                        className="grid gap-3"
                        onSubmit={form.handleSubmit(handleSubmit)}
                    >
                        {canLinkLead && (
                            <AsyncSelectField<LeadOption>
                                name="crm_lead_id"
                                label={{
                                    key: 'page.omnichannel_inbox.link_lead',
                                    fallback: 'Lead',
                                }}
                                url="/api/crm-leads"
                                placeholder={t(
                                    'page.omnichannel_inbox.no_link',
                                )}
                                leadingOption={leadingOption}
                                initialLabel={
                                    conversation.lead
                                        ? [
                                              conversation.lead.lead_number,
                                              conversation.lead.company_name,
                                          ]
                                              .filter(Boolean)
                                              .join(' — ')
                                        : undefined
                                }
                                labelFn={(lead) =>
                                    [lead.lead_number, lead.company_name]
                                        .filter(Boolean)
                                        .join(' — ')
                                }
                                valueFn={(lead) => String(lead.id)}
                            />
                        )}
                        {canLinkOpportunity && (
                            <AsyncSelectField<OpportunityOption>
                                name="crm_opportunity_id"
                                label={{
                                    key: 'page.omnichannel_inbox.link_opportunity',
                                    fallback: 'Opportunity',
                                }}
                                url="/api/crm-opportunities"
                                placeholder={t(
                                    'page.omnichannel_inbox.no_link',
                                )}
                                leadingOption={leadingOption}
                                initialLabel={
                                    conversation.opportunity
                                        ? [
                                              conversation.opportunity
                                                  .opportunity_number,
                                              conversation.opportunity.title,
                                          ]
                                              .filter(Boolean)
                                              .join(' — ')
                                        : undefined
                                }
                                labelFn={(opportunity) =>
                                    [
                                        opportunity.opportunity_number,
                                        opportunity.title,
                                    ]
                                        .filter(Boolean)
                                        .join(' — ')
                                }
                                valueFn={(opportunity) =>
                                    String(opportunity.id)
                                }
                            />
                        )}
                        {canLinkCustomer && (
                            <AsyncSelectField<NamedOption>
                                name="customer_id"
                                label={{
                                    key: 'page.omnichannel_inbox.link_customer',
                                    fallback: 'Customer',
                                }}
                                url="/api/customers"
                                placeholder={t(
                                    'page.omnichannel_inbox.no_link',
                                )}
                                leadingOption={leadingOption}
                                initialLabel={conversation.customer?.name}
                                labelFn={(customer) => customer.name}
                                valueFn={(customer) => String(customer.id)}
                            />
                        )}
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" disabled={isLoading}>
                                {t('page.omnichannel_inbox.save_link')}
                            </Button>
                        </DialogFooter>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}
