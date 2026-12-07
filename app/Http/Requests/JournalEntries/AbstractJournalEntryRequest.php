<?php

namespace App\Http\Requests\JournalEntries;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Accounting\DepartmentPostingRule;

abstract class AbstractJournalEntryRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'entry_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'exists:accounts,id'],
            'lines.*.branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'lines.*.department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'lines.*.project_id' => ['bail', 'nullable', 'integer', 'exists:projects,id'],
            'lines.*.project_task_id' => ['bail', 'nullable', 'integer', 'exists:project_tasks,id'],
            'lines.*.debit' => ['required', 'numeric', 'min:0'],
            'lines.*.credit' => ['required', 'numeric', 'min:0'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $lines = $this->input('lines', []);

            foreach ($lines as $line) {
                $debit = (float) ($line['debit'] ?? 0);
                $credit = (float) ($line['credit'] ?? 0);

                if ($debit > 0 && $credit > 0) {
                    $validator->errors()->add('lines', __('journal_entry.line_one_side_only'));

                    break;
                }

                if ($debit <= 0 && $credit <= 0) {
                    $validator->errors()->add('lines', __('journal_entry.line_amount_required'));

                    break;
                }
            }

            $totalDebit = collect($lines)->sum('debit');
            $totalCredit = collect($lines)->sum('credit');

            if (bccomp((string) $totalDebit, (string) $totalCredit, 2) !== 0) {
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
