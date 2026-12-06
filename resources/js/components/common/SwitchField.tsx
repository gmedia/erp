'use client';

import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
} from '@/components/ui/form';
import { Switch } from '@/components/ui/switch';

import { LabelText, type TranslatableLabel } from './TranslatedText';

interface SwitchFieldProps {
    name: string;
    label: TranslatableLabel;
}

export function SwitchField({ name, label }: Readonly<SwitchFieldProps>) {
    return (
        <FormField
            name={name}
            render={({ field }) => (
                <FormItem className="flex items-center justify-between gap-3 rounded-md border p-3">
                    <FormLabel>
                        <LabelText label={label} />
                    </FormLabel>
                    <FormControl>
                        <Switch
                            checked={Boolean(field.value)}
                            onCheckedChange={field.onChange}
                        />
                    </FormControl>
                </FormItem>
            )}
        />
    );
}
