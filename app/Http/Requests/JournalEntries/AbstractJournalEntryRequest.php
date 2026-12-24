<?php

namespace App\Http\Requests\JournalEntries;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\JournalEntry;
use App\Support\Accounting\DepartmentPostingRule;
use App\Support\Uploads\UploadTokenRule;

abstract class AbstractJournalEntryRequest extends AuthorizedFormRequest
{
    /**
     * Nilai skalar numerik (bukan bool/array) sebagai string desimal skala 2 untuk BCMath;
     * null bila bukan angka valid dengan maksimal 2 angka desimal (menolak notasi ilmiah/sub-sen).
     */
    private static function decimalString(mixed $value): ?string
    {
        if (! is_scalar($value) || is_bool($value) || ! is_numeric($value)) {
            return null;
        }

        $string = is_string($value) ? trim($value) : (string) $value;

        if (preg_match('/\A\d{1,15}(\.\d{1,2})?\z/', $string) !== 1) {
            return null;
        }

        return bcadd($string, '0', 2);
    }

    public function rules(): array
    {
        return [
            'entry_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'attachment_upload_id' => ['bail', 'nullable', 'string', new UploadTokenRule(JournalEntry::ATTACHMENT_PURPOSE)],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['bail', 'required', 'integer', 'exists:accounts,id'],
            'lines.*.branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'lines.*.department_id' => ['nullable', 'integer', 'exists:departments,id'],
            // Eksistensi + cakupan proyek/tugas diperiksa seragam di ProjectCostTagGuard (tanpa oracle 422 berbeda).
            'lines.*.project_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'lines.*.project_task_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'lines.*.debit' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
            'lines.*.credit' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            // Input cacat (tipe salah, array bersarang) sudah dilaporkan aturan dasar; jangan lanjut agar tak HTTP 500.
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $lines = $this->input('lines', []);

            if (! is_array($lines)) {
                return;
            }

            $totalDebit = '0.00';
            $totalCredit = '0.00';

            foreach ($lines as $line) {
                if (! is_array($line)) {
                    return;
                }

                $debit = self::decimalString($line['debit'] ?? 0);
                $credit = self::decimalString($line['credit'] ?? 0);

                if ($debit === null || $credit === null) {
                    $validator->errors()->add('lines', __('journal_entry.line_amount_required'));

                    return;
                }

                if (bccomp($debit, '0', 2) > 0 && bccomp($credit, '0', 2) > 0) {
                    $validator->errors()->add('lines', __('journal_entry.line_one_side_only'));

                    return;
                }

                if (bccomp($debit, '0', 2) <= 0 && bccomp($credit, '0', 2) <= 0) {
                    $validator->errors()->add('lines', __('journal_entry.line_amount_required'));

                    return;
                }

                $totalDebit = bcadd($totalDebit, $debit, 2);
                $totalCredit = bcadd($totalCredit, $credit, 2);
            }

            if (bccomp($totalDebit, $totalCredit, 2) !== 0) {
                $validator->errors()->add('lines', __('journal_entry.lines_not_balanced'));
            }

            // #563: departemen hanya untuk akun pendapatan/beban.
            $accountIds = collect($lines)
                ->filter(fn ($line): bool => ! empty($line['department_id']))
                ->pluck('account_id');
            $accountTypes = DepartmentPostingRule::accountTypesById($accountIds);

            foreach ($lines as $index => $line) {
                if (empty($line['department_id'])) {
                    continue;
                }

                $accountType = $accountTypes[(int) ($line['account_id'] ?? 0)] ?? null;

                if ($accountType !== null && ! DepartmentPostingRule::appliesTo($accountType)) {
                    $validator->errors()->add(
                        "lines.{$index}.department_id",
                        __('journal_entry.department_requires_revenue_or_expense'),
                    );
                }
            }
        });
    }
}
