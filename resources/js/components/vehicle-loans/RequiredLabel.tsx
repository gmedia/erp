import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import type { ComponentProps } from 'react';

type RequiredLabelProps = Readonly<
    ComponentProps<typeof Label> & {
        /** Tampilkan tanda bintang wajib. Default `true`. */
        required?: boolean;
    }
>;

/**
 * Label form dengan penanda wajib (`*`) yang konsisten di modul Vehicle Loans.
 */
export function RequiredLabel({
    children,
    required = true,
    className,
    ...props
}: RequiredLabelProps) {
    return (
        <Label className={cn('leading-snug', className)} {...props}>
            {children}
            {required && (
                <span className="ml-1 text-destructive" aria-hidden="true">
                    *
                </span>
            )}
        </Label>
    );
}
