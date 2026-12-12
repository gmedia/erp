import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { memo, useState } from 'react';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import {
    isUploadTokenRejected,
    useChunkedUpload,
    type ChunkedUploadResult,
} from '@/hooks/useChunkedUpload';
import axios from '@/lib/axios';
import { useQueryClient } from '@tanstack/react-query';
import rawAxios from 'axios';
import { FileSpreadsheet, Loader2, Upload } from 'lucide-react';
import { toast } from 'sonner';

const STATEMENT_UPLOAD_PURPOSE = 'bank_statement_import';
const CHUNK_SIZE = 1024 * 1024;

interface ImportStatementChunkDialogProps {
    bankReconciliationUlid: string;
    trigger?: React.ReactNode;
    onImported?: () => void;
}

interface ImportStatementResult {
    data: {
        imported_rows_count: number;
        skipped_duplicates_count: number;
        original_filename: string;
    };
}

/**
 * Impor mutasi bank standar (T5B-PR8 endpoint) dengan chunk upload (T5B-PR9, #1301).
 * Berkas diunggah per potongan dengan purpose `bank_statement_import`; form submit
 * hanya mengirim `upload_id`, bukan multipart file.
 */
export const ImportStatementChunkDialog = memo<ImportStatementChunkDialogProps>(
    function ImportStatementChunkDialog({
        bankReconciliationUlid,
        trigger,
        onImported,
    }) {
        const { t } = useTranslation();
        const queryClient = useQueryClient();
        const [open, setOpen] = useState(false);
        const [file, setFile] = useState<File | null>(null);
        const [upload, setUpload] = useState<ChunkedUploadResult | null>(null);
        const [loading, setLoading] = useState(false);
        const [result, setResult] = useState<
            ImportStatementResult['data'] | null
        >(null);
        const chunked = useChunkedUpload({ purpose: STATEMENT_UPLOAD_PURPOSE });

        const reset = () => {
            setFile(null);
            setUpload(null);
            setResult(null);
        };

        const postImport = async (uploadId: string) => {
            const response = await axios.post<ImportStatementResult>(
                `/api/bank-reconciliations/${bankReconciliationUlid}/statement-imports`,
                {
                    upload_id: uploadId,
                    driver: 'standard_csv',
                },
            );

            return response.data.data;
        };

        const handleImport = async () => {
            if (!upload) return;

            setLoading(true);

            try {
                let imported: ImportStatementResult['data'];
                try {
                    imported = await postImport(upload.uploadId);
                } catch (error: unknown) {
                    if (!isUploadTokenRejected(error) || !file) throw error;

                    const retried = await chunked.upload(file, CHUNK_SIZE);
                    if (!retried) throw error;
                    setUpload(retried);
                    imported = await postImport(retried.uploadId);
                }

                setResult(imported);
                toast.success(t('bank_reconciliation.import_completed'), {
                    description: t('bank_reconciliation.import_result', {
                        imported: String(imported.imported_rows_count),
                        skipped: String(imported.skipped_duplicates_count),
                    }),
                });
                await queryClient.invalidateQueries({
                    queryKey: ['bank-reconciliation-statement-lines'],
                });
                onImported?.();
            } catch (error: unknown) {
                const message =
                    rawAxios.isAxiosError(error) &&
                    error.response?.status === 422
                        ? (error.response.data?.message as string | undefined)
                        : undefined;

                toast.error(t('bank_reconciliation.import_failed'), {
                    description:
                        message ?? t('bank_reconciliation.unexpected_error'),
                });
            } finally {
                setLoading(false);
            }
        };

        const handleClose = () => {
            setOpen(false);
            setTimeout(reset, 300);
        };

        return (
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogTrigger asChild>
                    {trigger || (
                        <Button variant="outline" size="sm">
                            <FileSpreadsheet className="mr-2 size-4" />
                            {t('bank_reconciliation.import_statement')}
                        </Button>
                    )}
                </DialogTrigger>
                <DialogContent mobileFullscreen className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            {t('bank_reconciliation.import_statement')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('bank_reconciliation.import_statement_hint')}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 py-2">
                        <div className="grid gap-2">
                            <Label htmlFor="statement-chunk-file">
                                {t('bank_reconciliation.statement_file')}
                            </Label>
                            <ChunkedFileInput
                                id="statement-chunk-file"
                                purpose={STATEMENT_UPLOAD_PURPOSE}
                                chunkSize={CHUNK_SIZE}
                                value={upload}
                                accept=".csv,.txt"
                                onFileSelect={setFile}
                                onChange={setUpload}
                            />
                        </div>

                        {result && (
                            <div className="rounded-md border bg-muted/40 p-3 text-sm">
                                <p className="font-medium">
                                    {result.original_filename}
                                </p>
                                <p className="text-muted-foreground">
                                    {t('bank_reconciliation.import_result', {
                                        imported: String(
                                            result.imported_rows_count,
                                        ),
                                        skipped: String(
                                            result.skipped_duplicates_count,
                                        ),
                                    })}
                                </p>
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={handleClose}
                        >
                            {t('common.close')}
                        </Button>
                        <Button
                            type="button"
                            onClick={handleImport}
                            disabled={!upload || loading}
                        >
                            {loading ? (
                                <>
                                    <Loader2 className="mr-2 size-4 animate-spin" />
                                    {t('bank_reconciliation.importing')}
                                </>
                            ) : (
                                <>
                                    <Upload className="mr-2 size-4" />
                                    {t('bank_reconciliation.import')}
                                </>
                            )}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        );
    },
);
