'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { downloadBlob } from '@/utils/downloadBlob';
import { parseApiError } from '@/utils/errorHandling';
import { useMutation } from '@tanstack/react-query';
import { toast } from 'sonner';

export type IntegratorPackFormat = 'postman' | 'typescript';

const INTEGRATOR_PACK_ENDPOINT = '/api/api-keys/integrator-pack';

const FALLBACK_FILENAMES: Record<IntegratorPackFormat, string> = {
    postman: 'erp-external-v1-postman.json',
    typescript: 'erp-external-v1-client.ts',
};

const DOWNLOADED_MESSAGE_KEYS: Record<IntegratorPackFormat, string> = {
    postman: 'webhooks_api.integrator_pack_postman_downloaded',
    typescript: 'webhooks_api.integrator_pack_typescript_downloaded',
};

const FILENAME_PATTERN = /filename="([^"]+)"/i;

function parseFilename(header: unknown, format: IntegratorPackFormat): string {
    const value = Array.isArray(header)
        ? header[0]
        : typeof header === 'string'
          ? header
          : '';
    const match = FILENAME_PATTERN.exec(value);

    return match?.[1] || FALLBACK_FILENAMES[format];
}

interface IntegratorPackDownloadResult {
    format: IntegratorPackFormat;
    filename: string;
}

/**
 * Mengunduh paket integrator API eksternal v1 (Postman v2.1 atau SDK TypeScript)
 * dari endpoint terautentikasi, lalu memicu unduhan berkas di browser.
 */
export function useDownloadIntegratorPack() {
    const { t } = useTranslation();

    const mutation = useMutation<
        IntegratorPackDownloadResult,
        unknown,
        IntegratorPackFormat
    >({
        mutationFn: async (format) => {
            const response = await axios.get<Blob>(
                `${INTEGRATOR_PACK_ENDPOINT}/${format}`,
                { responseType: 'blob' },
            );
            const filename = parseFilename(
                response.headers['content-disposition'],
                format,
            );

            downloadBlob(response.data, filename);

            return { format, filename };
        },
        onSuccess: ({ format }) => {
            toast.success(t(DOWNLOADED_MESSAGE_KEYS[format]));
        },
        onError: (error) => {
            toast.error(
                parseApiError(error).message ||
                    t('webhooks_api.integrator_pack_download_failed'),
            );
        },
    });

    return {
        download: mutation.mutate,
        downloadingFormat: mutation.isPending
            ? (mutation.variables ?? null)
            : null,
    };
}
