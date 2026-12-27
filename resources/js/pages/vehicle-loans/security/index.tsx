import { PageHeader } from '@/components/common/PageHeader';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useVehicleLoanPageText } from '@/components/vehicle-loans/useVehicleLoanPageText';
import { VehicleLoanStatusBadge } from '@/components/vehicle-loans/VehicleLoanStatusBadge';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { cn } from '@/lib/utils';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { useToastTranslator } from '@/utils/i18nFallback';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { CheckCircle2 } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link } from 'react-router-dom';
import { toast } from 'sonner';

interface SecurityLoan {
    id: number;
    ulid: string;
    code: string;
    status: string;
    requester_name: string;
    plate_number: string | null;
    driver_name: string | null;
    start_at: string;
    end_at: string;
    is_overdue?: boolean;
    approval_requests?: Array<{ status: string }>;
    pickup?: {
        id: number;
        ulid: string;
        key_handover_at: string | null;
    } | null;
}

type QueueFilter = 'all' | 'ready' | 'handed';

export default function VehicleLoanSecurityPage() {
    const queryClient = useQueryClient();
    const [search, setSearch] = useState('');
    const [filter, setFilter] = useState<QueueFilter>('all');
    const [pendingLoan, setPendingLoan] = useState<SecurityLoan | null>(null);
    const [processing, setProcessing] = useState(false);
    const submittingRef = useRef(false);
    const tToast = useToastTranslator('vehicle_loan_toast');
    const tPage = useVehicleLoanPageText();
    const { t } = useTranslation();

    const { data, isLoading } = useQuery({
        queryKey: ['vehicle-loans', 'security-queue'],
        queryFn: async () => {
            const response = await axios.get(
                '/api/vehicle-loans/security-queue',
            );
            return response.data.data as SecurityLoan[];
        },
    });

    const loans = useMemo(() => data ?? [], [data]);

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();

        return loans.filter((loan) => {
            const handed = Boolean(loan.pickup?.key_handover_at);
            const ready = Boolean(loan.pickup) && !handed;

            if (filter === 'ready' && !ready) return false;
            if (filter === 'handed' && !handed) return false;

            if (!term) return true;

            return [
                loan.code,
                loan.requester_name,
                loan.plate_number,
                loan.driver_name,
            ]
                .filter(Boolean)
                .some((value) => String(value).toLowerCase().includes(term));
        });
    }, [loans, filter, search]);

    async function confirmHandover() {
        if (!pendingLoan || submittingRef.current) return;

        const pickupUlid = pendingLoan.pickup?.ulid;
        if (!pickupUlid) return;

        submittingRef.current = true;
        setProcessing(true);

        try {
            await axios.post(
                `/api/vehicle-loans/pickups/${pickupUlid}/handover`,
            );
            toast.success(
                tToast('security_key_handed_over', 'Kunci diserahkan.'),
            );
            setPendingLoan(null);
            void queryClient.invalidateQueries({
                queryKey: ['vehicle-loans', 'security-queue'],
            });
            void queryClient.invalidateQueries({
                queryKey: ['vehicle-loans', 'dashboard'],
            });
        } catch {
            // Keep the dialog open so the user can retry safely.
            toast.error(
                tToast(
                    'security_handover_failed',
                    'Gagal menyerahkan kunci. Pastikan persetujuan sudah final.',
                ),
            );
        } finally {
            submittingRef.current = false;
            setProcessing(false);
        }
    }

    return (
        <AppLayout
            breadcrumbs={[
                {
                    title: tPage('security.breadcrumb', 'Antrean Keamanan'),
                    href: '/vehicle-loans/security',
                },
            ]}
        >
            <Helmet>
                <title>
                    {tPage(
                        'security.title_tag',
                        'Antrean Keamanan — Peminjaman Kendaraan',
                    )}
                </title>
            </Helmet>
            <div className="mx-auto w-full max-w-7xl space-y-4 p-4 md:p-6">
                <PageHeader
                    title={tPage('security.title', 'Antrean Keamanan')}
                    description={tPage(
                        'security.description',
                        'Verifikasi status persetujuan sebelum menyerahkan kunci kendaraan.',
                    )}
                />

                <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_220px_auto] sm:items-end">
                    <div className="grid gap-1">
                        <Label htmlFor="security-search" className="text-xs">
                            {tPage('security.search_label', 'Cari')}
                        </Label>
                        <Input
                            id="security-search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            className="h-11 sm:h-8"
                            placeholder={tPage(
                                'security.search_placeholder',
                                'Cari kode atau plat',
                            )}
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="security-filter" className="text-xs">
                            {tPage(
                                'security.queue_status_label',
                                'Status antrean',
                            )}
                        </Label>
                        <Select
                            value={filter}
                            onValueChange={(value) =>
                                setFilter(value as QueueFilter)
                            }
                        >
                            <SelectTrigger
                                id="security-filter"
                                className="h-11 sm:h-8"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    {tPage(
                                        'security.filter_all',
                                        'Semua permintaan',
                                    )}
                                </SelectItem>
                                <SelectItem value="ready">
                                    {tPage(
                                        'security.filter_ready',
                                        'Siap diserahkan',
                                    )}
                                </SelectItem>
                                <SelectItem value="handed">
                                    {tPage(
                                        'security.filter_handed',
                                        'Sudah diserahkan',
                                    )}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <p
                        className="text-sm text-muted-foreground"
                        aria-live="polite"
                    >
                        {tPage('security.count_suffix', '{count} permintaan', {
                            count: String(filtered.length),
                        })}
                    </p>
                </div>

                {isLoading && (
                    <Card>
                        <CardContent className="py-10 text-center text-sm text-muted-foreground">
                            {tPage(
                                'security.loading',
                                'Memuat antrean keamanan...',
                            )}
                        </CardContent>
                    </Card>
                )}
                {!isLoading && filtered.length === 0 && (
                    <Card>
                        <CardContent className="space-y-3 py-10 text-center">
                            <div>
                                <p className="font-medium">
                                    {tPage(
                                        'security.empty_title',
                                        'Tidak ada permintaan pada filter ini',
                                    )}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {tPage(
                                        'security.empty_hint',
                                        'Ubah filter atau kata pencarian untuk melihat antrean lain.',
                                    )}
                                </p>
                            </div>
                            <Button
                                variant="outline"
                                size="sm"
                                className="max-md:min-h-11"
                                onClick={() => {
                                    setFilter('all');
                                    setSearch('');
                                }}
                            >
                                {tPage('security.show_all', 'Tampilkan Semua')}
                            </Button>
                        </CardContent>
                    </Card>
                )}
                {!isLoading && filtered.length > 0 && (
                    <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {filtered.map((loan) => {
                            const handed = Boolean(
                                loan.pickup?.key_handover_at,
                            );
                            const ready = Boolean(loan.pickup) && !handed;
                            const approvalStatus =
                                loan.approval_requests?.[0]?.status;

                            return (
                                <Card key={loan.id} className="gap-0 py-0">
                                    <CardContent className="flex flex-1 flex-col gap-3 p-4">
                                        <div className="flex flex-col gap-2 md:min-h-14">
                                            <div className="flex min-w-0 items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="font-semibold">
                                                        {loan.code}
                                                    </p>
                                                    <p className="truncate text-xs text-muted-foreground">
                                                        {tPage(
                                                            'detail.requester',
                                                            'Peminjam',
                                                        )}
                                                        : {loan.requester_name}
                                                    </p>
                                                </div>
                                                <VehicleLoanStatusBadge
                                                    loan={loan}
                                                />
                                            </div>
                                            <div
                                                className={cn(
                                                    'md:min-h-6',
                                                    !loan.is_overdue &&
                                                        'max-md:hidden',
                                                )}
                                            >
                                                {loan.is_overdue && (
                                                    <span className="inline-flex rounded-full bg-destructive-soft px-2 py-1 text-xs font-medium text-destructive-foreground">
                                                        {tPage(
                                                            'security.overdue_badge',
                                                            'Terlambat',
                                                        )}
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                        <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 text-sm">
                                            <dt className="text-muted-foreground">
                                                {tPage(
                                                    'detail.vehicle',
                                                    'Kendaraan',
                                                )}
                                            </dt>
                                            <dd>{loan.plate_number ?? '-'}</dd>
                                            <dt className="text-muted-foreground">
                                                {tPage(
                                                    'detail.driver',
                                                    'Pengemudi',
                                                )}
                                            </dt>
                                            <dd>{loan.driver_name ?? '-'}</dd>
                                            <dt className="text-muted-foreground">
                                                {tPage('detail.start', 'Mulai')}
                                            </dt>
                                            <dd>
                                                {formatDateTimeByRegionalSettings(
                                                    loan.start_at,
                                                )}
                                            </dd>
                                            <dt className="text-muted-foreground">
                                                {tPage('detail.end', 'Selesai')}
                                            </dt>
                                            <dd>
                                                {formatDateTimeByRegionalSettings(
                                                    loan.end_at,
                                                )}
                                            </dd>
                                            <dt className="text-muted-foreground">
                                                {tPage(
                                                    'security.approval_label',
                                                    'Persetujuan',
                                                )}
                                            </dt>
                                            <dd>
                                                {approvalStatus ? (
                                                    approvalStatus ===
                                                    loan.status ? (
                                                        <span className="text-muted-foreground">
                                                            {tPage(
                                                                'security.approval_same_as_status',
                                                                'Sama dengan status',
                                                            )}
                                                        </span>
                                                    ) : (
                                                        <VehicleLoanStatusBadge
                                                            status={
                                                                approvalStatus
                                                            }
                                                        />
                                                    )
                                                ) : (
                                                    '-'
                                                )}
                                            </dd>
                                        </dl>
                                        <div className="mt-auto flex items-center justify-between gap-2 border-t pt-3">
                                            <div className="min-w-0">
                                                {handed && (
                                                    <span className="inline-flex items-center gap-1 text-xs font-medium text-success">
                                                        <CheckCircle2
                                                            className="size-4"
                                                            aria-hidden="true"
                                                        />
                                                        {tPage(
                                                            'security.key_handed_badge',
                                                            'Kunci sudah diserahkan',
                                                        )}
                                                    </span>
                                                )}
                                                {ready && (
                                                    <Button
                                                        size="sm"
                                                        className="min-h-11"
                                                        disabled={processing}
                                                        onClick={() =>
                                                            setPendingLoan(loan)
                                                        }
                                                    >
                                                        {tPage(
                                                            'security.handover_button',
                                                            'Serahkan Kunci',
                                                        )}
                                                    </Button>
                                                )}
                                                {!handed && !ready && (
                                                    <span className="text-xs text-muted-foreground">
                                                        {tPage(
                                                            'security.waiting_pickup',
                                                            'Menunggu pengambilan',
                                                        )}
                                                    </span>
                                                )}
                                            </div>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                className="min-h-11"
                                                asChild
                                            >
                                                <Link
                                                    to={`/vehicle-loans/${loan.ulid}`}
                                                >
                                                    {tPage(
                                                        'security.detail_button',
                                                        'Detail',
                                                    )}
                                                </Link>
                                            </Button>
                                        </div>
                                    </CardContent>
                                </Card>
                            );
                        })}
                    </div>
                )}
            </div>

            <AlertDialog
                open={pendingLoan !== null}
                onOpenChange={(next) => {
                    if (!next && !processing) setPendingLoan(null);
                }}
            >
                <AlertDialogContent>
                    {pendingLoan && (
                        <>
                            <AlertDialogHeader>
                                <AlertDialogTitle>
                                    {tPage(
                                        'security.handover_button',
                                        'Serahkan Kunci',
                                    )}
                                </AlertDialogTitle>
                                <AlertDialogDescription asChild>
                                    <div className="space-y-3">
                                        <p className="text-base font-semibold text-foreground">
                                            {pendingLoan.code}
                                        </p>
                                        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                                            <dt className="text-muted-foreground">
                                                {tPage(
                                                    'detail.requester',
                                                    'Peminjam',
                                                )}
                                            </dt>
                                            <dd className="text-foreground">
                                                {pendingLoan.requester_name}
                                            </dd>
                                            <dt className="text-muted-foreground">
                                                {tPage(
                                                    'detail.vehicle',
                                                    'Kendaraan',
                                                )}
                                            </dt>
                                            <dd className="text-foreground">
                                                {pendingLoan.plate_number ??
                                                    '-'}
                                            </dd>
                                            <dt className="text-muted-foreground">
                                                {tPage('detail.start', 'Mulai')}
                                            </dt>
                                            <dd className="text-foreground">
                                                {formatDateTimeByRegionalSettings(
                                                    pendingLoan.start_at,
                                                )}
                                            </dd>
                                            <dt className="text-muted-foreground">
                                                {tPage('detail.end', 'Selesai')}
                                            </dt>
                                            <dd className="text-foreground">
                                                {formatDateTimeByRegionalSettings(
                                                    pendingLoan.end_at,
                                                )}
                                            </dd>
                                        </dl>
                                    </div>
                                </AlertDialogDescription>
                            </AlertDialogHeader>
                            <AlertDialogFooter>
                                <AlertDialogCancel
                                    className="min-h-11"
                                    disabled={processing}
                                    onClick={() => setPendingLoan(null)}
                                >
                                    {t('common.cancel')}
                                </AlertDialogCancel>
                                <AlertDialogAction
                                    className="min-h-11"
                                    disabled={processing}
                                    onClick={(event) => {
                                        event.preventDefault();
                                        void confirmHandover();
                                    }}
                                >
                                    {processing
                                        ? t('common.saving')
                                        : t('common.confirm')}
                                </AlertDialogAction>
                            </AlertDialogFooter>
                        </>
                    )}
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}
