'use client';

import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/form';
import { Input } from '@/components/ui/input';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { useRegionalDateInput } from '@/hooks/useRegionalDateInput';
import { cn } from '@/lib/utils';
import { getRegionalDateInputFormatHint } from '@/utils/date-format';
import { CalendarIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useFormContext } from 'react-hook-form';

import { HelpHintLabel } from './HelpHint';
import {
    LabelText,
    type TranslatableLabel,
    useTranslatableText,
} from './TranslatedText';

interface DatePickerFieldProps {
    name: string;
    label: TranslatableLabel;
    placeholder?: TranslatableLabel;
    disabled?: (date: Date) => boolean;
    locked?: boolean;
    className?: string;
    hint?: string;
}

interface DatePickerFieldInputProps {
    name: string;
    field: { value?: string; onChange: (value: string) => void };
    disabled?: (date: Date) => boolean;
    locked: boolean;
    labelText: string;
    placeholder: string;
    formatHint: string;
}

function DatePickerFieldInput({
    name,
    field,
    disabled,
    locked,
    labelText,
    placeholder,
    formatHint,
}: Readonly<DatePickerFieldInputProps>) {
    const { setError, clearErrors } = useFormContext();
    const [calendarOpen, setCalendarOpen] = useState(false);
    const {
        text,
        invalid,
        inputRef,
        selectedDate,
        handleTextChange,
        handleBlur,
        handleSelect,
    } = useRegionalDateInput(field.value, field.onChange);

    useEffect(() => {
        if (invalid) {
            setError(name, {
                type: 'manual',
                message: 'validation.common.date_invalid',
            });
        } else {
            clearErrors(name);
        }
    }, [invalid, name, setError, clearErrors]);

    return (
        <div className="relative">
            <FormControl>
                <Input
                    ref={inputRef}
                    type="text"
                    inputMode="numeric"
                    autoComplete="off"
                    disabled={locked}
                    placeholder={placeholder}
                    title={formatHint}
                    value={text}
                    onChange={(event) => handleTextChange(event.target.value)}
                    onBlur={handleBlur}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            handleBlur();
                        }
                    }}
                    className="pr-8"
                />
            </FormControl>
            <Popover open={calendarOpen} onOpenChange={setCalendarOpen}>
                <PopoverTrigger asChild>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label={labelText || placeholder}
                        disabled={locked}
                        className={cn(
                            'absolute top-0 right-0 h-8 w-8 rounded-[6px]',
                            'border border-transparent shadow-none',
                            'text-muted-foreground hover:bg-transparent',
                        )}
                    >
                        <CalendarIcon className="size-3.5" />
                    </Button>
                </PopoverTrigger>
                <PopoverContent className="w-auto p-0" align="start">
                    <Calendar
                        mode="single"
                        selected={selectedDate}
                        onSelect={(date) => {
                            handleSelect(date);

                            if (date) {
                                setCalendarOpen(false);
                            }
                        }}
                        disabled={disabled}
                        autoFocus
                    />
                </PopoverContent>
            </Popover>
        </div>
    );
}

/**
 * Renders an editable Calendar+Popover date picker as a react-hook-form
 * FormField. Stores the value as a yyyy-MM-dd string to match project-wide
 * Zod schemas, while accepting regional `dd/mm/yyyy` typed input.
 */
export function DatePickerField({
    name,
    label,
    placeholder = { key: 'common.pick_date', fallback: 'Pick a date' },
    disabled,
    locked = false,
    className,
    hint,
}: Readonly<DatePickerFieldProps>) {
    const translatedPlaceholder = useTranslatableText(placeholder);
    const labelText = useTranslatableText(label);
    const formatHint = getRegionalDateInputFormatHint();

    return (
        <FormField
            name={name}
            render={({ field }) => (
                <FormItem className={className}>
                    <HelpHintLabel hint={hint}>
                        <FormLabel>
                            <LabelText label={label} />
                        </FormLabel>
                    </HelpHintLabel>
                    <DatePickerFieldInput
                        name={name}
                        field={field}
                        disabled={disabled}
                        locked={locked}
                        labelText={labelText}
                        placeholder={translatedPlaceholder}
                        formatHint={formatHint}
                    />
                    <FormMessage />
                </FormItem>
            )}
        />
    );
}
