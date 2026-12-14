'use client';

import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import {
    isUploadTokenRejected,
    useChunkedUpload,
    type ChunkedUploadResult,
} from '@/hooks/useChunkedUpload';
import axios from '@/lib/axios';
import { Loader2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

const IMPORT_UPLOAD_PURPOSE = 'import_spreadsheet';
const CHUNK_SIZE = 1024 * 1024;

/** Satu baris gagal dari respons impor (nomor baris = urutan data, header tidak dihitung). */
export interface CustomFieldImportError {
    row: number;
    message: string;
}

/**
 * Ringkasan impor. Definisi mengembalikan `created`/`updated`; nilai mengembalikan `saved`.
 */
export interface CustomFieldImportResult {
    created?: number;
    updated?: number;
    saved?: number;
    errors: CustomFieldImportError[];
}

interface CustomFieldImportDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    importRoute: string;
    title: string;
    onImported: () => void;
}

export function CustomFieldImportDialog({
    open,
    onOpenChange,
    importRoute,
    title,
    onImported,
}: Readonly<CustomFieldImportDialogProps>) {
    const { t } = useTranslation();
    const chunked = useChunkedUpload({ purpose: IMPORT_UPLOAD_PURPOSE });
    const [file, setFile] = useState<File | null>(null);
    const [upload, setUpload] = useState<ChunkedUploadResult | null>(null);
    const [loading, setLoading] = useState(false);
    const [result, setResult] = useState<CustomFieldImportResult | null>(null);

    const postImport = async (uploadId: string) => {
        const response = await axios.post<CustomFieldImportResult>(
            importRoute,
            {
                upload_id: uploadId,
            },
        );

        return response.data;
    };

    const handleFileChange = (next: ChunkedUploadResult | null) => {
        setUpload(next);
        setResult(null);
    };

    const handleImport = async () => {
        if (!upload) return;

        setLoading(true);

        try {
            let data: CustomFieldImportResult;

            try {
                data = await postImport(upload.uploadId);
            } catch (error: unknown) {
                // Token kedaluwarsa: unggah ulang berkas yang sama sekali, lalu coba sekali lagi.
                if (!isUploadTokenRejected(error) || !file) throw error;

                const retried = await chunked.upload(file, CHUNK_SIZE);
                if (!retried) throw error;
                setUpload(retried);
                data = await postImport(retried.uploadId);
            }

            setResult(data);

            const written =
                (data.created ?? 0) + (data.updated ?? 0) + (data.saved ?? 0);
            if (written > 0) {
                onImported();
            }
        } catch {
            toast.error(t('page.custom_fields.import_failed'));
        } finally {
            setLoading(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90dvh] overflow-y-auto sm:max-w-md md:max-w-lg"
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>
                        {t('page.custom_fields.import_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4 py-4">
                    <div className="grid w-full max-w-sm items-center gap-1.5">
                        <Label htmlFor="custom-field-import-file">
                            {t('page.custom_fields.import_file')}
                        </Label>
                        <ChunkedFileInput
                            id="custom-field-import-file"
                            purpose={IMPORT_UPLOAD_PURPOSE}
                            chunkSize={CHUNK_SIZE}
                            value={upload}
                            accept=".csv, .xlsx, .xls"
                            onFileSelect={setFile}
                            onChange={handleFileChange}
                        />
                    </div>

                    {result && (
                        <div
                            role="status"
                            aria-live="polite"
                            className="grid gap-2 rounded-md border border-border p-3 text-sm"
                        >
                            <p className="font-medium text-foreground">
                                {t('page.custom_fields.import_result_title')}
                            </p>
                            <ul className="grid gap-1 text-muted-foreground">
                                {result.created !== undefined && (
                                    <li>
                                        {t(
                                            'page.custom_fields.import_result_created',
                                        )}
                                        : {result.created}
                                    </li>
                                )}
                                {result.updated !== undefined && (
                                    <li>
                                        {t(
                                            'page.custom_fields.import_result_updated',
                                        )}
                                        : {result.updated}
                                    </li>
                                )}
                                {result.saved !== undefined && (
                                    <li>
                                        {t(
                                            'page.custom_fields.import_result_saved',
                                        )}
                                        : {result.saved}
                                    </li>
                                )}
                                <li>
                                    {t(
                                        'page.custom_fields.import_result_errors',
                                    )}
                                    : {result.errors.length}
                                </li>
                            </ul>
                            {result.errors.length > 0 && (
                                <ul className="grid max-h-40 gap-1 overflow-y-auto text-destructive">
                                    {result.errors.map((error) => (
                                        <li
                                            key={`${error.row}-${error.message}`}
                                        >
                                            {t(
                                                'page.custom_fields.import_result_row',
                                                {
                                                    row: String(error.row),
                                                },
                                            )}
                                            : {error.message}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    )}
                </div>

                <DialogFooter className="sm:justify-end">
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => onOpenChange(false)}
                        className="max-md:h-11"
                    >
                        {t('page.custom_fields.import_close')}
                    </Button>
                    <Button
                        type="button"
                        onClick={handleImport}
                        disabled={!upload || loading}
                        className="max-md:h-11"
                    >
                        {loading && (
                            <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                        )}
                        {t('page.custom_fields.import_start')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
