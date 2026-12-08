'use client';

import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/form';
import { type ReactNode } from 'react';
import { AsyncSelect } from './AsyncSelect';
import { HelpHintLabel } from './HelpHint';
import {
    LabelText,
    type TranslatableLabel,
    useTranslatableText,
} from './TranslatedText';

interface AsyncSelectFieldProps<T extends object = Record<string, unknown>> {
    readonly name: string;
    readonly label?: TranslatableLabel;
    readonly url: string; // API URL
    readonly placeholder?: TranslatableLabel;
    readonly className?: string;
    readonly children?: ReactNode;
    readonly labelFn?: (item: T) => string;
    readonly valueFn?: (item: T) => string;
    readonly initialLabel?: string;
    readonly onItemSelect?: (item: T) => void;
    readonly preferredMetaKey?: string;
    readonly filterItems?: (item: T) => boolean;
    readonly disabled?: boolean;
    readonly hint?: string;
    readonly leadingOption?: { value: string; label: string };
    readonly requestHeaders?: Record<string, string>;
}

export default function AsyncSelectField<
    T extends object = Record<string, unknown>,
>({
    name,
    label,
    url,
    placeholder = '',
    className,
    children,
    hint,
    labelFn,
    valueFn,
    initialLabel,
    onItemSelect,
    preferredMetaKey,
    filterItems,
    disabled = false,
    leadingOption,
    requestHeaders,
}: Readonly<AsyncSelectFieldProps<T>>) {
    const translatedPlaceholder = useTranslatableText(placeholder);
    const translatedLabel = useTranslatableText(label ?? '');
    return (
        <FormField
            name={name}
            render={({ field }) => (
                <FormItem className={className}>
                    {label && (
                        <HelpHintLabel hint={hint}>
                            <FormLabel>
                                <LabelText label={label} />
                            </FormLabel>
                        </HelpHintLabel>
                    )}
                    <FormControl>
                        <AsyncSelect<T>
                            value={
                                field.value ? String(field.value) : undefined
                            }
                            onValueChange={field.onChange}
                            url={url}
                            placeholder={translatedPlaceholder}
                            labelFn={labelFn}
                            valueFn={valueFn}
                            initialLabel={initialLabel}
                            onItemSelect={onItemSelect}
                            label={
                                label === undefined
                                    ? undefined
                                    : translatedLabel
                            }
                            preferredMetaKey={preferredMetaKey}
                            filterItems={filterItems}
                            disabled={disabled}
                            leadingOption={leadingOption}
                            requestHeaders={requestHeaders}
                        />
                    </FormControl>
                    <FormMessage />
                    {children}
                </FormItem>
            )}
        />
    );
}
