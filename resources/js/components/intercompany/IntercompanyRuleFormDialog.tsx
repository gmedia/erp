'use client';

import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { useOvertimeFormDialog } from '@/components/hr-overtime/useOvertimeFormDialog';
import { useEntityForm } from '@/hooks/useEntityForm';
import axiosInstance from '@/lib/axios';
import {
    INTERCOMPANY_RULE_ENDPOINT,
    INTERCOMPANY_RULE_QUERY_KEY,
    INTERCOMPANY_RULE_TYPE_OPTIONS,
    type IntercompanyRuleItem,
} from './intercompany-helpers';
import {
    intercompanyRuleFormSchema,
    type IntercompanyRuleFormData,
} from './intercompany-schemas';

interface IntercompanyRuleFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity: IntercompanyRuleItem | null;
}

const getDefaults = (
    entity?: IntercompanyRuleItem | null,
): IntercompanyRuleFormData => ({
    name: entity?.name ?? '',
    rule_type: entity?.rule_type ?? 'receivable_payable',
    source_account_code: entity?.source_account_code ?? '',
    target_account_code: entity?.target_account_code ?? '',
    is_active: entity?.is_active ?? true,
    notes: entity?.notes ?? '',
});

export function IntercompanyRuleFormDialog({
    open,
    onOpenChange,
    entity,
}: Readonly<IntercompanyRuleFormDialogProps>) {
    const form = useEntityForm<IntercompanyRuleFormData, IntercompanyRuleItem>({
        schema: intercompanyRuleFormSchema,
        getDefaults,
        entity,
    });

    const { isEdit, save, shellProps } = useOvertimeFormDialog({
        open,
        onOpenChange,
        entity,
        form,
        getDefaults,
        queryKey: INTERCOMPANY_RULE_QUERY_KEY,
        saveFailedKey: 'page.intercompany.rule.save_failed',
        addTitleKey: 'page.intercompany.rule.add_title',
        editTitleKey: 'page.intercompany.rule.edit_title',
    });

    const handleSave = (values: IntercompanyRuleFormData) => {
        const payload = { ...values, notes: values.notes || null };

        return save(() =>
            isEdit && entity
                ? axiosInstance.put(
                      `${INTERCOMPANY_RULE_ENDPOINT}/${entity.ulid}`,
                      payload,
                  )
                : axiosInstance.post(INTERCOMPANY_RULE_ENDPOINT, payload),
        );
    };

    return (
        <EntityForm form={form} onSubmit={handleSave} {...shellProps}>
            <InputField
                name="name"
                label={{ key: 'page.intercompany.rule.name', fallback: 'Name' }}
            />
            <SelectField
                name="rule_type"
                label={{
                    key: 'page.intercompany.rule.rule_type',
                    fallback: 'Rule type',
                }}
                options={[...INTERCOMPANY_RULE_TYPE_OPTIONS]}
            />
            <div className="grid gap-4 sm:grid-cols-2">
                <InputField
                    name="source_account_code"
                    label={{
                        key: 'page.intercompany.rule.source_account_code',
                        fallback: 'Source account',
                    }}
                />
                <InputField
                    name="target_account_code"
                    label={{
                        key: 'page.intercompany.rule.target_account_code',
                        fallback: 'Target account',
                    }}
                />
            </div>
            <SwitchField
                name="is_active"
                label={{
                    key: 'page.intercompany.rule.is_active',
                    fallback: 'Active',
                }}
            />
            <TextareaField
                name="notes"
                label={{
                    key: 'page.intercompany.rule.notes',
                    fallback: 'Notes',
                }}
            />
        </EntityForm>
    );
}
