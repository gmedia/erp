'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useEntityFormDialog } from '@/hooks/useEntityFormDialog';
import axiosInstance from '@/lib/axios';
import { toDateInputValue } from '@/utils/date-format';
import { useWatch } from 'react-hook-form';
import {
    COUNTERPART_REQUIRED_TYPES,
    INTERCOMPANY_TX_ENDPOINT,
    INTERCOMPANY_TX_QUERY_KEY,
    INTERCOMPANY_TYPE_OPTIONS,
    type IntercompanyTransactionItem,
} from './intercompany-helpers';
import {
    intercompanyTransactionFormSchema,
    type IntercompanyTransactionFormData,
} from './intercompany-schemas';

interface IntercompanyTransactionFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** null = tambah, nilai = ubah draf. */
    entity: IntercompanyTransactionItem | null;
}

const idOf = (value: number | null | undefined) =>
    value === null || value === undefined ? '' : String(value);

const getDefaults = (
    entity?: IntercompanyTransactionItem | null,
): IntercompanyTransactionFormData => ({
    source_company_id: idOf(entity?.source_company_id),
    target_company_id: idOf(entity?.target_company_id),
    transaction_type: entity?.transaction_type ?? 'sale',
    // Tanggal dokumen `YYYY-MM-DD` dipakai apa adanya (tanpa parsing UTC); tambah baru = hari ini (lokal).
    transaction_date:
        entity?.transaction_date?.slice(0, 10) ?? toDateInputValue(new Date()),
    currency_id: idOf(entity?.currency_id),
    amount: entity?.amount ?? '',
    source_counterpart_account_id: idOf(entity?.source_counterpart_account_id),
    target_counterpart_account_id: idOf(entity?.target_counterpart_account_id),
    reference: entity?.reference ?? '',
    description: entity?.description ?? '',
});

const optionalId = (value: string | null | undefined) =>
    value ? Number(value) : null;

const labelOfAccount = (item: { code?: string; name?: string }) =>
    `${item.code ?? ''} - ${item.name ?? ''}`;

const labelOfCurrency = (item: { code?: string; name?: string }) =>
    `${item.code ?? ''} - ${item.name ?? ''}`;

export function IntercompanyTransactionFormDialog({
    open,
    onOpenChange,
    entity,
}: Readonly<IntercompanyTransactionFormDialogProps>) {
    const form = useEntityForm<
        IntercompanyTransactionFormData,
        IntercompanyTransactionItem
    >({
        schema: intercompanyTransactionFormSchema,
        getDefaults,
        entity,
    });

    const { isEdit, save, shellProps } = useEntityFormDialog({
        open,
        onOpenChange,
        entity,
        form,
        getDefaults,
        queryKey: INTERCOMPANY_TX_QUERY_KEY,
        saveFailedKey: 'page.intercompany.save_failed',
        addTitleKey: 'page.intercompany.form.add_title',
        editTitleKey: 'page.intercompany.form.edit_title',
    });

    const type = useWatch({ control: form.control, name: 'transaction_type' });
    const needsCounterpart = COUNTERPART_REQUIRED_TYPES.includes(type);

    const handleSave = (values: IntercompanyTransactionFormData) => {
        const payload = {
            source_company_id: Number(values.source_company_id),
            target_company_id: Number(values.target_company_id),
            transaction_type: values.transaction_type,
            transaction_date: values.transaction_date,
            currency_id: Number(values.currency_id),
            amount: values.amount,
            source_counterpart_account_id: needsCounterpart
                ? optionalId(values.source_counterpart_account_id)
                : null,
            target_counterpart_account_id: needsCounterpart
                ? optionalId(values.target_counterpart_account_id)
                : null,
            reference: values.reference || null,
            description: values.description || null,
        };

        return save(() =>
            isEdit && entity
                ? axiosInstance.put(
                      `${INTERCOMPANY_TX_ENDPOINT}/${entity.ulid}`,
                      payload,
                  )
                : axiosInstance.post(INTERCOMPANY_TX_ENDPOINT, payload),
        );
    };

    return (
        <EntityForm form={form} onSubmit={handleSave} {...shellProps}>
            <div className="grid gap-4 sm:grid-cols-2">
                <AsyncSelectField
                    name="source_company_id"
                    url="/api/companies/options?is_active=1"
                    initialLabel={entity?.source_company.name}
                    label={{
                        key: 'page.intercompany.form.source_company',
                        fallback: 'Source company',
                    }}
                />
                <AsyncSelectField
                    name="target_company_id"
                    url="/api/companies/options?is_active=1"
                    initialLabel={entity?.target_company.name}
                    label={{
                        key: 'page.intercompany.form.target_company',
                        fallback: 'Target company',
                    }}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <SelectField
                    name="transaction_type"
                    label={{
                        key: 'page.intercompany.column.type',
                        fallback: 'Type',
                    }}
                    options={[...INTERCOMPANY_TYPE_OPTIONS]}
                />
                <DatePickerField
                    name="transaction_date"
                    label={{
                        key: 'page.intercompany.column.date',
                        fallback: 'Date',
                    }}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <AsyncSelectField
                    name="currency_id"
                    url="/api/currencies?is_active=1"
                    labelFn={labelOfCurrency}
                    initialLabel={
                        entity ? labelOfCurrency(entity.currency) : undefined
                    }
                    label={{
                        key: 'page.intercompany.form.currency',
                        fallback: 'Currency',
                    }}
                />
                <InputField
                    name="amount"
                    inputMode="decimal"
                    label={{
                        key: 'page.intercompany.column.amount',
                        fallback: 'Amount',
                    }}
                />
            </div>
            {needsCounterpart ? (
                <div className="grid gap-4 sm:grid-cols-2">
                    <AsyncSelectField
                        name="source_counterpart_account_id"
                        url="/api/accounts?is_active=1&has_children=0"
                        labelFn={labelOfAccount}
                        initialLabel={
                            entity?.source_counterpart_account
                                ? labelOfAccount(
                                      entity.source_counterpart_account,
                                  )
                                : undefined
                        }
                        label={{
                            key: 'page.intercompany.form.source_counterpart',
                            fallback: 'Source counterpart account',
                        }}
                    />
                    <AsyncSelectField
                        name="target_counterpart_account_id"
                        url="/api/accounts?is_active=1&has_children=0"
                        labelFn={labelOfAccount}
                        initialLabel={
                            entity?.target_counterpart_account
                                ? labelOfAccount(
                                      entity.target_counterpart_account,
                                  )
                                : undefined
                        }
                        label={{
                            key: 'page.intercompany.form.target_counterpart',
                            fallback: 'Target counterpart account',
                        }}
                    />
                </div>
            ) : null}
            <InputField
                name="reference"
                label={{
                    key: 'page.intercompany.form.reference',
                    fallback: 'Reference',
                }}
            />
            <TextareaField
                name="description"
                label={{
                    key: 'page.intercompany.form.description',
                    fallback: 'Description',
                }}
            />
        </EntityForm>
    );
}
