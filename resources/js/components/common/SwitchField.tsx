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

interface SwitchFieldProps {
    name: string;
    label: TranslatableLabel;
    className?: string;
}

export function SwitchField({
    name,
    label,
    className,
}: Readonly<SwitchFieldProps>) {
    return (
        <FormField
            name={name}
            render={({ field }) => (
                <FormItem className={className}>
                    <div className="flex items-center justify-between gap-3">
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
                            />
                        </FormControl>
                    </div>
                    <FormMessage />
                </FormItem>
            )}
        />
    );
}
