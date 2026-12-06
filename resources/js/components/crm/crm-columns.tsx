'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { createSelectColumn } from '@/utils/columns';
import { formatCurrency, formatNumber } from '@/utils/formatters';
import {
    createCustomActionsColumn,
    createDocumentColumns,
    createPartyRelation,
} from '@/utils/mobile-card-meta';
import { type ColumnDef } from '@tanstack/react-table';
import { type ReactNode } from 'react';

import { CrmStatusBadge } from './CrmStatusBadge';
import { type CrmLead, type CrmOpportunity } from './crm-helpers';

export type CrmLeadRowHandlers = {
    canEdit: boolean;
    canDelete: boolean;
    canConvert: boolean;
    canActivity: boolean;
    onEdit: (item: CrmLead) => void;
    onDelete: (item: CrmLead) => void;
    onConvert: (item: CrmLead) => void;
    onActivity: (item: CrmLead) => void;
};

export type CrmOpportunityRowHandlers = {
    canEdit: boolean;
    canDelete: boolean;
    canActivity: boolean;
    canQuotation: boolean;
    onEdit: (item: CrmOpportunity) => void;
    onDelete: (item: CrmOpportunity) => void;
    onActivity: (item: CrmOpportunity) => void;
    onQuotation: (item: CrmOpportunity) => void;
};

type CrmExtraAction = {
    key: string;
    label: TranslatableLabel;
    onSelect: () => void;
    visible: boolean;
};

function crmActionItems(actions: CrmExtraAction[]): ReactNode[] {
    return actions
        .filter((action) => action.visible)
        .map((action) => (
            <DropdownMenuItem key={action.key} onClick={action.onSelect}>
                <LabelText label={action.label} />
            </DropdownMenuItem>
        ));
}

const ACTIVITY_LABEL: TranslatableLabel = {
    key: 'page.crm_activities.open',
    fallback: 'Activity Timeline',
};
const CONVERT_LABEL: TranslatableLabel = {
    key: 'page.crm_leads.convert',
    fallback: 'Convert Lead',
};
const QUOTATION_LABEL: TranslatableLabel = {
    key: 'page.crm_opportunities.create_quotation',
    fallback: 'Create Sales Quotation',
};

export function createCrmLeadColumns(
    handlers: CrmLeadRowHandlers,
): ColumnDef<CrmLead>[] {
    return [
        createSelectColumn<CrmLead>(),
        ...createDocumentColumns<CrmLead>({
            number: {
                accessorKey: 'lead_number',
                label: { key: 'column.lead_number', fallback: 'Lead Number' },
            },
            party: createPartyRelation<CrmLead>({
                accessorKey: 'company_name',
                label: { key: 'column.company', fallback: 'Company' },
                party: (row) => ({ id: row.id, name: row.company_name }),
            }),
            leadingDetails: [
                {
                    kind: 'text',
                    accessorKey: 'contact_name',
                    label: {
                        key: 'column.contact_person',
                        fallback: 'Contact',
                    },
                    mobile: 'detail',
                },
            ],
            date: {
                accessorKey: 'created_at',
                label: { key: 'column.created_at', fallback: 'Created At' },
            },
            extraDetails: [
                {
                    kind: 'badge',
                    accessorKey: 'source',
                    label: { key: 'column.source', fallback: 'Source' },
                    mobile: 'detail',
                    render: (row) => (
                        <CrmStatusBadge
                            group="lead_source"
                            value={row.source}
                        />
                    ),
                },
            ],
            status: {
                accessorKey: 'status',
                label: { key: 'column.status', fallback: 'Status' },
                render: (row) => (
                    <CrmStatusBadge group="lead_status" value={row.status} />
                ),
            },
            total: {
                accessorKey: 'estimated_value',
                label: {
                    key: 'column.estimated_value',
                    fallback: 'Estimated Value',
                },
                render: (row) =>
                    formatCurrency(row.estimated_value, {
                        currency: row.currency,
                    }),
            },
            currency: true,
        }),
        createCustomActionsColumn<CrmLead>((item) => (
            <GenericActions
                item={item}
                onEdit={
                    handlers.canEdit && item.status !== 'converted'
                        ? handlers.onEdit
                        : undefined
                }
                onDelete={
                    handlers.canDelete && item.status !== 'converted'
                        ? handlers.onDelete
                        : undefined
                }
                extraItems={crmActionItems([
                    {
                        key: 'activity',
                        label: ACTIVITY_LABEL,
                        onSelect: () => handlers.onActivity(item),
                        visible: handlers.canActivity,
                    },
                    {
                        key: 'convert',
                        label: CONVERT_LABEL,
                        onSelect: () => handlers.onConvert(item),
                        visible:
                            handlers.canConvert &&
                            item.status !== 'converted' &&
                            item.status !== 'disqualified',
                    },
                ])}
            />
        )),
    ];
}

export function createCrmOpportunityColumns(
    handlers: CrmOpportunityRowHandlers,
): ColumnDef<CrmOpportunity>[] {
    return [
        createSelectColumn<CrmOpportunity>(),
        ...createDocumentColumns<CrmOpportunity>({
            number: {
                accessorKey: 'opportunity_number',
                label: {
                    key: 'column.opportunity_number',
                    fallback: 'Opportunity Number',
                },
            },
            party: createPartyRelation<CrmOpportunity>({
                accessorKey: 'customer',
                label: { key: 'column.customer', fallback: 'Customer' },
                party: (row) => {
                    const name = row.customer?.name ?? row.lead?.company_name;

                    return name ? { id: row.id, name } : null;
                },
            }),
            leadingDetails: [
                {
                    kind: 'text',
                    accessorKey: 'title',
                    label: {
                        key: 'form_fields.crm_opportunities.title',
                        fallback: 'Opportunity Title',
                    },
                    mobile: 'detail',
                },
                {
                    kind: 'badge',
                    accessorKey: 'stage',
                    label: { key: 'column.stage', fallback: 'Stage' },
                    mobile: 'detail',
                    render: (row) => (
                        <CrmStatusBadge group="stage" value={row.stage} />
                    ),
                },
            ],
            date: {
                accessorKey: 'expected_close_date',
                label: {
                    key: 'column.expected_close_date',
                    fallback: 'Expected Close',
                },
            },
            extraDetails: [
                {
                    kind: 'text',
                    accessorKey: 'probability',
                    label: {
                        key: 'column.probability',
                        fallback: 'Probability',
                    },
                    mobile: 'detail',
                    render: (row) => `${formatNumber(row.probability)}%`,
                },
            ],
            status: {
                accessorKey: 'status',
                label: { key: 'column.status', fallback: 'Status' },
                render: (row) => (
                    <CrmStatusBadge
                        group="opportunity_status"
                        value={row.status}
                    />
                ),
            },
            total: {
                accessorKey: 'expected_amount',
                label: {
                    key: 'column.expected_amount',
                    fallback: 'Expected Amount',
                },
                render: (row) =>
                    formatCurrency(row.expected_amount, {
                        currency: row.currency,
                    }),
            },
            currency: true,
        }),
        createCustomActionsColumn<CrmOpportunity>((item) => (
            <GenericActions
                item={item}
                onEdit={
                    handlers.canEdit && item.status === 'open'
                        ? handlers.onEdit
                        : undefined
                }
                onDelete={
                    handlers.canDelete &&
                    item.status === 'open' &&
                    item.sales_quotation_id === null
                        ? handlers.onDelete
                        : undefined
                }
                extraItems={crmActionItems([
                    {
                        key: 'activity',
                        label: ACTIVITY_LABEL,
                        onSelect: () => handlers.onActivity(item),
                        visible: handlers.canActivity,
                    },
                    {
                        key: 'quotation',
                        label: QUOTATION_LABEL,
                        onSelect: () => handlers.onQuotation(item),
                        visible:
                            handlers.canQuotation &&
                            item.status === 'open' &&
                            item.sales_quotation_id === null,
                    },
                ])}
            />
        )),
    ];
}
