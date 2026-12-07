'use client';

import {
    createSelectFilterField,
    createSimpleEntityFilterFields,
    type FieldDescriptor,
    type SelectOption,
} from '@/components/common/filters';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { useTranslatableText } from '@/components/common/TranslatedText';
import { resolveOpenRecord } from '@/components/hr-ess/essAttendanceClock';
import {
    essAttendanceColumns,
    toEssAttendanceRow,
    type EssAttendanceRow,
} from '@/components/hr-ess/essColumns';
import { essLabel } from '@/components/hr-ess/essLabels';
import { HrLeaveTabPanel } from '@/components/hr-leaves/HrLeaveTabPanel';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type EssAttendanceRecord } from '@/types/hr-ess';
import { handleApiError } from '@/utils/errorHandling';
import { formatDate, formatTime } from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { format, subDays, subMonths } from 'date-fns';
import { LogIn, LogOut } from 'lucide-react';
import { useMemo } from 'react';
import { toast } from 'sonner';

const QUERY_KEY = 'ess-attendance';
const ENDPOINT = '/api/ess/attendance';
const MONTH_OPTIONS_COUNT = 6;

type ClockAction = 'clock-in' | 'clock-out';

function useClockActions() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: async (action: ClockAction) => {
            const response = await axios.post(`${ENDPOINT}/${action}`, {
                source: 'web',
            });
            return { action, message: response.data?.message as string };
        },
        onSuccess: ({ message }) => {
            toast.success(message || t('page.hr_ess.clock_done'));
            void queryClient.invalidateQueries({ queryKey: [QUERY_KEY] });
        },
        onError: (error) => {
            handleApiError(error, t('page.hr_ess.clock_failed'));
        },
    });
}

function ClockCard({ hasBranch }: Readonly<{ hasBranch: boolean }>) {
    const { t } = useTranslation();
    const now = new Date();
    const today = format(now, 'yyyy-MM-dd');
    const yesterday = format(subDays(now, 1), 'yyyy-MM-dd');
    const clock = useClockActions();
    const { data, isLoading } = useQuery({
        queryKey: [QUERY_KEY, 'today'],
        queryFn: async () => {
            const response = await axios.get<{ data: EssAttendanceRecord[] }>(
                ENDPOINT,
                { params: { per_page: 3 } },
            );
            return response.data.data;
        },
    });

    const record = resolveOpenRecord(data ?? [], today, yesterday);
    const clockedIn = Boolean(record?.clock_in_at);
    const clockedOut = Boolean(record?.clock_out_at);
    let hint = t('page.hr_ess.clock_hint_idle');
    if (clockedOut) {
        hint = t('page.hr_ess.clock_hint_done');
    } else if (clockedIn) {
        hint = t('page.hr_ess.clock_hint_working');
    }

    return (
        <Card data-testid="ess-clock-card" className="gap-3 py-4">
            <CardHeader className="flex flex-row items-start justify-between gap-2 px-4">
                <div className="min-w-0">
                    <CardTitle className="text-base">
                        {t('page.hr_ess.today_title')}
                    </CardTitle>
                    <p className="text-sm text-muted-foreground">
                        {formatDate(today)}
                    </p>
                </div>
                {record ? <StatusBadgeLabel status={record.status} /> : null}
            </CardHeader>
            <CardContent className="grid gap-3 px-4">
                <dl className="grid grid-cols-2 gap-3 text-sm">
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            {t('page.hr_ess.col_clock_in')}
                        </dt>
                        <dd
                            className="font-medium tabular-nums"
                            data-testid="ess-clock-in-time"
                        >
                            {formatTime(record?.clock_in_at)}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            {t('page.hr_ess.col_clock_out')}
                        </dt>
                        <dd
                            className="font-medium tabular-nums"
                            data-testid="ess-clock-out-time"
                        >
                            {formatTime(record?.clock_out_at)}
                        </dd>
                    </div>
                </dl>
                <p className="text-sm text-muted-foreground">{hint}</p>
                <div className="grid grid-cols-2 gap-2">
                    <Button
                        className="h-11"
                        disabled={
                            !hasBranch ||
                            isLoading ||
                            clockedIn ||
                            clock.isPending
                        }
                        onClick={() => clock.mutate('clock-in')}
                    >
                        <LogIn className="mr-2 size-4" aria-hidden="true" />
                        {t('page.hr_ess.clock_in')}
                    </Button>
                    <Button
                        className="h-11"
                        variant="outline"
                        disabled={
                            !hasBranch ||
                            isLoading ||
                            !clockedIn ||
                            clockedOut ||
                            clock.isPending
                        }
                        onClick={() => clock.mutate('clock-out')}
                    >
                        <LogOut className="mr-2 size-4" aria-hidden="true" />
                        {t('page.hr_ess.clock_out')}
                    </Button>
                </div>
            </CardContent>
        </Card>
    );
}

function monthOptions(): SelectOption[] {
    const now = new Date();

    return Array.from({ length: MONTH_OPTIONS_COUNT }, (_, index) => {
        const date = subMonths(now, index);

        return {
            value: format(date, 'yyyy-MM'),
            label: format(date, 'MM/yyyy'),
        };
    });
}

const SEARCH_LABEL = essLabel('search_attendance', 'Search status or notes...');

/** Tab Absensi Saya: tombol Clock-In/Out mandiri + riwayat absensi bulanan. */
export function EssAttendanceTab({
    hasBranch,
}: Readonly<{ hasBranch: boolean }>) {
    const { t } = useTranslation();
    const columns = useMemo(() => essAttendanceColumns, []);
    const currentMonth = format(new Date(), 'yyyy-MM');
    const monthLabel = useTranslatableText(essLabel('filter_month', 'Month'));
    const allLabel = useTranslatableText(
        essLabel('filter_all_months', 'All months'),
    );
    const filterFields: FieldDescriptor[] = useMemo(
        () => [
            ...createSimpleEntityFilterFields(SEARCH_LABEL),
            createSelectFilterField(
                'month',
                monthLabel,
                monthOptions(),
                allLabel,
            ),
        ],
        [monthLabel, allLabel],
    );

    return (
        <div className="grid gap-3" data-testid="ess-attendance-tab">
            <ClockCard hasBranch={hasBranch} />
            <HrLeaveTabPanel<EssAttendanceRecord, EssAttendanceRow, never>
                columns={columns}
                mapRow={toEssAttendanceRow}
                apiEndpoint={ENDPOINT}
                queryKey={[QUERY_KEY]}
                entityName={t('page.hr_ess.tab_attendance')}
                searchPlaceholder={SEARCH_LABEL}
                initialFilters={{ search: '', month: currentMonth }}
                filterFields={filterFields}
            />
        </div>
    );
}
