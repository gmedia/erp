'use client';

import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';

interface LogPage<T> {
    data: T[];
    meta?: { current_page: number; last_page: number; total: number };
}

interface LogDrawerProps<T extends { id: number }> {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description: string;
    emptyLabel: string;
    /** Endpoint log; null = drawer tidak memuat apa pun. */
    endpoint: string | null;
    queryKey: string[];
    testId: string;
    /** Parameter tambahan, mis. filter status. */
    params?: Record<string, string>;
    toolbar?: ReactNode;
    renderItem: (item: T) => ReactNode;
}

const PER_PAGE = 15;

/** Drawer (Sheet) log berhalaman: log pemakaian API key & riwayat pengiriman webhook. */
export function LogDrawer<T extends { id: number }>({
    open,
    onOpenChange,
    title,
    description,
    emptyLabel,
    endpoint,
    queryKey,
    testId,
    params,
    toolbar,
    renderItem,
}: Readonly<LogDrawerProps<T>>) {
    const { t } = useTranslation();
    const [page, setPage] = useState(1);
    const paramsKey = JSON.stringify(params ?? {});

    useEffect(() => {
        if (open) setPage(1);
    }, [open, endpoint, paramsKey]);

    const query = useQuery<LogPage<T>>({
        queryKey: [...queryKey, endpoint, page, paramsKey],
        enabled: open && endpoint !== null,
        queryFn: async () => {
            const response = await axios.get(endpoint as string, {
                params: { page, per_page: PER_PAGE, ...params },
            });

            return response.data as LogPage<T>;
        },
    });

    const rows = query.data?.data ?? [];
    const lastPage = query.data?.meta?.last_page ?? 1;

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="right"
                className="w-full gap-2 sm:max-w-xl"
                data-testid={testId}
            >
                <SheetHeader className="pr-10">
                    <SheetTitle>{title}</SheetTitle>
                    <SheetDescription>{description}</SheetDescription>
                </SheetHeader>
                {toolbar ? <div className="px-4">{toolbar}</div> : null}
                <div
                    className="min-h-0 flex-1 space-y-2 overflow-y-auto px-4 pb-2"
                    aria-busy={query.isLoading}
                >
                    {query.isLoading ? (
                        <div className="flex justify-center py-8">
                            <Loader2 className="size-6 animate-spin text-primary" />
                        </div>
                    ) : query.isError ? (
                        <div
                            role="alert"
                            className="space-y-3 rounded-lg border border-destructive bg-card p-6 text-center text-sm text-destructive-foreground"
                            data-testid={`${testId}-error`}
                        >
                            <p>{t('page.webhooks_api.load_failed')}</p>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="max-md:h-11"
                                onClick={() => void query.refetch()}
                            >
                                {t('page.webhooks_api.retry')}
                            </Button>
                        </div>
                    ) : rows.length === 0 ? (
                        <p
                            className="rounded-lg border bg-card p-6 text-center text-sm text-muted-foreground"
                            data-testid={`${testId}-empty`}
                        >
                            {emptyLabel}
                        </p>
                    ) : (
                        rows.map((item) => (
                            <div
                                key={item.id}
                                className="min-w-0 rounded-lg border bg-card p-3 text-sm"
                                data-testid={`${testId}-item`}
                            >
                                {renderItem(item)}
                            </div>
                        ))
                    )}
                </div>
                <div className="flex items-center justify-between gap-2 border-t px-4 py-3">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="max-md:h-11"
                        disabled={page <= 1}
                        onClick={() => setPage((value) => value - 1)}
                    >
                        {t('pagination.previous')}
                    </Button>
                    <span className="text-xs text-muted-foreground">
                        {t('pagination.page')} {page} {t('pagination.of')}{' '}
                        {lastPage}
                    </span>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="max-md:h-11"
                        disabled={page >= lastPage}
                        onClick={() => setPage((value) => value + 1)}
                    >
                        {t('pagination.next')}
                    </Button>
                </div>
            </SheetContent>
        </Sheet>
    );
}
