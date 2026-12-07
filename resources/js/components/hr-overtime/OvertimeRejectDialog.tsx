'use client';

import EntityForm from '@/components/common/EntityForm';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useState } from 'react';
import type { OvertimeRequestItem } from './hr-overtime-helpers';
import {
    overtimeRejectSchema,
    type OvertimeRejectFormData,
} from './hr-overtime-schemas';
import { useOvertimeWorkflow } from './useOvertimeWorkflow';

interface OvertimeRejectDialogProps {
    item: OvertimeRequestItem | null;
    onClose: () => void;
}

const getDefaults = (): OvertimeRejectFormData => ({ reason: '' });

export function OvertimeRejectDialog({
    item,
    onClose,
}: Readonly<OvertimeRejectDialogProps>) {
    const { t } = useTranslation();
    const workflow = useOvertimeWorkflow();
    const [submitting, setSubmitting] = useState(false);

    const form = useEntityForm<OvertimeRejectFormData>({
        schema: overtimeRejectSchema,
        getDefaults,
    });

    const handleClose = (next: boolean) => {
        if (!next) {
            form.reset(getDefaults());
            onClose();
        }
    };

    const handleSubmit = async (values: OvertimeRejectFormData) => {
        if (!item) {
            return;
        }
        setSubmitting(true);
        const ok = await workflow.run('reject', item, {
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
            title={t('page.hr_overtime.reject.title')}
            onSubmit={handleSubmit}
            submitLabel={t('page.hr_overtime.action.reject')}
            isLoading={submitting}
            className="sm:max-w-[480px]"
        >
            <TextareaField
                name="reason"
                label={{
                    key: 'page.hr_overtime.reject.reason',
                    fallback: 'Rejection reason',
                }}
            />
        </EntityForm>
    );
}
