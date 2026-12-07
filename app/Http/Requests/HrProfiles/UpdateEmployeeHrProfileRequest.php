<?php

namespace App\Http\Requests\HrProfiles;

use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Support\Access\BranchScopeResolver;
use App\Support\Privacy\PiiMasker;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Validasi upsert profil HR (T3A-PR1, #1035).
 *
 * - Payload non-scalar (array/objek) ditolak sebelum aturan lain berjalan.
 * - NIK 16 digit, NPWP 15/16 digit; PII dinormalkan ke digit sebelum validasi.
 * - Duplikasi NIK/NPWP/BPJS/rekening lintas karyawan dicek lewat blind index (422).
 */
class UpdateEmployeeHrProfileRequest extends AuthorizedFormRequest
{
    /**
     * Field PII yang menerima input plaintext dan dicek duplikasinya.
     * Nilai = kunci terjemahan pesan duplikat (eksplisit agar terdaftar di lang/).
     *
     * @var array<string, string>
     */
    private const PII_FIELDS = [
        'nik' => 'hr.nik_duplicate',
        'npwp_16' => 'hr.npwp_16_duplicate',
        'bpjs_kesehatan_no' => 'hr.bpjs_kesehatan_no_duplicate',
        'bpjs_ketenagakerjaan_no' => 'hr.bpjs_ketenagakerjaan_no_duplicate',
        'bank_account_number' => 'hr.bank_account_number_duplicate',
    ];

    /** Pemetaan field PII ke kolom purpose (blind index) dan aturan format. */
    private const PII_PURPOSE = [
        'nik' => 'nik',
        'npwp_16' => 'npwp_16',
        'bpjs_kesehatan_no' => 'bpjs_kesehatan_no',
        'bpjs_ketenagakerjaan_no' => 'bpjs_ketenagakerjaan_no',
        'bank_account_number' => 'bank_account_number',
    ];

    /**
     * Nilai PII asli (sebelum normalisasi digit) per field yang dikirim non-kosong.
     *
     * @var array<string, string>
     */
    private array $originalPii = [];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ptkp_status' => ['required', 'string', Rule::in([
                'TK/0', 'TK/1', 'TK/2', 'TK/3',
                'K/0', 'K/1', 'K/2', 'K/3',
                'K/I/0', 'K/I/1', 'K/I/2', 'K/I/3',
            ])],
            'marital_status' => ['required', 'string', Rule::in(['single', 'married', 'divorced', 'widowed'])],
            'dependents_count' => ['bail', 'required', function (string $_attribute, mixed $value, Closure $fail): void {
                if (is_bool($value)) {
                    $fail(__('hr.dependents_invalid'));
                }
            }, 'integer', 'min:0', 'max:10'],
            'tax_calculation_method' => ['required', 'string', Rule::in(['gross', 'gross_up'])],
            'jkk_risk_group' => ['required', 'string', Rule::in(['very_low', 'low', 'medium', 'high', 'very_high'])],
            'is_bpjs_kesehatan_enrolled' => ['required', 'boolean'],
            'is_bpjs_ketenagakerjaan_enrolled' => ['required', 'boolean'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_branch' => ['nullable', 'string', 'max:100'],
            'bank_account_holder' => ['nullable', 'string', 'max:150'],
            'nik' => ['nullable', 'string', 'max:64'],
            'npwp_16' => ['nullable', 'string', 'max:64'],
            'bpjs_kesehatan_no' => ['nullable', 'string', 'max:64'],
            'bpjs_ketenagakerjaan_no' => ['nullable', 'string', 'max:64'],
            'bank_account_number' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validatePiiFormats($validator);
            $this->validatePiiDuplicates($validator);
        });
    }

    /**
     * Cakupan cabang dicek di sini (sebelum validasi aturan), agar PUT lintas cabang
     * selalu dijawab 404 meski payload PII-nya tidak valid atau duplikat.
     */
    public function authorize(): bool
    {
        $this->ensureEmployeeInAllowedBranch();

        return true;
    }

    /**
     * Menolak payload non-scalar sebelum validasi aturan (mis. `nik: {"a":1}`).
     *
     * Cakupan cabang dicek lebih dulu: `prepareForValidation()` berjalan SEBELUM `authorize()`,
     * sehingga tanpa ini PUT lintas cabang dengan payload tidak valid akan dijawab 422 (oracle
     * eksistensi). Dengan urutan ini jawabannya selalu 404.
     *
     * Iterasi langsung atas `$this->all()` (bukan dot-notation `Arr::get`) agar
     * kunci berisi titik tidak melewati pengecekan.
     */
    protected function prepareForValidation(): void
    {
        $this->ensureEmployeeInAllowedBranch();

        foreach ($this->all() as $value) {
            if ($value !== null && ! is_scalar($value)) {
                throw ApiErrorException::translated(422, 'hr.payload_invalid', 'hr.payload_invalid');
            }
        }

        foreach (array_keys(self::PII_FIELDS) as $field) {
            $value = $this->input($field);

            if (is_string($value) && $value !== '') {
                $this->originalPii[$field] = $value;
                $this->merge([$field => PiiMasker::normalizeDigits($value)]);
            }
        }
    }

    /**
     * Format PII: NIK 16 digit, NPWP 15/16 digit, nomor BPJS 13 digit, rekening 5-20 digit.
     *
     * Nilai asli non-kosong yang tidak berisi digit (mis. "---") sudah dinormalkan menjadi
     * string kosong di prepareForValidation(); nilai asli itu disimpan di $originalPii agar
     * tetap ditolak 422 dan tidak diam-diam menghapus data tersimpan.
     */
    private function validatePiiFormats(Validator $validator): void
    {
        $formats = [
            'nik' => ['/^\d{16}$/', 'hr.nik_invalid'],
            'npwp_16' => ['/^\d{15,16}$/', 'hr.npwp_invalid'],
            'bpjs_kesehatan_no' => ['/^\d{13}$/', 'hr.bpjs_kesehatan_invalid'],
            'bpjs_ketenagakerjaan_no' => ['/^\d{11}$/', 'hr.bpjs_ketenagakerjaan_invalid'],
            'bank_account_number' => ['/^\d{5,20}$/', 'hr.bank_account_invalid'],
        ];

        foreach ($formats as $field => [$pattern, $translationKey]) {
            $value = $this->input($field);

            // Input asli berisi karakter non-digit saja (mis. "---") -> normalisasi kosong, tetap 422.
            if (isset($this->originalPii[$field]) && $value === '') {
                $validator->errors()->add($field, __($translationKey));

                continue;
            }

            if (is_string($value) && $value !== '' && preg_match($pattern, $value) !== 1) {
                $validator->errors()->add($field, __($translationKey));
            }
        }
    }

    /**
     * Cek duplikasi lintas karyawan lewat blind index. Nilai kosong dilewati.
     */
    private function validatePiiDuplicates(Validator $validator): void
    {
        $employee = $this->employeeForProfile();

        foreach (self::PII_PURPOSE as $field => $purpose) {
            $value = $this->input($field);

            if (! is_string($value) || $value === '') {
                continue;
            }

            $hash = PiiMasker::blindIndex($value, $purpose);

            $exists = EmployeeHrProfile::query()
                ->where($purpose . '_hash', $hash)
                ->when($employee !== null, fn ($query) => $query->where('employee_id', '!=', $employee->id))
                ->exists();

            if ($exists) {
                $validator->errors()->add($field, __(self::PII_FIELDS[$field]));
            }
        }
    }

    /**
     * Anti-oracle lintas cabang: karyawan di luar cabang yang boleh diakses dijawab 404.
     */
    private function ensureEmployeeInAllowedBranch(): void
    {
        $employee = $this->employeeForProfile();

        if ($employee === null) {
            return;
        }

        $allowedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);
        $recordBranchId = $employee->currentEmployment?->branch_id;

        if ($allowedBranchId !== null && $recordBranchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function employeeForProfile(): ?Employee
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee ? $employee : null;
    }
}
