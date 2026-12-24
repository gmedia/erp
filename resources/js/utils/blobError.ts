import { handleApiError } from '@/utils/errorHandling';

interface BlobErrorBody {
    message?: unknown;
}

/**
 * Saat gagal, `responseType: 'blob'` membuat body error (JSON) ikut berbentuk Blob. Body
 * itu dibaca dan di-parse agar pesan backend tetap tampil; bila tidak bisa dibaca, fallback
 * yang sudah dilokalisasi dipakai.
 */
export async function handleBlobApiError(
    error: unknown,
    fallbackMessage: string,
): Promise<void> {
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
