'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import type { BomLineItem, BomProductOption } from '@/types/manufacturing-bom';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useFieldArray, useFormContext, useWatch } from 'react-hook-form';
import type { BomFormData, BomFormLine } from './bom-schemas';

interface BomUnitOption {
    id: number;
    name: string;
}

const productLabel = (item: BomProductOption) => `${item.code} - ${item.name}`;

/** Bahan baku boleh barang apa pun selain jasa (sama dengan `SaveBomRequest`). */
const isComponentProduct = (item: BomProductOption) => item.type !== 'service';

export function emptyBomLine(sequence: number): BomFormLine {
    return {
        raw_material_id: '',
        unit_id: '',
        quantity: '1',
        waste_percentage: '0',
        sequence: String(sequence),
        notes: '',
    };
}

export function bomLineToForm(line: BomLineItem): BomFormLine {
    return {
        raw_material_id: String(line.raw_material_id),
        unit_id: line.unit_id === null ? '' : String(line.unit_id),
        quantity: String(line.quantity),
        waste_percentage: String(line.waste_percentage),
        sequence: String(line.sequence),
        notes: line.notes ?? '',
    };
}

interface BomLinesEditorProps {
    /** Komponen versi yang sedang diedit, untuk label awal AsyncSelect. */
    initialLines: BomLineItem[];
}

/** Editor baris komponen BOM: tambah/hapus baris, bahan baku, jumlah, waste %, satuan, urutan. */
export function BomLinesEditor({
    initialLines,
}: Readonly<BomLinesEditorProps>) {
    const { t } = useTranslation();
    const {
        control,
        setValue,
        formState: { errors },
    } = useFormContext<BomFormData>();
    const { fields, append, remove } = useFieldArray({
        control,
        name: 'lines',
    });
    const watchedLines = useWatch({ control, name: 'lines' });
    // Label satuan per id satuan: memilih bahan baku baru memperbarui tampilan UOM
    // tanpa menampilkan satuan bahan baku sebelumnya.
    const [unitLabels, setUnitLabels] = useState<Record<string, string>>(() => {
        const labels: Record<string, string> = {};
        for (const line of initialLines) {
            if (line.unit_id !== null && line.unit?.name) {
                labels[String(line.unit_id)] = line.unit.name;
            }
        }

        return labels;
    });

    return (
        <section className="space-y-2" data-testid="bom-lines-editor">
            <div className="flex items-center justify-between gap-2">
                <h3 className="text-sm font-semibold">
                    <LabelText
                        label={{
                            key: 'page.boms.form.lines_title',
                            fallback: 'Components',
                        }}
                    />
                </h3>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="max-sm:h-11"
                    onClick={() => append(emptyBomLine(fields.length + 1))}
                >
                    <Plus className="mr-2 h-4 w-4" />
                    {t('page.boms.form.add_line')}
                </Button>
            </div>

            {fields.length === 0 ? (
                <p className="rounded-md border border-dashed p-3 text-sm text-muted-foreground">
                    {t('page.boms.form.lines_empty')}
                </p>
            ) : null}

            {fields.map((field, index) => {
                const initial = initialLines.find(
                    (line) =>
                        String(line.raw_material_id) === field.raw_material_id,
                );
                const watchedUnitId = watchedLines?.[index]?.unit_id ?? '';

                return (
                    <div
                        key={field.id}
                        data-testid="bom-line-row"
                        className="grid grid-cols-2 gap-3 rounded-md border p-3 md:grid-cols-6"
                    >
                        <AsyncSelectField<BomProductOption>
                            name={`lines.${index}.raw_material_id`}
                            url="/api/products"
                            className="col-span-2 md:col-span-3"
                            label={{
                                key: 'page.boms.form.material',
                                fallback: 'Raw Material',
                            }}
                            placeholder={{
                                key: 'page.boms.form.select_material',
                                fallback: 'Select material',
                            }}
                            initialLabel={
                                initial
                                    ? `${initial.raw_material.code} - ${initial.raw_material.name}`
                                    : undefined
                            }
                            labelFn={productLabel}
                            filterItems={isComponentProduct}
                            onItemSelect={(item) => {
                                if (item.unit?.id) {
                                    if (item.unit.name) {
                                        const unitName = item.unit.name;
                                        setUnitLabels((labels) => ({
                                            ...labels,
                                            [String(item.unit?.id)]: unitName,
                                        }));
                                    }
                                    setValue(
                                        `lines.${index}.unit_id`,
                                        String(item.unit.id),
                                        { shouldDirty: true },
                                    );
                                }
                            }}
                        />
                        <AsyncSelectField<BomUnitOption>
                            key={`${field.id}-${watchedUnitId}`}
                            name={`lines.${index}.unit_id`}
                            url="/api/units"
                            className="col-span-2 md:col-span-3"
                            label={{
                                key: 'page.boms.form.unit',
                                fallback: 'Unit',
                            }}
                            placeholder={{
                                key: 'page.boms.form.select_unit',
                                fallback: 'Select unit',
                            }}
                            initialLabel={unitLabels[watchedUnitId]}
                            onItemSelect={(unit) => {
                                setUnitLabels((labels) => ({
                                    ...labels,
                                    [String(unit.id)]: unit.name,
                                }));
                            }}
                        />
                        <InputField
                            name={`lines.${index}.quantity`}
                            inputMode="decimal"
                            className="md:col-span-2"
                            label={{
                                key: 'page.boms.form.quantity',
                                fallback: 'Quantity',
                            }}
                        />
                        <InputField
                            name={`lines.${index}.waste_percentage`}
                            inputMode="decimal"
                            className="md:col-span-2"
                            label={{
                                key: 'page.boms.form.waste',
                                fallback: 'Waste (%)',
                            }}
                        />
                        <InputField
                            name={`lines.${index}.sequence`}
                            inputMode="numeric"
                            className="md:col-span-1"
                            label={{
                                key: 'page.boms.form.sequence',
                                fallback: 'Sequence',
                            }}
                        />
                        <div className="flex items-end justify-end md:col-span-1">
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="max-sm:size-11"
                                aria-label={t('page.boms.form.remove_line', {
                                    number: String(index + 1),
                                })}
                                onClick={() => remove(index)}
                            >
                                <Trash2 className="h-4 w-4" />
                            </Button>
                        </div>
                    </div>
                );
            })}
            {typeof errors.lines?.message === 'string' ? (
                <p className="text-sm text-destructive" role="alert">
                    {t(errors.lines.message)}
                </p>
            ) : null}
        </section>
    );
}
