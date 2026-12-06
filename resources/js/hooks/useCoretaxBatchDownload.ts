'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type CoretaxExportBatch } from '@/types/tax';
import { downloadBlob } from '@/utils/downloadBlob';
import { handleApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { useMutation } from '@tanstack/react-query';

interface BlobErrorBody {
    message?: unknown;
}

/**
 * Unduhan batch lewat request terautentikasi (Bearer Sanctum), bukan tautan langsung,
 * sehingga token tetap ikut dan berkas dibaca sebagai blob.
 *
 * Saat gagal, `responseType: 'blob'` membuat body error (JSON) ikut berbentuk Blob. Body
 * itu dibaca dan di-parse agar pesan backend tetap tampil; bila tidak bisa dibaca, fallback
 * yang sudah dilokalisasi dipakai.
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
        onError: async (error) => {
            const response = (
                error as {
                    response?: { status: number; data?: unknown };
                }
            ).response;

            if (response?.data instanceof Blob) {
                const message = await readBlobMessage(response.data);

                handleApiError(
                    {
                        response: {
                            status: response.status,
                            data: { message },
                        },
                    },
                    fallbackMessage,
                );

                return;
            }

            handleApiError(error, fallbackMessage);
        },
    });
}

async function readBlobMessage(blob: Blob): Promise<string | undefined> {
    try {
        const parsed = JSON.parse(await blob.text()) as BlobErrorBody;

        return typeof parsed.message === 'string' && parsed.message !== ''
            ? parsed.message
            : undefined;
    } catch {
        return undefined;
    }
}
