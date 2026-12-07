'use client';

import { formatIdr } from '@/components/hr-payroll/PayrollMoney';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type PayrollItem } from '@/types/hr-payroll';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

interface ItemsResponse {
    data: PayrollItem[];
    meta: { current_page: number; last_page: number; total: number };
}

interface PayrollRunItemsTableProps {
    runUlid: string;
    /** Run sudah dihitung dan slip dapat dibuka (status approved/posted/paid). */
    payslipAvailable: boolean;
    onOpenPayslip: (item: PayrollItem) => void;
}

/**
 * Daftar item karyawan per run. Identitas (NIK/NPWP/rekening) sudah di-mask oleh
 * backend kecuali pemegang `hr_payroll.view_sensitive`, sehingga tabel hanya merender
 * nilai yang diterima apa adanya.
 */
export function PayrollRunItemsTable({
    runUlid,
    payslipAvailable,
    onOpenPayslip,
}: Readonly<PayrollRunItemsTableProps>) {
    const { t } = useTranslation();
    const prefix = 'page.hr_payroll_runs';
    const [page, setPage] = useState(1);

    const { data, isLoading } = useQuery<ItemsResponse>({
        queryKey: ['payroll-runs', 'items', runUlid, page],
        queryFn: async () => {
            const response = await axios.get<ItemsResponse>(
                `/api/payroll-runs/${runUlid}/items`,
                { params: { page, per_page: 15 } },
            );

            return response.data;
        },
    });

    const items = data?.data ?? [];

    if (!isLoading && items.length === 0) {
        return (
            <p className="py-4 text-sm text-muted-foreground">
                {t(`${prefix}.no_items`)}
            </p>
        );
    }

    return (
        <div className="space-y-2" data-testid="payroll-items">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('column.employee')}</TableHead>
                        <TableHead>{t(`${prefix}.tax_identity`)}</TableHead>
                        <TableHead className="text-right">
                            {t('column.gross_income')}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('column.pph21')}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('column.net_pay')}
                        </TableHead>
                        <TableHead className="w-24" />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {items.map((item) => (
                        <TableRow key={item.ulid}>
                            <TableCell className="font-medium">
                                {item.employee_name ?? '-'}
                                <div className="text-xs font-normal text-muted-foreground">
                                    {item.bank_name ?? '-'}{' '}
                                    {item.bank_account_number ?? ''}
                                </div>
                            </TableCell>
                            <TableCell className="text-xs text-muted-foreground">
                                <div>NIK {item.nik ?? '-'}</div>
                                <div>NPWP {item.npwp ?? '-'}</div>
                            </TableCell>
                            <TableCell className="text-right tabular-nums">
                                {formatIdr(item.gross_income)}
                            </TableCell>
                            <TableCell className="text-right tabular-nums">
                                {formatIdr(item.pph21_amount)}
                            </TableCell>
                            <TableCell className="text-right font-medium tabular-nums">
                                {formatIdr(item.net_pay)}
                            </TableCell>
                            <TableCell>
                                {payslipAvailable && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => onOpenPayslip(item)}
                                    >
                                        {t(`${prefix}.payslip`)}
                                    </Button>
                                )}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
            {data && data.meta.last_page > 1 && (
                <div className="flex items-center justify-between text-sm">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={page <= 1}
                        onClick={() => setPage(page - 1)}
                    >
                        {t('pagination.previous')}
                    </Button>
                    <span>
                        {t('pagination.page')} {data.meta.current_page}{' '}
                        {t('pagination.of')} {data.meta.last_page}
                    </span>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={page >= data.meta.last_page}
                        onClick={() => setPage(page + 1)}
                    >
                        {t('pagination.next')}
                    </Button>
                </div>
            )}
        </div>
    );
}
