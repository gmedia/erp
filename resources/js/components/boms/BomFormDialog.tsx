'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import { type ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import type { BomItem, BomProductOption } from '@/types/manufacturing-bom';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { memo, useMemo, useState } from 'react';
import { useFormContext } from 'react-hook-form';
import { toast } from 'sonner';
import { BomLinesEditor, bomLineToForm, emptyBomLine } from './BomLinesEditor';
import {
    BOM_API_ENDPOINT,
    BOM_QUERY_KEY,
    findLatestDraft,
} from './bom-helpers';
import {
    BOM_ATTACHMENT_ACCEPT,
    BOM_ATTACHMENT_PURPOSE,
    createBomFormSchema,
    type BomFormData,
} from './bom-schemas';

interface BomFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** null = tambah; nilai = ubah header + versi draft terbaru. */
    entity: BomItem | null;
}

const FINISHED_TYPES = new Set(['finished_good', 'work_in_progress']);
const isFinishedProduct = (item: BomProductOption) =>
    FINISHED_TYPES.has(item.type);
const productLabel = (item: BomProductOption) => `${item.code} - ${item.name}`;

function getDefaults(entity?: BomItem | null): BomFormData {
    const draft = entity ? findLatestDraft(entity) : null;

    return {
        finished_product_id: entity ? String(entity.finished_product_id) : '',
        code: entity?.code ?? '',
        name: entity?.name ?? '',
        description: entity?.description ?? '',
        branch_id: entity?.branch ? String(entity.branch.id) : '',
        standard_batch_size: draft?.standard_batch_size
            ? String(draft.standard_batch_size)
            : '1',
        standard_overhead_cost: draft?.standard_overhead_cost
            ? String(draft.standard_overhead_cost)
            : '0',
        effective_from: draft?.effective_from ?? '',
        effective_to: draft?.effective_to ?? '',
        notes: draft?.notes ?? '',
        attachment_upload_id: '',
        lines: draft
            ? draft.lines.map(bomLineToForm)
            : entity
              ? []
              : [emptyBomLine(1)],
    };
}

function buildPayload(
    values: BomFormData,
    entity: BomItem | null,
    draftUlid: string | null,
) {
    const header = {
        code: values.code.trim(),
        name: values.name.trim(),
        description: values.description.trim() || null,
        ...(values.branch_id ? { branch_id: Number(values.branch_id) } : {}),
    };

    if (entity && draftUlid === null) {
        return header;
    }

    const version = {
        standard_batch_size: values.standard_batch_size,
        standard_overhead_cost: values.standard_overhead_cost,
        effective_from: values.effective_from || null,
        effective_to: values.effective_to || null,
        notes: values.notes.trim() || null,
        ...(values.attachment_upload_id
            ? { attachment_upload_id: values.attachment_upload_id }
            : {}),
        lines: values.lines.map((line) => ({
            raw_material_id: Number(line.raw_material_id),
            quantity: line.quantity,
            waste_percentage: line.waste_percentage,
            sequence: Number(line.sequence),
            notes: line.notes.trim() || null,
            ...(line.unit_id ? { unit_id: Number(line.unit_id) } : {}),
        })),
    };

    return entity
        ? { ...header, ...version, version_ulid: draftUlid }
        : {
              ...header,
              ...version,
              finished_product_id: Number(values.finished_product_id),
          };
}

function BomAttachmentField({
    hasExisting,
}: Readonly<{ hasExisting: boolean }>) {
    const { t } = useTranslation();
    const { setValue } = useFormContext<BomFormData>();
    const [result, setResult] = useState<ChunkedUploadResult | null>(null);

    return (
        <div className="space-y-2">
            <div className="text-sm leading-none font-medium">
                {t('page.boms.form.attachment')}
            </div>
            {hasExisting && result === null ? (
                <p className="text-sm text-muted-foreground">
                    {t('page.boms.form.attachment_current')}
                </p>
            ) : null}
            <ChunkedFileInput
                id="bom-attachment"
                purpose={BOM_ATTACHMENT_PURPOSE}
                maxMb={10}
                accept={BOM_ATTACHMENT_ACCEPT}
                value={result}
                hint={t('page.boms.form.attachment_hint')}
                onChange={(next) => {
                    setResult(next);
                    setValue('attachment_upload_id', next?.uploadId ?? '', {
                        shouldDirty: true,
                    });
                }}
            />
        </div>
    );
}

function BomFormInner({
    open,
    onOpenChange,
    entity,
}: Readonly<BomFormDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [saving, setSaving] = useState(false);
    const [apiError, setApiError] = useState<string | null>(null);

    const isEdit = entity !== null;
    const draft = entity ? findLatestDraft(entity) : null;
    const editsVersion = !isEdit || draft !== null;
    const canPickBranch = can('view_all_branches');

    const schema = useMemo(
        () => createBomFormSchema({ isEdit, requireLines: editsVersion }),
        [isEdit, editsVersion],
    );
    const form = useEntityForm<BomFormData, BomItem>({
        schema,
        getDefaults,
        entity,
    });

    const handleSave = async (values: BomFormData) => {
        setSaving(true);
        setApiError(null);
        const payload = buildPayload(values, entity, draft?.ulid ?? null);

        try {
            await (entity
                ? axiosInstance.put(
                      `${BOM_API_ENDPOINT}/${entity.ulid}`,
                      payload,
                  )
                : axiosInstance.post(BOM_API_ENDPOINT, payload));
            await queryClient.invalidateQueries({ queryKey: BOM_QUERY_KEY });
            toast.success(
                t(
                    isEdit
                        ? 'page.boms.toast.updated'
                        : 'page.boms.toast.created',
                ),
            );
            onOpenChange(false);
        } catch (error: unknown) {
            // Siklus/kedalaman/duplikat dari API ditampilkan inline di dalam dialog.
            setApiError(parseApiError(error).message);
            for (const [field, message] of Object.entries(
                mapFirstValidationErrors(error),
            )) {
                form.setError(field as keyof BomFormData, { message });
            }
        } finally {
            setSaving(false);
        }
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t(
                isEdit
                    ? 'page.boms.form.edit_title'
                    : 'page.boms.form.add_title',
            )}
            submitLabel={t(isEdit ? 'common.update' : 'common.create')}
            isLoading={saving}
            onSubmit={handleSave}
            className="sm:max-w-[820px]"
        >
            {apiError ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="bom-form-error"
                >
                    <AlertDescription>{apiError}</AlertDescription>
                </Alert>
            ) : null}

            <AsyncSelectField<BomProductOption>
                name="finished_product_id"
                url="/api/products"
                disabled={isEdit}
                initialLabel={
                    entity
                        ? `${entity.finished_product.code} - ${entity.finished_product.name}`
                        : undefined
                }
                label={{
                    key: 'page.boms.form.finished_product',
                    fallback: 'Finished Product',
                }}
                placeholder={{
                    key: 'page.boms.form.select_product',
                    fallback: 'Select finished product',
                }}
                labelFn={productLabel}
                filterItems={isFinishedProduct}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <InputField
                    name="code"
                    label={{
                        key: 'page.boms.column.code',
                        fallback: 'BOM Code',
                    }}
                />
                <InputField
                    name="name"
                    label={{ key: 'page.boms.form.name', fallback: 'BOM Name' }}
                />
            </div>
            {canPickBranch ? (
                <AsyncSelectField
                    name="branch_id"
                    url="/api/branches"
                    initialLabel={entity?.branch?.name}
                    label={{
                        key: 'page.boms.column.branch',
                        fallback: 'Branch',
                    }}
                    placeholder={{
                        key: 'page.boms.shared_branch',
                        fallback: 'All branches',
                    }}
                />
            ) : null}
            <TextareaField
                name="description"
                label={{
                    key: 'page.boms.form.description',
                    fallback: 'Description',
                }}
            />

            {editsVersion ? (
                <>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <InputField
                            name="standard_batch_size"
                            inputMode="decimal"
                            label={{
                                key: 'page.boms.form.batch_size',
                                fallback: 'Standard Batch Size',
                            }}
                        />
                        <InputField
                            name="standard_overhead_cost"
                            inputMode="decimal"
                            label={{
                                key: 'page.boms.form.overhead',
                                fallback: 'Standard Overhead Cost',
                            }}
                        />
                        <DatePickerField
                            name="effective_from"
                            label={{
                                key: 'page.boms.form.effective_from',
                                fallback: 'Effective From',
                            }}
                        />
                        <DatePickerField
                            name="effective_to"
                            label={{
                                key: 'page.boms.form.effective_to',
                                fallback: 'Effective To',
                            }}
                        />
                    </div>
                    <TextareaField
                        name="notes"
                        label={{
                            key: 'page.boms.form.notes',
                            fallback: 'Version Notes',
                        }}
                    />
                    <BomAttachmentField
                        hasExisting={draft?.has_attachment ?? false}
                    />
                    <BomLinesEditor initialLines={draft?.lines ?? []} />
                </>
            ) : (
                <Alert>
                    <AlertDescription>
                        {t('page.boms.form.no_draft_hint')}
                    </AlertDescription>
                </Alert>
            )}
        </EntityForm>
    );
}

/** Dialog tambah/ubah BOM; dipasang ulang tiap dibuka agar state dan galat inline bersih. */
export const BomFormDialog = memo<BomFormDialogProps>(
    function BomFormDialog(props) {
        return (
            <BomFormInner
                key={props.open ? (props.entity?.ulid ?? 'create') : 'closed'}
                {...props}
            />
        );
    },
);
