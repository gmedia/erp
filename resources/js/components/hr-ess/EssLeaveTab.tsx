'use client';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { EssDetailDialog } from '@/components/hr-ess/EssDetailDialog';
import { EssLeaveBalanceCards } from '@/components/hr-ess/EssLeaveBalanceCards';
import { EssLeaveFormDialog } from '@/components/hr-ess/EssLeaveFormDialog';
import {
    essLeaveColumns,
    toEssLeaveRow,
    type EssLeaveRow,
} from '@/components/hr-ess/essColumns';
import { essLabel } from '@/components/hr-ess/essLabels';
import { ESS_LEAVE_BALANCES_KEY } from '@/components/hr-ess/useEssLeaveBalances';
import { HrLeaveTabPanel } from '@/components/hr-leaves/HrLeaveTabPanel';
import { useTranslation } from '@/contexts/i18n-context';
import { type EssLeaveFormData } from '@/types/hr-ess';
import { type LeaveRequest } from '@/types/hr-leave';
import { formatDate } from '@/utils/formatters';
import { useMemo, useState } from 'react';

const QUERY_KEY = 'ess-leave-requests';
const ENDPOINT = '/api/ess/leave-requests';
const SEARCH_LABEL = essLabel(
    'search_leave',
    'Search request number or reason...',
);

/** Tab Cuti Saya: kartu saldo, daftar pengajuan pribadi, ajukan (ChunkedFileInput), batal. */
export function EssLeaveTab() {
    const { t } = useTranslation();
    const [detail, setDetail] = useState<LeaveRequest | null>(null);
    const columns = useMemo(
        () => (access: { onView?: (row: EssLeaveRow) => void }) =>
            essLeaveColumns({ onView: access.onView }),
        [],
    );

    const fields = detail
        ? [
              {
                  label: t('page.hr_ess.col_request_number'),
                  value: detail.request_number,
              },
              {
                  label: t('page.hr_ess.col_status'),
                  value: <StatusBadgeLabel status={detail.status} />,
              },
              {
                  label: t('page.hr_ess.form_leave_type'),
                  value: detail.leave_type?.name ?? '-',
              },
              {
                  label: t('page.hr_ess.col_days'),
                  value: detail.total_days,
              },
              {
                  label: t('page.hr_ess.col_start_date'),
                  value: formatDate(detail.start_date),
              },
              {
                  label: t('page.hr_ess.col_end_date'),
                  value: formatDate(detail.end_date),
              },
              { label: t('page.hr_ess.form_reason'), value: detail.reason },
              ...(detail.rejection_reason
                  ? [
                        {
                            label: t('page.hr_ess.rejection_reason'),
                            value: detail.rejection_reason,
                        },
                    ]
                  : []),
          ]
        : [];

    return (
        <div className="grid gap-3" data-testid="ess-leave-tab">
            <EssLeaveBalanceCards />
            <HrLeaveTabPanel<LeaveRequest, EssLeaveRow, EssLeaveFormData>
                columns={columns}
                mapRow={toEssLeaveRow}
                apiEndpoint={ENDPOINT}
                queryKey={[QUERY_KEY]}
                entityName={t('page.hr_ess.tab_leave')}
                searchPlaceholder={SEARCH_LABEL}
                FormComponent={EssLeaveFormDialog}
                createPermission="ess"
                onView={setDetail}
            />
            <EssDetailDialog
                open={detail !== null}
                onClose={() => setDetail(null)}
                title={t('page.hr_ess.leave_detail_title')}
                description={detail?.request_number ?? ''}
                fields={fields}
                request={
                    detail && !detail.is_locked_by_payroll
                        ? {
                              endpoint: ENDPOINT,
                              queryKey: QUERY_KEY,
                              status: detail.status,
                              ulid: detail.ulid,
                              refreshKeys: [ESS_LEAVE_BALANCES_KEY],
                          }
                        : undefined
                }
            />
        </div>
    );
}
