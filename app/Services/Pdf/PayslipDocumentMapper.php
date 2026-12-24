<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\DTOs\Pdf\PayslipDocument;
use App\Models\PayrollItem;
use App\Models\PayrollItemLine;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollAmounts;
use App\Services\Hr\PayslipPresenter;
use App\Services\Pdf\Concerns\BuildsDocumentText;
use Illuminate\Support\Carbon;

/**
 * Memetakan satu slip gaji ke {@see PayslipDocument} dalam bahasa request aktif (#2050).
 *
 * Identitas selalu tersamar, juga untuk pemegang `hr_payroll.view_sensitive`: berkas PDF mudah diteruskan ke luar sistem.
 *
 * @phpstan-import-type PayslipSection from PayslipDocument
 */
final class PayslipDocumentMapper
{
    use BuildsDocumentText;

    private const EARNING_CATEGORIES = [PayrollItemLine::CATEGORY_EARNING, PayrollItemLine::CATEGORY_ALLOWANCE];

    private const DEDUCTION_CATEGORIES = [
        PayrollItemLine::CATEGORY_DEDUCTION,
        PayrollItemLine::CATEGORY_BPJS_EMPLOYEE,
        PayrollItemLine::CATEGORY_TAX,
    ];

    public function __construct(private readonly DocumentValueFormatter $format) {}

    public function map(PayrollItem $item, PayrollRun $run): PayslipDocument
    {
        $item->loadMissing(['employee', 'lines']);
        $masked = PayslipPresenter::item($item, false);
        $employer = $this->section($item, 'employer_contributions', [PayrollItemLine::CATEGORY_BPJS_EMPLOYER]);

        return new PayslipDocument(
            title: $this->label('title.payslip'),
            number: $run->document_number,
            details: [
                $this->field('number', $run->document_number),
                $this->field('period', $this->period($run)),
                $this->field('payroll_type', $this->optionLabel("form_fields.payroll_runs.type_{$run->run_type}", $run->run_type)),
                $this->field('status', $this->statusLabel($run->status)),
                $this->field('ptkp_status', $item->ptkp_status),
            ],
            partyLabel: $this->label('party.payslip'),
            partyName: $this->text($item->employee?->name) ?? '-',
            partyFields: [
                $this->field('employee_id', $this->text($item->employee?->employee_id) ?? '-'),
                $this->field('nik', $masked['nik'] ?? '-'),
                $this->field('tax_id', $masked['npwp'] ?? '-'),
                $this->field('bank_account', trim(($item->bank_name ?? '-') . ' ' . $masked['bank_account_number'])),
            ],
            sections: [
                $this->section($item, 'earnings', self::EARNING_CATEGORIES),
                $this->section($item, 'deductions', self::DEDUCTION_CATEGORIES),
            ],
            netPay: ['label' => $this->label('payslip.net_pay'), 'value' => $this->format->money($item->net_pay)],
            employerContributions: $employer['lines'] === [] ? null : $employer,
        );
    }

    /**
     * Baris diurutkan menurut kategori lalu id, karena urutan dari database tidak dijamin.
     *
     * @param  list<string>  $categories
     * @return PayslipSection
     */
    private function section(PayrollItem $item, string $key, array $categories): array
    {
        $lines = $item->lines
            ->whereIn('category', $categories)
            ->sortBy(fn (PayrollItemLine $line): array => [array_search($line->category, $categories, true), $line->id]);

        return [
            'title' => $this->label("payslip.{$key}"),
            'lines' => array_values($lines->map(fn (PayrollItemLine $line): array => [
                'label' => $line->name,
                'value' => $this->format->money($line->amount),
            ])->all()),
            'total' => [
                'label' => $this->label("payslip.total_{$key}"),
                'value' => $this->format->money(PayrollAmounts::add(...array_values($lines->pluck('amount')->all()))),
            ],
        ];
    }

    private function period(PayrollRun $run): string
    {
        return Carbon::create($run->period_year, $run->period_month)
            ->locale(app()->getLocale())
            ->translatedFormat('F Y');
    }
}
