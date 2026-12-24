import { PageBanner } from '@/components/common/PageBanner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useApplyPermissionPreset,
    usePermissionPresets,
    usePresetText,
} from '@/hooks/permissions/usePermissionPresets';
import { cn } from '@/lib/utils';
import {
    PresetApplicationMode,
    summarizePresetApplication,
} from '@/utils/permissionPresets';
import { Loader2 } from 'lucide-react';
import { useId, useState } from 'react';

const APPLY = 'permission_presets.ui.apply';
const MODES: PresetApplicationMode[] = ['merge', 'replace'];

interface ApplyPresetDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    employeeUlid: string;
    /** Saved permissions of the employee, which is what the server applies the preset to. */
    currentIds: number[];
    hasUnsavedChanges: boolean;
    onApplied: () => void;
}

export function ApplyPresetDialog({
    open,
    onOpenChange,
    employeeUlid,
    currentIds,
    hasUnsavedChanges,
    onApplied,
}: Readonly<ApplyPresetDialogProps>) {
    const { t } = useTranslation();
    const applyPreset = useApplyPermissionPreset();

    // Closing mid-request would skip `onApplied` and leave the tree stale.
    const handleOpenChange = (nextOpen: boolean) => {
        if (!applyPreset.isPending) {
            onOpenChange(nextOpen);
        }
    };

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent
                closeLabel={t('common.close')}
                className="max-h-[90dvh] overflow-y-auto"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('permission_presets.ui.apply_button')}
                    </DialogTitle>
                    <DialogDescription>
                        {t(`${APPLY}.description`)}
                    </DialogDescription>
                </DialogHeader>
                <ApplyPresetFields
                    currentIds={currentIds}
                    hasUnsavedChanges={hasUnsavedChanges}
                    isApplying={applyPreset.isPending}
                    onCancel={() => handleOpenChange(false)}
                    onApply={(presetId, mode) =>
                        applyPreset.mutate(
                            { employeeUlid, presetId, mode },
                            { onSuccess: onApplied },
                        )
                    }
                />
            </DialogContent>
        </Dialog>
    );
}

function ApplyPresetFields({
    currentIds,
    hasUnsavedChanges,
    isApplying,
    onCancel,
    onApply,
}: Readonly<{
    currentIds: number[];
    hasUnsavedChanges: boolean;
    isApplying: boolean;
    onCancel: () => void;
    onApply: (presetId: number, mode: PresetApplicationMode) => void;
}>) {
    const { t } = useTranslation();
    const presetText = usePresetText();
    const selectId = useId();
    const modeLabelId = useId();
    const [presetId, setPresetId] = useState('');
    const [mode, setMode] = useState<PresetApplicationMode>('merge');
    const {
        data: presets,
        isError,
        refetch,
    } = usePermissionPresets({ enabled: true });

    const preset = presets?.find((item) => String(item.id) === presetId);
    const summary = preset
        ? summarizePresetApplication(
              currentIds,
              preset.permissions.map(({ id }) => id),
              mode,
          )
        : null;
    const description = preset ? presetText(preset).description : '';

    let placeholder = t(`${APPLY}.preset_placeholder`);
    if (!presets) {
        placeholder = t('common.loading');
    } else if (presets.length === 0) {
        placeholder = t('permission_presets.ui.empty_title');
    }

    return (
        <>
            <div className="space-y-4">
                {isError && !presets && (
                    <PageBanner
                        tone="destructive"
                        title={t('common.load_error')}
                        action={
                            <Button
                                type="button"
                                variant="link"
                                onClick={() => void refetch()}
                            >
                                {t('common.retry')}
                            </Button>
                        }
                    />
                )}

                <div className="space-y-2">
                    <Label htmlFor={selectId}>
                        {t(`${APPLY}.preset_label`)}
                    </Label>
                    <Select
                        value={presetId}
                        onValueChange={setPresetId}
                        disabled={!presets?.length || isApplying}
                    >
                        <SelectTrigger id={selectId}>
                            <SelectValue placeholder={placeholder} />
                        </SelectTrigger>
                        <SelectContent>
                            {presets?.map((item) => (
                                <SelectItem
                                    key={item.id}
                                    value={String(item.id)}
                                >
                                    {presetText(item).name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {description && (
                        <p className="text-xs text-muted-foreground">
                            {description}
                        </p>
                    )}
                </div>

                <div className="space-y-2">
                    <p id={modeLabelId} className="text-sm font-medium">
                        {t(`${APPLY}.mode_label`)}
                    </p>
                    <RadioGroup
                        value={mode}
                        onValueChange={(value) =>
                            setMode(value as PresetApplicationMode)
                        }
                        aria-labelledby={modeLabelId}
                        disabled={isApplying}
                        className="gap-2"
                    >
                        {MODES.map((value) => (
                            <Label
                                key={value}
                                className="flex items-start gap-3 leading-normal"
                            >
                                <RadioGroupItem
                                    value={value}
                                    className="mt-0.5"
                                />
                                <span className="space-y-0.5">
                                    <span className="block">
                                        {t(`${APPLY}.mode_${value}`)}
                                    </span>
                                    <span className="block text-xs font-normal text-muted-foreground">
                                        {t(`${APPLY}.mode_${value}_hint`)}
                                    </span>
                                </span>
                            </Label>
                        ))}
                    </RadioGroup>
                </div>

                {summary && (
                    <dl
                        aria-live="polite"
                        className="grid grid-cols-3 gap-2 rounded-xl bg-card p-3 text-center"
                    >
                        <PreviewFigure
                            label={t(`${APPLY}.preview_added`)}
                            value={summary.added.length}
                            className={cn(
                                summary.added.length > 0 && 'text-success',
                            )}
                        />
                        <PreviewFigure
                            label={t(`${APPLY}.preview_removed`)}
                            value={summary.removed.length}
                            className={cn(
                                summary.removed.length > 0 &&
                                    'text-destructive-foreground',
                            )}
                        />
                        <PreviewFigure
                            label={t(`${APPLY}.preview_unchanged`)}
                            value={summary.unchanged.length}
                        />
                    </dl>
                )}

                {summary && summary.removed.length > 0 && (
                    <PageBanner
                        tone="warning"
                        title={t(`${APPLY}.replace_warning_title`)}
                    >
                        {t(`${APPLY}.replace_warning`, {
                            count: String(summary.removed.length),
                        })}
                    </PageBanner>
                )}

                {hasUnsavedChanges && (
                    <PageBanner title={t(`${APPLY}.unsaved_title`)}>
                        {t(`${APPLY}.unsaved_note`)}
                    </PageBanner>
                )}
            </div>

            <DialogFooter>
                <Button
                    type="button"
                    variant="outline"
                    onClick={onCancel}
                    disabled={isApplying}
                    className="max-sm:h-11"
                >
                    {t('common.cancel')}
                </Button>
                <Button
                    type="button"
                    onClick={() => preset && onApply(preset.id, mode)}
                    disabled={!preset || isApplying}
                    data-testid="apply-preset-submit"
                    className="max-sm:h-11"
                >
                    {isApplying && <Loader2 className="animate-spin" />}
                    {isApplying
                        ? t(`${APPLY}.submitting`)
                        : t(`${APPLY}.submit`)}
                </Button>
            </DialogFooter>
        </>
    );
}

function PreviewFigure({
    label,
    value,
    className,
}: Readonly<{ label: string; value: number; className?: string }>) {
    return (
        <div className="flex flex-col-reverse justify-end gap-0.5">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className={cn('text-xl font-semibold tabular-nums', className)}>
                {value}
            </dd>
        </div>
    );
}
