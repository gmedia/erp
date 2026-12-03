<?php

namespace App\Http\Requests\Uploads;

use App\Http\Requests\AuthorizedFormRequest;

class StoreChunkedUploadChunkRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'chunk' => ['required', 'file', 'max:' . (int) ceil(config('uploads.chunk_size') / 1024)],
        ];
    }
}
