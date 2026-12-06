'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { Button } from '@/components/ui/button';
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
} from '@/components/ui/form';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import {
    documentSequenceFormSchema,
    type DocumentSequenceFormData,
} from '@/utils/schemas';
import { useMutation } from '@tanstack/react-query';
import { toast } from 'sonner';
import { type DocumentSequence } from './DocumentSequenceColumns';

interface DocumentSequenceDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: DocumentSequence | null;
    onSubmit: (data: DocumentSequenceFormData) => void;
    isLoading?: boolean;
}

const getDefaults = (
    entity?: DocumentSequence | null,
): DocumentSequenceFormData => ({
    document_type: entity?.document_type ?? '',
    prefix: entity?.prefix ?? '',
    format_pattern: entity?.format_pattern ?? '{PREFIX}-{YYYY}-{SEQ}',
    reset_policy: entity?.reset_policy ?? 'yearly',
    padding: entity ? String(entity.padding) : '6',
    branch_id: entity?.branch ? String(entity.branch.id) : '',
    is_active: entity?.is_active ?? true,
});

const RESET_POLICY_OPTIONS = [
    {
        value: 'yearly',
        label: {
            key: 'form_fields.document_sequences.reset_yearly',
            fallback: 'Yearly',
        },
    },
    {
        value: 'monthly',
        label: {
            key: 'form_fields.document_sequences.reset_monthly',
            fallback: 'Monthly',
        },
    },
    {
        value: 'never',
        label: {
            key: 'form_fields.document_sequences.reset_never',
            fallback: 'Never',
        },
    },
];

/**
 * Dialog definisi nomor dokumen. Pratinjau memanggil POST /api/document-sequences/preview
 * tanpa menyimpan atau menaikkan penghitung.
 */
export function DocumentSequenceDialog({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<DocumentSequenceDialogProps>) {
    const { t } = useTranslation();
    const tf = (key: string, fallback: string) => {
        const translated = t(`form_fields.document_sequences.${key}`);
        return translated === `form_fields.document_sequences.${key}`
            ? fallback
            : translated;
    };
    const form = useEntityForm<DocumentSequenceFormData, DocumentSequence>({
        schema: documentSequenceFormSchema,
        getDefaults,
        entity,
    });

    const previewMutation = useMutation({
        mutationFn: async (values: DocumentSequenceFormData) => {
            const response = await axios.post(
                '/api/document-sequences/preview',
                {
                    document_type: values.document_type,
                    branch_id: values.branch_id || null,
                    date: new Date().toISOString().slice(0, 10),
                },
            );
            return response.data as { number: string };
        },
        onSuccess: (data) => {
            toast.success(`${tf('preview_result', 'Preview')}: ${data.number}`);
        },
        onError: (error) => {
            toast.error(
                handleApiError(error, tf('preview', 'Preview number')).message,
            );
        },
    });

    const handlePreview = () => {
        void form.trigger(['document_type']).then((valid) => {
            if (valid) {
                previewMutation.mutate(form.getValues());
            }
        });
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                entity
                    ? tf('edit_title', 'Edit Document Sequence')
                    : tf('add_title', 'Add New Document Sequence')
            }
            onSubmit={onSubmit}
            isLoading={isLoading}
            className="sm:max-w-[600px]"
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <InputField
                    name="document_type"
                    label={{
                        key: 'form_fields.document_sequences.document_type',
                        fallback: 'Document Type',
                    }}
                />
                <InputField
                    name="prefix"
                    label={{
                        key: 'form_fields.document_sequences.prefix',
                        fallback: 'Prefix',
                    }}
                />
            </div>
            <InputField
                name="format_pattern"
                label={{
                    key: 'form_fields.document_sequences.format_pattern',
                    fallback: 'Number Format',
                }}
                hint={tf(
                    'format_hint',
                    'Must contain {SEQ}. Placeholders: {PREFIX}, {YYYY}, {MM}, {SEQ}.',
                )}
            />
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <SelectField
                    name="reset_policy"
                    label={{
                        key: 'form_fields.document_sequences.reset_policy',
                        fallback: 'Reset Policy',
                    }}
                    options={RESET_POLICY_OPTIONS}
                />
                <InputField
                    name="padding"
                    type="number"
                    label={{
                        key: 'form_fields.document_sequences.padding',
                        fallback: 'Padding',
                    }}
                />
            </div>
            <AsyncSelectField
                name="branch_id"
                label={{
                    key: 'form_fields.document_sequences.branch',
                    fallback: 'Branch',
                }}
                url="/api/branches"
                placeholder={{
                    key: 'form_fields.document_sequences.all_branches',
                    fallback: 'All branches',
                }}
            />
            <FormField
                name="is_active"
                render={({ field }) => (
                    <FormItem className="flex items-center justify-between gap-3 rounded-md border p-3">
                        <FormLabel>{tf('is_active', 'Active')}</FormLabel>
                        <FormControl>
                            <Switch
                                checked={field.value}
                                onCheckedChange={field.onChange}
                            />
                        </FormControl>
                    </FormItem>
                )}
            />
            {entity ? (
                <div className="flex items-center justify-between gap-3 rounded-md border bg-muted/40 p-3">
                    <div className="min-w-0 text-sm">
                        <div className="font-medium">
                            {tf('preview_title', 'Number Preview')}
                        </div>
                        <div className="text-xs text-muted-foreground">
                            {tf('preview_hint', 'Does not consume a number.')}
                        </div>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={handlePreview}
                        disabled={previewMutation.isPending}
                    >
                        {tf('preview_button', 'Preview Number')}
                    </Button>
                </div>
            ) : (
                <p className="text-xs text-muted-foreground">
                    {tf(
                        'preview_after_save',
                        'Save the definition first to preview its number.',
                    )}
                </p>
            )}
        </EntityForm>
    );
}
