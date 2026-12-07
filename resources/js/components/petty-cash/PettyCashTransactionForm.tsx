'use client';

import { memo, useState } from 'react';
import { useFormContext } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField, { type Option } from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { type ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type PettyCashTransaction,
    type PettyCashTransactionFormData,
} from '@/types/treasury';
import { pettyCashTransactionFormSchema } from '@/utils/treasury-schemas';

interface PettyCashTransactionFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: PettyCashTransaction | null;
    onSubmit: (data: PettyCashTransactionFormData) => void;
    isLoading?: boolean;
}

type NamedOption = { id: number } & Record<string, string | number>;

export const PETTY_CASH_VOUCHER_PURPOSE = 'petty_cash_voucher';

const emptyForm = (): PettyCashTransactionFormData => ({
    petty_cash_fund_id: '',
    type: 'disbursement',
    transaction_date: '',
    amount: '',
    description: '',
    expense_category_id: '',
    counterpart_account_id: '',
    receipt_upload_id: '',
});

function getPettyCashTransactionFormDefaults(
    entity?: PettyCashTransaction | null,
): PettyCashTransactionFormData {
    if (!entity) {
        return emptyForm();
    }

    return {
        petty_cash_fund_id: entity.fund ? String(entity.fund.id) : '',
        type: entity.type,
        transaction_date: entity.transaction_date,
        amount: entity.amount,
        description: entity.description,
        expense_category_id: entity.expense_category
            ? String(entity.expense_category.id)
            : '',
        counterpart_account_id: entity.counterpart_account
            ? String(entity.counterpart_account.id)
            : '',
        // Kwitansi lama tidak dikirim ulang: token baru hanya bila pengguna mengunggah berkas.
        receipt_upload_id: '',
    };
}

/**
 * Kwitansi memakai chunk upload (Rule 9): form hanya menyimpan `receipt_upload_id`.
 */
function ReceiptField({
    hasExistingReceipt,
}: Readonly<{ hasExistingReceipt: boolean }>) {
    const { t } = useTranslation();
    const { setValue } = useFormContext<PettyCashTransactionFormData>();
    const [upload, setUpload] = useState<ChunkedUploadResult | null>(null);

    const handleChange = (result: ChunkedUploadResult | null) => {
        setUpload(result);
        setValue('receipt_upload_id', result?.uploadId ?? '', {
            shouldDirty: true,
        });
    };

    return (
        <div className="space-y-1">
            <p className="text-sm font-medium">
                {t('form_fields.petty_cash_transactions.receipt')}
            </p>
            {hasExistingReceipt && upload === null && (
                <p className="text-xs text-muted-foreground">
                    {t('page.petty_cash.receipt_attached')}
                </p>
            )}
            <ChunkedFileInput
                purpose={PETTY_CASH_VOUCHER_PURPOSE}
                value={upload}
                accept="application/pdf,image/*"
                maxMb={5}
                hint={t('form_fields.petty_cash_transactions.receipt_hint')}
                onChange={handleChange}
            />
        </div>
    );
}

function PettyCashTransactionFormFields({
    isEdit,
    entity,
}: Readonly<{ isEdit: boolean; entity?: PettyCashTransaction | null }>) {
    const { t } = useTranslation();

    const typeOptions: Option[] = [
        {
            value: 'opening',
            label: t('form_fields.petty_cash_transactions.type_opening'),
        },
        {
            value: 'disbursement',
            label: t('form_fields.petty_cash_transactions.type_disbursement'),
        },
        {
            value: 'replenishment',
            label: t('form_fields.petty_cash_transactions.type_replenishment'),
        },
        {
            value: 'return',
            label: t('form_fields.petty_cash_transactions.type_return'),
        },
    ];

    return (
        <>
            {!isEdit && (
                <AsyncSelectField<NamedOption>
                    name="petty_cash_fund_id"
                    label={t('form_fields.petty_cash_transactions.fund')}
                    url="/api/petty-cash-funds"
                    placeholder={t(
                        'form_fields.petty_cash_transactions.fund_placeholder',
                    )}
                    labelFn={(item) =>
                        String(item.name ?? item.code ?? item.id)
                    }
                />
            )}
            <SelectField
                name="type"
                label={t('form_fields.petty_cash_transactions.type')}
                options={typeOptions}
                disabled={isEdit}
            />
            <DatePickerField
                name="transaction_date"
                label={t(
                    'form_fields.petty_cash_transactions.transaction_date',
                )}
            />
            <InputField
                name="amount"
                label={t('form_fields.petty_cash_transactions.amount')}
                inputMode="decimal"
            />
            <TextareaField
                name="description"
                label={t('form_fields.petty_cash_transactions.description')}
            />
            <AsyncSelectField<NamedOption>
                name="expense_category_id"
                label={t(
                    'form_fields.petty_cash_transactions.expense_category',
                )}
                url="/api/expense-categories"
                placeholder={t(
                    'form_fields.petty_cash_transactions.expense_category_placeholder',
                )}
                labelFn={(item) => String(item.name ?? item.code ?? item.id)}
                initialLabel={entity?.expense_category?.name}
            />
            <AsyncSelectField<NamedOption>
                name="counterpart_account_id"
                label={t(
                    'form_fields.petty_cash_transactions.counterpart_account',
                )}
                url="/api/accounts?is_active=1&postable=1"
                placeholder={t(
                    'form_fields.petty_cash_transactions.counterpart_account_placeholder',
                )}
                labelFn={(item) =>
                    `${String(item.code ?? '')} ${String(item.name ?? item.id)}`.trim()
                }
                initialLabel={
                    entity?.counterpart_account
                        ? `${entity.counterpart_account.code} ${entity.counterpart_account.name}`
                        : undefined
                }
            />
            <ReceiptField hasExistingReceipt={entity?.has_receipt ?? false} />
        </>
    );
}

function PettyCashTransactionFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<PettyCashTransactionFormProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<
        PettyCashTransactionFormData,
        PettyCashTransaction
    >({
        schema: pettyCashTransactionFormSchema,
        getDefaults: getPettyCashTransactionFormDefaults,
        entity,
    });

    const isEdit = entity !== null && entity !== undefined;

    // Dana tidak dapat diubah: backend menolak `petty_cash_fund_id` pada PUT (422).
    const handleSubmit = (data: PettyCashTransactionFormData) => {
        if (!isEdit) {
            onSubmit(data);
            return;
        }
        onSubmit(
            Object.fromEntries(
                Object.entries(data).filter(
                    ([key]) => key !== 'petty_cash_fund_id',
                ),
            ) as unknown as PettyCashTransactionFormData,
        );
    };

    return (
        <EntityForm<PettyCashTransactionFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('page.petty_cash.edit_transaction')
                    : t('page.petty_cash.add_transaction')
            }
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            onSubmit={handleSubmit}
            isLoading={isLoading}
        >
            <PettyCashTransactionFormFields isEdit={isEdit} entity={entity} />
        </EntityForm>
    );
}

export const PettyCashTransactionForm = memo<PettyCashTransactionFormProps>(
    function PettyCashTransactionForm(props) {
        return <PettyCashTransactionFormInner {...props} />;
    },
);
