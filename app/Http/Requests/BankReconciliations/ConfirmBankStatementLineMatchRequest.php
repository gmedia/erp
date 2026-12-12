<?php

namespace App\Http\Requests\BankReconciliations;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Konfirmasi/override match baris statement (T5B-PR9, #1301).
 *
 * `journal_entry_line_id` opsional: bila kosong, match usulan mesin yang sudah
 * tersimpan pada baris dikonfirmasi. Bila diisi, kandidat divalidasi di Action
 * (posted, akun bank yang sama, perusahaan aktif, belum dipakai baris lain).
 */
class ConfirmBankStatementLineMatchRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'journal_entry_line_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
