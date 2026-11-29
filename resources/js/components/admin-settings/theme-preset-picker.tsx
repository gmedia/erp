import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { useTranslation } from '@/contexts/i18n-context';
import { THEME_PRESETS, type ThemePreset } from '@/lib/theme-presets';
import { cn } from '@/lib/utils';

interface ThemePresetPickerProps {
    value: ThemePreset;
    onChange: (value: ThemePreset) => void;
    disabled?: boolean;
}

export function ThemePresetPicker({
    value,
    onChange,
    disabled = false,
}: Readonly<ThemePresetPickerProps>) {
    const { t } = useTranslation();

    return (
        <div className="space-y-2">
            <RadioGroup
                value={value}
                onValueChange={(next) => onChange(next as ThemePreset)}
                disabled={disabled}
                aria-label={t('admin.theme.label')}
                className="grid grid-cols-2 gap-3 sm:grid-cols-4"
            >
                {THEME_PRESETS.map((preset) => {
                    const selected = value === preset;
                    const label = t(`admin.theme.presets.${preset}`);

                    return (
                        <label
                            key={preset}
                            htmlFor={`theme-preset-${preset}`}
                            data-testid={`theme-preset-option-${preset}`}
                            className={cn(
                                'flex flex-col gap-2 rounded-lg border bg-card p-2 transition-colors',
                                disabled
                                    ? 'cursor-not-allowed opacity-50'
                                    : 'cursor-pointer',
                                selected
                                    ? 'border-primary ring-2 ring-ring'
                                    : 'border-input hover:border-muted-foreground/50 hover:bg-card/60',
                            )}
                        >
                            <span
                                data-theme-preset={preset}
                                aria-hidden="true"
                                className={cn(
                                    'theme-swatch flex h-10 items-center justify-center',
                                    'rounded-md text-sm font-semibold',
                                )}
                            >
                                Aa
                            </span>
                            <span className="flex items-start justify-between gap-2 px-0.5">
                                <span className="min-h-8 text-xs leading-tight font-medium text-foreground">
                                    {label}
                                </span>
                                <RadioGroupItem
                                    id={`theme-preset-${preset}`}
                                    value={preset}
                                    aria-label={label}
                                    data-testid={`theme-preset-${preset}`}
                                    className="mt-0.5 border-muted-foreground dark:border-muted-foreground"
                                />
                            </span>
                        </label>
                    );
                })}
            </RadioGroup>
            <p className="text-xs text-muted-foreground">
                {t('admin.theme.previewHint')}
            </p>
        </div>
    );
}
