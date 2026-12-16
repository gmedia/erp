import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { format, isValid, parse } from 'date-fns';
import { CalendarIcon } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { RequiredLabel } from './RequiredLabel';
import { useVehicleLoanPageText } from './useVehicleLoanPageText';

interface VehicleLoanDateTimeFieldsProps {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    required?: boolean;
    defaultHourOffset?: number;
    error?: string;
}

const TIME_PATTERN = /^([01]\d|2[0-3]):([0-5]\d)$/;
const HOUR_OPTIONS = Array.from({ length: 24 }, (_, index) =>
    String(index).padStart(2, '0'),
);
const BASE_MINUTE_OPTIONS = ['00', '15', '30', '45'];

function toParts(value: string): { date: Date | undefined; time: string } {
    if (!value) {
        return { date: undefined, time: '' };
    }

    const [datePart = '', timePart = ''] = value.split('T');
    const parsed = parse(datePart, 'yyyy-MM-dd', new Date());

    return {
        date: isValid(parsed) ? parsed : undefined,
        time: timePart.slice(0, 5),
    };
}

function toValue(date: Date | undefined, time: string): string | null {
    if (!date || !TIME_PATTERN.test(time)) {
        return null;
    }

    return `${format(date, 'yyyy-MM-dd')}T${time}`;
}

function nextRoundedTime(offsetHours: number): string {
    const base = new Date();
    base.setMinutes(0, 0, 0);
    base.setHours(base.getHours() + 1 + offsetHours);

    return format(base, 'HH:mm');
}

export function VehicleLoanDateTimeFields({
    id,
    label,
    value,
    onChange,
    required = false,
    defaultHourOffset = 0,
    error,
}: Readonly<VehicleLoanDateTimeFieldsProps>) {
    const tPage = useVehicleLoanPageText();
    const [defaultTime] = useState(() => nextRoundedTime(defaultHourOffset));
    const initial = toParts(value);
    const [date, setDate] = useState<Date | undefined>(initial.date);
    const [time, setTime] = useState(initial.time || defaultTime);
    const [open, setOpen] = useState(false);

    useEffect(() => {
        if (!value) {
            setDate(undefined);
            setTime(defaultTime);
        }
    }, [value, defaultTime]);

    const [hour = '', minute = ''] = time.split(':');
    const timeInvalid = time !== '' && !TIME_PATTERN.test(time);
    const minuteOptions = useMemo(
        () =>
            minute && !BASE_MINUTE_OPTIONS.includes(minute)
                ? [minute, ...BASE_MINUTE_OPTIONS]
                : BASE_MINUTE_OPTIONS,
        [minute],
    );

    function emit(nextDate: Date | undefined, nextTime: string) {
        const next = toValue(nextDate, nextTime);

        if (next) {
            onChange(next);
        }
    }

    function changeTime(nextHour: string, nextMinute: string) {
        const next = `${nextHour}:${nextMinute}`;
        setTime(next);
        emit(date, next);
    }

    return (
        <div className="grid min-w-0 gap-1.5">
            <RequiredLabel htmlFor={`${id}_date`} required={required}>
                {label}
            </RequiredLabel>
            <div className="grid min-w-0 gap-2">
                <Popover open={open} onOpenChange={setOpen}>
                    <PopoverTrigger asChild>
                        <Button
                            id={`${id}_date`}
                            type="button"
                            variant="secondary"
                            aria-invalid={Boolean(error)}
                            aria-describedby={error ? `${id}_error` : undefined}
                            className={cn(
                                'h-11 w-full min-w-0 justify-start gap-1.5 rounded-md px-2.5 text-left text-sm font-normal shadow-none hover:bg-secondary sm:h-8',
                                'aria-invalid:ring-2 aria-invalid:ring-destructive/40',
                                !date && 'text-muted-foreground',
                            )}
                        >
                            <span className="truncate">
                                {date
                                    ? formatDateByRegionalSettings(date)
                                    : tPage(
                                          'date_placeholder',
                                          'Pilih tanggal',
                                      )}
                            </span>
                            <CalendarIcon className="ml-auto size-3.5 shrink-0 text-muted-foreground" />
                        </Button>
                    </PopoverTrigger>
                    <PopoverContent className="w-auto p-0" align="start">
                        <Calendar
                            mode="single"
                            selected={date}
                            onSelect={(next) => {
                                setDate(next);
                                setOpen(false);
                                emit(next, time);
                            }}
                            autoFocus
                        />
                    </PopoverContent>
                </Popover>
                <div className="grid min-w-0 grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2">
                    <Select
                        value={hour}
                        onValueChange={(next) => changeTime(next, minute)}
                    >
                        <SelectTrigger
                            id={`${id}_hour`}
                            className="h-11 min-w-0 rounded-md sm:h-8"
                            aria-invalid={Boolean(error)}
                            aria-describedby={error ? `${id}_error` : undefined}
                            aria-label={tPage('request.hour_label', 'Jam')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {HOUR_OPTIONS.map((option) => (
                                <SelectItem key={option} value={option}>
                                    {option}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <span
                        id={`${id}_time_separator`}
                        aria-hidden="true"
                        className="text-sm font-medium text-muted-foreground"
                    >
                        :
                    </span>
                    <Select
                        value={minute}
                        onValueChange={(next) => changeTime(hour, next)}
                    >
                        <SelectTrigger
                            id={`${id}_minute`}
                            className="h-11 min-w-0 rounded-md sm:h-8"
                            aria-invalid={Boolean(error)}
                            aria-describedby={error ? `${id}_error` : undefined}
                            aria-label={tPage('request.minute_label', 'Menit')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {minuteOptions.map((option) => (
                                <SelectItem key={option} value={option}>
                                    {option}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
            </div>
            {error ? (
                <p
                    id={`${id}_error`}
                    role="alert"
                    className="text-xs text-destructive"
                >
                    {error}
                </p>
            ) : (
                timeInvalid && (
                    <p className="text-xs text-destructive">
                        {tPage('time_invalid', 'Gunakan format 24 jam HH:mm.')}
                    </p>
                )
            )}
        </div>
    );
}
