import {
    formatDateByRegionalSettings,
    parseDateByRegionalSettings,
} from '@/utils/date-format';
import { format } from 'date-fns';
import { useEffect, useRef, useState } from 'react';

function toLocalDate(value?: string): Date | undefined {
    if (!value) {
        return undefined;
    }

    return parseDateByRegionalSettings(value) ?? undefined;
}

function formatValue(value?: string): string {
    const date = toLocalDate(value);

    return date ? formatDateByRegionalSettings(date) : '';
}

export interface RegionalDateInput {
    text: string;
    invalid: boolean;
    inputRef: React.RefObject<HTMLInputElement | null>;
    selectedDate: Date | undefined;
    handleTextChange: (raw: string) => void;
    handleBlur: () => void;
    handleSelect: (date: Date | undefined) => void;
}

/**
 * State bersama untuk input tanggal yang bisa diketik (`dd/mm/yyyy` sesuai
 * `date_format` regional) sekaligus dipilih lewat kalender. Nilai yang
 * dikomit selalu `yyyy-MM-dd`; teks yang tidak valid ditandai `invalid`.
 */
export function useRegionalDateInput(
    value: string | undefined,
    onCommit: (isoValue: string) => void,
): RegionalDateInput {
    const inputRef = useRef<HTMLInputElement>(null);
    const [text, setText] = useState<string>(() => formatValue(value));
    const [invalid, setInvalid] = useState(false);
    const selectedDate = toLocalDate(value);

    useEffect(() => {
        if (document.activeElement !== inputRef.current) {
            setText(formatValue(value));
            setInvalid(false);
        }
    }, [value]);

    const handleTextChange = (raw: string) => {
        setText(raw);
        const trimmed = raw.trim();

        if (trimmed === '') {
            onCommit('');
            setInvalid(false);
            return;
        }

        const parsed = parseDateByRegionalSettings(trimmed);

        if (parsed) {
            onCommit(format(parsed, 'yyyy-MM-dd'));
            setInvalid(false);
        } else {
            onCommit('');
            setInvalid(false);
        }
    };

    const handleBlur = () => {
        const trimmed = text.trim();

        if (trimmed === '') {
            setInvalid(false);
            return;
        }

        const parsed = parseDateByRegionalSettings(trimmed);

        if (!parsed) {
            setInvalid(true);
            return;
        }

        setInvalid(false);
        setText(formatDateByRegionalSettings(parsed));
    };

    const handleSelect = (date: Date | undefined) => {
        if (!date) {
            onCommit('');
            return;
        }

        onCommit(format(date, 'yyyy-MM-dd'));
        setText(formatDateByRegionalSettings(date));
        setInvalid(false);
    };

    return {
        text,
        invalid,
        inputRef,
        selectedDate,
        handleTextChange,
        handleBlur,
        handleSelect,
    };
}
