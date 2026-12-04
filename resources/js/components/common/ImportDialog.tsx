import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { ImportResultSummary } from '@/components/common/ImportResultSummary';
import { ImportStructureCheckPanel } from '@/components/common/ImportStructureCheckPanel';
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
    useChunkedUpload,
    type ChunkedUploadResult,
} from '@/hooks/useChunkedUpload';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import rawAxios from 'axios';
import { Download, Loader2, Upload } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

const IMPORT_UPLOAD_PURPOSE = 'import_spreadsheet';
const CHUNK_SIZE = 1024 * 1024;

export interface ImportStructureCheckConfig {
    /** Advisory endpoint, e.g. `/api/employees/import/structure-check`. */
    route: string;
}

// Token impor sekali pakai: 422 pada `upload_id` = sudah dipakai atau kedaluwarsa.
function isTokenRejected(error: unknown): boolean {
    if (!rawAxios.isAxiosError(error) || error.response?.status !== 422) {
        return false;
    }

    const errors = (error.response.data as { errors?: Record<string, unknown> })
        ?.errors;

    return Array.isArray(errors?.upload_id);
}

interface ImportDialogProps {
    title?: string;
    trigger?: React.ReactNode;
    importRoute: string;
    templateHeaders: string[];
    sampleData?: Record<string, unknown>[];
    onSuccess?: () => void;
    /** Opt-in advisory structure check. Omit to keep the dialog unchanged. */
    structureCheck?: ImportStructureCheckConfig;
}

/**
 * Tombol import hanya tampil bila pengguna punya `permission` (sama dengan middleware route import).
 */
export default function ImportDialog({
    permission,
    ...props
}: Readonly<ImportDialogProps & { permission?: string }>) {
    const { can } = usePermissions();

    if (permission && !can(permission)) return null;

    return <ImportDialogContent {...props} />;
}

function ImportDialogContent({
    title,
    trigger,
    importRoute,
    templateHeaders,
    sampleData = [],
    onSuccess,
    structureCheck,
}: Readonly<ImportDialogProps>) {
    const { t } = useTranslation();
    const dialogTitle = title ?? t('shell.import_title');
    const [open, setOpen] = useState(false);
    const [file, setFile] = useState<File | null>(null);
    const [upload, setUpload] = useState<ChunkedUploadResult | null>(null);
    const [loading, setLoading] = useState(false);
    const chunked = useChunkedUpload({ purpose: IMPORT_UPLOAD_PURPOSE });
    const [result, setResult] = useState<{
        imported: number;
        skipped: number;
        errors: { row: number; field: string; message: string }[];
    } | null>(null);

    const downloadTemplate = () => {
        // Create CSV content
        const headerRow = templateHeaders.join(',');
        // Add an empty row or sample data
        const rows =
            sampleData.length > 0
                ? sampleData.map((row) =>
                      templateHeaders
                          .map((header) => {
                              const value = row[header];
                              if (value == null) {
                                  return '';
                              }

                              if (typeof value === 'string') {
                                  return value;
                              }

                              if (
                                  typeof value === 'number' ||
                                  typeof value === 'boolean' ||
                                  typeof value === 'bigint'
                              ) {
                                  return value.toString();
                              }

                              if (value instanceof Date) {
                                  return value.toISOString();
                              }

                              if (typeof value === 'object') {
                                  return JSON.stringify(value);
                              }

                              return '';
                          })
                          .join(','),
                  )
                : [templateHeaders.map(() => '').join(',')];

        const csvContent =
            'data:text/csv;charset=utf-8,' + [headerRow, ...rows].join('\n');
        const encodedUri = encodeURI(csvContent);
        const link = document.createElement('a');
        link.setAttribute('href', encodedUri);
        link.setAttribute('download', 'import_template.csv');
        document.body.appendChild(link);
        link.click();
        link.remove();
    };

    const uploadChunked = (selected: File) =>
        chunked.upload(selected, CHUNK_SIZE);

    const handleFileChange = (next: ChunkedUploadResult | null) => {
        setUpload(next);
        setResult(null);
    };

    const postImport = async (uploadId: string) => {
        const response = await axios.post(importRoute, {
            upload_id: uploadId,
        });

        return response.data;
    };

    const handleImport = async () => {
        if (!upload) return;

        setLoading(true);

        try {
            let data;
            try {
                data = await postImport(upload.uploadId);
            } catch (error: unknown) {
                if (!isTokenRejected(error) || !file) throw error;

                const retried = await uploadChunked(file);
                if (!retried) throw error;
                setUpload(retried);
                data = await postImport(retried.uploadId);
            }

            setLoading(false);
            setResult(data);
            if (data.imported > 0) {
                toast.success(t('shell.import_completed'), {
                    description: t('shell.import_success_rows', {
                        count: String(data.imported),
                    }),
                });
                if (onSuccess) onSuccess();
                globalThis.location.reload();
            } else if (data.errors.length > 0) {
                toast.error(t('shell.import_finished_with_errors'), {
                    description: t('shell.import_check_errors'),
                });
            } else {
                toast.success(t('shell.import_completed'), {
                    description: t('shell.import_no_data'),
                });
            }
        } catch (error: unknown) {
            setLoading(false);
            if (
                rawAxios.isAxiosError(error) &&
                error.response?.status === 422
            ) {
                toast.error(t('shell.import_validation_error'), {
                    description:
                        error.response.data.message ||
                        t('shell.import_invalid_file'),
                });
            } else {
                toast.error(t('shell.import_failed'), {
                    description: t('shell.import_unexpected_error'),
                });
            }
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                {trigger || (
                    <Button variant="outline" aria-label={t('shell.import')}>
                        <Upload className="h-4 w-4 sm:mr-2" />
                        <span className="hidden sm:inline">
                            {t('shell.import')}
                        </span>
                    </Button>
                )}
            </DialogTrigger>
            <DialogContent
                mobileFullscreen
                className={
                    structureCheck
                        ? 'max-h-[90dvh] overflow-y-auto max-sm:max-h-dvh sm:max-w-md md:max-w-lg'
                        : 'sm:max-w-md md:max-w-lg'
                }
            >
                <DialogHeader>
                    <DialogTitle>{dialogTitle}</DialogTitle>
                    <DialogDescription>
                        {t('shell.import_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4 py-4">
                    <div className="flex items-center justify-between">
                        <Label>{t('shell.import_template')}</Label>
                        <Button
                            variant="link"
                            size="sm"
                            onClick={downloadTemplate}
                            className="h-auto p-0 text-primary"
                        >
                            <Download className="mr-2 h-3.5 w-3.5" />
                            {t('shell.import_download_template')}
                        </Button>
                    </div>

                    <div className="grid w-full max-w-sm items-center gap-1.5">
                        <Label htmlFor="file">{t('shell.import_file')}</Label>
                        <ChunkedFileInput
                            id="file"
                            purpose={IMPORT_UPLOAD_PURPOSE}
                            chunkSize={CHUNK_SIZE}
                            value={upload}
                            accept=".csv, .xlsx, .xls"
                            onFileSelect={setFile}
                            onChange={handleFileChange}
                        />
                    </div>

                    {structureCheck && (
                        <ImportStructureCheckPanel
                            upload={upload}
                            checkRoute={structureCheck.route}
                        />
                    )}

                    {result && (
                        <ImportResultSummary result={result} className="mt-4" />
                    )}
                </div>

                <DialogFooter className="sm:justify-end">
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => setOpen(false)}
                        className="max-md:h-11"
                    >
                        {t('shell.import_close')}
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
                        {t('shell.import')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
