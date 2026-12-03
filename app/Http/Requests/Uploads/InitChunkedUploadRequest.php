<?php

namespace App\Http\Requests\Uploads;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

class InitChunkedUploadRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'purpose' => ['required', 'string', Rule::in(array_keys(config('uploads.purposes', [])))],
            'file_name' => ['required', 'string', 'max:255'],
            'file_size' => [
                'required',
                'integer',
                'min:1',
                'max:' . $this->maxBytesForPurpose(),
            ],
        ];
    }

    /**
     * Pesan ukuran dalam MB (bukan kilobyte bawaan Laravel). Sumber batas: max_kb purpose.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file_size.max' => __('upload.file_too_large', ['mb' => $this->maxMegabytesForPurpose()]),
        ];
    }

    private function maxMegabytesForPurpose(): int
    {
        return max(1, (int) floor($this->maxBytesForPurpose() / 1024 / 1024));
    }

    private function maxBytesForPurpose(): int
    {
        $purpose = (string) $this->input('purpose');
        $maxKb = config('uploads.purposes.' . $purpose . '.max_kb');

        return is_int($maxKb) ? $maxKb * 1024 : 1;
    }
}
