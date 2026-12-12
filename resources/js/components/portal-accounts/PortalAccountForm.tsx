'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import type { PortalAccount } from '@/types/portal';
import { portalAccountSchema } from '@/utils/portal-account-schemas';
import { useMemo } from 'react';

interface PortalAccountFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity: PortalAccount | null;
    isLoading: boolean;
    onSubmit: (values: PortalAccountFormValues) => void;
}

export interface PortalAccountFormValues {
    portal_type: 'customer' | 'supplier';
    customer_id: string;
    supplier_id: string;
    name: string;
    email: string;
    password: string;
    is_active: boolean;
}

function getDefaults(entity?: PortalAccount | null): PortalAccountFormValues {
    return {
        portal_type: entity?.portal_type ?? 'customer',
        customer_id: entity?.customer_id ? String(entity.customer_id) : '',
        supplier_id: entity?.supplier_id ? String(entity.supplier_id) : '',
        name: entity?.name ?? '',
        email: entity?.email ?? '',
        password: '',
        is_active: entity?.is_active ?? false,
    };
}

/** Dialog provisioning akun portal pelanggan/pemasok (back-office). */
export function PortalAccountForm({
    open,
    onOpenChange,
    entity,
    isLoading,
    onSubmit,
}: Readonly<PortalAccountFormProps>) {
    const { t } = useTranslation();
    const isEdit = entity !== null;
    const schema = useMemo(() => portalAccountSchema(isEdit), [isEdit]);
    const form = useEntityForm<PortalAccountFormValues, PortalAccount>({
        schema,
        getDefaults,
        entity,
    });
    const portalType = form.watch('portal_type');
    const label = (key: string, fallback: string) => ({
        key: `portal_ui.accounts.${key}`,
        fallback,
    });

    return (
        <EntityForm<PortalAccountFormValues>
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('portal_ui.accounts.form_edit_title')
                    : t('portal_ui.accounts.form_create_title')
            }
            form={form}
            isLoading={isLoading}
            onSubmit={onSubmit}
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <SelectField
                    name="portal_type"
                    label={label('form_type', 'Portal type')}
                    options={[
                        {
                            value: 'customer',
                            label: label('type_customer', 'Customer'),
                        },
                        {
                            value: 'supplier',
                            label: label('type_supplier', 'Supplier'),
                        },
                    ]}
                    disabled={isEdit}
                />
                {portalType === 'customer' ? (
                    <AsyncSelectField
                        name="customer_id"
                        label={label('form_party', 'Linked party')}
                        url="/api/customers"
                        placeholder={label(
                            'form_party_placeholder',
                            'Select a party...',
                        )}
                        initialLabel={entity?.customer?.name}
                        disabled={isEdit}
                    />
                ) : (
                    <AsyncSelectField
                        name="supplier_id"
                        label={label('form_party', 'Linked party')}
                        url="/api/suppliers"
                        placeholder={label(
                            'form_party_placeholder',
                            'Select a party...',
                        )}
                        initialLabel={entity?.supplier?.name}
                        disabled={isEdit}
                    />
                )}
                <InputField
                    name="name"
                    label={label('form_name', 'Name')}
                    placeholder={label(
                        'form_name_placeholder',
                        'e.g. Siti Rahmawati',
                    )}
                />
                <InputField
                    name="email"
                    type="email"
                    label={label('form_email', 'Email')}
                    placeholder={label(
                        'form_email_placeholder',
                        'name@example.com',
                    )}
                />
                <InputField
                    name="password"
                    type="password"
                    autoComplete="new-password"
                    label={label('form_password', 'Password')}
                    placeholder={
                        isEdit ? t('portal_ui.accounts.form_password_hint') : ''
                    }
                />
                <SwitchField
                    name="is_active"
                    label={label('form_active', 'Active')}
                />
            </div>

            {isEdit ? (
                <p className="text-xs text-muted-foreground">
                    {t('portal_ui.accounts.form_party_locked')}
                </p>
            ) : null}
        </EntityForm>
    );
}
