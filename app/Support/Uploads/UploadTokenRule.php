<?php

namespace App\Support\Uploads;

use App\Models\ChunkedUpload;
use App\Models\PortalAccount;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;

/**
 * Memvalidasi token chunk upload: milik pengguna yang login, purpose cocok,
 * status completed, belum dipakai, dan belum kedaluwarsa.
 *
 * Sejak T5B-PR4 (#1295) aturan ini juga mengenali pemilik portal. Token milik akun portal
 * hanya sah bila `(portal_account_id, company_id)` sama persis dengan akun yang login —
 * kecocokan `user_id` internal tidak pernah dipakai untuk akun portal (anti-IDOR).
 */
class UploadTokenRule implements ValidationRule
{
    public function __construct(private readonly string $purpose) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            $fail(__('upload.token_invalid'));

            return;
        }

        $upload = ChunkedUpload::query()->find($value);

        if (
            $upload === null
            || $upload->purpose !== $this->purpose
            || $upload->status !== ChunkedUpload::STATUS_COMPLETED
            || $upload->used_at !== null
            || $upload->expires_at->isPast()
        ) {
            $fail(__('upload.token_invalid'));

            return;
        }

        $authenticated = Auth::guard('sanctum')->user();

        if ($authenticated instanceof PortalAccount) {
            if (
                $upload->portal_account_id === null
                || $upload->company_id === null
                || (int) $upload->portal_account_id !== (int) $authenticated->id
                || (int) $upload->company_id !== (int) $authenticated->company_id
            ) {
                $fail(__('upload.token_invalid'));
            }

            return;
        }

        $userId = $authenticated instanceof User ? $authenticated->getKey() : Auth::id();

        if ($userId === null || $upload->user_id === null || (int) $upload->user_id !== (int) $userId) {
            $fail(__('upload.token_invalid'));
        }
    }
}
