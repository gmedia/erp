import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleBlobApiError } from '@/utils/blobError';
import { downloadBlob } from '@/utils/downloadBlob';
import { useMutation } from '@tanstack/react-query';
import { toast } from 'sonner';

export type DocumentPdfResource =
    | 'sales-quotations'
    | 'sales-orders'
    | 'customer-invoices'
    | 'purchase-orders'
    | 'delivery-orders'
    | 'ar-receipts'
    | 'payslips';

interface UseDocumentPdfOptions {
    resource: DocumentPdfResource;
    ulid: string;
    documentNumber?: string | null;
    /** Diisi bila alamat PDF tidak mengikuti pola `/api/{resource}/{ulid}/pdf`. */
    endpoint?: string;
}

// Tab pratinjau butuh waktu untuk memuat blob sebelum URL-nya boleh dicabut.
const PREVIEW_URL_LIFETIME_MS = 60_000;

/**
 * Mengunduh satu PDF lewat request terautentikasi; pesan gagal dari server tetap tampil.
 *
 * `networkMode: 'always'`: saat offline request langsung gagal, bukan ditahan.
 */
export function usePdfDownload(
    fetchPdf: () => Promise<Blob>,
    filename: string,
) {
    const { t } = useTranslation();

    return useMutation<void, Error, void>({
        networkMode: 'always',
        mutationFn: async () => downloadBlob(await fetchPdf(), filename),
        onError: (error) =>
            handleBlobApiError(error, t('document_pdf.ui.download_failed')),
    });
}

export function useDocumentPdf({
    resource,
    ulid,
    documentNumber,
    endpoint = `/api/${resource}/${ulid}/pdf`,
}: Readonly<UseDocumentPdfOptions>) {
    const { t } = useTranslation();

    const basename = documentNumber
        ? documentNumber.replace(/[^\w.-]/g, '-')
        : `${resource}-${ulid}`;
    const download = usePdfDownload(
        async () =>
            (await axios.get<Blob>(endpoint, { responseType: 'blob' })).data,
        `${basename}.pdf`,
    );

    // `networkMode: 'always'`: tab pratinjau tidak dibiarkan kosong saat offline.
    const preview = useMutation<void, Error, Window>({
        networkMode: 'always',
        mutationFn: async (tab) => {
            const response = await axios.get<Blob>(endpoint, {
                params: { inline: 1 },
                responseType: 'blob',
            });

            if (tab.closed) return;

            const url = window.URL.createObjectURL(
                new Blob([response.data], { type: 'application/pdf' }),
            );
            tab.location.replace(url);
            window.setTimeout(
                () => window.URL.revokeObjectURL(url),
                PREVIEW_URL_LIFETIME_MS,
            );
        },
        onError: (error, tab) => {
            tab.close();

            return handleBlobApiError(error, t('document_pdf.ui.print_failed'));
        },
    });

    // CSP (`frame-src 'none'`) memblokir iframe cetak, jadi PDF dibuka di tab baru.
    // `window.open` harus sinkron di dalam klik; setelah `await` popup diblokir.
    const openPrintPreview = () => {
        const tab = window.open('', '_blank');

        if (!tab) {
            toast.error(t('document_pdf.ui.popup_blocked'));

            return;
        }

        tab.opener = null;
        preview.mutate(tab);
    };

    return {
        download: () => download.mutate(),
        isDownloading: download.isPending,
        openPrintPreview,
        isPreparingPrint: preview.isPending,
    };
}
