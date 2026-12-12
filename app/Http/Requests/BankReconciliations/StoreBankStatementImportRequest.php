<?php

namespace App\Http\Requests\BankReconciliations;

use App\Http\Requests\AuthorizedFormRequest;
use App\Services\Banking\BankStatementParserManager;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Validation\Rule;

/**
 * Impor mutasi bank (T5B-PR8, #1300).
 *
 * Berkas hanya diterima lewat token chunk upload (`upload_id`, purpose
 * `bank_statement_import`). Tidak ada multipart `file` di endpoint ini.
 */
class StoreBankStatementImportRequest extends AuthorizedFormRequest
{
    public const UPLOAD_PURPOSE = 'bank_statement_import';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'upload_id' => ['required', 'string', 'size:26', new UploadTokenRule(self::UPLOAD_PURPOSE)],
            'driver' => ['sometimes', 'string', Rule::in(app(BankStatementParserManager::class)->names())],
            'options' => ['sometimes', 'array'],
            'options.delimiter' => ['sometimes', 'string', Rule::in([',', ';', "\t", '|'])],
            'options.mapping' => ['sometimes', 'array'],
            'options.mapping.date' => ['sometimes', 'string', 'max:120'],
            'options.mapping.value_date' => ['sometimes', 'string', 'max:120'],
            'options.mapping.description' => ['sometimes', 'string', 'max:120'],
            'options.mapping.reference' => ['sometimes', 'string', 'max:120'],
            'options.mapping.debit' => ['sometimes', 'string', 'max:120'],
            'options.mapping.credit' => ['sometimes', 'string', 'max:120'],
            'options.mapping.amount' => ['sometimes', 'string', 'max:120'],
            'options.mapping.balance' => ['sometimes', 'string', 'max:120'],
        ];
    }
}
