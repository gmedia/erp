<?php

namespace App\Support\DocumentSequences;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Memastikan format nomor dokumen memuat placeholder {SEQ}; tanpanya nomor tidak akan bertambah.
 */
class SeqPlaceholderRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! str_contains($value, '{SEQ}')) {
            $fail(__('document_sequences.seq_placeholder_required'));
        }
    }
}
