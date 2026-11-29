'use client';

import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import { Input } from '@/components/ui/input';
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
import { useState } from 'react';

interface FilterDatePickerProps {
    label?: string;
    /** Tampilkan label sebagai prefix di dalam tombol (toolbar satu baris). */
    inlineLabel?: boolean;
    value?: string;
    onChange?: (e: { target: { value: string } }) => void;
    placeholder?: string;
    className?: string;
}

export function FilterDatePicker({
    label,
    inlineLabel = false,
    value,
    onChange,
    placeholder = 'Pick a date',
    className,
}: Readonly<FilterDatePickerProps>) {
    const { t } = useOptionalTranslation();
    const [calendarOpen, setCalendarOpen] = useState(false);
    const {
        text,
        invalid,
        inputRef,
        selectedDate,
        handleTextChange,
        handleBlur,
        handleSelect,
    } = useRegionalDateInput(value, (nextValue) =>
        onChange?.({ target: { value: nextValue } }),
    );
    const formatHint = getRegionalDateInputFormatHint();
    const accessibleLabel = label ?? placeholder;

    return (
        <div className="space-y-2">
            {label && !inlineLabel && (
                <label className="text-sm font-medium">{label}</label>
            )}
            <Popover open={calendarOpen} onOpenChange={setCalendarOpen}>
                <div
                    className={cn(
                        'flex h-8 items-center rounded-[6px] bg-secondary',
                        'focus-within:ring-2 focus-within:ring-ring/40',
                        className,
                    )}
                >
                    {label && inlineLabel && (
                        <span className="pl-2.5 text-sm text-muted-foreground">
                            {label}
                        </span>
                    )}
                    <Input
                        ref={inputRef}
                        type="text"
                        inputMode="numeric"
                        autoComplete="off"
                        aria-label={accessibleLabel}
                        placeholder={placeholder}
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
                        className="h-8 flex-1 border-0 bg-transparent px-2.5 focus-visible:ring-0"
                    />
                    <PopoverTrigger asChild>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label={accessibleLabel}
                            className="mr-0.5 h-8 w-8 shrink-0 rounded-[6px] border border-transparent text-muted-foreground shadow-none hover:bg-transparent"
                        >
                            <CalendarIcon className="size-4" />
                        </Button>
                    </PopoverTrigger>
                </div>
                <PopoverContent
                    className="w-auto p-0"
                    align="end"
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
                        autoFocus
                    />
                </PopoverContent>
            </Popover>
            {invalid && (
                <p className="text-sm text-destructive">
                    {t('validation.common.date_invalid')}
                </p>
            )}
        </div>
    );
}
