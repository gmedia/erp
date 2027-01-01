'use client';

import { memo, useEffect, useState } from 'react';
import { useFormContext } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import SelectField, { type Option } from '@/components/common/SelectField';
import { TranslatedText } from '@/components/common/TranslatedText';
import { evaluateCoretaxBatchGate } from '@/components/coretax/coretaxBatchGate';
import {
    taxPeriodMonthOptions,
    taxPeriodYearOptions,
} from '@/components/tax/taxPeriodOptions';
import {
    useFormOpenCycleKey,
    useTaxFormText,
} from '@/components/tax/useTaxFormText';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
} from '@/components/ui/form';
import { Switch } from '@/components/ui/switch';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import {
    CORETAX_EXPORT_TYPES,
    type CoretaxExportBatchFormData,
    type CoretaxExportTemplate,
    type CoretaxExportType,
} from '@/types/tax';
import { coretaxExportBatchFormSchema } from '@/utils/schemas';

interface CoretaxBatchCreateDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSubmit: (data: CoretaxExportBatchFormData) => void;
    isLoading?: boolean;
}

const FORM_PREFIX = 'form_fields.coretax_export_batches';

const EXPORT_TYPE_LABELS: Record<CoretaxExportType, Option['label']> = {
    vat_output_xml: {
        key: 'coretax_exports.type_vat_output_xml',
        fallback: 'VAT output (XML)',
    },
    vat_input_csv: {
        key: 'coretax_exports.type_vat_input_csv',
        fallback: 'VAT input (CSV)',
    },
    nota_retur_xml: {
        key: 'coretax_exports.type_nota_retur_xml',
        fallback: 'Input tax invoice return (XML)',
    },
    vat_digunggung_xml: {
        key: 'coretax_exports.type_vat_digunggung_xml',
        fallback: 'Retail VAT digunggung (XML)',
    },
    vat_digunggung_csv: {
        key: 'coretax_exports.type_vat_digunggung_csv',
        fallback: 'Retail VAT digunggung (CSV)',
    },
    withholding_bupot_xml: {
        key: 'coretax_exports.type_withholding_bupot_xml',
        fallback: 'Withholding slip (XML)',
    },
    withholding_bupot_csv: {
        key: 'coretax_exports.type_withholding_bupot_csv',
        fallback: 'Withholding slip (CSV)',
    },
    bupot_21_bulanan_xml: {
        key: 'coretax_exports.type_bupot_21_bulanan_xml',
        fallback: 'Employee income tax PPh 21 monthly (XML)',
    },
    bupot_21_bulanan_csv: {
        key: 'coretax_exports.type_bupot_21_bulanan_csv',
        fallback: 'Employee income tax PPh 21 monthly (CSV)',
    },
    bupot_21_a1_xml: {
        key: 'coretax_exports.type_bupot_21_a1_xml',
        fallback: 'Employee income tax 1721-A1 annual (XML)',
    },
};

const EXPORT_TYPE_OPTIONS: Option[] = CORETAX_EXPORT_TYPES.map((value) => ({
    value,
    label: EXPORT_TYPE_LABELS[value],
}));

const PAYROLL_EXPORT_TYPES: readonly string[] = [
    'bupot_21_bulanan_xml',
    'bupot_21_bulanan_csv',
    'bupot_21_a1_xml',
];

const NON_PAYROLL_EXPORT_TYPE_OPTIONS: Option[] = EXPORT_TYPE_OPTIONS.filter(
    (option) => !PAYROLL_EXPORT_TYPES.includes(option.value),
);

const PERIOD_MONTH_OPTIONS: Option[] = taxPeriodMonthOptions();
const PERIOD_YEAR_OPTIONS: Option[] = taxPeriodYearOptions(
    new Date().getFullYear(),
);

const emptyForm = (): CoretaxExportBatchFormData => ({
    branch_id: '',
    export_type: '',
    coretax_export_template_id: '',
    tax_period_month: '',
    tax_period_year: '',
    is_simulation: true,
});

function templateUrl(exportType: string): string {
    const query = new URLSearchParams({ export_type: exportType });

    return `/api/coretax-export-templates?${query.toString()}`;
}

interface CoretaxBatchFormFieldsProps {
    template: CoretaxExportTemplate | null;
    onTemplateChange: (template: CoretaxExportTemplate | null) => void;
}

function CoretaxBatchFormFields({
    template,
    onTemplateChange,
}: Readonly<CoretaxBatchFormFieldsProps>) {
    const { ft } = useTaxFormText(FORM_PREFIX);
    const { can } = usePermissions();
    // Cermin CoretaxPayrollAccessGate::REQUIRED_PERMISSIONS (backend tetap penegak 403).
    const canExportPayroll =
        can('hr_payroll.export_coretax') && can('hr_payroll.view_sensitive');
    const exportTypeOptions = canExportPayroll
        ? EXPORT_TYPE_OPTIONS
        : NON_PAYROLL_EXPORT_TYPE_OPTIONS;
    const { watch, setValue } = useFormContext<CoretaxExportBatchFormData>();
    const exportType = watch('export_type');
    const gate = evaluateCoretaxBatchGate(template);

    useEffect(() => {
        setValue('coretax_export_template_id', '', { shouldDirty: true });
        onTemplateChange(null);
    }, [exportType, setValue, onTemplateChange]);

    useEffect(() => {
        if (gate.forceSimulation) {
            setValue('is_simulation', true, { shouldDirty: true });
        }
    }, [gate.forceSimulation, setValue]);

    return (
        <>
            <AsyncSelectField<{ id: number } & Record<string, string | number>>
                name="branch_id"
                label={ft('branch', 'Branch')}
                url="/api/branches"
                placeholder={ft('branch_placeholder', 'Select a branch')}
                labelFn={(item) => String(item.name ?? item.id)}
            />
            <SelectField
                name="export_type"
                label={ft('export_type', 'Export type')}
                options={exportTypeOptions}
            />
            <AsyncSelectField<CoretaxExportTemplate>
                key={exportType}
                name="coretax_export_template_id"
                label={ft('template', 'Export template')}
                url={templateUrl(exportType)}
                placeholder={ft('template_placeholder', 'Select a template')}
                labelFn={(item) => String(item.name ?? item.code ?? item.id)}
                onItemSelect={onTemplateChange}
                disabled={!exportType}
            />
            {gate.requiresU6Warning && (
                <Alert variant="destructive">
                    <AlertTitle>
                        <TranslatedText
                            k="coretax_exports.u6_gate_title"
                            fallback="Template not approved (U6)"
                        />
                    </AlertTitle>
                    <AlertDescription>
                        <TranslatedText
                            k="coretax_exports.u6_gate_description"
                            fallback="This template has no U6 consultant approval. Only simulation batches can be created."
                        />
                    </AlertDescription>
                </Alert>
            )}
            <SelectField
                name="tax_period_month"
                label={ft('tax_period_month', 'Tax period month')}
                options={PERIOD_MONTH_OPTIONS}
            />
            <SelectField
                name="tax_period_year"
                label={ft('tax_period_year', 'Tax period year')}
                options={PERIOD_YEAR_OPTIONS}
            />
            <FormField
                name="is_simulation"
                render={({ field }) => (
                    <FormItem className="flex items-center justify-between gap-3 rounded-md border p-3">
                        <FormLabel>
                            <TranslatedText
                                k="coretax_exports.mode_simulation"
                                fallback="Simulation mode"
                            />
                        </FormLabel>
                        <FormControl>
                            <Switch
                                checked={Boolean(field.value)}
                                onCheckedChange={field.onChange}
                                disabled={gate.forceSimulation}
                            />
                        </FormControl>
                    </FormItem>
                )}
            />
            {gate.forceSimulation && (
                <p className="text-sm text-muted-foreground">
                    <TranslatedText
                        k="coretax_exports.mode_locked_hint"
                        fallback="Production mode is locked until the template is approved (U6)."
                    />
                </p>
            )}
        </>
    );
}

function CoretaxBatchCreateInner({
    open,
    onOpenChange,
    onSubmit,
    isLoading = false,
}: Readonly<CoretaxBatchCreateDialogProps>) {
    const { tf } = useTaxFormText(FORM_PREFIX);
    const [template, setTemplate] = useState<CoretaxExportTemplate | null>(
        null,
    );
    const gate = evaluateCoretaxBatchGate(template);
    const form = useEntityForm<CoretaxExportBatchFormData, never>({
        schema: coretaxExportBatchFormSchema,
        getDefaults: emptyForm,
        entity: undefined,
    });

    const handleSubmit = (data: CoretaxExportBatchFormData) => {
        onSubmit({
            ...data,
            is_simulation: gate.forceSimulation ? true : data.is_simulation,
        });
    };

    return (
        <EntityForm<CoretaxExportBatchFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={tf('add_title', 'Create Coretax Export Batch')}
            onSubmit={handleSubmit}
            isLoading={isLoading}
        >
            <CoretaxBatchFormFields
                template={template}
                onTemplateChange={setTemplate}
            />
        </EntityForm>
    );
}

export const CoretaxBatchCreateDialog = memo<CoretaxBatchCreateDialogProps>(
    function CoretaxBatchCreateDialog(props) {
        const formKey = useFormOpenCycleKey(props.open, 'create');

        return <CoretaxBatchCreateInner key={formKey} {...props} />;
    },
);
