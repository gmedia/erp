import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { cn } from '@/lib/utils';
import type {
    DashboardLayoutResponse,
    DashboardLayoutWidget,
    PivotWidgetSize,
} from '@/types/pivot-analytics';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowDown, ArrowUp, RotateCcw } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';

interface DashboardLayoutDialogProps {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
}

function normalizeDraft(
    widgets: DashboardLayoutWidget[],
): DashboardLayoutWidget[] {
    return [...widgets]
        .sort((a, b) => a.position - b.position)
        .map((widget, index) => ({ ...widget, position: index }));
}

async function fetchDashboardLayout(): Promise<DashboardLayoutResponse> {
    const response = await axios.get<{ data: DashboardLayoutResponse }>(
        '/api/dashboard/layout',
    );

    return response.data.data;
}

export function DashboardLayoutDialog({
    open,
    onOpenChange,
}: DashboardLayoutDialogProps) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [draft, setDraft] = useState<DashboardLayoutWidget[]>([]);

    const layoutQuery = useQuery({
        queryKey: ['dashboard-layout'],
        queryFn: fetchDashboardLayout,
        enabled: open,
        staleTime: 30_000,
        refetchOnWindowFocus: false,
    });

    useEffect(() => {
        if (open && layoutQuery.data) {
            setDraft(normalizeDraft(layoutQuery.data.widgets));
        }
    }, [open, layoutQuery.data]);

    const catalogLabels = useMemo(
        () =>
            new Map(
                (layoutQuery.data?.catalog ?? []).map((entry) => [
                    entry.widget_key,
                    entry.label,
                ]),
            ),
        [layoutQuery.data?.catalog],
    );

    const widgetLabel = (key: string): string => {
        const translationKey = `pivot_analytics.widget.${key}`;
        const translated = t(translationKey);

        return translated === translationKey
            ? (catalogLabels.get(key) ?? key)
            : translated;
    };

    const saveMutation = useMutation({
        mutationFn: async (widgets: DashboardLayoutWidget[]) => {
            const response = await axios.put<{ data: DashboardLayoutResponse }>(
                '/api/dashboard/layout',
                { widgets },
            );

            return response.data.data;
        },
        onSuccess: (data) => {
            queryClient.setQueryData(['dashboard-layout'], data);
            setDraft(normalizeDraft(data.widgets));
            toast.success(t('pivot_analytics.dashboard_layout.saved'));
        },
        onError: (error) =>
            handleApiError(
                error,
                t('pivot_analytics.dashboard_layout.save_failed'),
            ),
    });

    const resetMutation = useMutation({
        mutationFn: async () => {
            const response = await axios.delete<{
                data: DashboardLayoutResponse;
            }>('/api/dashboard/layout');

            return response.data.data;
        },
        onSuccess: (data) => {
            queryClient.setQueryData(['dashboard-layout'], data);
            setDraft(normalizeDraft(data.widgets));
            toast.success(t('pivot_analytics.dashboard_layout.reset_done'));
        },
        onError: (error) =>
            handleApiError(
                error,
                t('pivot_analytics.dashboard_layout.reset_failed'),
            ),
    });

    const moveWidget = (index: number, delta: -1 | 1) => {
        setDraft((current) => {
            const target = index + delta;

            if (target < 0 || target >= current.length) {
                return current;
            }

            const next = [...current];
            const [item] = next.splice(index, 1);

            if (!item) {
                return current;
            }

            next.splice(target, 0, item);

            return normalizeDraft(next);
        });
    };

    const toggleVisible = (key: string, visible: boolean) => {
        setDraft((current) =>
            current.map((widget) =>
                widget.widget_key === key ? { ...widget, visible } : widget,
            ),
        );
    };

    const changeSize = (key: string, size: PivotWidgetSize) => {
        setDraft((current) =>
            current.map((widget) =>
                widget.widget_key === key ? { ...widget, size } : widget,
            ),
        );
    };

    const isBusy = layoutQuery.isLoading || saveMutation.isPending;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="sm:max-w-2xl"
                mobileFullscreen
                closeLabel={t('pivot_analytics.dashboard_layout.close')}
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('pivot_analytics.dashboard_layout.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('pivot_analytics.dashboard_layout.description')}
                    </DialogDescription>
                </DialogHeader>

                {layoutQuery.isLoading ? (
                    <div className="space-y-2">
                        {[1, 2, 3, 4].map((row) => (
                            <Skeleton key={row} className="h-14 w-full" />
                        ))}
                    </div>
                ) : layoutQuery.isError ? (
                    <div className="flex flex-col items-start gap-2 rounded-lg border p-4 text-sm text-destructive-foreground">
                        <span>
                            {t('pivot_analytics.dashboard_layout.load_failed')}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => void layoutQuery.refetch()}
                        >
                            {t('shell.refresh')}
                        </Button>
                    </div>
                ) : (
                    <div className="max-h-[55vh] space-y-2 overflow-y-auto pr-1">
                        {draft.map((widget, index) => (
                            <div
                                key={widget.widget_key}
                                className="flex flex-col gap-2 rounded-lg border p-3 sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="flex min-w-0 items-center gap-2">
                                    <Switch
                                        checked={widget.visible}
                                        onCheckedChange={(checked) =>
                                            toggleVisible(
                                                widget.widget_key,
                                                checked,
                                            )
                                        }
                                        aria-label={`${widgetLabel(widget.widget_key)} ${t(
                                            'pivot_analytics.dashboard_layout.visible',
                                        )}`}
                                    />
                                    <span
                                        className={cn(
                                            'truncate text-sm font-medium',
                                            !widget.visible &&
                                                'text-muted-foreground line-through',
                                        )}
                                    >
                                        {widgetLabel(widget.widget_key)}
                                    </span>
                                </div>
                                <div className="flex items-center justify-end gap-2">
                                    <Select
                                        value={widget.size}
                                        onValueChange={(value) =>
                                            changeSize(
                                                widget.widget_key,
                                                value as PivotWidgetSize,
                                            )
                                        }
                                    >
                                        <SelectTrigger
                                            className="w-28"
                                            aria-label={`${widgetLabel(widget.widget_key)} ${t(
                                                'pivot_analytics.dashboard_layout.size',
                                            )}`}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="sm">
                                                {t(
                                                    'pivot_analytics.dashboard_layout.size_sm',
                                                )}
                                            </SelectItem>
                                            <SelectItem value="md">
                                                {t(
                                                    'pivot_analytics.dashboard_layout.size_md',
                                                )}
                                            </SelectItem>
                                            <SelectItem value="lg">
                                                {t(
                                                    'pivot_analytics.dashboard_layout.size_lg',
                                                )}
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="icon"
                                        disabled={index === 0}
                                        onClick={() => moveWidget(index, -1)}
                                        aria-label={`${widgetLabel(widget.widget_key)} ${t(
                                            'pivot_analytics.dashboard_layout.move_up',
                                        )}`}
                                    >
                                        <ArrowUp className="h-4 w-4" />
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="icon"
                                        disabled={index === draft.length - 1}
                                        onClick={() => moveWidget(index, 1)}
                                        aria-label={`${widgetLabel(widget.widget_key)} ${t(
                                            'pivot_analytics.dashboard_layout.move_down',
                                        )}`}
                                    >
                                        <ArrowDown className="h-4 w-4" />
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </div>
                )}

                <DialogFooter className="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => resetMutation.mutate()}
                        disabled={isBusy || resetMutation.isPending}
                    >
                        <RotateCcw className="h-4 w-4" />
                        {t('pivot_analytics.dashboard_layout.reset')}
                    </Button>
                    <Button
                        type="button"
                        onClick={() =>
                            saveMutation.mutate(normalizeDraft(draft))
                        }
                        disabled={
                            isBusy || layoutQuery.isError || draft.length === 0
                        }
                    >
                        {t('pivot_analytics.dashboard_layout.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
