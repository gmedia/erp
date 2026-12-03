<?php

namespace App\Support\Uploads;

use App\Models\ChunkedUpload;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;

/**
 * Memvalidasi token chunk upload: milik pengguna yang login, purpose cocok,
 * status completed, belum dipakai, dan belum kedaluwarsa.
 */
class UploadTokenRule implements ValidationRule
{
    public function __construct(private readonly string $purpose) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! ChunkedUpload::query()->whereKey($value)->exists()) {
            $fail(__('validation.upload_token_invalid'));

            return;
        }

        $upload = ChunkedUpload::query()->find($value);

        if (
            $upload === null
            || (int) $upload->user_id !== (int) Auth::id()
            || $upload->purpose !== $this->purpose
            || $upload->status !== ChunkedUpload::STATUS_COMPLETED
            || $upload->used_at !== null
            || $upload->expires_at->isPast()
        ) {
            $fail(__('validation.upload_token_invalid'));
        }
    }
}
