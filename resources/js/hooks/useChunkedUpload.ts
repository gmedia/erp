import sharedAxios from '@/lib/axios';
import { isAxiosError, type AxiosInstance } from 'axios';
import { useCallback, useRef, useState } from 'react';

/**
 * Chunk upload generik (#813). Klien mengirim berkas per potongan ke API Laravel;
 * form submit hanya membawa `uploadId` (token). Tidak ada presigned URL.
 *
 * `basePath`/`client` opsional dipakai portal eksternal yang punya instance
 * axios dan endpoint unggah sendiri (T5B-PR5, #1296); pemanggil lama tidak berubah.
 */

export type ChunkedUploadStatus =
    | 'idle'
    | 'uploading'
    | 'completed'
    | 'error'
    | 'cancelled';

export interface ChunkedUploadResult {
    uploadId: string;
    fileName: string;
    fileSize: number;
    mimeType: string | null;
}

export interface UseChunkedUploadOptions {
    purpose: string;
    /** Jumlah percobaan ulang per potongan sebelum gagal. Default 3. */
    maxRetries?: number;
    /** Base path endpoint upload. Default `/api/uploads` (internal). */
    basePath?: string;
    /** Klien HTTP; portal memakai instance ber-token sendiri. */
    client?: AxiosInstance;
}

interface InitResponse {
    data: {
        upload_id: string;
        total_chunks: number;
        received_indexes?: number[];
    };
}

interface ChunkResponse {
    data: {
        received_indexes: number[];
    };
}

interface CompleteResponse {
    data: {
        upload_id: string;
        file_name: string;
        file_size: number;
        mime_type: string | null;
    };
}

const DEFAULT_MAX_RETRIES = 3;

export function useChunkedUpload({
    purpose,
    maxRetries = DEFAULT_MAX_RETRIES,
    basePath = '/api/uploads',
    client = sharedAxios,
}: UseChunkedUploadOptions) {
    const [status, setStatus] = useState<ChunkedUploadStatus>('idle');
    const [progress, setProgress] = useState(0);
    const [error, setError] = useState<string | null>(null);
    const [result, setResult] = useState<ChunkedUploadResult | null>(null);
    const abortRef = useRef<AbortController | null>(null);

    const reset = useCallback(() => {
        abortRef.current?.abort();
        abortRef.current = null;
        setStatus('idle');
        setProgress(0);
        setError(null);
        setResult(null);
    }, []);

    const cancel = useCallback(() => {
        abortRef.current?.abort();
        abortRef.current = null;
        setStatus('cancelled');
    }, []);

    const upload = useCallback(
        async (
            file: File,
            chunkSize: number,
        ): Promise<ChunkedUploadResult | null> => {
            const controller = new AbortController();
            abortRef.current = controller;
            setStatus('uploading');
            setProgress(0);
            setError(null);
            setResult(null);

            try {
                const init = await client.post<InitResponse>(
                    basePath,
                    { purpose, file_name: file.name, file_size: file.size },
                    { signal: controller.signal },
                );
                const uploadId = init.data.data.upload_id;
                const totalChunks = init.data.data.total_chunks;
                const received = new Set<number>(
                    init.data.data.received_indexes ?? [],
                );

                for (let index = 0; index < totalChunks; index++) {
                    if (received.has(index)) {
                        continue;
                    }

                    const blob = file.slice(
                        index * chunkSize,
                        (index + 1) * chunkSize,
                    );
                    const body = new FormData();
                    body.append('chunk', blob, file.name);

                    await sendChunkWithRetry(
                        client,
                        `${basePath}/${uploadId}/chunks/${index}`,
                        body,
                        controller.signal,
                        maxRetries,
                    );

                    setProgress(Math.round(((index + 1) / totalChunks) * 100));
                }

                const complete = await client.post<CompleteResponse>(
                    `${basePath}/${uploadId}/complete`,
                    undefined,
                    { signal: controller.signal },
                );

                const next: ChunkedUploadResult = {
                    uploadId: complete.data.data.upload_id,
                    fileName: complete.data.data.file_name,
                    fileSize: complete.data.data.file_size,
                    mimeType: complete.data.data.mime_type,
                };
                setResult(next);
                setStatus('completed');
                setProgress(100);

                return next;
            } catch (caught) {
                if (controller.signal.aborted) {
                    setStatus('cancelled');

                    return null;
                }

                setError(extractMessage(caught));
                setStatus('error');

                return null;
            } finally {
                if (abortRef.current === controller) {
                    abortRef.current = null;
                }
            }
        },
        [purpose, maxRetries, basePath, client],
    );

    return { upload, cancel, reset, status, progress, error, result };
}

async function sendChunkWithRetry(
    client: AxiosInstance,
    url: string,
    body: FormData,
    signal: AbortSignal,
    maxRetries: number,
): Promise<void> {
    let attempt = 0;

    for (;;) {
        try {
            await client.put<ChunkResponse>(url, body, {
                signal,
                headers: { 'Content-Type': 'multipart/form-data' },
            });

            return;
        } catch (caught) {
            if (
                signal.aborted ||
                !isRetryable(caught) ||
                attempt >= maxRetries
            ) {
                throw caught;
            }

            attempt++;
            await delay(500 * 2 ** attempt, signal);
        }
    }
}

export function isUploadTokenRejected(caught: unknown): boolean {
    if (!isAxiosError(caught) || caught.response?.status !== 422) {
        return false;
    }

    const errors = (
        caught.response.data as { errors?: Record<string, unknown> }
    )?.errors;

    return Array.isArray(errors?.upload_id);
}

/** Galat jaringan dan 5xx dicoba ulang; 4xx (validasi/kepemilikan) tidak. */
function isRetryable(caught: unknown): boolean {
    if (!isAxiosError(caught)) {
        return false;
    }

    const status = caught.response?.status;

    return status === undefined || status >= 500;
}

function delay(ms: number, signal: AbortSignal): Promise<void> {
    return new Promise((resolve, reject) => {
        const timer = setTimeout(resolve, ms);
        signal.addEventListener(
            'abort',
            () => {
                clearTimeout(timer);
                reject(new DOMException('Aborted', 'AbortError'));
            },
            { once: true },
        );
    });
}

function extractMessage(caught: unknown): string {
    if (isAxiosError(caught)) {
        const data = caught.response?.data as
            | {
                  message?: string;
                  errors?: Record<string, string[] | undefined>;
              }
            | undefined;

        const firstField = Object.values(data?.errors ?? {}).find(
            (messages) => messages?.[0],
        );

        return firstField?.[0] ?? data?.message ?? caught.message;
    }

    return caught instanceof Error ? caught.message : String(caught);
}
