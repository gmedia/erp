import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import type { DocumentAttachment } from '@/types/document-attachment';
import { handleBlobApiError } from '@/utils/blobError';
import { downloadBlob } from '@/utils/downloadBlob';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { toast } from 'sonner';

export type DocumentAttachmentResource =
    'journal-entries' | 'customer-invoices';

/**
 * Lampiran satu dokumen: simpan (pasang atau ganti), hapus, dan unduh.
 *
 * Jawaban server setelah perubahan menang atas `initial`, karena data dari baris daftar bisa sudah usang.
 */
export function useDocumentAttachment(
    resource: DocumentAttachmentResource,
    ulid: string,
    initial: DocumentAttachment,
) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [changed, setChanged] = useState<DocumentAttachment | null>(null);
    const attachment = changed ?? initial;
    const endpoint = `/api/${resource}/${ulid}/attachment`;

    const applyChange = (next: DocumentAttachment, message: string) => {
        setChanged(next);
        toast.success(message);
        void queryClient.invalidateQueries({ queryKey: [resource] });
        void queryClient.invalidateQueries({ queryKey: ['audit-logs'] });
    };

    const save = useMutation<DocumentAttachment, Error, string>({
        mutationFn: async (uploadId) => {
            const response = await axios.post<{ data: DocumentAttachment }>(
                endpoint,
                { upload_id: uploadId },
            );

            return response.data.data;
        },
        onSuccess: (next) =>
            applyChange(next, t('document_attachment.ui.saved')),
        onError: (error) =>
            handleApiError(error, t('document_attachment.ui.save_failed')),
    });

    const remove = useMutation<DocumentAttachment, Error, void>({
        mutationFn: async () => {
            const response = await axios.delete<{ data: DocumentAttachment }>(
                endpoint,
            );

            return response.data.data;
        },
        onSuccess: (next) =>
            applyChange(next, t('document_attachment.ui.removed')),
        onError: (error) =>
            handleApiError(error, t('document_attachment.ui.remove_failed')),
    });

    const download = useMutation<void, Error, void>({
        mutationFn: async () => {
            const response = await axios.get<Blob>(endpoint, {
                responseType: 'blob',
            });

            downloadBlob(
                response.data,
                attachment.attachment_original_name ?? `${resource}-${ulid}`,
            );
        },
        onError: (error) =>
            handleBlobApiError(
                error,
                t('document_attachment.ui.download_failed'),
            ),
    });

    return { attachment, save, remove, download };
}
