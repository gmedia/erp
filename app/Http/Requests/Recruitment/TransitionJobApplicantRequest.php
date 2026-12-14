<?php

namespace App\Http\Requests\Recruitment;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Recruitment\Concerns\ValidatesRecruitmentScope;
use App\Models\JobApplicant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Validasi transisi tahap pelamar (T6D-PR1, #1391). Tahap `hired` hanya lewat konversi.
 */
class TransitionJobApplicantRequest extends AuthorizedFormRequest
{
    use ValidatesRecruitmentScope;

    public function authorize(): bool
    {
        $current = $this->route('job_applicant');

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
        return [
            'stage' => [
                'required',
                'string',
                Rule::in(array_values(array_diff(JobApplicant::STAGES, [JobApplicant::STAGE_HIRED]))),
            ],
        ];
    }
}
