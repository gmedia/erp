'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type PayrollRun } from '@/types/hr-payroll';
import { downloadBlob } from '@/utils/downloadBlob';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation } from '@tanstack/react-query';

/**
 * Unduh CSV transfer bank lewat request terautentikasi (Bearer), dibaca sebagai blob.
 * Rekening di CSV di-mask backend kecuali pemegang `hr_payroll.view_sensitive`.
 */
export function useBankCsvDownload() {
    const { t } = useTranslation();

    return useMutation<void, Error, PayrollRun>({
        mutationFn: async (run) => {
            const response = await axios.get(
                `/api/payroll-runs/${run.ulid}/bank-transfer-csv`,
                { responseType: 'blob' },
            );

            downloadBlob(
                response.data as Blob,
                `bank-transfer-${run.document_number}.csv`,
            );
        },
        onError: (error) =>
            handleApiError(error, t('page.hr_payroll_runs.download_failed')),
    });
}
