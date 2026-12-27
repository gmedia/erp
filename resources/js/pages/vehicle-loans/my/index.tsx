import { PageHeader } from '@/components/common/PageHeader';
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useVehicleLoanPageText } from '@/components/vehicle-loans/useVehicleLoanPageText';
import { VehicleLoanStatusBadge } from '@/components/vehicle-loans/VehicleLoanStatusBadge';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { cn } from '@/lib/utils';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import {
    AWAITING_KEY_HANDOVER,
    vehicleLoanDisplayStatus,
} from '@/utils/vehicle-loan-status';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useSearchParams } from 'react-router-dom';

const HIGHLIGHT_DURATION_MS = 4000;

interface MyLoan {
    id: number;
    ulid: string;
    code: string;
    status: string;
    start_at: string | null;
    end_at: string | null;
    plate_number: string | null;
    pickup?: { key_handover_at: string | null } | null;
}

const STATUS_FILTERS = [
    'all',
    'pending',
    'in_progress',
    'approved',
    'pickup_done',
    'returned',
    'rejected',
    'cancelled',
    'draft',
] as const;

type StatusFilter = (typeof STATUS_FILTERS)[number];

export default function VehicleLoanMyPage() {
    const tPage = useVehicleLoanPageText();
    const [status, setStatus] = useState<StatusFilter>('all');
    const [search, setSearch] = useState('');
    const [searchParams] = useSearchParams();
    const highlightParam = searchParams.get('highlight');
    const [highlightId, setHighlightId] = useState<string | null>(
        highlightParam,
    );
    const highlightNodeRef = useRef<HTMLElement | null>(null);

    useEffect(() => {
        setHighlightId(highlightParam);
    }, [highlightParam]);

    useEffect(() => {
        if (!highlightId) return;

        const timer = window.setTimeout(
            () => setHighlightId(null),
            HIGHLIGHT_DURATION_MS,
        );

        return () => window.clearTimeout(timer);
    }, [highlightId]);

    function clearHighlight() {
        setHighlightId(null);
    }

    const { data, isLoading } = useQuery({
        queryKey: ['vehicle-loans', 'mine'],
        queryFn: async () => {
            const response = await axios.get(
                '/api/vehicle-loans?mine=1&per_page=100',
            );
            return response.data.data as MyLoan[];
        },
    });

    const loans = useMemo(() => data ?? [], [data]);

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();

        return loans.filter((loan) => {
            if (status !== 'all' && loan.status !== status) return false;
            if (!term) return true;

            return loan.code.toLowerCase().includes(term);
        });
    }, [loans, status, search]);

    useEffect(() => {
        if (!highlightId || !highlightNodeRef.current) return;

        highlightNodeRef.current.scrollIntoView({
            behavior: 'smooth',
            block: 'center',
        });
    }, [highlightId, filtered]);

    function highlightProps(loanUlid: string) {
        const isHighlighted = highlightId === loanUlid;

        return {
            ref: isHighlighted
                ? (node: HTMLElement | null) => {
                      highlightNodeRef.current = node;
                  }
                : undefined,
            'data-highlighted': isHighlighted ? 'true' : undefined,
            className: isHighlighted
                ? 'bg-accent outline-2 -outline-offset-2 outline-primary/60 transition-colors'
                : 'transition-colors',
        };
    }

    function actionFor(loan: MyLoan) {
        const displayStatus = vehicleLoanDisplayStatus(loan);

        if (loan.status === 'approved') {
            return {
                label: tPage('my.action_pickup', 'Lanjutkan Pengambilan'),
                to: '/vehicle-loans/pickup',
            };
        }
        if (displayStatus === AWAITING_KEY_HANDOVER) {
            return null;
        }
        if (loan.status === 'pickup_done') {
            return {
                label: tPage('my.action_return', 'Lanjutkan Pengembalian'),
                to: '/vehicle-loans/return',
            };
        }
        return null;
    }

    return (
        <AppLayout
            breadcrumbs={[
                {
                    title: tPage('request.breadcrumb', 'Peminjaman Kendaraan'),
                    href: '/vehicle-loans/request',
                },
                {
                    title: tPage('my.breadcrumb', 'Peminjaman Saya'),
                    href: '/vehicle-loans/my',
                },
            ]}
        >
            <Helmet>
                <title>{tPage('my.title_tag', 'Peminjaman Saya')}</title>
            </Helmet>
            <div
                className="mx-auto w-full max-w-7xl space-y-4 p-4 md:p-6"
                onPointerDown={clearHighlight}
                onKeyDown={clearHighlight}
            >
                <PageHeader
                    title={tPage('my.title', 'Peminjaman Saya')}
                    description={tPage(
                        'my.description',
                        'Pantau status permintaan peminjaman kendaraan Anda.',
                    )}
                />

                <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_220px] sm:items-end">
                    <div className="grid gap-1">
                        <Label htmlFor="my-loans-search" className="text-xs">
                            {tPage('my.search_label', 'Cari')}
                        </Label>
                        <Input
                            id="my-loans-search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            className="h-11 sm:h-8"
                            placeholder={tPage(
                                'my.search_placeholder',
                                'Cari kode peminjaman',
                            )}
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="my-loans-status" className="text-xs">
                            {tPage('my.status_label', 'Status')}
                        </Label>
                        <Select
                            value={status}
                            onValueChange={(value) =>
                                setStatus(value as StatusFilter)
                            }
                        >
                            <SelectTrigger
                                id="my-loans-status"
                                className="h-11 sm:h-8"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {STATUS_FILTERS.map((value) => (
                                    <SelectItem key={value} value={value}>
                                        {value === 'all'
                                            ? tPage(
                                                  'my.filter_all',
                                                  'Semua status',
                                              )
                                            : tPage(`status.${value}`, value)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </div>

                {isLoading && (
                    <Card>
                        <CardContent className="py-10 text-center text-sm text-muted-foreground">
                            {tPage('my.loading', 'Memuat peminjaman...')}
                        </CardContent>
                    </Card>
                )}

                {!isLoading && filtered.length === 0 && (
                    <Card>
                        <CardContent className="space-y-3 py-10 text-center">
                            <div>
                                <p className="font-medium">
                                    {tPage(
                                        'my.empty_title',
                                        'Belum ada peminjaman',
                                    )}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {tPage(
                                        'my.empty_hint',
                                        'Ubah filter atau kata pencarian, atau buat permintaan baru.',
                                    )}
                                </p>
                            </div>
                            <Button
                                variant="outline"
                                size="sm"
                                className="max-md:min-h-11"
                                asChild
                            >
                                <Link to="/vehicle-loans/request">
                                    {tPage('my.new_request', 'Permintaan Baru')}
                                </Link>
                            </Button>
                        </CardContent>
                    </Card>
                )}

                {!isLoading && filtered.length > 0 && (
                    <>
                        <div className="grid gap-3 md:hidden">
                            {filtered.map((loan) => {
                                const action = actionFor(loan);
                                const highlight = highlightProps(loan.ulid);
                                return (
                                    <Card
                                        key={loan.id}
                                        ref={highlight.ref}
                                        data-highlighted={
                                            highlight['data-highlighted']
                                        }
                                        className={cn(
                                            'gap-0 py-0',
                                            highlight.className,
                                        )}
                                    >
                                        <CardContent className="flex flex-col gap-3 p-4">
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="font-semibold">
                                                        {loan.code}
                                                    </p>
                                                    <p className="truncate text-xs text-muted-foreground">
                                                        {loan.plate_number ??
                                                            '-'}
                                                    </p>
                                                </div>
                                                <VehicleLoanStatusBadge
                                                    loan={loan}
                                                />
                                            </div>
                                            <p className="text-sm">
                                                {formatDateTimeByRegionalSettings(
                                                    loan.start_at,
                                                )}{' '}
                                                –{' '}
                                                {formatDateTimeByRegionalSettings(
                                                    loan.end_at,
                                                )}
                                            </p>
                                            <div className="flex flex-wrap items-center gap-2 border-t pt-3">
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="min-h-11 grow"
                                                    asChild
                                                >
                                                    <Link
                                                        to={`/vehicle-loans/${loan.ulid}`}
                                                    >
                                                        {tPage(
                                                            'my.action_detail',
                                                            'Detail',
                                                        )}
                                                    </Link>
                                                </Button>
                                                {action && (
                                                    <Button
                                                        size="sm"
                                                        className="min-h-11 grow"
                                                        asChild
                                                    >
                                                        <Link to={action.to}>
                                                            {action.label}
                                                        </Link>
                                                    </Button>
                                                )}
                                            </div>
                                        </CardContent>
                                    </Card>
                                );
                            })}
                        </div>

                        <Card className="hidden md:block">
                            <CardContent className="p-0">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {tPage('my.col_code', 'Kode')}
                                            </TableHead>
                                            <TableHead>
                                                {tPage(
                                                    'my.col_vehicle',
                                                    'Kendaraan',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {tPage(
                                                    'my.col_period',
                                                    'Periode',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {tPage(
                                                    'my.col_status',
                                                    'Status',
                                                )}
                                            </TableHead>
                                            <TableHead className="text-right">
                                                {tPage('my.col_action', 'Aksi')}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {filtered.map((loan) => {
                                            const action = actionFor(loan);
                                            const highlight = highlightProps(
                                                loan.ulid,
                                            );
                                            return (
                                                <TableRow
                                                    key={loan.id}
                                                    ref={highlight.ref}
                                                    data-highlighted={
                                                        highlight[
                                                            'data-highlighted'
                                                        ]
                                                    }
                                                    className={
                                                        highlight.className
                                                    }
                                                >
                                                    <TableCell className="font-medium">
                                                        {loan.code}
                                                    </TableCell>
                                                    <TableCell>
                                                        {loan.plate_number ??
                                                            '-'}
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap tabular-nums">
                                                        {formatDateTimeByRegionalSettings(
                                                            loan.start_at,
                                                        )}{' '}
                                                        –{' '}
                                                        {formatDateTimeByRegionalSettings(
                                                            loan.end_at,
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        <VehicleLoanStatusBadge
                                                            loan={loan}
                                                        />
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        <div className="flex justify-end gap-2">
                                                            <Button
                                                                size="sm"
                                                                variant="outline"
                                                                asChild
                                                            >
                                                                <Link
                                                                    to={`/vehicle-loans/${loan.ulid}`}
                                                                >
                                                                    {tPage(
                                                                        'my.action_detail',
                                                                        'Detail',
                                                                    )}
                                                                </Link>
                                                            </Button>
                                                            {action && (
                                                                <Button
                                                                    size="sm"
                                                                    asChild
                                                                >
                                                                    <Link
                                                                        to={
                                                                            action.to
                                                                        }
                                                                    >
                                                                        {
                                                                            action.label
                                                                        }
                                                                    </Link>
                                                                </Button>
                                                            )}
                                                        </div>
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })}
                                    </TableBody>
                                </Table>
                            </CardContent>
                        </Card>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
