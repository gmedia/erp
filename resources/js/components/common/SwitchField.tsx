'use client';

import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/form';
import { Switch } from '@/components/ui/switch';

import { LabelText, type TranslatableLabel } from './TranslatedText';

const DEFAULT_ITEM_CLASS =
    'flex items-center justify-between gap-3 rounded-md border p-3';

interface SwitchFieldProps {
    name: string;
    label: TranslatableLabel;
    className?: string;
    disabled?: boolean;
}

export function SwitchField({
    name,
    label,
    className = DEFAULT_ITEM_CLASS,
    disabled,
}: Readonly<SwitchFieldProps>) {
    return (
        <FormField
            name={name}
            render={({ field }) => (
                <FormItem className={className}>
                    <FormLabel>
                        <LabelText label={label} />
                    </FormLabel>
                    <FormControl>
                        <Switch
                            checked={Boolean(field.value)}
                            onCheckedChange={field.onChange}
                            onBlur={field.onBlur}
                            name={field.name}
                            ref={field.ref}
                            disabled={disabled}
                        />
                    </FormControl>
                    <FormMessage />
                </FormItem>
            )}
        />
    );
}
