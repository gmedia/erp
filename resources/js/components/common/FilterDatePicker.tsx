'use client';

import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { useOptionalTranslation } from '@/contexts/i18n-context';
import { useRegionalDateInput } from '@/hooks/useRegionalDateInput';
import { cn } from '@/lib/utils';
import { getRegionalDateInputFormatHint } from '@/utils/date-format';
import { CalendarIcon } from 'lucide-react';
import { useEffect, useId, useState } from 'react';

import { type TranslatableLabel } from './TranslatedText';

interface FilterDatePickerProps {
    label?: TranslatableLabel;
    /** Tampilkan label sebagai prefix di dalam tombol (toolbar satu baris). */
    inlineLabel?: boolean;
    value?: string;
    onChange?: (e: { target: { value: string } }) => void;
    placeholder?: TranslatableLabel;
    className?: string;
    id?: string;
    disabled?: boolean;
    required?: boolean;
    invalid?: boolean;
    testId?: string;
    disabledDate?: (date: Date) => boolean;
    align?: 'start' | 'end';
}

const DEFAULT_PLACEHOLDER: TranslatableLabel = {
    key: 'common.pick_date',
    fallback: 'Pick a date',
};

function resolveTranslatableText(
    value: TranslatableLabel | undefined,
    t: (key: string) => string,
): string | undefined {
    if (value === undefined) {
        return undefined;
    }

    if (typeof value === 'string') {
        return value;
    }

    const translated = t(value.key);

    return translated === value.key ? value.fallback : translated;
}

export function FilterDatePicker({
    label,
    inlineLabel = false,
    value,
    onChange,
    placeholder = DEFAULT_PLACEHOLDER,
    className,
    id,
    disabled = false,
    required = false,
    invalid = false,
    testId,
    disabledDate,
    align = 'end',
}: Readonly<FilterDatePickerProps>) {
    const { t } = useOptionalTranslation();
    const generatedId = useId();
    const [calendarOpen, setCalendarOpen] = useState(false);
    const resolvedLabel = resolveTranslatableText(label, t);
    const resolvedPlaceholder =
        resolveTranslatableText(placeholder, t) ?? 'Pick a date';
    const inputId = id ?? (resolvedLabel ? generatedId : undefined);
    const accessibleLabel = resolvedLabel ?? resolvedPlaceholder;
    const hasAssociatedLabel =
        Boolean(resolvedLabel && !inlineLabel) || Boolean(id && !resolvedLabel);
    const {
        text,
        invalid: parseInvalid,
        inputRef,
        selectedDate,
        handleTextChange,
        handleBlur,
        handleSelect,
    } = useRegionalDateInput(value, (nextValue) =>
        onChange?.({ target: { value: nextValue } }),
    );
    const formatHint = getRegionalDateInputFormatHint();
    const isInvalid = invalid || parseInvalid;

    useEffect(() => {
        const input = inputRef.current;

        if (!input) {
            return;
        }

        input.setCustomValidity(
            parseInvalid ? t('validation.common.date_invalid') : '',
        );
    }, [parseInvalid, inputRef, t]);

    return (
        <div className="space-y-2">
            {resolvedLabel && !inlineLabel && (
                <Label htmlFor={inputId}>{resolvedLabel}</Label>
            )}
            <Popover open={calendarOpen} onOpenChange={setCalendarOpen}>
                <div
                    className={cn(
                        'flex h-8 items-center rounded-[6px] bg-secondary',
                        isInvalid
                            ? 'ring-2 ring-destructive/40 focus-within:ring-destructive/40'
                            : 'focus-within:ring-2 focus-within:ring-ring/40',
                        className,
                    )}
                >
                    {resolvedLabel && inlineLabel && (
                        <span className="pl-2.5 text-sm text-muted-foreground">
                            {resolvedLabel}
                        </span>
                    )}
                    <Input
                        ref={inputRef}
                        id={inputId}
                        type="text"
                        inputMode="numeric"
                        autoComplete="off"
                        aria-label={
                            hasAssociatedLabel ? undefined : accessibleLabel
                        }
                        aria-invalid={isInvalid ? true : undefined}
                        data-testid={testId}
                        disabled={disabled}
                        required={required}
                        placeholder={resolvedPlaceholder}
                        title={formatHint}
                        value={text}
                        onChange={(event) =>
                            handleTextChange(event.target.value)
                        }
                        onBlur={handleBlur}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                handleBlur();
                            }
                        }}
                        className="h-8 flex-1 border-0 bg-transparent px-2.5 focus-visible:ring-0 aria-invalid:ring-0"
                    />
                    <PopoverTrigger asChild>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label={accessibleLabel}
                            disabled={disabled}
                            className="mr-0.5 h-8 w-8 shrink-0 rounded-[6px] border border-transparent text-muted-foreground shadow-none hover:bg-transparent"
                        >
                            <CalendarIcon className="size-4" />
                        </Button>
                    </PopoverTrigger>
                </div>
                <PopoverContent
                    className="w-auto p-0"
                    align={align}
                    sideOffset={4}
                >
                    <Calendar
                        mode="single"
                        selected={selectedDate}
                        onSelect={(date) => {
                            handleSelect(date);

                            if (date) {
                                setCalendarOpen(false);
                            }
                        }}
                        disabled={disabledDate}
                        autoFocus
                    />
                </PopoverContent>
            </Popover>
            {parseInvalid && (
                <p className="text-sm text-destructive">
                    {t('validation.common.date_invalid')}
                </p>
            )}
        </div>
    );
}
