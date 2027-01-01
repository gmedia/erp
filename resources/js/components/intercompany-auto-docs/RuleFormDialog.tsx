'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useEntityFormDialog } from '@/hooks/useEntityFormDialog';
import axios from '@/lib/axios';
import { useMemo } from 'react';
import { useWatch } from 'react-hook-form';
import {
    autoDocRuleFormSchema,
    type AutoDocRuleFormData,
} from './auto-doc-schemas';
import {
    AUTO_DOC_RULES_ENDPOINT,
    AUTO_DOC_RULES_QUERY_KEY,
    type AutoDocRule,
} from './types';

const NONE_VALUE = '0';

interface RuleFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity: AutoDocRule | null;
}

const idOf = (value: number | null | undefined) =>
    value === null || value === undefined ? '' : String(value);

const optionalIdOf = (value: number | null | undefined) =>
    value === null || value === undefined ? NONE_VALUE : String(value);

const getDefaults = (entity?: AutoDocRule | null): AutoDocRuleFormData => ({
    buyer_company_id: idOf(entity?.buyer_company_id),
    seller_company_id: idOf(entity?.seller_company_id),
    buyer_supplier_id: idOf(entity?.buyer_supplier_id),
    seller_customer_id: idOf(entity?.seller_customer_id),
    buyer_branch_id: optionalIdOf(entity?.buyer_branch_id),
    seller_branch_id: optionalIdOf(entity?.seller_branch_id),
    buyer_warehouse_id: optionalIdOf(entity?.buyer_warehouse_id),
    seller_warehouse_id: optionalIdOf(entity?.seller_warehouse_id),
    is_enabled: entity?.is_enabled ?? false,
    auto_generate_so_from_po: entity?.auto_generate_so_from_po ?? false,
    auto_generate_bill_from_invoice:
        entity?.auto_generate_bill_from_invoice ?? false,
    notes: entity?.notes ?? '',
});

const optionalId = (value: string | undefined): number | null =>
    !value || value === NONE_VALUE ? null : Number(value);

const labelOfCompany = (item: { code?: string; name?: string }) =>
    `${item.code ?? ''} - ${item.name ?? ''}`;

export function RuleFormDialog({
    open,
    onOpenChange,
    entity,
}: Readonly<RuleFormDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<AutoDocRuleFormData, AutoDocRule>({
        schema: autoDocRuleFormSchema,
        getDefaults,
        entity,
    });

    const { isEdit, save, shellProps } = useEntityFormDialog({
        open,
        onOpenChange,
        entity,
        form,
        getDefaults,
        queryKey: AUTO_DOC_RULES_QUERY_KEY,
        saveFailedKey: 'intercompany_auto_docs.form.save_failed',
        addTitleKey: 'intercompany_auto_docs.form.add_title',
        editTitleKey: 'intercompany_auto_docs.form.edit_title',
    });

    const buyerCompanyId = useWatch({
        control: form.control,
        name: 'buyer_company_id',
    });
    const sellerCompanyId = useWatch({
        control: form.control,
        name: 'seller_company_id',
    });

    const buyerHeaders = useMemo(
        () =>
            buyerCompanyId
                ? { 'X-Company-Id': String(buyerCompanyId) }
                : undefined,
        [buyerCompanyId],
    );
    const sellerHeaders = useMemo(
        () =>
            sellerCompanyId
                ? { 'X-Company-Id': String(sellerCompanyId) }
                : undefined,
        [sellerCompanyId],
    );

    const handleSave = (values: AutoDocRuleFormData) => {
        const payload = {
            buyer_company_id: Number(values.buyer_company_id),
            seller_company_id: Number(values.seller_company_id),
            buyer_supplier_id: Number(values.buyer_supplier_id),
            seller_customer_id: Number(values.seller_customer_id),
            buyer_branch_id: optionalId(values.buyer_branch_id),
            seller_branch_id: optionalId(values.seller_branch_id),
            buyer_warehouse_id: optionalId(values.buyer_warehouse_id),
            seller_warehouse_id: optionalId(values.seller_warehouse_id),
            is_enabled: values.is_enabled,
            auto_generate_so_from_po: values.auto_generate_so_from_po,
            auto_generate_bill_from_invoice:
                values.auto_generate_bill_from_invoice,
            notes: values.notes?.trim() ? values.notes.trim() : null,
        };

        return save(() =>
            isEdit && entity
                ? axios.put(
                      `${AUTO_DOC_RULES_ENDPOINT}/${entity.ulid}`,
                      payload,
                  )
                : axios.post(AUTO_DOC_RULES_ENDPOINT, payload),
        );
    };

    const noneOption = useMemo(
        () => ({
            value: NONE_VALUE,
            label: t('intercompany_auto_docs.misc.none'),
        }),
        [t],
    );

    return (
        <EntityForm form={form} onSubmit={handleSave} {...shellProps}>
            <div className="grid gap-4 sm:grid-cols-2">
                <AsyncSelectField
                    name="buyer_company_id"
                    url="/api/companies/options?is_active=1"
                    labelFn={labelOfCompany}
                    initialLabel={
                        entity?.buyer_company
                            ? labelOfCompany(entity.buyer_company)
                            : undefined
                    }
                    label={{
                        key: 'intercompany_auto_docs.form.buyer_company',
                        fallback: 'Buyer Company',
                    }}
                    onItemSelect={() => {
                        form.setValue('buyer_supplier_id', '');
                        form.setValue('buyer_branch_id', NONE_VALUE);
                        form.setValue('buyer_warehouse_id', NONE_VALUE);
                    }}
                />
                <AsyncSelectField
                    name="seller_company_id"
                    url="/api/companies/options?is_active=1"
                    labelFn={labelOfCompany}
                    initialLabel={
                        entity?.seller_company
                            ? labelOfCompany(entity.seller_company)
                            : undefined
                    }
                    label={{
                        key: 'intercompany_auto_docs.form.seller_company',
                        fallback: 'Seller Company',
                    }}
                    onItemSelect={() => {
                        form.setValue('seller_customer_id', '');
                        form.setValue('seller_branch_id', NONE_VALUE);
                        form.setValue('seller_warehouse_id', NONE_VALUE);
                    }}
                />
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <AsyncSelectField
                    name="buyer_supplier_id"
                    url="/api/suppliers"
                    requestHeaders={buyerHeaders}
                    disabled={!buyerCompanyId}
                    placeholder={{
                        key: 'intercompany_auto_docs.form.select_company_first',
                        fallback: 'Select the company first',
                    }}
                    initialLabel={entity?.buyer_supplier?.name}
                    label={{
                        key: 'intercompany_auto_docs.form.buyer_supplier',
                        fallback: 'Buyer Supplier',
                    }}
                />
                <AsyncSelectField
                    name="seller_customer_id"
                    url="/api/customers"
                    requestHeaders={sellerHeaders}
                    disabled={!sellerCompanyId}
                    placeholder={{
                        key: 'intercompany_auto_docs.form.select_company_first',
                        fallback: 'Select the company first',
                    }}
                    initialLabel={entity?.seller_customer?.name}
                    label={{
                        key: 'intercompany_auto_docs.form.seller_customer',
                        fallback: 'Seller Customer',
                    }}
                />
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <AsyncSelectField
                    name="buyer_branch_id"
                    url="/api/branches"
                    requestHeaders={buyerHeaders}
                    disabled={!buyerCompanyId}
                    leadingOption={noneOption}
                    placeholder={{
                        key: 'intercompany_auto_docs.form.select_company_first',
                        fallback: 'Select the company first',
                    }}
                    initialLabel={entity?.buyer_branch?.name}
                    label={{
                        key: 'intercompany_auto_docs.form.buyer_branch',
                        fallback: 'Buyer Branch',
                    }}
                />
                <AsyncSelectField
                    name="seller_branch_id"
                    url="/api/branches"
                    requestHeaders={sellerHeaders}
                    disabled={!sellerCompanyId}
                    leadingOption={noneOption}
                    placeholder={{
                        key: 'intercompany_auto_docs.form.select_company_first',
                        fallback: 'Select the company first',
                    }}
                    initialLabel={entity?.seller_branch?.name}
                    label={{
                        key: 'intercompany_auto_docs.form.seller_branch',
                        fallback: 'Seller Branch',
                    }}
                />
                <AsyncSelectField
                    name="buyer_warehouse_id"
                    url="/api/warehouses"
                    requestHeaders={buyerHeaders}
                    disabled={!buyerCompanyId}
                    leadingOption={noneOption}
                    placeholder={{
                        key: 'intercompany_auto_docs.form.select_company_first',
                        fallback: 'Select the company first',
                    }}
                    initialLabel={entity?.buyer_warehouse?.name}
                    label={{
                        key: 'intercompany_auto_docs.form.buyer_warehouse',
                        fallback: 'Buyer Warehouse',
                    }}
                />
                <AsyncSelectField
                    name="seller_warehouse_id"
                    url="/api/warehouses"
                    requestHeaders={sellerHeaders}
                    disabled={!sellerCompanyId}
                    leadingOption={noneOption}
                    placeholder={{
                        key: 'intercompany_auto_docs.form.select_company_first',
                        fallback: 'Select the company first',
                    }}
                    initialLabel={entity?.seller_warehouse?.name}
                    label={{
                        key: 'intercompany_auto_docs.form.seller_warehouse',
                        fallback: 'Seller Warehouse',
                    }}
                />
            </div>

            <SwitchField
                name="is_enabled"
                label={{
                    key: 'intercompany_auto_docs.form.is_enabled',
                    fallback: 'Enable this pairing rule',
                }}
            />
            <SwitchField
                name="auto_generate_so_from_po"
                label={{
                    key: 'intercompany_auto_docs.form.auto_generate_so_from_po',
                    fallback: 'Allow mirroring PO to draft SO',
                }}
            />
            <SwitchField
                name="auto_generate_bill_from_invoice"
                label={{
                    key: 'intercompany_auto_docs.form.auto_generate_bill_from_invoice',
                    fallback: 'Allow mirroring Invoice to draft Bill',
                }}
            />
            <TextareaField
                name="notes"
                placeholder={{
                    key: 'intercompany_auto_docs.form.notes_placeholder',
                    fallback: 'Optional notes for this pairing',
                }}
                label={{
                    key: 'intercompany_auto_docs.form.notes',
                    fallback: 'Notes',
                }}
            />
        </EntityForm>
    );
}
