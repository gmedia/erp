import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import type { PortalPaginationMeta } from '@/types/portal';
import { ChevronLeft, ChevronRight } from 'lucide-react';

interface PortalPaginationProps {
    meta: PortalPaginationMeta | undefined;
    onPageChange: (page: number) => void;
}

export function PortalPagination({
    meta,
    onPageChange,
}: Readonly<PortalPaginationProps>) {
    const { t } = useTranslation();

    if (!meta || meta.last_page <= 1) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
            <span>
                {t('portal_vendor.page_of', {
                    page: String(meta.current_page),
                    last: String(meta.last_page),
                })}
            </span>
            <div className="flex items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={meta.current_page <= 1}
                    onClick={() => onPageChange(meta.current_page - 1)}
                >
                    <ChevronLeft className="size-3.5" aria-hidden="true" />
                    {t('portal_vendor.previous')}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={meta.current_page >= meta.last_page}
                    onClick={() => onPageChange(meta.current_page + 1)}
                >
                    {t('portal_vendor.next')}
                    <ChevronRight className="size-3.5" aria-hidden="true" />
                </Button>
            </div>
        </div>
    );
}
