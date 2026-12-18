'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { History, Pencil, Play, Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { PivotDeliveryHistoryDialog } from './PivotDeliveryHistoryDialog';
import { PivotScheduleDialog } from './PivotScheduleDialog';
import {
    apiErrorMessage,
    formatHourWib,
    formatWibDateTime,
    type PaginatedResponse,
    type PivotBranchOption,
    type PivotDefinitionOption,
    type PivotSchedule,
    type PivotSchedulePayload,
    type PivotUserOption,
} from './types';

type PivotSchedulesPanelProps = {
    definitions: PivotDefinitionOption[];
};

export function PivotSchedulesPanel({
    definitions,
}: Readonly<PivotSchedulesPanelProps>) {
    const { t, locale } = useTranslation();
    const { can } = usePermissions();
    const { user } = useAuth();

    const canSchedule = can('pivot_report.schedule');
    const canListUsers = can('user');
    const canListBranches = can('branch');

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editingSchedule, setEditingSchedule] =
        useState<PivotSchedule | null>(null);
    const [saving, setSaving] = useState(false);
    const [deletingSchedule, setDeletingSchedule] =
        useState<PivotSchedule | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [runningUlid, setRunningUlid] = useState<string | null>(null);
    const [historySchedule, setHistorySchedule] =
        useState<PivotSchedule | null>(null);

    const schedulesQuery = useQuery({
        queryKey: ['pivot-schedules'],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<PivotSchedule>>(
                '/api/pivot-schedules',
                { params: { per_page: 100 } },
            );

            return data.data;
        },
    });

    const usersQuery = useQuery({
        queryKey: ['pivot-schedule-users'],
        enabled: canListUsers,
        queryFn: async () => {
            const { data } = await axios.get<{
                data: PivotUserOption[];
            }>('/api/users');

            return data.data;
        },
    });

    const branchesQuery = useQuery({
        queryKey: ['pivot-schedule-branches'],
        enabled: canListBranches,
        queryFn: async () => {
            const { data } = await axios.get<
                PaginatedResponse<PivotBranchOption>
            >('/api/branches', { params: { per_page: 100 } });

            return data.data;
        },
    });

    const userOptions = useMemo(() => {
        const map = new Map<number, PivotUserOption>();

        if (user) {
            map.set(user.id, { id: user.id, name: user.name });
        }

        for (const item of usersQuery.data ?? []) {
            if (!map.has(item.id)) {
                map.set(item.id, { id: item.id, name: item.name });
            }
        }

        return [...map.values()].sort((left, right) =>
            left.name.localeCompare(right.name),
        );
    }, [user, usersQuery.data]);

    const branchOptions = useMemo(
        () => branchesQuery.data ?? [],
        [branchesQuery.data],
    );

    const definitionById = useMemo(
        () =>
            new Map(
                definitions.map((definition) => [definition.id, definition]),
            ),
        [definitions],
    );

    const branchById = useMemo(
        () => new Map(branchOptions.map((branch) => [branch.id, branch.name])),
        [branchOptions],
    );

    const branchLabel = (schedule: PivotSchedule): string =>
        schedule.branch_id === null
            ? t('pivot_bi.schedule_branch_all')
            : (branchById.get(schedule.branch_id) ?? `#${schedule.branch_id}`);

    const definitionLabel = (schedule: PivotSchedule): string => {
        const definition = definitionById.get(
            schedule.pivot_report_definition_id,
        );

        return (
            definition?.name ??
            t('pivot_bi.schedule_definition_missing', {
                id: String(schedule.pivot_report_definition_id),
            })
        );
    };

    const timingLabel = (schedule: PivotSchedule): string => {
        const parts = [t(`pivot_bi.frequency_${schedule.frequency}`)];

        if (schedule.frequency === 'weekly' && schedule.day_of_week !== null) {
            parts.push(t(`pivot_bi.weekday_${schedule.day_of_week}`));
        }

        if (
            schedule.frequency === 'monthly' &&
            schedule.day_of_month !== null
        ) {
            parts.push(
                t('pivot_bi.schedule_day_of_month_value', {
                    day: String(schedule.day_of_month),
                }),
            );
        }

        parts.push(formatHourWib(schedule.run_hour_wib));

        return parts.join(' · ');
    };

    const channelsLabel = (schedule: PivotSchedule): string =>
        schedule.delivery_channels
            .map((channel) =>
                channel === 'in_app'
                    ? t('pivot_bi.schedule_channel_in_app')
                    : t('pivot_bi.schedule_channel_email'),
            )
            .join(', ');

    const openCreate = (): void => {
        setEditingSchedule(null);
        setDialogOpen(true);
    };

    const openEdit = (schedule: PivotSchedule): void => {
        setEditingSchedule(schedule);
        setDialogOpen(true);
    };

    const submitSchedule = async (
        payload: PivotSchedulePayload,
    ): Promise<void> => {
        setSaving(true);

        try {
            if (editingSchedule) {
                await axios.put(
                    `/api/pivot-schedules/${editingSchedule.ulid}`,
                    payload,
                );
            } else {
                await axios.post('/api/pivot-schedules', payload);
            }

            await schedulesQuery.refetch();
            setDialogOpen(false);
            setEditingSchedule(null);
            toast.success(t('pivot_bi.schedule_saved'));
        } catch (error) {
            toast.error(
                apiErrorMessage(error, t('pivot_bi.schedule_save_failed')),
            );
        } finally {
            setSaving(false);
        }
    };

    const confirmDelete = async (): Promise<void> => {
        if (!deletingSchedule) {
            return;
        }

        setDeleting(true);

        try {
            await axios.delete(`/api/pivot-schedules/${deletingSchedule.ulid}`);
            setDeletingSchedule(null);
            await schedulesQuery.refetch();
            toast.success(t('pivot_bi.schedule_deleted'));
        } catch (error) {
            toast.error(
                apiErrorMessage(error, t('pivot_bi.schedule_delete_failed')),
            );
        } finally {
            setDeleting(false);
        }
    };

    const runNow = async (schedule: PivotSchedule): Promise<void> => {
        setRunningUlid(schedule.ulid);

        try {
            await axios.post(`/api/pivot-schedules/${schedule.ulid}/run-now`);
            await schedulesQuery.refetch();
            toast.success(t('pivot_bi.schedule_run_now_done'));
        } catch (error) {
            toast.error(
                apiErrorMessage(error, t('pivot_bi.schedule_run_now_failed')),
            );
        } finally {
            setRunningUlid(null);
        }
    };

    const schedules = schedulesQuery.data ?? [];

    return (
        <>
            <Card data-testid="pivot-schedules-panel">
                <CardHeader>
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="min-w-0 space-y-1">
                            <CardTitle>
                                {t('pivot_bi.schedules_title')}
                            </CardTitle>
                            <CardDescription>
                                {t('pivot_bi.schedules_description')}
                            </CardDescription>
                        </div>
                        {canSchedule ? (
                            <Button
                                type="button"
                                data-testid="pivot-schedule-add"
                                onClick={openCreate}
                            >
                                <Plus className="size-3.5" />
                                {t('pivot_bi.schedule_create')}
                            </Button>
                        ) : null}
                    </div>
                </CardHeader>
                <CardContent className="grid gap-3">
                    {schedulesQuery.isLoading ? (
                        <div className="grid gap-3">
                            <Skeleton className="h-24 w-full" />
                            <Skeleton className="h-24 w-full" />
                        </div>
                    ) : null}

                    {!schedulesQuery.isLoading && schedulesQuery.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('pivot_bi.schedules_load_failed')}
                        />
                    ) : null}

                    {!schedulesQuery.isLoading &&
                    !schedulesQuery.isError &&
                    schedules.length === 0 ? (
                        <p className="py-8 text-center text-sm text-muted-foreground">
                            {t('pivot_bi.schedules_empty')}
                        </p>
                    ) : null}

                    {!schedulesQuery.isLoading &&
                        !schedulesQuery.isError &&
                        schedules.map((schedule) => (
                            <div
                                key={schedule.ulid}
                                data-testid="pivot-schedule-row"
                                className="grid min-w-0 gap-3 rounded-lg bg-secondary p-4 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-start"
                            >
                                <div className="min-w-0 space-y-2">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="min-w-0 font-medium break-words">
                                            {schedule.name}
                                        </span>
                                        <Badge
                                            variant={
                                                schedule.is_active
                                                    ? 'success'
                                                    : 'outline'
                                            }
                                        >
                                            {schedule.is_active
                                                ? t('pivot_bi.schedule_active')
                                                : t(
                                                      'pivot_bi.schedule_inactive',
                                                  )}
                                        </Badge>
                                        <Badge variant="secondary">
                                            {schedule.export_format.toUpperCase()}
                                        </Badge>
                                    </div>
                                    <p className="text-xs break-words text-muted-foreground">
                                        {definitionLabel(schedule)}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {timingLabel(schedule)} ·{' '}
                                        {t(
                                            `pivot_bi.window_${schedule.date_window}`,
                                        )}
                                    </p>
                                    <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
                                        <span>
                                            {t('pivot_bi.schedule_branch')}:{' '}
                                            {branchLabel(schedule)}
                                        </span>
                                        <span>
                                            {t('pivot_bi.schedule_channels')}:{' '}
                                            {channelsLabel(schedule)}
                                        </span>
                                        <span className="tabular-nums">
                                            {t('pivot_bi.schedule_next_run')}:{' '}
                                            {formatWibDateTime(
                                                schedule.next_run_at,
                                                locale,
                                            )}
                                        </span>
                                        <span className="tabular-nums">
                                            {t('pivot_bi.schedule_last_run')}:{' '}
                                            {formatWibDateTime(
                                                schedule.last_run_at,
                                                locale,
                                            )}
                                        </span>
                                    </div>
                                </div>

                                <div className="flex flex-wrap gap-2 lg:justify-end">
                                    {canSchedule ? (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            data-testid="pivot-schedule-run-now"
                                            disabled={
                                                runningUlid === schedule.ulid
                                            }
                                            onClick={() => {
                                                void runNow(schedule);
                                            }}
                                        >
                                            <Play className="size-3.5" />
                                            {t('pivot_bi.schedule_run_now')}
                                        </Button>
                                    ) : null}
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        data-testid="pivot-schedule-history"
                                        onClick={() =>
                                            setHistorySchedule(schedule)
                                        }
                                    >
                                        <History className="size-3.5" />
                                        {t('pivot_bi.schedule_history')}
                                    </Button>
                                    {canSchedule ? (
                                        <>
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                size="sm"
                                                data-testid="pivot-schedule-edit"
                                                onClick={() =>
                                                    openEdit(schedule)
                                                }
                                            >
                                                <Pencil className="size-3.5" />
                                                {t('pivot_bi.schedule_edit')}
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="destructive-soft"
                                                size="sm"
                                                data-testid="pivot-schedule-delete"
                                                onClick={() =>
                                                    setDeletingSchedule(
                                                        schedule,
                                                    )
                                                }
                                            >
                                                <Trash2 className="size-3.5" />
                                                {t('pivot_bi.schedule_delete')}
                                            </Button>
                                        </>
                                    ) : null}
                                </div>
                            </div>
                        ))}
                </CardContent>
            </Card>

            <PivotScheduleDialog
                open={dialogOpen}
                onOpenChange={(open) => {
                    setDialogOpen(open);

                    if (!open) {
                        setEditingSchedule(null);
                    }
                }}
                schedule={editingSchedule}
                definitions={definitions}
                users={userOptions}
                branches={branchOptions}
                currentUserId={user?.id ?? null}
                saving={saving}
                onSubmit={submitSchedule}
            />

            {historySchedule ? (
                <PivotDeliveryHistoryDialog
                    schedule={historySchedule}
                    users={userOptions}
                    onClose={() => setHistorySchedule(null)}
                />
            ) : null}

            <DeleteConfirmationDialog
                open={deletingSchedule !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeletingSchedule(null);
                    }
                }}
                item={deletingSchedule}
                isLoading={deleting}
                title={t('pivot_bi.schedule_delete_title')}
                getDeleteMessage={(schedule) =>
                    t('pivot_bi.schedule_delete_confirm', {
                        name: schedule.name,
                    })
                }
                onConfirm={() => {
                    void confirmDelete();
                }}
            />
        </>
    );
}
