'use client';

import { memo, useEffect } from 'react';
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
import { useCoretaxExportTemplates } from '@/hooks/useCoretaxExportTemplates';
import { useEntityForm } from '@/hooks/useEntityForm';
import { type CoretaxExportBatchFormData } from '@/types/tax';
import { coretaxExportBatchFormSchema } from '@/utils/schemas';

interface CoretaxBatchCreateDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSubmit: (data: CoretaxExportBatchFormData) => void;
    isLoading?: boolean;
}

const FORM_PREFIX = 'form_fields.coretax_export_batches';

const EXPORT_TYPE_OPTIONS: Option[] = [
    {
        value: 'efaktur_output_xml',
        label: {
            key: 'coretax_exports.type_efaktur_output',
            fallback: 'Output e-Faktur (XML)',
        },
    },
    {
        value: 'bukti_potong_xml',
        label: {
            key: 'coretax_exports.type_bukti_potong',
            fallback: 'Bukti Potong PPh (XML)',
        },
    },
];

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

/**
 * Menjaga gerbang U6 di dalam form: bila templat terpilih belum U6, `is_simulation`
 * dipaksa `true` dan switch dikunci, sehingga UI tidak pernah mengirim produksi tanpa U6.
 */
function CoretaxBatchFormFields() {
    const { ft } = useTaxFormText(FORM_PREFIX);
    const { watch, setValue } = useFormContext<CoretaxExportBatchFormData>();
    const templateKey = watch('coretax_export_template_id');
    const { data: templates = [] } = useCoretaxExportTemplates();
    const template =
        templates.find(
            (item) =>
                String(item.id) === templateKey || item.ulid === templateKey,
        ) ?? null;
    const gate = evaluateCoretaxBatchGate(template);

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
                options={EXPORT_TYPE_OPTIONS}
            />
            <AsyncSelectField<{ id: number } & Record<string, string | number>>
                name="coretax_export_template_id"
                label={ft('template', 'Export template')}
                url="/api/coretax-export-templates"
                placeholder={ft('template_placeholder', 'Select a template')}
                labelFn={(item) => String(item.name ?? item.code ?? item.id)}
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
    const form = useEntityForm<CoretaxExportBatchFormData, never>({
        schema: coretaxExportBatchFormSchema,
        getDefaults: emptyForm,
        entity: undefined,
    });

    return (
        <EntityForm<CoretaxExportBatchFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={tf('add_title', 'Create Coretax Export Batch')}
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <CoretaxBatchFormFields />
        </EntityForm>
    );
}

export const CoretaxBatchCreateDialog = memo<CoretaxBatchCreateDialogProps>(
    function CoretaxBatchCreateDialog(props) {
        const formKey = useFormOpenCycleKey(props.open, 'create');

        return <CoretaxBatchCreateInner key={formKey} {...props} />;
    },
);
