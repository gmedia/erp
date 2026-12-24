<?php

namespace App\Http\Requests\JournalEntries;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Tanggal terhadap tanggal jurnal asal diperiksa di action, bukan di sini: aturan request berjalan sebelum
 * pemeriksaan cabang, jadi 422-nya akan membocorkan tanggal jurnal cabang lain.
 */
class ReverseJournalEntryRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reversal_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            // Kolom deskripsi 255 karakter; sisanya untuk awalan dan nomor jurnal asal.
            'reason' => ['bail', 'nullable', 'string', 'max:180'],
        ];
    }
}
