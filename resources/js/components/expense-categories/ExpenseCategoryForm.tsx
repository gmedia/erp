'use client';

import { memo } from 'react';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { SwitchField } from '@/components/common/SwitchField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type ExpenseCategory,
    type ExpenseCategoryFormData,
} from '@/types/treasury';
import { expenseCategoryFormSchema } from '@/utils/treasury-schemas';

interface ExpenseCategoryFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: ExpenseCategory | null;
    onSubmit: (data: ExpenseCategoryFormData) => void;
    isLoading?: boolean;
}

type NamedOption = { id: number } & Record<string, string | number>;

const emptyForm = (): ExpenseCategoryFormData => ({
    code: '',
    name: '',
    default_account_id: '',
    requires_receipt: false,
    max_amount_per_claim: '',
    is_active: true,
});

function getExpenseCategoryFormDefaults(
    entity?: ExpenseCategory | null,
): ExpenseCategoryFormData {
    if (!entity) {
        return emptyForm();
    }

    return {
        code: entity.code,
        name: entity.name,
        default_account_id: entity.default_account
            ? String(entity.default_account.id)
            : '',
        requires_receipt: entity.requires_receipt,
        max_amount_per_claim: entity.max_amount_per_claim ?? '',
        is_active: entity.is_active,
    };
}

/** Kode dikunci saat ubah: backend tidak menerima perubahan kode (lihat ExpenseCategoryController). */
function ExpenseCategoryFormFields({
    isEdit,
    initialAccountLabel,
}: Readonly<{ isEdit: boolean; initialAccountLabel?: string }>) {
    const { t } = useTranslation();

    return (
        <>
            <InputField
                name="code"
                label={t('form_fields.expense_categories.code')}
                placeholder={t(
                    'form_fields.expense_categories.code_placeholder',
                )}
                disabled={isEdit}
            />
            <InputField
                name="name"
                label={t('form_fields.expense_categories.name')}
                placeholder={t(
                    'form_fields.expense_categories.name_placeholder',
                )}
            />
            <AsyncSelectField<NamedOption>
                name="default_account_id"
                label={t('form_fields.expense_categories.default_account')}
                url="/api/accounts?is_active=1&postable=1"
                placeholder={t(
                    'form_fields.expense_categories.default_account_placeholder',
                )}
                labelFn={(item) =>
                    `${String(item.code ?? '')} ${String(item.name ?? item.id)}`.trim()
                }
                initialLabel={initialAccountLabel}
            />
            <SwitchField
                name="requires_receipt"
                label={t('form_fields.expense_categories.requires_receipt')}
            />
            <InputField
                name="max_amount_per_claim"
                label={t('form_fields.expense_categories.max_amount_per_claim')}
                inputMode="decimal"
            />
            <SwitchField
                name="is_active"
                label={t('form_fields.expense_categories.is_active')}
            />
        </>
    );
}

function ExpenseCategoryFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<ExpenseCategoryFormProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<ExpenseCategoryFormData, ExpenseCategory>({
        schema: expenseCategoryFormSchema,
        getDefaults: getExpenseCategoryFormDefaults,
        entity,
    });

    const isEdit = entity !== null && entity !== undefined;

    // Kode tidak dapat diubah: backend menolak `code` pada PUT (422).
    const handleSubmit = (data: ExpenseCategoryFormData) => {
        if (!isEdit) {
            onSubmit(data);
            return;
        }
        onSubmit(
            Object.fromEntries(
                Object.entries(data).filter(([key]) => key !== 'code'),
            ) as unknown as ExpenseCategoryFormData,
        );
    };

    return (
        <EntityForm<ExpenseCategoryFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('form_fields.expense_categories.edit_title')
                    : t('form_fields.expense_categories.add_title')
            }
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            onSubmit={handleSubmit}
            isLoading={isLoading}
        >
            <ExpenseCategoryFormFields
                isEdit={isEdit}
                initialAccountLabel={
                    entity?.default_account
                        ? `${entity.default_account.code} ${entity.default_account.name}`
                        : undefined
                }
            />
        </EntityForm>
    );
}

export const ExpenseCategoryForm = memo<ExpenseCategoryFormProps>(
    function ExpenseCategoryForm(props) {
        return <ExpenseCategoryFormInner {...props} />;
    },
);
