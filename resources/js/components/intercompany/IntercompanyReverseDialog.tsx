'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { toDateInputValue } from '@/utils/date-format';
import { useState } from 'react';
import type { IntercompanyTransactionItem } from './intercompany-helpers';
import {
    intercompanyReverseSchema,
    type IntercompanyReverseFormData,
} from './intercompany-schemas';
import type { IntercompanyWorkflow } from './useIntercompanyWorkflow';

interface IntercompanyReverseDialogProps {
    item: IntercompanyTransactionItem | null;
    workflow: IntercompanyWorkflow;
    onClose: () => void;
}

const getDefaults = (): IntercompanyReverseFormData => ({
    reversal_date: toDateInputValue(new Date().toISOString().slice(0, 10)),
    reason: '',
});

/** Pembalikan transaksi terposting: tanggal pembalikan + alasan wajib (kedua jurnal cermin dibalik). */
export function IntercompanyReverseDialog({
    item,
    workflow,
    onClose,
}: Readonly<IntercompanyReverseDialogProps>) {
    const { t } = useTranslation();
    const [submitting, setSubmitting] = useState(false);

    const form = useEntityForm<IntercompanyReverseFormData>({
        schema: intercompanyReverseSchema,
        getDefaults,
        entity: item,
    });

    const handleClose = (next: boolean) => {
        if (!next) {
            form.reset(getDefaults());
            onClose();
        }
    };

    const handleSubmit = async (values: IntercompanyReverseFormData) => {
        if (!item) {
            return;
        }
        setSubmitting(true);
        const ok = await workflow.run('reverse', item, {
            reversal_date: values.reversal_date,
            reason: values.reason,
        });
        setSubmitting(false);
        if (ok) {
            handleClose(false);
        }
    };

    return (
        <EntityForm
            form={form}
            open={item !== null}
            onOpenChange={handleClose}
            title={t('page.intercompany.reverse.title')}
            onSubmit={handleSubmit}
            submitLabel={t('page.intercompany.action.reverse')}
            isLoading={submitting}
            className="sm:max-w-[480px]"
        >
            <DatePickerField
                name="reversal_date"
                label={{
                    key: 'page.intercompany.reverse.date',
                    fallback: 'Reversal date',
                }}
            />
            <TextareaField
                name="reason"
                label={{
                    key: 'page.intercompany.reverse.reason',
                    fallback: 'Reason',
                }}
            />
        </EntityForm>
    );
}
