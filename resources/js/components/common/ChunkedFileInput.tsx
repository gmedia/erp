import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Progress } from '@/components/ui/progress';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useChunkedUpload,
    type ChunkedUploadResult,
} from '@/hooks/useChunkedUpload';
import { Paperclip } from 'lucide-react';
import { memo, useRef, useState, type ChangeEvent } from 'react';

/**
 * Input berkas berbasis chunk upload (#813). Setelah berkas dipilih, komponen
 * mengunggah per potongan ke backend dan melaporkan `uploadId` (token) ke form.
 * Form submit hanya mengirim token, bukan berkas.
 */
export interface ChunkedFileInputProps {
    /** Purpose yang terdaftar di `config/uploads.php`. */
    purpose: string;
    /** Ukuran potongan dalam byte. Harus sama dengan `uploads.chunk_size` backend. */
    chunkSize?: number;
    maxMb?: number;
    /** Dipanggil saat unggahan selesai (token siap) atau dibatalkan (`null`). */
    onChange: (result: ChunkedUploadResult | null) => void;
    /** Token saat ini untuk menampilkan status; dikosongkan oleh parent. */
    value?: ChunkedUploadResult | null;
    accept?: string;
    buttonLabel?: string;
    hint?: string;
    disabled?: boolean;
    capture?: boolean;
    id?: string;
}

/** Sinkron dengan `uploads.chunk_size` (1 MB). */
const DEFAULT_CHUNK_SIZE = 1024 * 1024;

export const ChunkedFileInput = memo<ChunkedFileInputProps>(
    function ChunkedFileInput({
        purpose,
        chunkSize = DEFAULT_CHUNK_SIZE,
        maxMb,
        onChange,
        value,
        accept,
        buttonLabel,
        hint,
        disabled = false,
        capture = false,
        id,
    }) {
        const { t } = useTranslation();
        const inputRef = useRef<HTMLInputElement>(null);
        const [tooLarge, setTooLarge] = useState(false);
        const { upload, cancel, reset, status, progress, error } =
            useChunkedUpload({ purpose });

        const isBusy = status === 'uploading';
        const hasToken = status === 'completed' && value != null;
        const maxBytes = maxMb ? maxMb * 1024 * 1024 : null;

        const clearInput = () => {
            if (inputRef.current) {
                inputRef.current.value = '';
            }
        };

        const handleFileChange = async (
            event: ChangeEvent<HTMLInputElement>,
        ) => {
            const file = event.target.files?.[0];
            if (!file) {
                return;
            }

            if (maxBytes !== null && file.size > maxBytes) {
                reset();
                clearInput();
                onChange(null);
                setTooLarge(true);

                return;
            }

            setTooLarge(false);
            const result = await upload(file, chunkSize);
            onChange(result);
        };

        const handleClear = () => {
            reset();
            onChange(null);
            clearInput();
        };

        const handleCancel = () => {
            cancel();
            onChange(null);
            clearInput();
        };

        return (
            <div className="space-y-2">
                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        ref={inputRef}
                        id={id}
                        type="file"
                        accept={accept}
                        capture={capture ? 'environment' : undefined}
                        disabled={disabled || isBusy}
                        aria-invalid={
                            status === 'error' || tooLarge || undefined
                        }
                        className="hidden"
                        onChange={handleFileChange}
                    />
                    <Button
                        type="button"
                        variant="outline"
                        disabled={disabled || isBusy}
                        onClick={() => inputRef.current?.click()}
                    >
                        <Paperclip className="size-4" aria-hidden="true" />
                        {buttonLabel ?? t('chunkedUpload.choose')}
                    </Button>
                </div>

                {hint && !hasToken && !isBusy && (
                    <p className="text-xs text-muted-foreground">{hint}</p>
                )}

                {tooLarge && maxMb && (
                    <p
                        role="alert"
                        className="text-xs text-destructive-foreground"
                    >
                        {t('chunkedUpload.too_large', {
                            mb: String(maxMb),
                        })}
                    </p>
                )}

                {isBusy && (
                    <div className="space-y-1" aria-live="polite">
                        <Progress
                            value={progress}
                            aria-label={t('chunkedUpload.progress_label')}
                        />
                        <div className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                            <span>
                                {t('chunkedUpload.uploading', {
                                    percent: String(progress),
                                })}
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={handleCancel}
                            >
                                {t('chunkedUpload.cancel')}
                            </Button>
                        </div>
                    </div>
                )}

                {hasToken && (
                    <div className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                        <span>
                            {t('chunkedUpload.ready', { name: value.fileName })}
                        </span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={handleClear}
                            disabled={disabled}
                        >
                            {t('chunkedUpload.remove')}
                        </Button>
                    </div>
                )}

                {status === 'error' && error && (
                    <p
                        role="alert"
                        className="text-xs text-destructive-foreground"
                    >
                        {t('chunkedUpload.failed', { message: error })}
                    </p>
                )}
            </div>
        );
    },
);
