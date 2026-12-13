<?php

namespace App\Http\Requests\Recruitment;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Recruitment\Concerns\ValidatesRecruitmentScope;
use App\Models\JobApplicant;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Validasi penawaran kerja (T6D-PR1, #1391). Status hanya diubah lewat aksi terkait, sehingga dilarang di payload.
 */
class SaveJobOfferRequest extends AuthorizedFormRequest
{
    use ValidatesRecruitmentScope;

    public function authorize(): bool
    {
        $current = $this->route('job_offer');

        if ($current instanceof Model) {
            $this->assertRecruitmentRecordAccessible($current);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isUpdate = $this->isMethod('put') || $this->isMethod('patch');
        $required = $isUpdate ? 'sometimes' : 'required';

        return [
            'job_applicant_id' => [$required, 'integer', 'min:1', $this->applicantInActiveCompanyRule()],
            'position_id' => ['nullable', 'integer', 'min:1', 'exists:positions,id'],
            'salary' => [$required, 'numeric', 'min:0', 'max:999999999999999'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'status' => ['prohibited'],
            'company_id' => ['prohibited'],
        ];
    }

    /**
     * Pelamar harus milik perusahaan aktif. Id tidak ada atau milik perusahaan lain -> 422 seragam.
     */
    private function applicantInActiveCompanyRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $companyId = JobApplicant::query()->whereKey((int) $value)->value('company_id');

            if ($companyId === null || (int) $companyId !== $this->activeRecruitmentCompanyId()) {
                $fail(__('validation.exists', ['attribute' => $attribute]));
            }
        };
    }
}
