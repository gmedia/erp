'use client';

import {
    LabelText,
    useTranslatableText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/form';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';

interface Props {
    name: string;
    label: TranslatableLabel;
    /** Nilai ter-masking dari server, mis. `************0001`. */
    masked: string | null | undefined;
    revealed: boolean;
}

/**
 * Field PII (UU PDP): default hanya menampilkan nilai ter-masking dan input kosong
 * untuk mengganti nilai. Setelah "Tampilkan Data Sensitif" input terisi nilai asli.
 */
export function EmployeeHrPiiField({
    name,
    label,
    masked,
    revealed,
}: Readonly<Props>) {
    const { t } = useTranslation();
    const labelText = useTranslatableText(label);

    return (
        <FormField
            name={name}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>
                        <LabelText label={label} />
                    </FormLabel>
                    {!revealed && (
                        <p
                            className="font-mono text-sm tracking-wider text-muted-foreground tabular-nums"
                            data-testid={`pii-masked-${name}`}
                        >
                            {masked ?? t('page.employees.hr_profile.not_set')}
                        </p>
                    )}
                    <FormControl>
                        <Input
                            {...field}
                            value={field.value ?? ''}
                            inputMode="numeric"
                            autoComplete="off"
                            aria-label={labelText}
                            placeholder={
                                revealed
                                    ? ''
                                    : t(
                                          'page.employees.hr_profile.replace_placeholder',
                                      )
                            }
                        />
                    </FormControl>
                    <FormMessage />
                </FormItem>
            )}
        />
    );
}
