<?php

namespace App\Http\Requests\Recruitment;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Recruitment\Concerns\ValidatesRecruitmentScope;
use App\Models\JobApplicant;
use App\Models\JobVacancy;
use App\Support\Uploads\UploadTokenRule;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/**
 * Validasi pelamar (T6D-PR1, #1391). Berkas CV hanya lewat token chunk upload (`recruitment_resume`).
 * Tahap dan konversi hanya diubah lewat aksi transisi/konversi, sehingga dilarang di payload.
 */
class SaveJobApplicantRequest extends AuthorizedFormRequest
{
    use ValidatesRecruitmentScope;

    public const RESUME_PURPOSE = 'recruitment_resume';

    public function authorize(): bool
    {
        $current = $this->route('job_applicant');

        if ($current instanceof Model) {
            $this->assertRecruitmentRecordAccessible($current);
        }

        if (! $this->isMethodSafe()) {
            $this->assertBranchWithinUserScope($this->integerOrNull('branch_id'));
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('job_applicant');
        $isUpdate = $this->isMethod('put') || $this->isMethod('patch');
        $required = $isUpdate ? 'sometimes' : 'required';
        $ignoreId = $current instanceof Model ? $current->getKey() : null;

        return [
            'job_vacancy_id' => [$required, 'integer', 'min:1', $this->vacancyInActiveCompanyRule()],
            'name' => [$required, 'string', 'max:150'],
            'email' => [$required, 'string', 'email:rfc', 'max:150', $this->uniqueEmailForVacancyRule($ignoreId)],
            'phone' => ['nullable', 'string', 'max:30'],
            'resume_upload_id' => ['nullable', 'string', 'size:26', new UploadTokenRule(self::RESUME_PURPOSE)],
            'source' => ['nullable', 'string', 'max:30'],
            'applied_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'branch_id' => ['nullable', 'integer', 'min:1', $this->branchInActiveCompanyRule()],
            'stage' => ['prohibited'],
            'converted_employee_id' => ['prohibited'],
            'company_id' => ['prohibited'],
        ];
    }

    /**
     * Lowongan harus milik perusahaan aktif. Id tidak ada atau milik perusahaan lain -> 422 seragam.
     */
    private function vacancyInActiveCompanyRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $companyId = JobVacancy::query()->whereKey((int) $value)->value('company_id');

            if ($companyId === null || (int) $companyId !== $this->activeRecruitmentCompanyId()) {
                $fail(__('validation.exists', ['attribute' => $attribute]));
            }
        };
    }

    /**
     * Email unik per lowongan (sesuai `unique(job_vacancy_id, email)`).
     */
    private function uniqueEmailForVacancyRule(?int $ignoreId): Unique
    {
        $vacancyId = $this->integerOrNull('job_vacancy_id')
            ?? ($this->route('job_applicant') instanceof JobApplicant ? $this->route('job_applicant')->job_vacancy_id : null);

        return Rule::unique('job_applicants', 'email')
            ->where(fn ($query) => $query->where('job_vacancy_id', $vacancyId))
            ->ignore($ignoreId);
    }

    private function integerOrNull(string $key): ?int
    {
        $value = $this->input($key);

        return is_numeric($value) ? (int) $value : null;
    }
}
