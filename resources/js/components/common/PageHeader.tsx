import { PageHelpButton } from '@/components/common/PageHelpButton';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import { useEffect, useRef, useState, type ReactNode } from 'react';

export type PageHeaderProps = {
    title: ReactNode;
    description?: ReactNode;
    actions?: ReactNode;
    /** Kelas tambahan untuk wrapper `actions` (mis. `sm:shrink-0` untuk aksi tunggal). */
    actionsClassName?: string;
    className?: string;
    meta?: ReactNode;
};

export function PageHeader({
    title,
    description,
    actions,
    actionsClassName,
    className,
    meta,
}: Readonly<PageHeaderProps>) {
    const { t } = useTranslation();
    const [descriptionOpen, setDescriptionOpen] = useState(false);
    const [descriptionOverflowing, setDescriptionOverflowing] = useState(false);
    const descriptionRef = useRef<HTMLParagraphElement>(null);

    useEffect(() => {
        const node = descriptionRef.current;

        if (!node) {
            return;
        }

        const measure = () => {
            if (!descriptionOpen) {
                setDescriptionOverflowing(
                    node.scrollHeight > node.clientHeight + 1,
                );
            }
        };

        measure();

        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        const observer = new ResizeObserver(measure);
        observer.observe(node);

        return () => observer.disconnect();
    }, [description, descriptionOpen]);

    return (
        <div
            className={cn(
                'flex flex-col items-start justify-between gap-4 max-md:gap-3 md:flex-row md:items-center md:gap-6',
                className,
            )}
        >
            <div className="min-w-0 space-y-1 max-md:space-y-0.5">
                <div className="flex items-center gap-1">
                    <h1 className="text-2xl font-semibold tracking-tight text-foreground max-md:text-xl">
                        {title}
                    </h1>
                    <PageHelpButton
                        pageTitle={
                            typeof title === 'string' ? title : undefined
                        }
                    />
                </div>
                {description ? (
                    <div className="max-md:flex max-md:items-center max-md:gap-2 max-md:pr-2">
                        <p
                            ref={descriptionRef}
                            className={cn(
                                'min-w-0 text-sm text-muted-foreground md:text-base',
                                !descriptionOpen && 'max-md:line-clamp-1',
                            )}
                        >
                            {description}
                        </p>
                        {descriptionOverflowing || descriptionOpen ? (
                            <Button
                                type="button"
                                variant="link"
                                size="sm"
                                className={cn(
                                    'relative hidden shrink-0 px-0 text-xs font-medium underline-offset-2',
                                    'hover:underline max-md:inline-flex max-md:h-4',
                                    'max-md:after:absolute max-md:after:-inset-x-2 max-md:after:-top-7 max-md:after:bottom-0',
                                )}
                                aria-expanded={descriptionOpen}
                                onClick={() =>
                                    setDescriptionOpen((open) => !open)
                                }
                            >
                                {descriptionOpen
                                    ? t('common.show_less')
                                    : t('common.show_more')}
                            </Button>
                        ) : null}
                    </div>
                ) : null}
                {meta ? (
                    <div className="text-sm text-muted-foreground">{meta}</div>
                ) : null}
            </div>
            {actions ? (
                <div
                    className={cn(
                        'flex w-full min-w-0 flex-col items-stretch gap-2 sm:w-auto sm:flex-row sm:items-center sm:justify-end',
                        actionsClassName,
                    )}
                >
                    {actions}
                </div>
            ) : null}
        </div>
    );
}

export default PageHeader;
