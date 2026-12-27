import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Progress } from '@/components/ui/progress';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useChunkedUpload,
    type ChunkedUploadResult,
} from '@/hooks/useChunkedUpload';
import { takePhoto } from '@/lib/camera';
import { cn } from '@/lib/utils';
import { Capacitor } from '@capacitor/core';
import type { AxiosInstance } from 'axios';
import { Camera, CheckCircle2, Images, Paperclip } from 'lucide-react';
import { memo, useRef, useState, type ChangeEvent } from 'react';

type CameraFailure = 'denied' | 'cancelled' | 'failed';

function classifyCameraError(error: unknown): CameraFailure {
    const message = error instanceof Error ? error.message : String(error);

    if (/denied|permission/i.test(message)) {
        return 'denied';
    }

    if (/cancel/i.test(message)) {
        return 'cancelled';
    }

    return 'failed';
}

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
    /** Base path endpoint upload. Default `/api/uploads` (internal). */
    basePath?: string;
    /** Klien HTTP portal eksternal; default instance axios internal. */
    client?: AxiosInstance;
    /** Dipanggil saat unggahan selesai (token siap) atau dibatalkan (`null`). */
    onChange: (result: ChunkedUploadResult | null) => void;
    /** Berkas yang dipilih, sebelum diunggah. Dipakai bila pemanggil perlu mengunggah ulang. */
    onFileSelect?: (file: File) => void;
    /**
     * Pemeriksaan opsional sebelum unggahan dimulai. Kembalikan pesan galat untuk
     * memblokir berkas, atau `null` untuk melanjutkan unggahan.
     */
    validateFile?: (file: File) => string | null;
    /** Dipanggil saat `validateFile` memblokir berkas; unggahan tidak dijalankan. */
    onFileRejected?: (file: File, reason: string) => void;
    /** Token saat ini untuk menampilkan status; dikosongkan oleh parent. */
    value?: ChunkedUploadResult | null;
    accept?: string;
    buttonLabel?: string;
    hint?: string;
    disabled?: boolean;
    capture?: boolean;
    id?: string;
    /** Kelas tambahan untuk semua tombol aksi (mis. `min-h-11` untuk target sentuh). */
    buttonClassName?: string;
    /** Ikon kamera pada tombol pilih berkas, untuk unggahan yang berupa foto. */
    preferCameraIcon?: boolean;
}

/** Sinkron dengan `uploads.chunk_size` (1 MB). */
const DEFAULT_CHUNK_SIZE = 1024 * 1024;

export const ChunkedFileInput = memo<ChunkedFileInputProps>(
    function ChunkedFileInput({
        purpose,
        chunkSize = DEFAULT_CHUNK_SIZE,
        maxMb,
        basePath,
        client,
        onChange,
        onFileSelect,
        validateFile,
        onFileRejected,
        value,
        accept,
        buttonLabel,
        hint,
        disabled = false,
        capture = false,
        id,
        buttonClassName,
        preferCameraIcon = false,
    }) {
        const ChooseIcon = preferCameraIcon ? Camera : Paperclip;
        const { t } = useTranslation();
        const inputRef = useRef<HTMLInputElement>(null);
        const [tooLarge, setTooLarge] = useState(false);
        const [cameraFailure, setCameraFailure] =
            useState<CameraFailure | null>(null);
        const [capturing, setCapturing] = useState(false);
        const { upload, cancel, reset, status, progress, error } =
            useChunkedUpload({ purpose, basePath, client });

        const isBusy = status === 'uploading';
        const hasToken = status === 'completed' && value != null;
        const maxBytes = maxMb ? maxMb * 1024 * 1024 : null;
        const useNativeCamera = capture && Capacitor.isNativePlatform();

        const clearInput = () => {
            if (inputRef.current) {
                inputRef.current.value = '';
            }
        };

        const processFile = async (file: File) => {
            if (maxBytes !== null && file.size > maxBytes) {
                reset();
                clearInput();
                onChange(null);
                setTooLarge(true);

                return;
            }

            const rejection = validateFile?.(file) ?? null;
            if (rejection !== null) {
                reset();
                clearInput();
                onChange(null);
                setTooLarge(false);
                setCameraFailure(null);
                onFileRejected?.(file, rejection);

                return;
            }

            setTooLarge(false);
            onFileSelect?.(file);
            const result = await upload(file, chunkSize);
            onChange(result);
        };

        const handleFileChange = async (
            event: ChangeEvent<HTMLInputElement>,
        ) => {
            const file = event.target.files?.[0];
            if (!file) {
                return;
            }

            setCameraFailure(null);
            await processFile(file);
        };

        const handleTakePhoto = async () => {
            setCapturing(true);
            setCameraFailure(null);

            let file: File | null = null;
            try {
                file = await takePhoto();
            } catch (cameraError) {
                const failure = classifyCameraError(cameraError);
                if (failure !== 'cancelled') {
                    setCameraFailure(failure);
                }
            } finally {
                setCapturing(false);
            }

            if (file) {
                await processFile(file);
            }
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
                        id={useNativeCamera ? undefined : id}
                        type="file"
                        accept={accept}
                        capture={
                            capture && !useNativeCamera
                                ? 'environment'
                                : undefined
                        }
                        disabled={disabled || isBusy}
                        aria-invalid={
                            status === 'error' || tooLarge || undefined
                        }
                        className="hidden"
                        onChange={handleFileChange}
                    />
                    {useNativeCamera ? (
                        <>
                            <Button
                                id={id}
                                type="button"
                                variant="outline"
                                className={buttonClassName}
                                disabled={disabled || isBusy || capturing}
                                onClick={() => void handleTakePhoto()}
                            >
                                <Camera className="size-4" aria-hidden="true" />
                                {capturing
                                    ? t('chunkedUpload.taking_photo')
                                    : (buttonLabel ??
                                      t('chunkedUpload.take_photo'))}
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                className={buttonClassName}
                                disabled={disabled || isBusy || capturing}
                                onClick={() => inputRef.current?.click()}
                            >
                                <Images className="size-4" aria-hidden="true" />
                                {t('chunkedUpload.pick_gallery')}
                            </Button>
                        </>
                    ) : (
                        <Button
                            type="button"
                            variant="outline"
                            className={buttonClassName}
                            disabled={disabled || isBusy}
                            onClick={() => inputRef.current?.click()}
                        >
                            <ChooseIcon className="size-4" aria-hidden="true" />
                            {buttonLabel ?? t('chunkedUpload.choose')}
                        </Button>
                    )}
                </div>

                {cameraFailure && (
                    <p
                        role="alert"
                        className="text-xs text-destructive-foreground"
                    >
                        {cameraFailure === 'denied'
                            ? t('chunkedUpload.camera_denied')
                            : t('chunkedUpload.camera_failed')}
                    </p>
                )}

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
                                className={buttonClassName}
                                onClick={handleCancel}
                            >
                                {t('chunkedUpload.cancel')}
                            </Button>
                        </div>
                    </div>
                )}

                {hasToken && (
                    <div className="flex items-center gap-2 rounded-md bg-secondary py-1 pr-1 pl-3 text-sm text-foreground">
                        <CheckCircle2
                            className="size-4 shrink-0 text-success"
                            aria-hidden="true"
                        />
                        <span className="min-w-0 flex-1 wrap-anywhere">
                            {t('chunkedUpload.ready', { name: value.fileName })}
                        </span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className={cn('shrink-0', buttonClassName)}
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
