<?php

namespace App\Http\Requests\Recruitment;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Recruitment\Concerns\ScopesRecruitmentRequests;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

/**
 * Validasi lowongan kerja (T6D-PR1, #1391). Status hanya diubah lewat aksi, sehingga dilarang di payload.
 */
class SaveJobVacancyRequest extends AuthorizedFormRequest
{
    use ScopesRecruitmentRequests;

    public function authorize(): bool
    {
        return $this->authorizeRecruitmentScope('job_vacancy');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('job_vacancy');
        $required = $this->requiredUnlessUpdate();

        return [
            'code' => [$required, 'string', 'max:40', $this->uniqueVacancyCodeRule($current instanceof Model ? $current->getKey() : null)],
            'title' => [$required, 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'employment_type' => [$required, 'string', 'in:permanent,contract,internship'],
            'headcount' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'branch_id' => ['nullable', 'integer', 'min:1', $this->branchInActiveCompanyRule()],
            'department_id' => ['nullable', 'integer', 'min:1', 'exists:departments,id'],
            'position_id' => ['nullable', 'integer', 'min:1', 'exists:positions,id'],
            'status' => ['prohibited'],
        ];
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            // Status dan company_id tidak boleh dikirim klien; company_id selalu diisi perusahaan aktif.
            if ($this->has('company_id')) {
                $validator->errors()->add('company_id', __('recruitment.field_prohibited'));
            }
        }];
    }
}
