import { useEffect } from 'react';
import { type FieldValues, type UseFormReturn } from 'react-hook-form';

/**
 * Setel ulang formulir ke nilai awal setiap kali dialog dibuka, termasuk Tambah berturut-turut
 * (entitas tetap `null`, jadi `useEntityForm` saja tidak mengosongkan sisa isian sebelumnya).
 */
export function useResetFormOnOpen<TValues extends FieldValues>(
    form: UseFormReturn<TValues>,
    open: boolean,
    defaults: TValues,
) {
    useEffect(() => {
        if (open) {
            form.reset(defaults);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, form]);
}
