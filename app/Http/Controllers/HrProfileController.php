<?php

namespace App\Http\Controllers;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Requests\HrProfiles\UpdateEmployeeHrProfileRequest;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Support\Privacy\PiiMasker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Profil HR karyawan (T3A-PR1, #1035). PII default tampil masked (UU PDP).
 *
 * - GET default mengembalikan nilai masked. `?reveal=1` butuh `hr_payroll.view_sensitive`,
 *   dan setiap reveal dicatat di log audit TANPA nilai plaintext.
 * - Record karyawan di luar cakupan cabang user dijawab 404 (tidak membocorkan keberadaannya).
 */
class HrProfileController extends Controller
{
    use EnforcesEmployeeScope;

    /**
     * Field PII: kolom last4 untuk tampilan masked dan panjang total mask.
     *
     * @var array<string, array{column: string, length: int}>
     */
    private const MASKED_FIELDS = [
        'nik' => ['column' => 'nik_last4', 'length' => 16],
        'npwp_16' => ['column' => 'npwp_16_last4', 'length' => 16],
        'bpjs_kesehatan_no' => ['column' => 'bpjs_kesehatan_no_last4', 'length' => 13],
        'bpjs_ketenagakerjaan_no' => ['column' => 'bpjs_ketenagakerjaan_no_last4', 'length' => 11],
        'bank_account_number' => ['column' => 'bank_account_number_last4', 'length' => 16],
    ];

    /**
     * Field input => purpose (kolom `*_encrypted`, `*_last4`, `*_hash`).
     *
     * @var array<string, string>
     */
    private const PII_PURPOSES = [
        'nik' => 'nik',
        'npwp_16' => 'npwp_16',
        'bpjs_kesehatan_no' => 'bpjs_kesehatan_no',
        'bpjs_ketenagakerjaan_no' => 'bpjs_ketenagakerjaan_no',
        'bank_account_number' => 'bank_account_number',
    ];

    public function show(Request $request, Employee $employee): JsonResponse
    {
        $this->ensureEmployeeInAllowedBranch($request, $employee);

        // Cek izin reveal sebelum profil dicek null, agar `?reveal=1` tanpa izin selalu 403
        // (tidak bisa dipakai untuk menebak keberadaan profil).
        $reveal = $request->boolean('reveal');

        if ($reveal) {
            $this->ensureCanRevealSensitive();
        }

        $profile = $employee->hrProfile;

        if ($profile === null) {
            return response()->json(['data' => null]);
        }

        if ($reveal) {
            $this->auditReveal($employee, $profile);

            return response()->json(['data' => $this->presentProfile($profile, reveal: true)]);
        }

        return response()->json(['data' => $this->presentProfile($profile, reveal: false)]);
    }

    public function update(UpdateEmployeeHrProfileRequest $request, Employee $employee): JsonResponse
    {
        $this->ensureEmployeeInAllowedBranch($request, $employee);

        $validated = $request->validated();
        $profile = EmployeeHrProfile::query()->firstOrNew(['employee_id' => $employee->id]);

        $profile->fill($this->profileAttributes($validated));

        if (! $profile->exists) {
            $currentEmployment = $employee->currentEmployment;
            $companyResolver = app(CompanyScopeResolver::class);
            $profile->company_id = $currentEmployment?->getAttribute('company_id')
                ?? $companyResolver->resolve($request)
                ?? $companyResolver->defaultCompanyId();
        }

        $profile->save();

        return response()->json(['data' => $this->presentProfile($profile->refresh(), reveal: false)]);
    }

    /**
     * Pemetaan input validasi ke kolom model. Field PII menghasilkan ciphertext, last4, dan hash.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function profileAttributes(array $validated): array
    {
        $attributes = [
            'ptkp_status' => $validated['ptkp_status'],
            'marital_status' => $validated['marital_status'],
            'dependents_count' => (int) $validated['dependents_count'],
            'tax_calculation_method' => $validated['tax_calculation_method'],
            'jkk_risk_group' => $validated['jkk_risk_group'],
            'is_bpjs_kesehatan_enrolled' => (bool) $validated['is_bpjs_kesehatan_enrolled'],
            'is_bpjs_ketenagakerjaan_enrolled' => (bool) $validated['is_bpjs_ketenagakerjaan_enrolled'],
            'bank_name' => $validated['bank_name'] ?? null,
            'bank_branch' => $validated['bank_branch'] ?? null,
            'bank_account_holder' => $validated['bank_account_holder'] ?? null,
        ];

        foreach (self::PII_PURPOSES as $field => $purpose) {
            if (! array_key_exists($field, $validated)) {
                continue;
            }

            $value = $validated[$field];

            if ($value === null || $value === '') {
                $attributes[$purpose . '_encrypted'] = null;
                $attributes[$purpose . '_last4'] = null;
                $attributes[$purpose . '_hash'] = null;

                continue;
            }

            $attributes[$purpose . '_encrypted'] = (string) $value;
            $attributes[$purpose . '_last4'] = PiiMasker::extractLast4((string) $value);
            $attributes[$purpose . '_hash'] = PiiMasker::blindIndex((string) $value, $purpose);
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentProfile(EmployeeHrProfile $profile, bool $reveal): array
    {
        $data = [
            'id' => $profile->id,
            'ulid' => $profile->ulid,
            'employee_id' => $profile->employee_id,
            'company_id' => $profile->company_id,
            'ptkp_status' => $profile->ptkp_status,
            'marital_status' => $profile->marital_status,
            'dependents_count' => $profile->dependents_count,
            'tax_calculation_method' => $profile->tax_calculation_method,
            'jkk_risk_group' => $profile->jkk_risk_group,
            'is_bpjs_kesehatan_enrolled' => $profile->is_bpjs_kesehatan_enrolled,
            'is_bpjs_ketenagakerjaan_enrolled' => $profile->is_bpjs_ketenagakerjaan_enrolled,
            'bank_name' => $profile->bank_name,
            'bank_branch' => $profile->bank_branch,
            'bank_account_holder' => $profile->bank_account_holder,
        ];

        foreach (self::MASKED_FIELDS as $field => $meta) {
            $data[$field . '_masked'] = PiiMasker::mask($profile->{$meta['column']}, $meta['length']);
        }

        if ($reveal) {
            foreach (array_keys(self::MASKED_FIELDS) as $field) {
                $data[$field] = $profile->{$field . '_encrypted'};
            }
        }

        return $data;
    }

    private function ensureCanRevealSensitive(): void
    {
        $employee = Auth::user()?->employee;

        if ($employee === null || ! $employee->hasPermission('hr_payroll.view_sensitive')) {
            throw ApiErrorException::translated(403, 'hr.pii_reveal_forbidden', 'hr.pii_reveal_forbidden');
        }
    }

    /**
     * Cakupan perusahaan + cabang: karyawan target harus berada di perusahaan aktif dan di cabang user
     * (`view_all_branches` tidak melintasi perusahaan tanpa `view_all_companies`); selain itu 404.
     */
    private function ensureEmployeeInAllowedBranch(Request $request, Employee $employee): void
    {
        $this->abortUnlessEmployeeInTenantScope($request, $employee->id);
    }

    /**
     * Audit reveal lewat activity_log. Hanya metadata (siapa, kapan, field apa);
     * nilai plaintext tidak pernah ikut tercatat.
     */
    private function auditReveal(Employee $employee, EmployeeHrProfile $profile): void
    {
        activity('hr_pii')
            ->performedOn($profile)
            ->causedBy(Auth::user())
            ->withProperties([
                'event' => 'pii_revealed',
                'employee_id' => $employee->id,
                'fields' => array_keys(self::MASKED_FIELDS),
            ])
            ->log('hr.pii_revealed');
    }
}
