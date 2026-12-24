import { TextareaField } from '@/components/common/TextareaField';
import { TreeView } from '@/components/tree/tree-view';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Form,
    FormControl,
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/form';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import { useSavePermissionPreset } from '@/hooks/permissions/usePermissionPresets';
import { useEntityForm } from '@/hooks/useEntityForm';
import { Permission } from '@/types/permission';
import { PermissionPreset } from '@/types/permission-preset';
import {
    PRESET_CODE_MAX_LENGTH,
    PRESET_CODE_PATTERN,
    PRESET_DESCRIPTION_MAX_LENGTH,
    PRESET_NAME_MAX_LENGTH,
    presetCodeFromName,
} from '@/utils/permissionPresets';
import { isAxiosError } from 'axios';
import { useId, useRef } from 'react';
import * as z from 'zod';

const VALIDATION = 'permission_presets.ui.validation';

const presetFormSchema = z.object({
    name: z
        .string()
        .trim()
        .min(1, `${VALIDATION}.name_required`)
        .max(PRESET_NAME_MAX_LENGTH, `${VALIDATION}.name_max`),
    code: z
        .string()
        .min(1, `${VALIDATION}.code_required`)
        .max(PRESET_CODE_MAX_LENGTH, `${VALIDATION}.code_max`)
        .regex(PRESET_CODE_PATTERN, `${VALIDATION}.code_format`),
    description: z
        .string()
        .max(PRESET_DESCRIPTION_MAX_LENGTH, `${VALIDATION}.description_max`),
    permissions: z
        .array(z.number())
        .min(1, `${VALIDATION}.permissions_required`),
});

type PresetFormData = z.infer<typeof presetFormSchema>;

const PRESET_FORM_FIELDS = [
    'name',
    'code',
    'description',
    'permissions',
] as const;

function getPresetFormDefaults(
    preset?: PermissionPreset | null,
): PresetFormData {
    return {
        name: preset?.name ?? '',
        code: preset?.code ?? '',
        description: preset?.description ?? '',
        permissions: preset?.permissions.map(({ id }) => id) ?? [],
    };
}

interface PresetFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    preset: PermissionPreset | null;
    permissions: Permission[];
}

export function PresetFormDialog({
    open,
    onOpenChange,
    preset,
    permissions,
}: Readonly<PresetFormDialogProps>) {
    const { t } = useTranslation();

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                closeLabel={t('common.close')}
                className="flex max-h-[calc(100dvh-4rem)] flex-col overflow-hidden p-0 max-sm:max-h-dvh max-sm:pt-0 max-sm:pb-0 sm:max-w-[600px] lg:max-h-[90vh]"
            >
                {/* Mounted only while the dialog is shown, so every opening starts from a fresh form. */}
                <PresetFormBody
                    preset={preset}
                    permissions={permissions}
                    onClose={() => onOpenChange(false)}
                />
            </DialogContent>
        </Dialog>
    );
}

function PresetFormBody({
    preset,
    permissions,
    onClose,
}: Readonly<{
    preset: PermissionPreset | null;
    permissions: Permission[];
    onClose: () => void;
}>) {
    const { t } = useTranslation();
    const formId = useId();
    const codeEditedRef = useRef(false);
    const savePreset = useSavePermissionPreset();
    const form = useEntityForm<PresetFormData, PermissionPreset>({
        schema: presetFormSchema,
        getDefaults: getPresetFormDefaults,
        entity: preset,
    });
    const { isSubmitted } = form.formState;

    const suggestCode = (name: string) => {
        if (preset || codeEditedRef.current) {
            return;
        }

        form.setValue('code', presetCodeFromName(name), {
            shouldValidate: isSubmitted,
        });
    };

    const showServerErrors = (error: unknown) => {
        if (!isAxiosError<{ errors?: Record<string, string[]> }>(error)) {
            return;
        }

        Object.entries(error.response?.data?.errors ?? {}).forEach(
            ([key, messages]) => {
                // Item errors such as `permissions.0` belong to the list field.
                const field = PRESET_FORM_FIELDS.find(
                    (name) => name === key.split('.')[0],
                );

                if (field) {
                    form.setError(field, { message: messages[0] });
                }
            },
        );
    };

    const submit = (values: PresetFormData) => {
        savePreset.mutate(
            {
                ulid: preset?.ulid,
                payload: {
                    code: values.code,
                    name: values.name,
                    description: values.description.trim() || null,
                    permissions: values.permissions,
                },
            },
            { onSuccess: onClose, onError: showServerErrors },
        );
    };

    let submitText = preset ? t('common.update') : t('common.create');
    if (savePreset.isPending) {
        submitText = t('common.saving');
    }

    return (
        <>
            <DialogHeader className="shrink-0 gap-1 px-4 pt-4 pb-1 max-sm:pt-[calc(var(--safe-area-top)+1rem)] max-sm:pr-14">
                <DialogTitle className="text-base leading-tight">
                    {preset
                        ? t('permission_presets.ui.form.edit_title')
                        : t('permission_presets.ui.create_button')}
                </DialogTitle>
                <DialogDescription className="text-xs">
                    {t('permission_presets.ui.form.description_text')}
                </DialogDescription>
            </DialogHeader>
            <Form {...form}>
                <div className="min-h-0 flex-1 space-y-3 overflow-y-auto px-4 pt-1 pb-4">
                    {/*
                     * The permission tree stays outside <form>: its expand buttons have no
                     * `type`, and Radix checkboxes inside a form replay clicks on their row.
                     */}
                    <form
                        id={formId}
                        onSubmit={form.handleSubmit(submit)}
                        className="space-y-3"
                        noValidate
                    >
                        <FormField
                            control={form.control}
                            name="name"
                            render={({ field }) => (
                                <FormItem>
                                    <FormLabel>
                                        {t('permission_presets.ui.form.name')}
                                    </FormLabel>
                                    <FormControl>
                                        <Input
                                            {...field}
                                            autoComplete="off"
                                            maxLength={PRESET_NAME_MAX_LENGTH}
                                            placeholder={t(
                                                'permission_presets.ui.form.name_placeholder',
                                            )}
                                            onChange={(event) => {
                                                field.onChange(event);
                                                suggestCode(event.target.value);
                                            }}
                                        />
                                    </FormControl>
                                    <FormMessage />
                                </FormItem>
                            )}
                        />
                        <FormField
                            control={form.control}
                            name="code"
                            render={({ field }) => (
                                <FormItem>
                                    <FormLabel>
                                        {t('permission_presets.ui.form.code')}
                                    </FormLabel>
                                    <FormControl>
                                        <Input
                                            {...field}
                                            autoComplete="off"
                                            maxLength={PRESET_CODE_MAX_LENGTH}
                                            placeholder={t(
                                                'permission_presets.ui.form.code_placeholder',
                                            )}
                                            onChange={(event) => {
                                                codeEditedRef.current = true;
                                                field.onChange(event);
                                            }}
                                        />
                                    </FormControl>
                                    <FormDescription className="text-xs">
                                        {t(
                                            'permission_presets.ui.form.code_hint',
                                        )}
                                    </FormDescription>
                                    <FormMessage />
                                </FormItem>
                            )}
                        />
                        <TextareaField
                            name="description"
                            label={t('permission_presets.ui.form.description')}
                            maxLength={PRESET_DESCRIPTION_MAX_LENGTH}
                            rows={2}
                        />
                    </form>
                    <FormField
                        control={form.control}
                        name="permissions"
                        render={({ field }) => (
                            <FormItem>
                                {/* Focus target on failed submit, so the message scrolls into view. */}
                                <div
                                    ref={field.ref}
                                    tabIndex={-1}
                                    className="flex items-center justify-between gap-2 rounded-sm outline-none focus-visible:ring-2 focus-visible:ring-ring/40"
                                >
                                    <FormLabel>
                                        {t(
                                            'permission_presets.ui.form.permissions',
                                        )}
                                    </FormLabel>
                                    <span className="text-xs text-muted-foreground tabular-nums">
                                        {t(
                                            'permission_presets.ui.form.selected_count',
                                            {
                                                count: String(
                                                    field.value.length,
                                                ),
                                            },
                                        )}
                                    </span>
                                </div>
                                <FormMessage />
                                <FormControl>
                                    <div
                                        role="group"
                                        aria-label={t(
                                            'permission_presets.ui.form.permissions',
                                        )}
                                    >
                                        <TreeView
                                            data={permissions}
                                            selectedIds={field.value}
                                            onSelectionChange={field.onChange}
                                        />
                                    </div>
                                </FormControl>
                            </FormItem>
                        )}
                    />
                </div>
                <DialogFooter className="mx-4 shrink-0 border-t pt-3 pb-4 max-sm:pb-[calc(var(--safe-area-bottom)+1rem)]">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={savePreset.isPending}
                        className="max-sm:h-11"
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="submit"
                        form={formId}
                        disabled={savePreset.isPending}
                        className="max-sm:h-11"
                    >
                        {submitText}
                    </Button>
                </DialogFooter>
            </Form>
        </>
    );
}
