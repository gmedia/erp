import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import {
    isUploadTokenRejected,
    type ChunkedUploadResult,
} from '@/hooks/useChunkedUpload';
import {
    useDocumentAttachment,
    type DocumentAttachmentResource,
} from '@/hooks/useDocumentAttachment';
import { usePermissions } from '@/hooks/usePermissions';
import type { DocumentAttachment } from '@/types/document-attachment';
import { Download, Loader2, Paperclip, Trash2 } from 'lucide-react';
import { useState } from 'react';

/** `purpose` sama dengan kunci di `config/uploads.php`; izin sama dengan middleware route lampiran. */
const RESOURCES: Record<
    DocumentAttachmentResource,
    { purpose: string; editPermission: string }
> = {
    'journal-entries': {
        purpose: 'journal_entry_attachment',
        editPermission: 'journal_entry.edit',
    },
    'customer-invoices': {
        purpose: 'customer_invoice_attachment',
        editPermission: 'customer_invoice.edit',
    },
};

/** Sinkron dengan `extensions` dan `max_kb` kedua purpose di atas. */
const ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp';
const MAX_MB = 10;

interface DocumentAttachmentSectionProps {
    resource: DocumentAttachmentResource;
    ulid: string;
    record: DocumentAttachment;
}

/** Lampiran pendukung di dialog rincian; tersedia untuk semua status dokumen (#2075). */
export function DocumentAttachmentSection({
    resource,
    ulid,
    record,
}: Readonly<DocumentAttachmentSectionProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { attachment, save, remove, download } = useDocumentAttachment(
        resource,
        ulid,
        record,
    );
    const [upload, setUpload] = useState<ChunkedUploadResult | null>(null);
    const [inputKey, setInputKey] = useState(0);
    const [confirmingRemoval, setConfirmingRemoval] = useState(false);
    const { purpose, editPermission } = RESOURCES[resource];
    const canEdit = can(editPermission);
    const fileName = attachment.attachment_original_name ?? '';

    const resetInput = () => {
        setUpload(null);
        setInputKey((key) => key + 1);
    };

    const handleSave = (uploadId: string) =>
        save.mutate(uploadId, {
            onSuccess: resetInput,
            // Token yang kedaluwarsa atau sudah dipakai tidak bisa dikirim ulang; pengguna memilih berkas lagi.
            onError: (error) => {
                if (isUploadTokenRejected(error)) resetInput();
            },
        });

    return (
        <section className="space-y-2" data-testid="document-attachment">
            <p className="text-sm font-medium text-muted-foreground">
                {t('document_attachment.ui.title')}
            </p>

            {attachment.has_attachment ? (
                <div className="flex flex-wrap items-center gap-2">
                    <span className="flex min-w-0 items-center gap-2 text-sm">
                        <Paperclip
                            className="size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <span
                            className="min-w-0 break-all"
                            data-testid="document-attachment-name"
                        >
                            {fileName}
                        </span>
                    </span>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => download.mutate()}
                        disabled={download.isPending}
                        data-testid="document-attachment-download"
                    >
                        {download.isPending ? (
                            <Loader2 className="animate-spin" />
                        ) : (
                            <Download />
                        )}
                        {t('document_attachment.ui.download')}
                    </Button>
                    {canEdit && (
                        <Button
                            type="button"
                            variant="destructive-soft"
                            onClick={() => setConfirmingRemoval(true)}
                            disabled={remove.isPending || save.isPending}
                            data-testid="document-attachment-remove"
                        >
                            <Trash2 />
                            {t('document_attachment.ui.remove')}
                        </Button>
                    )}
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    {t('document_attachment.ui.empty')}
                </p>
            )}

            {canEdit && (
                <>
                    <ChunkedFileInput
                        key={inputKey}
                        id={`${resource}-attachment`}
                        purpose={purpose}
                        accept={ACCEPT}
                        maxMb={MAX_MB}
                        value={upload}
                        onChange={setUpload}
                        disabled={save.isPending || remove.isPending}
                        buttonLabel={t(
                            attachment.has_attachment
                                ? 'document_attachment.ui.choose_replacement'
                                : 'document_attachment.ui.choose',
                        )}
                        hint={t('document_attachment.ui.hint')}
                    />
                    {upload && (
                        <Button
                            type="button"
                            onClick={() => handleSave(upload.uploadId)}
                            disabled={save.isPending || remove.isPending}
                            data-testid="document-attachment-save"
                        >
                            {save.isPending && (
                                <Loader2 className="animate-spin" />
                            )}
                            {t(
                                attachment.has_attachment
                                    ? 'document_attachment.ui.replace'
                                    : 'document_attachment.ui.save',
                            )}
                        </Button>
                    )}
                    <DeleteConfirmationDialog
                        open={confirmingRemoval}
                        onOpenChange={setConfirmingRemoval}
                        item={fileName}
                        title={t('document_attachment.ui.remove_title')}
                        getDeleteMessage={(name) =>
                            t('document_attachment.ui.remove_description', {
                                name,
                            })
                        }
                        onConfirm={() => remove.mutate()}
                        isLoading={remove.isPending}
                    />
                </>
            )}
        </section>
    );
}
