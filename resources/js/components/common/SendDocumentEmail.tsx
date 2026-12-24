import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import {
    documentEmailSchema,
    splitEmails,
    type DocumentEmailFormData,
} from '@/utils/document-email';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { zodResolver } from '@hookform/resolvers/zod';
import { useMutation } from '@tanstack/react-query';
import { Mail } from 'lucide-react';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { toast } from 'sonner';

const EDIT_PERMISSIONS = {
    'sales-quotations': 'sales_quotation.edit',
    'customer-invoices': 'customer_invoice.edit',
    'purchase-orders': 'purchase_order.edit',
} as const;

interface SendDocumentEmailProps {
    resource: keyof typeof EDIT_PERMISSIONS;
    ulid: string;
    documentNumber?: string | null;
    /** Email pelanggan atau pemasok; mengisi penerima bila ada. */
    partyEmail?: string | null;
}

export function SendDocumentEmail(props: Readonly<SendDocumentEmailProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [open, setOpen] = useState(false);

    if (!can(EDIT_PERMISSIONS[props.resource])) return null;

    return (
        <>
            <Button
                type="button"
                variant="secondary"
                onClick={() => setOpen(true)}
                data-testid="document-email-open"
            >
                <Mail />
                {t('document_email.ui.send')}
            </Button>
            {/* Dipasang hanya saat terbuka supaya isian selalu mulai dari data dokumen terkini. */}
            {open && (
                <SendDocumentEmailDialog
                    {...props}
                    onClose={() => setOpen(false)}
                />
            )}
        </>
    );
}

function SendDocumentEmailDialog({
    resource,
    ulid,
    documentNumber,
    partyEmail,
    onClose,
}: Readonly<SendDocumentEmailProps & { onClose: () => void }>) {
    const { t } = useTranslation();
    const number = documentNumber ?? '';
    const [formError, setFormError] = useState<string | null>(null);
    const form = useForm<DocumentEmailFormData>({
        resolver: zodResolver(documentEmailSchema),
        defaultValues: {
            to: partyEmail ?? '',
            cc: '',
            subject: '',
            message: '',
        },
    });

    const showError = (error: unknown) => {
        // Nama kolom dari server: `to`, `cc`, `cc.0`, `subject`, `message`.
        const fieldErrors = Object.entries(mapFirstValidationErrors(error));
        for (const [field, message] of fieldErrors) {
            form.setError(field.split('.')[0] as keyof DocumentEmailFormData, {
                message,
            });
        }

        if (fieldErrors.length > 0) return;

        const { statusCode, message } = parseApiError(error);
        setFormError(
            statusCode === 429 ? t('document_email.ui.rate_limited') : message,
        );
    };

    // `networkMode: 'always'`: saat offline request langsung gagal, bukan terkirim diam-diam nanti.
    const send = useMutation<string, Error, DocumentEmailFormData>({
        networkMode: 'always',
        mutationFn: async (values) => {
            const response = await axios.post<{ message: string }>(
                `/api/${resource}/${ulid}/send-email`,
                { ...values, cc: splitEmails(values.cc) },
            );

            return response.data.message;
        },
        onMutate: () => setFormError(null),
        onSuccess: (message) => {
            toast.success(message);
            onClose();
        },
        onError: showError,
    });

    return (
        <EntityForm
            form={form}
            open
            onOpenChange={(isOpen) => {
                if (!isOpen && !send.isPending) onClose();
            }}
            title={t('document_email.ui.title', { number })}
            submitLabel={t('document_email.ui.send')}
            loadingLabel={t('document_email.ui.sending')}
            isLoading={send.isPending}
            onSubmit={(values) => send.mutate(values)}
        >
            {formError && (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="document-email-error"
                >
                    <AlertDescription>{formError}</AlertDescription>
                </Alert>
            )}
            <InputField
                name="to"
                inputMode="email"
                label={t('document_email.ui.to')}
                autoComplete="off"
            />
            <InputField
                name="cc"
                label={t('document_email.ui.cc')}
                placeholder={t('document_email.ui.cc_placeholder')}
                autoComplete="off"
            />
            <InputField
                name="subject"
                label={t('document_email.ui.subject')}
                placeholder={t('document_email.ui.subject_placeholder')}
            />
            <TextareaField
                name="message"
                label={t('document_email.ui.message')}
                placeholder={t('document_email.ui.message_placeholder')}
                rows={5}
            />
            <p className="text-sm text-muted-foreground">
                {t('document_email.ui.attachment_note', { number })}
            </p>
        </EntityForm>
    );
}
