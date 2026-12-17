'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { Plus, Trash } from 'lucide-react';
import { memo, useEffect, useMemo } from 'react';
import { useFieldArray, useForm, type UseFormReturn } from 'react-hook-form';
import * as z from 'zod';

import EntityForm from '@/components/common/EntityForm';
import { HelpHint } from '@/components/common/HelpHint';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { type TranslatableLabel } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { type ReportConfiguration } from '@/types/report-configuration';

const reportSectionSchema = z.object({
    id: z.number().optional(),
    code: z.string().min(1, {
        message: 'validation.report_configuration.section_code_required',
    }),
    name: z.string().min(1, {
        message: 'validation.report_configuration.section_name_required',
    }),
    sort_order: z.coerce.number().int().min(0).default(0),
    section_type: z.enum([
        'header',
        'detail',
        'subtotal',
        'total',
        'separator',
    ]),
    account_type_filter: z.string().optional().nullable(),
    account_sub_type_filter: z.string().optional().nullable(),
    sign_convention: z.enum(['normal', 'reversed']).default('normal'),
    formula: z.string().optional().nullable(),
    is_active: z.boolean().default(true),
    parent_code: z.string().optional().nullable(),
});

const reportConfigurationFormSchema = z.object({
    code: z
        .string()
        .min(1, { message: 'validation.report_configuration.code_required' })
        .max(255),
    name: z
        .string()
        .min(1, { message: 'validation.report_configuration.name_required' })
        .max(255),
    description: z.string().optional().nullable(),
    report_type: z.enum([
        'balance_sheet',
        'income_statement',
        'cash_flow',
        'trial_balance',
        'custom',
    ]),
    is_active: z.boolean().default(true),
    sections: z.array(reportSectionSchema).default([]),
});

type ReportConfigurationFormData = z.infer<
    typeof reportConfigurationFormSchema
>;

interface ReportConfigurationFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: ReportConfiguration | null;
    onSubmit: (data: ReportConfigurationFormData) => void;
    isLoading?: boolean;
}

const flLabel = (key: string, fallback: string): TranslatableLabel => ({
    key: `form_fields.report_configurations.${key}`,
    fallback,
});

const reportTypeOptions = [
    {
        value: 'balance_sheet',
        label: flLabel('report_type_balance_sheet', 'Balance Sheet'),
    },
    {
        value: 'income_statement',
        label: flLabel('report_type_income_statement', 'Income Statement'),
    },
    {
        value: 'cash_flow',
        label: flLabel('report_type_cash_flow', 'Cash Flow'),
    },
    {
        value: 'trial_balance',
        label: flLabel('report_type_trial_balance', 'Trial Balance'),
    },
    { value: 'custom', label: flLabel('report_type_custom', 'Custom') },
];

const sectionTypeOptions = [
    { value: 'header', label: flLabel('section_type_header', 'Header') },
    { value: 'detail', label: flLabel('section_type_detail', 'Detail') },
    {
        value: 'subtotal',
        label: flLabel('section_type_subtotal', 'Subtotal'),
    },
    { value: 'total', label: flLabel('section_type_total', 'Total') },
    {
        value: 'separator',
        label: flLabel('section_type_separator', 'Separator'),
    },
];

const signConventionOptions = [
    { value: 'normal', label: flLabel('sign_normal', 'Normal') },
    { value: 'reversed', label: flLabel('sign_reversed', 'Reversed') },
];

const ORDER_INPUT_CLASS = [
    'text-xs',
    '[appearance:textfield]',
    '[&::-webkit-inner-spin-button]:appearance-none',
    '[&::-webkit-outer-spin-button]:appearance-none',
].join(' ');

const getDefaults = (
    entity?: ReportConfiguration | null,
): ReportConfigurationFormData => {
    if (!entity) {
        return {
            code: '',
            name: '',
            description: '',
            report_type: 'balance_sheet',
            is_active: true,
            sections: [],
        };
    }

    return {
        code: entity.code,
        name: entity.name,
        description: entity.description ?? '',
        report_type: entity.report_type,
        is_active: entity.is_active,
        sections: (entity.sections ?? []).map((section) => ({
            id: section.id,
            code: section.code,
            name: section.name,
            sort_order: section.sort_order ?? 0,
            section_type: section.section_type,
            account_type_filter: section.account_type_filter ?? '',
            account_sub_type_filter: section.account_sub_type_filter ?? '',
            sign_convention: section.sign_convention ?? 'normal',
            formula: section.formula ?? '',
            is_active: section.is_active,
            parent_code: section.parent_code ?? '',
        })),
    };
};

export const ReportConfigurationForm = memo<ReportConfigurationFormProps>(
    function ReportConfigurationForm({
        open,
        onOpenChange,
        entity,
        onSubmit,
        isLoading = false,
    }) {
        const isEdit = !!entity;
        const { t } = useTranslation();
        const fl = (key: string, fallback: string): string => {
            const full = `form_fields.report_configurations.${key}`;
            const translated = t(full);

            return translated === full ? fallback : translated;
        };

        const defaultValues = useMemo(() => getDefaults(entity), [entity]);

        const form = useForm<z.input<typeof reportConfigurationFormSchema>>({
            resolver: zodResolver(reportConfigurationFormSchema),
            defaultValues,
        });

        const { fields, append, remove } = useFieldArray({
            control: form.control,
            name: 'sections',
        });

        useEffect(() => {
            if (open) {
                form.reset(defaultValues);
            }
        }, [open, defaultValues, form]);

        const handleAddSection = () => {
            append({
                code: '',
                name: '',
                sort_order: (fields.length + 1) * 10,
                section_type: 'detail',
                account_type_filter: '',
                account_sub_type_filter: '',
                sign_convention: 'normal',
                formula: '',
                is_active: true,
                parent_code: '',
            });
        };

        return (
            <EntityForm
                form={form as UseFormReturn<ReportConfigurationFormData>}
                open={open}
                onOpenChange={onOpenChange}
                title={
                    isEdit
                        ? fl('edit_title', 'Edit Report Configuration')
                        : fl('add_title', 'Add New Report Configuration')
                }
                onSubmit={onSubmit}
                isLoading={isLoading}
                className="sm:max-w-7xl"
            >
                <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                    <div className="space-y-6 py-2">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <InputField
                                name="code"
                                label={flLabel('code', 'Code')}
                                placeholder={flLabel(
                                    'code_placeholder',
                                    'e.g. balance_sheet',
                                )}
                                required
                            />
                            <InputField
                                name="name"
                                label={flLabel('name', 'Name')}
                                placeholder={flLabel(
                                    'name_placeholder',
                                    'Report name',
                                )}
                                required
                            />
                            <SelectField
                                name="report_type"
                                label={flLabel('report_type', 'Report Type')}
                                options={reportTypeOptions}
                                placeholder={flLabel(
                                    'report_type_placeholder',
                                    'Select report type',
                                )}
                            />
                            <div className="flex items-center space-x-2 pt-6">
                                <Checkbox
                                    id="is_active"
                                    checked={form.watch('is_active')}
                                    onCheckedChange={(v) =>
                                        form.setValue('is_active', !!v)
                                    }
                                />
                                <Label htmlFor="is_active">
                                    {fl('active', 'Active')}
                                </Label>
                            </div>
                            <div className="sm:col-span-2">
                                <InputField
                                    name="description"
                                    label={flLabel(
                                        'description',
                                        'Description',
                                    )}
                                    placeholder={flLabel(
                                        'description_placeholder',
                                        'Optional description',
                                    )}
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <div className="flex items-center justify-between">
                                <h4 className="text-sm font-semibold">
                                    {fl('sections', 'Sections')}
                                </h4>
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={handleAddSection}
                                >
                                    <Plus className="h-4 w-4" />{' '}
                                    {fl('add_section', 'Add Section')}
                                </Button>
                            </div>

                            <div className="min-w-0 overflow-x-auto rounded-md border">
                                {/* Column widths sum to min-w-[1204px]; keep Name/Formula wide enough
                                    for their inputs to stay usable under Chromium content-box clientWidth. */}
                                <Table className="w-full min-w-[1204px] table-fixed">
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead className="w-[60px] text-xs leading-tight whitespace-normal">
                                                {fl('column_order', 'Order')}
                                            </TableHead>
                                            <TableHead className="w-[216px] text-xs leading-tight whitespace-normal">
                                                {fl('column_code', 'Code')}
                                            </TableHead>
                                            <TableHead className="w-[200px] text-xs leading-tight whitespace-normal">
                                                {fl('column_name', 'Name')}
                                            </TableHead>
                                            <TableHead className="w-[100px] text-xs leading-tight whitespace-normal">
                                                <span className="inline-flex items-center gap-1">
                                                    {fl('column_type', 'Type')}
                                                    <HelpHint term="report_config.section_type" />
                                                </span>
                                            </TableHead>
                                            <TableHead className="w-[86px] text-xs leading-tight whitespace-normal">
                                                {fl(
                                                    'column_account_type',
                                                    'Account Type',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[92px] text-xs leading-tight whitespace-normal">
                                                {fl(
                                                    'column_sub_type',
                                                    'Sub Type',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[92px] text-xs leading-tight whitespace-normal">
                                                <span className="inline-flex items-center gap-1">
                                                    {fl('column_sign', 'Sign')}
                                                    <HelpHint term="report_config.sign" />
                                                </span>
                                            </TableHead>
                                            <TableHead className="w-[228px] text-xs leading-tight whitespace-normal">
                                                <span className="inline-flex items-center gap-1">
                                                    {fl(
                                                        'column_formula',
                                                        'Formula',
                                                    )}
                                                    <HelpHint term="report_config.formula" />
                                                </span>
                                            </TableHead>
                                            <TableHead className="w-[86px] text-xs leading-tight whitespace-normal">
                                                <span className="inline-flex items-center gap-1">
                                                    {fl(
                                                        'column_parent_code',
                                                        'Parent Code',
                                                    )}
                                                    <HelpHint term="report_config.parent_code" />
                                                </span>
                                            </TableHead>
                                            <TableHead className="w-[44px] text-xs leading-tight whitespace-normal">
                                                <span className="sr-only">
                                                    {fl(
                                                        'column_action',
                                                        'Action',
                                                    )}
                                                </span>
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {fields.length === 0 ? (
                                            <TableRow>
                                                <TableCell
                                                    colSpan={10}
                                                    className="text-center text-muted-foreground"
                                                >
                                                    {fl(
                                                        'no_sections',
                                                        'No sections defined. Click "Add Section" to start.',
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ) : (
                                            fields.map((field, index) => (
                                                <TableRow key={field.id}>
                                                    <TableCell>
                                                        <Input
                                                            type="number"
                                                            className={
                                                                ORDER_INPUT_CLASS
                                                            }
                                                            {...form.register(
                                                                `sections.${index}.sort_order`,
                                                                {
                                                                    valueAsNumber: true,
                                                                },
                                                            )}
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            className="text-xs"
                                                            {...form.register(
                                                                `sections.${index}.code`,
                                                            )}
                                                            title={
                                                                form.watch(
                                                                    `sections.${index}.code`,
                                                                ) || undefined
                                                            }
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            className="text-xs"
                                                            {...form.register(
                                                                `sections.${index}.name`,
                                                            )}
                                                            title={
                                                                form.watch(
                                                                    `sections.${index}.name`,
                                                                ) || undefined
                                                            }
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <SelectField
                                                            name={`sections.${index}.section_type`}
                                                            options={
                                                                sectionTypeOptions
                                                            }
                                                            triggerClassName="pl-1.5 pr-1 text-xs"
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            className="text-xs"
                                                            {...form.register(
                                                                `sections.${index}.account_type_filter`,
                                                            )}
                                                            placeholder={fl(
                                                                'account_type_placeholder',
                                                                'asset',
                                                            )}
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            className="text-xs"
                                                            {...form.register(
                                                                `sections.${index}.account_sub_type_filter`,
                                                            )}
                                                            placeholder={fl(
                                                                'sub_type_placeholder',
                                                                'current_asset',
                                                            )}
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <SelectField
                                                            name={`sections.${index}.sign_convention`}
                                                            options={
                                                                signConventionOptions
                                                            }
                                                            triggerClassName="pl-1.5 pr-1 text-xs"
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            className="text-xs"
                                                            {...form.register(
                                                                `sections.${index}.formula`,
                                                            )}
                                                            placeholder={fl(
                                                                'formula_placeholder',
                                                                '{revenue} - {expense}',
                                                            )}
                                                            title={
                                                                form.watch(
                                                                    `sections.${index}.formula`,
                                                                ) || undefined
                                                            }
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            className="text-xs"
                                                            {...form.register(
                                                                `sections.${index}.parent_code`,
                                                            )}
                                                            title={
                                                                form.watch(
                                                                    `sections.${index}.parent_code`,
                                                                ) || undefined
                                                            }
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={() =>
                                                                remove(index)
                                                            }
                                                        >
                                                            <Trash className="h-4 w-4 text-destructive-foreground" />
                                                        </Button>
                                                    </TableCell>
                                                </TableRow>
                                            ))
                                        )}
                                    </TableBody>
                                </Table>
                            </div>
                        </div>
                    </div>
                </div>
            </EntityForm>
        );
    },
);
