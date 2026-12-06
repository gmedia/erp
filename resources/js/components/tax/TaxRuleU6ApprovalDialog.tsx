'use client';

import { memo } from 'react';

import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import {
    useFormOpenCycleKey,
    useTaxFormText,
} from '@/components/tax/useTaxFormText';
import { useEntityForm } from '@/hooks/useEntityForm';
import { type ApproveTaxRuleU6FormData, type TaxRule } from '@/types/tax';
import { approveTaxRuleU6FormSchema } from '@/utils/schemas';

interface TaxRuleU6ApprovalDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: TaxRule | null;
    onSubmit: (data: ApproveTaxRuleU6FormData) => void;
    isLoading?: boolean;
}

const getU6FormDefaults = (): ApproveTaxRuleU6FormData => ({
    consultant_approved_by_name: '',
    consultant_license_ref: '',
    u6_verification_notes: '',
});

function TaxRuleU6ApprovalForm({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<TaxRuleU6ApprovalDialogProps>) {
    const { ft, tf } = useTaxFormText('form_fields.tax_rules');
    const form = useEntityForm<ApproveTaxRuleU6FormData, TaxRule>({
        schema: approveTaxRuleU6FormSchema,
        getDefaults: getU6FormDefaults,
        entity,
    });

    return (
        <EntityForm<ApproveTaxRuleU6FormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={tf('u6_title', 'Approve tax rule (U6)')}
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <InputField
                name="consultant_approved_by_name"
                label={ft('u6_approver_name', 'Consultant name')}
                placeholder={ft('u6_approver_name_placeholder', 'Full name')}
            />
            <InputField
                name="consultant_license_ref"
                label={ft('u6_license_ref', 'License reference')}
                placeholder={ft(
                    'u6_license_ref_placeholder',
                    'Consultant license number',
                )}
            />
            <TextareaField
                name="u6_verification_notes"
                label={ft('u6_notes', 'Verification notes')}
                rows={3}
            />
        </EntityForm>
    );
}

export const TaxRuleU6ApprovalDialog = memo<TaxRuleU6ApprovalDialogProps>(
    function TaxRuleU6ApprovalDialog(props) {
        const formKey = useFormOpenCycleKey(
            props.open,
            props.entity?.ulid ?? 'none',
        );

        return <TaxRuleU6ApprovalForm key={formKey} {...props} />;
    },
);
