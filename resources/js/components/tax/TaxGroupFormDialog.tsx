'use client';

import { memo } from 'react';

import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import NameField from '@/components/common/NameField';
import SelectField, { type Option } from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import {
    useFormOpenCycleKey,
    useTaxFormText,
} from '@/components/tax/useTaxFormText';
import { useEntityForm } from '@/hooks/useEntityForm';
import { type TaxGroup, type TaxGroupFormData } from '@/types/tax';
import { taxGroupFormSchema } from '@/utils/schemas';

interface TaxGroupFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: TaxGroup | null;
    onSubmit: (data: TaxGroupFormData) => void;
    isLoading?: boolean;
}

const FORM_PREFIX = 'form_fields.tax_groups';

const getTaxGroupFormDefaults = (
    entity?: TaxGroup | null,
): TaxGroupFormData => {
    if (!entity) {
        return {
            code: '',
            name: '',
            tax_category: 'vat',
            description: '',
            is_active: true,
        };
    }

    return {
        code: entity.code,
        name: entity.name,
        tax_category: entity.tax_category,
        description: entity.description ?? '',
        is_active: entity.is_active,
    };
};

function TaxGroupFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<TaxGroupFormDialogProps>) {
    const { ft, tf } = useTaxFormText(FORM_PREFIX);
    const form = useEntityForm<TaxGroupFormData, TaxGroup>({
        schema: taxGroupFormSchema,
        getDefaults: getTaxGroupFormDefaults,
        entity,
    });

    const taxCategoryOptions: Option[] = [
        { value: 'vat', label: ft('category_vat', 'VAT') },
        {
            value: 'withholding',
            label: ft('category_withholding', 'Withholding'),
        },
        { value: 'composite', label: ft('category_composite', 'Composite') },
    ];

    return (
        <EntityForm<TaxGroupFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                entity
                    ? tf('edit_title', 'Edit Tax Group')
                    : tf('add_title', 'Add New Tax Group')
            }
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <InputField
                name="code"
                label={ft('code', 'Code')}
                placeholder={ft('code_placeholder', 'TAX-GRP-01')}
            />
            <NameField
                name="name"
                label={ft('name', 'Name')}
                placeholder={ft('name_placeholder', 'Tax group name')}
            />
            <SelectField
                name="tax_category"
                label={ft('tax_category', 'Category')}
                options={taxCategoryOptions}
            />
            <TextareaField
                name="description"
                label={ft('description', 'Description')}
                rows={2}
            />
            <SwitchField name="is_active" label={ft('is_active', 'Active')} />
        </EntityForm>
    );
}

export const TaxGroupFormDialog = memo<TaxGroupFormDialogProps>(
    function TaxGroupFormDialog(props) {
        const formKey = useFormOpenCycleKey(
            props.open,
            props.entity?.ulid ?? 'create',
        );

        return <TaxGroupFormInner key={formKey} {...props} />;
    },
);
