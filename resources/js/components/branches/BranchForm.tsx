'use client';

import { memo } from 'react';

import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import NameField from '@/components/common/NameField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';

import { Branch, BranchFormData } from '@/types/branch';
import { branchFormSchema } from '@/utils/schemas';

interface BranchFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: Branch | null;
    onSubmit: (data: BranchFormData) => void;
    isLoading?: boolean;
}

const ft = (key: string, fallback: string) => ({
    key: `form_fields.branches.${key}`,
    fallback,
});

const getBranchFormDefaults = (entity?: Branch | null): BranchFormData => {
    if (!entity) {
        return {
            name: '',
            npwp_16: '',
            nitku_22: '',
            is_pkp: false,
            tax_office_code: '',
            tax_address: '',
        };
    }

    return {
        name: entity.name,
        npwp_16: entity.npwp_16 ?? '',
        nitku_22: entity.nitku_22 ?? '',
        is_pkp: Boolean(entity.is_pkp),
        tax_office_code: entity.tax_office_code ?? '',
        tax_address: entity.tax_address ?? '',
    };
};

export const BranchForm = memo<BranchFormProps>(function BranchForm({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}) {
    const { t } = useTranslation();
    const tf = (key: string, fallback: string) => {
        const translated = t(`form_fields.branches.${key}`);
        return translated === `form_fields.branches.${key}`
            ? fallback
            : translated;
    };
    const form = useEntityForm<BranchFormData, Branch>({
        schema: branchFormSchema,
        getDefaults: getBranchFormDefaults,
        entity,
    });

    return (
        <EntityForm<BranchFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                entity
                    ? tf('edit_title', 'Edit Branch')
                    : tf('add_title', 'Add New Branch')
            }
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <NameField
                name="name"
                label={ft('name', 'Name')}
                placeholder={ft('name_placeholder', 'e.g., Branch')}
            />
            <h3 className="text-sm font-semibold text-foreground">
                {tf('tax_identity_title', 'Tax identity')}
            </h3>
            <InputField
                name="npwp_16"
                label={ft('npwp_16', 'NPWP (16 digits)')}
                placeholder={ft('npwp_16_placeholder', '16-digit NPWP')}
                inputMode="numeric"
                maxLength={16}
            />
            <InputField
                name="nitku_22"
                label={ft('nitku_22', 'NITKU (22 digits)')}
                placeholder={ft('nitku_22_placeholder', '22-digit NITKU')}
                inputMode="numeric"
                maxLength={22}
            />
            <SwitchField
                name="is_pkp"
                label={ft('is_pkp', 'Taxable Entrepreneur (PKP)')}
            />
            <InputField
                name="tax_office_code"
                label={ft('tax_office_code', 'Tax office code')}
                placeholder={ft(
                    'tax_office_code_placeholder',
                    'Tax office code',
                )}
            />
            <TextareaField
                name="tax_address"
                label={ft('tax_address', 'Tax address')}
                rows={2}
            />
        </EntityForm>
    );
});
