'use client';

import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { CustomFieldDefinition } from '@/types/custom-field';
import { useId } from 'react';

interface MultiSelectOptionsProps {
    options: string[];
    selected: string[];
    onToggle: (option: string) => void;
    disabled?: boolean;
    testId?: string;
}

export function MultiSelectOptions({
    options,
    selected,
    onToggle,
    disabled = false,
    testId,
}: Readonly<MultiSelectOptionsProps>) {
    const baseId = useId();

    if (options.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-col gap-2" data-testid={testId}>
            {selected.length > 0 && (
                <div className="flex flex-wrap gap-1">
                    {selected.map((value) => (
                        <Badge key={value} variant="secondary">
                            {value}
                        </Badge>
                    ))}
                </div>
            )}
            <div className="grid gap-1.5">
                {options.map((option, index) => {
                    const id = `${baseId}-${index}`;
                    return (
                        <div key={option} className="flex items-center gap-2">
                            <Checkbox
                                id={id}
                                checked={selected.includes(option)}
                                onCheckedChange={() => onToggle(option)}
                                disabled={disabled}
                            />
                            <Label
                                htmlFor={id}
                                className="cursor-pointer font-normal"
                            >
                                {option}
                            </Label>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

interface DerivedFieldValueProps {
    definition: CustomFieldDefinition;
    value: unknown;
    label: string;
    hint?: string;
}

export function DerivedFieldValue({
    definition,
    value,
    label,
    hint,
}: Readonly<DerivedFieldValueProps>) {
    const id = useId();
    const isEmpty = value === null || value === undefined || value === '';
    const display = isEmpty ? '-' : String(value);
    const numericClass =
        definition.type === 'calculated' ? 'tabular-nums' : undefined;

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                readOnly
                aria-readonly="true"
                value={display}
                className={numericClass}
                data-testid={`custom-field-derived-${definition.code}`}
            />
            {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </div>
    );
}
