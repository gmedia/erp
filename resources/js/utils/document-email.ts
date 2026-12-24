import { z } from 'zod';

// Sinkron dengan SendDocumentEmailRules di backend.
const MAX_CC = 5;
const MAX_EMAIL_LENGTH = 255;
const MAX_SUBJECT_LENGTH = 150;
const MAX_MESSAGE_LENGTH = 5000;

const emailAddress = z.email().max(MAX_EMAIL_LENGTH);

/** Alamat CC dari satu kolom teks: dipisah koma, titik koma, spasi, atau baris baru. */
export function splitEmails(value: string): string[] {
    return value.split(/[\s,;]+/).filter((address) => address !== '');
}

export const documentEmailSchema = z.object({
    to: z
        .string()
        .trim()
        .refine((value) => emailAddress.safeParse(value).success, {
            message: 'document_email.ui.to_invalid',
        }),
    cc: z.string().refine(
        (value) => {
            const addresses = splitEmails(value);

            return (
                addresses.length <= MAX_CC &&
                addresses.every(
                    (address) => emailAddress.safeParse(address).success,
                )
            );
        },
        { message: 'document_email.ui.cc_invalid' },
    ),
    subject: z.string().max(MAX_SUBJECT_LENGTH, {
        message: 'document_email.ui.subject_too_long',
    }),
    message: z.string().max(MAX_MESSAGE_LENGTH, {
        message: 'document_email.ui.message_too_long',
    }),
});

export type DocumentEmailFormData = z.infer<typeof documentEmailSchema>;
