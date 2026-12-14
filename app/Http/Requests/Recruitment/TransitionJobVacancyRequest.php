<?php

namespace App\Http\Requests\Recruitment;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Recruitment\Concerns\ValidatesRecruitmentScope;
use App\Models\JobVacancy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Validasi transisi status lowongan (T6D-PR2, #1392). Tujuan harus status yang dikenal.
 */
class TransitionJobVacancyRequest extends AuthorizedFormRequest
{
    use ValidatesRecruitmentScope;

    public function authorize(): bool
    {
        $current = $this->route('job_vacancy');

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
            'status' => ['required', 'string', Rule::in(JobVacancy::STATUSES)],
        ];
    }
}
