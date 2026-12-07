<?php

namespace App\Http\Requests\Treasury;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadTokenRule;

/**
 * Validasi klaim beban draft (T3B-PR2, #1049).
 *
 * Kwitansi per baris dikirim sebagai `receipt_upload_id` (token chunk upload, Rule 9), bukan
 * berkas multipart. Setiap aturan `exists:` diawali `bail` agar input array tidak pernah 500.
 * Cabang diturunkan dari karyawan, bukan dari payload.
 */
class SaveExpenseClaimRequest extends AuthorizedFormRequest
{
    private const MONEY_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    private const RATE_REGEX = 'regex:/\A\d{1,12}(\.\d{1,6})?\z/';

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate = true): array
    {
        $required = $isCreate ? 'required' : 'sometimes|required';

        return [
            'employee_id' => $isCreate ? 'required|integer|bail|exists:employees,id' : 'prohibited',
            'cash_advance_id' => $isCreate ? ['nullable', 'integer', 'bail', 'exists:cash_advances,id'] : 'prohibited',
            'department_id' => 'nullable|integer|bail|exists:departments,id',
            'claim_date' => $required . '|date_format:Y-m-d',
            'currency' => 'nullable|string|size:3|alpha',
            'exchange_rate' => ['nullable', 'string', self::RATE_REGEX],
            'notes' => 'nullable|string|max:2000',
            'lines' => [$required, 'array', 'min:1', 'max:100'],
            'lines.*.expense_category_id' => ['required', 'integer', 'bail', 'exists:expense_categories,id'],
            'lines.*.department_id' => 'nullable|integer|bail|exists:departments,id',
            'lines.*.expense_date' => 'required|date_format:Y-m-d',
            'lines.*.description' => 'required|string|max:255',
            'lines.*.amount' => ['required', 'numeric', 'min:0.01', self::MONEY_REGEX, 'max:9999999999999.99'],
            'lines.*.receipt_upload_id' => ['nullable', 'string', 'size:26', new UploadTokenRule('expense_receipt')],
        ];
    }

    /**
     * Aturan ESS: sama dengan create, tanpa `employee_id` (diisi dari profil karyawan yang login).
     *
     * @return array<string, mixed>
     */
    public static function rulesForSelfService(): array
    {
        return [...self::rulesFor(isCreate: true), 'employee_id' => 'prohibited'];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->isMethod('POST'));
    }
}
