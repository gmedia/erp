'use client';

import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { useTranslation } from '@/contexts/i18n-context';
import type { ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import { useState } from 'react';

export const PROJECT_ATTACHMENT_ACCEPT =
    '.pdf,.png,.jpg,.jpeg,.webp,.doc,.docx,.xls,.xlsx';

/** Nama berkas dari path penyimpanan (tanpa folder). */
export function attachmentFileName(path: string | null | undefined): string {
    return path ? (path.split('/').pop() ?? path) : '';
}

/**
 * Unggah lampiran proyek lewat chunk upload (purpose `project_attachment`).
 * Melaporkan token `uploadId` ke form; berkas tidak pernah ikut multipart.
 */
export function ProjectAttachmentField({
    existingPath,
    onTokenChange,
}: Readonly<{
    existingPath?: string | null;
    onTokenChange: (uploadId: string) => void;
}>) {
    const { t } = useTranslation();
    const [result, setResult] = useState<ChunkedUploadResult | null>(null);

    return (
        <div className="grid gap-2" data-testid="project-attachment-field">
            {existingPath && !result ? (
                <p
                    className="text-sm text-muted-foreground"
                    data-testid="project-existing-attachment"
                >
                    {t('page.projects.attachment.current')}:{' '}
                    {attachmentFileName(existingPath)}
                </p>
            ) : null}
            <ChunkedFileInput
                purpose="project_attachment"
                value={result}
                onChange={(next) => {
                    setResult(next);
                    onTokenChange(next?.uploadId ?? '');
                }}
                accept={PROJECT_ATTACHMENT_ACCEPT}
                maxMb={10}
                hint={t('page.projects.attachment.hint')}
            />
        </div>
    );
}
