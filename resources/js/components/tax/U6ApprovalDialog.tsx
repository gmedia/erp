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
import { type ApproveTaxRuleU6FormData } from '@/types/tax';
import { approveTaxRuleU6FormSchema } from '@/utils/schemas';

/**
 * Entitas yang dapat disetujui U6 (konsultan pajak). Field nyata pada
 * `TaxRule` dan `CoretaxExportTemplate`; keduanya memakai kolom yang sama.
 */
export interface U6ApprovableEntity {
    ulid: string;
    consultant_approved_by_name: string | null;
    consultant_license_ref: string | null;
    u6_verification_notes: string | null;
}

export interface U6ApprovalDialogProps<T extends U6ApprovableEntity> {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: T | null;
    onSubmit: (data: ApproveTaxRuleU6FormData) => void;
    isLoading?: boolean;
    /** Prefix kunci terjemahan form (mis. `form_fields.tax_rules`). */
    textPrefix: string;
    /** Judul dialog terjemahan (kunci relatif terhadap `textPrefix`). */
    titleKey?: string;
    titleFallback?: string;
}

// U6 selalu diisi ulang oleh konsultan: form dimulai kosong, bukan dari nilai lama.
const getU6FormDefaults = (): ApproveTaxRuleU6FormData => ({
    consultant_approved_by_name: '',
    consultant_license_ref: '',
    u6_verification_notes: '',
});

function U6ApprovalForm<T extends U6ApprovableEntity>({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
    textPrefix,
    titleKey = 'u6_title',
    titleFallback = 'Approve (U6)',
}: Readonly<U6ApprovalDialogProps<T>>) {
    const { ft, tf } = useTaxFormText(textPrefix);
    const form = useEntityForm<ApproveTaxRuleU6FormData, T>({
        schema: approveTaxRuleU6FormSchema,
        getDefaults: getU6FormDefaults,
        entity,
    });

    return (
        <EntityForm<ApproveTaxRuleU6FormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={tf(titleKey, titleFallback)}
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

function U6ApprovalDialogInner<T extends U6ApprovableEntity>(
    props: Readonly<U6ApprovalDialogProps<T>>,
) {
    const formKey = useFormOpenCycleKey(
        props.open,
        props.entity?.ulid ?? 'none',
    );

    return <U6ApprovalForm<T> key={formKey} {...props} />;
}

export const U6ApprovalDialog = memo(
    U6ApprovalDialogInner,
) as typeof U6ApprovalDialogInner;
