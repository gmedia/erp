<?php

declare(strict_types=1);

namespace App\Http\Requests\DocumentEmails;

/**
 * Aturan `POST .../send-email`. Dipakai lewat Validator di controller, bukan FormRequest, supaya cabang dokumen diperiksa
 * lebih dulu: dokumen cabang lain harus dijawab 404, bukan 422 yang membocorkan keberadaannya.
 */
final class SendDocumentEmailRules
{
    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'to' => ['required', 'string', 'email', 'max:255'],
            'cc' => ['nullable', 'array', 'max:5'],
            'cc.*' => ['required', 'string', 'email', 'max:255', 'distinct:ignore_case'],
            'subject' => ['nullable', 'string', 'max:150'],
            'message' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'to' => __('document_email.field.to'),
            'cc' => __('document_email.field.cc'),
            'cc.*' => __('document_email.field.cc'),
            'subject' => __('document_email.field.subject'),
            'message' => __('document_email.field.message'),
        ];
    }
}
