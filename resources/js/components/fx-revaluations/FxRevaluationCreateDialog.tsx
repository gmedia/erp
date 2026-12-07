'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { TextareaField } from '@/components/common/TextareaField';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import {
    fxRevaluationFormSchema,
    type FxRevaluationFormData,
} from '@/utils/schemas';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useWatch } from 'react-hook-form';
import type { FxRevaluationLine } from './FxRevaluationColumns';
import { FxRevaluationLinesTable } from './FxRevaluationLinesTable';
import { FxRevaluationSummary } from './FxRevaluationSummary';

interface PreviewResult {
    lines: FxRevaluationLine[];
    total_unrealized_gain: string;
    total_unrealized_loss: string;
    net_unrealized_fx: string;
}

interface FxRevaluationCreateDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

const getDefaults = (): FxRevaluationFormData => ({
    revaluation_date: '',
    branch_id: '',
    auto_reverse: false,
    reverse_date: '',
    notes: '',
});

const toPayload = (
    values: FxRevaluationFormData,
    forcedBranchId: number | null,
) => ({
    revaluation_date: values.revaluation_date,
    branch_id:
        forcedBranchId ?? (values.branch_id ? Number(values.branch_id) : null),
    auto_reverse: values.auto_reverse,
    reverse_date: values.auto_reverse ? values.reverse_date || null : null,
    notes: values.notes || null,
});

export function FxRevaluationCreateDialog({
    open,
    onOpenChange,
}: Readonly<FxRevaluationCreateDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { employee } = useAuth();
    const queryClient = useQueryClient();
    const [preview, setPreview] = useState<PreviewResult | null>(null);
    const [previewing, setPreviewing] = useState(false);
    const [saving, setSaving] = useState(false);

    const canPickGlobal = can('view_all_branches');
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;
    const lockedBranchId =
        !canPickGlobal && ownBranchId !== null ? ownBranchId : null;
    const defaultBranchId =
        lockedBranchId !== null ? String(lockedBranchId) : '';

    const form = useEntityForm<FxRevaluationFormData>({
        schema: fxRevaluationFormSchema,
        getDefaults,
    });

    const autoReverse = useWatch({
        control: form.control,
        name: 'auto_reverse',
    });
    const revaluationDate = useWatch({
        control: form.control,
        name: 'revaluation_date',
    });
    const branchId = useWatch({ control: form.control, name: 'branch_id' });
    const reverseDate = useWatch({
        control: form.control,
        name: 'reverse_date',
    });

    useEffect(() => {
        setPreview(null);
    }, [revaluationDate, branchId, reverseDate]);

    useEffect(() => {
        if (open && lockedBranchId !== null) {
            form.setValue('branch_id', String(lockedBranchId));
        }
    }, [open, lockedBranchId, form]);

    const handleClose = (next: boolean) => {
        if (!next) {
            setPreview(null);
            form.reset({ ...getDefaults(), branch_id: defaultBranchId });
        }
        onOpenChange(next);
    };

    const handlePreview = async () => {
        const valid = await form.trigger();
        if (!valid) {
            return;
        }
        setPreviewing(true);
        try {
            const response = await axiosInstance.post<{ data: PreviewResult }>(
                '/api/fx-revaluations/preview',
                toPayload(form.getValues(), lockedBranchId),
            );
            setPreview(response.data.data);
        } catch (error: unknown) {
            setPreview(null);
            handleApiError(error, t('fx.revaluation.preview_failed'));
        } finally {
            setPreviewing(false);
        }
    };

    const handleSaveDraft = async (values: FxRevaluationFormData) => {
        setSaving(true);
        try {
            await axiosInstance.post(
                '/api/fx-revaluations',
                toPayload(values, lockedBranchId),
            );
            await queryClient.invalidateQueries({
                queryKey: ['fx-revaluations'],
            });
            handleClose(false);
        } catch (error: unknown) {
            handleApiError(error, t('fx.revaluation.save_failed'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={handleClose}
            title={t('fx.revaluation.create_title')}
            onSubmit={handleSaveDraft}
            submitLabel={t('fx.revaluation.save_draft')}
            isLoading={previewing || saving}
            submitDisabled={!preview}
            className="sm:max-w-[720px]"
        >
            <DatePickerField
                name="revaluation_date"
                label={{
                    key: 'fx.column.revaluation_date',
                    fallback: 'Revaluation Date',
                }}
            />
            {canPickGlobal ? (
                <AsyncSelectField
                    name="branch_id"
                    url="/api/branches"
                    label={{ key: 'fx.form.branch', fallback: 'Branch' }}
                    placeholder={{
                        key: 'fx.form.branch_global',
                        fallback: 'Global (all branches)',
                    }}
                />
            ) : (
                <p className="text-sm text-muted-foreground">
                    <LabelText
                        label={{
                            key: 'fx.revaluation.own_branch',
                            fallback: 'Your branch',
                        }}
                    />
                </p>
            )}
            <div className="flex items-center gap-2">
                <Checkbox
                    id="fx-auto-reverse"
                    checked={autoReverse}
                    onCheckedChange={(checked) => {
                        form.setValue('auto_reverse', checked === true, {
                            shouldValidate: true,
                        });
                        setPreview(null);
                    }}
                />
                <Label htmlFor="fx-auto-reverse">
                    <LabelText
                        label={{
                            key: 'fx.revaluation.auto_reverse',
                            fallback: 'Auto-reverse the journal',
                        }}
                    />
                </Label>
            </div>
            {autoReverse && (
                <DatePickerField
                    name="reverse_date"
                    label={{
                        key: 'fx.revaluation.reverse_date',
                        fallback: 'Reverse Date (after revaluation date)',
                    }}
                />
            )}
            <TextareaField
                name="notes"
                label={{ key: 'fx.form.notes', fallback: 'Notes' }}
            />

            <Button
                type="button"
                variant="outline"
                onClick={handlePreview}
                disabled={previewing || saving}
                className="w-full sm:w-auto"
            >
                <LabelText
                    label={{
                        key: 'fx.revaluation.preview',
                        fallback: 'Preview',
                    }}
                />
            </Button>

            {preview && (
                <div
                    className="grid gap-2"
                    data-testid="fx-revaluation-preview"
                >
                    <FxRevaluationLinesTable lines={preview.lines} />
                    <FxRevaluationSummary
                        totalUnrealizedGain={preview.total_unrealized_gain}
                        totalUnrealizedLoss={preview.total_unrealized_loss}
                        netUnrealizedFx={preview.net_unrealized_fx}
                    />
                </div>
            )}
        </EntityForm>
    );
}
