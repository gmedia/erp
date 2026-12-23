'use client';

import { memo } from 'react';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { SwitchField } from '@/components/common/SwitchField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type PettyCashFund,
    type PettyCashFundFormData,
} from '@/types/treasury';
import { pettyCashFundFormSchema } from '@/utils/treasury-schemas';

interface PettyCashFundFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: PettyCashFund | null;
    onSubmit: (data: PettyCashFundFormData) => void;
    isLoading?: boolean;
}

type NamedOption = { id: number } & Record<string, string | number>;

const emptyForm = (): PettyCashFundFormData => ({
    code: '',
    name: '',
    branch_id: '',
    gl_account_id: '',
    custodian_employee_id: '',
    imprest_limit: '',
    is_active: true,
});

function getPettyCashFundFormDefaults(
    entity?: PettyCashFund | null,
): PettyCashFundFormData {
    if (!entity) {
        return emptyForm();
    }

    return {
        code: entity.code,
        name: entity.name,
        branch_id: entity.branch ? String(entity.branch.id) : '',
        gl_account_id: entity.gl_account ? String(entity.gl_account.id) : '',
        custodian_employee_id: entity.custodian
            ? String(entity.custodian.id)
            : '',
        imprest_limit: entity.imprest_limit,
        is_active: entity.is_active,
    };
}

function PettyCashFundFormFields({
    isEdit,
    entity,
}: Readonly<{ isEdit: boolean; entity?: PettyCashFund | null }>) {
    const { t } = useTranslation();

    return (
        <>
            <InputField
                name="code"
                label={t('form_fields.petty_cash_funds.code')}
                placeholder={t('form_fields.petty_cash_funds.code_placeholder')}
                disabled={isEdit}
            />
            <InputField
                name="name"
                label={t('form_fields.petty_cash_funds.name')}
                placeholder={t('form_fields.petty_cash_funds.name_placeholder')}
            />
            {!isEdit && (
                <AsyncSelectField<NamedOption>
                    name="branch_id"
                    label={t('form_fields.petty_cash_funds.branch')}
                    url="/api/branches"
                    placeholder={t(
                        'form_fields.petty_cash_funds.branch_placeholder',
                    )}
                    labelFn={(item) => String(item.name ?? item.id)}
                />
            )}
            <AsyncSelectField<NamedOption>
                name="gl_account_id"
                label={t('form_fields.petty_cash_funds.gl_account')}
                url="/api/accounts?is_active=1&postable=1"
                placeholder={t(
                    'form_fields.petty_cash_funds.gl_account_placeholder',
                )}
                labelFn={(item) =>
                    `${String(item.code ?? '')} ${String(item.name ?? item.id)}`.trim()
                }
                initialLabel={
                    entity?.gl_account
                        ? `${entity.gl_account.code} ${entity.gl_account.name}`
                        : undefined
                }
            />
            <AsyncSelectField<NamedOption>
                name="custodian_employee_id"
                label={t('form_fields.petty_cash_funds.custodian')}
                url="/api/employees/options"
                placeholder={t(
                    'form_fields.petty_cash_funds.custodian_placeholder',
                )}
                labelFn={(item) => String(item.name ?? item.id)}
                initialLabel={entity?.custodian?.name}
            />
            <InputField
                name="imprest_limit"
                label={t('form_fields.petty_cash_funds.imprest_limit')}
                inputMode="decimal"
            />
            <SwitchField
                name="is_active"
                label={t('form_fields.expense_categories.is_active')}
            />
        </>
    );
}

function PettyCashFundFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<PettyCashFundFormProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<PettyCashFundFormData, PettyCashFund>({
        schema: pettyCashFundFormSchema,
        getDefaults: getPettyCashFundFormDefaults,
        entity,
    });

    const isEdit = entity !== null && entity !== undefined;

    // Kode dan cabang tidak dapat diubah: backend menolak keduanya pada PUT (422).
    const handleSubmit = (data: PettyCashFundFormData) => {
        if (!isEdit) {
            onSubmit(data);
            return;
        }
        onSubmit(
            Object.fromEntries(
                Object.entries(data).filter(
                    ([key]) => key !== 'code' && key !== 'branch_id',
                ),
            ) as unknown as PettyCashFundFormData,
        );
    };

    return (
        <EntityForm<PettyCashFundFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('form_fields.petty_cash_funds.edit_title')
                    : t('form_fields.petty_cash_funds.add_title')
            }
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            onSubmit={handleSubmit}
            isLoading={isLoading}
        >
            <PettyCashFundFormFields isEdit={isEdit} entity={entity} />
        </EntityForm>
    );
}

export const PettyCashFundForm = memo<PettyCashFundFormProps>(
    function PettyCashFundForm(props) {
        return <PettyCashFundFormInner {...props} />;
    },
);
