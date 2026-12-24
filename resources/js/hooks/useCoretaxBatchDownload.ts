'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type CoretaxExportBatch } from '@/types/tax';
import { handleBlobApiError } from '@/utils/blobError';
import { downloadBlob } from '@/utils/downloadBlob';
import { translateOr } from '@/utils/i18nFallback';
import { useMutation } from '@tanstack/react-query';

/**
 * Unduhan batch lewat request terautentikasi (Bearer Sanctum), bukan tautan langsung,
 * sehingga token tetap ikut dan berkas dibaca sebagai blob.
 */
export function useCoretaxBatchDownload() {
    const { t } = useTranslation();
    const fallbackMessage = translateOr(
        t,
        'coretax_exports.download_failed',
        'Failed to download the Coretax export.',
    );

    return useMutation<void, Error, CoretaxExportBatch>({
        mutationFn: async (batch) => {
            const response = await axios.get(
                `/api/coretax-exports/${batch.ulid}/download`,
                { responseType: 'blob' },
            );
            const extension = batch.export_type.endsWith('_xml')
                ? 'xml'
                : 'csv';

            downloadBlob(
                response.data as Blob,
                `${batch.batch_number}.${extension}`,
            );
        },
        onError: (error) => handleBlobApiError(error, fallbackMessage),
    });
}
