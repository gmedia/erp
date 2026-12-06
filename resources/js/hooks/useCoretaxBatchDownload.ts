'use client';

import axios from '@/lib/axios';
import { type CoretaxExportBatch } from '@/types/tax';
import { downloadBlob } from '@/utils/downloadBlob';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation } from '@tanstack/react-query';

/**
 * Unduhan batch lewat request terautentikasi (Bearer Sanctum), bukan tautan langsung,
 * sehingga token tetap ikut dan berkas dibaca sebagai blob.
 */
export function useCoretaxBatchDownload() {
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
        onError: (error) => {
            handleApiError(error, 'Failed to download the Coretax export.');
        },
    });
}
