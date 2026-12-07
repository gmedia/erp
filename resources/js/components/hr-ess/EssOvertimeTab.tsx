'use client';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { EssDetailDialog } from '@/components/hr-ess/EssDetailDialog';
import { EssOvertimeFormDialog } from '@/components/hr-ess/EssOvertimeFormDialog';
import {
    essOvertimeColumns,
    toEssOvertimeRow,
    type EssOvertimeRow,
} from '@/components/hr-ess/essColumns';
import { essLabel } from '@/components/hr-ess/essLabels';
import { HrLeaveTabPanel } from '@/components/hr-leaves/HrLeaveTabPanel';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type EssOvertimeFormData,
    type EssOvertimeRequest,
} from '@/types/hr-ess';
import { formatDate } from '@/utils/formatters';
import { useMemo, useState } from 'react';

const QUERY_KEY = 'ess-overtime-requests';
const ENDPOINT = '/api/ess/overtime-requests';
const SEARCH_LABEL = essLabel(
    'search_overtime',
    'Search request number or reason...',
);

/** Tab Lembur Saya: daftar pengajuan pribadi, ajukan lembur, batal untuk draft/pending. */
export function EssOvertimeTab() {
    const { t } = useTranslation();
    const [detail, setDetail] = useState<EssOvertimeRequest | null>(null);
    const columns = useMemo(
        () => (access: { onView?: (row: EssOvertimeRow) => void }) =>
            essOvertimeColumns({ onView: access.onView }),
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
                  label: t('page.hr_ess.col_date'),
                  value: formatDate(detail.overtime_date),
              },
              {
                  label: t('page.hr_ess.overtime_time'),
                  value: `${detail.start_time.slice(0, 5)} - ${detail.end_time.slice(0, 5)}`,
              },
              {
                  label: t('page.hr_ess.form_day_type'),
                  value: t(`page.hr_ess.day_type_${detail.day_type}`),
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
        <div className="grid gap-3" data-testid="ess-overtime-tab">
            <HrLeaveTabPanel<
                EssOvertimeRequest,
                EssOvertimeRow,
                EssOvertimeFormData
            >
                columns={columns}
                mapRow={toEssOvertimeRow}
                apiEndpoint={ENDPOINT}
                queryKey={[QUERY_KEY]}
                entityName={t('page.hr_ess.tab_overtime')}
                searchPlaceholder={SEARCH_LABEL}
                FormComponent={EssOvertimeFormDialog}
                createPermission="ess"
                onView={setDetail}
            />
            <EssDetailDialog
                open={detail !== null}
                onClose={() => setDetail(null)}
                title={t('page.hr_ess.overtime_detail_title')}
                description={detail?.request_number ?? ''}
                fields={fields}
                request={
                    detail && !detail.is_locked_by_payroll
                        ? {
                              endpoint: ENDPOINT,
                              queryKey: QUERY_KEY,
                              status: detail.status,
                              ulid: detail.ulid,
                          }
                        : undefined
                }
            />
        </div>
    );
}
