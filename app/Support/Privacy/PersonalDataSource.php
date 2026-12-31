<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu tabel yang memuat data seorang subjek (#2263).
 *
 * @phpstan-type PersonalDataLink array{key: string, via?: array{0: string, 1: string}, where?: array<string, string>}
 */
final readonly class PersonalDataSource
{
    /**
     * @param  list<PersonalDataLink>  $links  kolom penghubung ke id subjek, atau lewat `via` = [tabel lain di peta, kolomnya]
     * @param  array<string, PersonalDataColumn>  $columns
     * @param  class-string<Model>|null  $model  tipe subjek di activity_log
     * @param  list<string>  $logKeys  kunci tambahan yang berisi data pribadi di activity_log, walau dokumennya disimpan
     * @param  string|null  $keepReason  alasan kolom yang tidak dianonimkan tetap disimpan
     * @param  bool  $identity  baris ini memuat nama atau kontak subjek
     * @param  bool  $printsMasterData  cetakan dokumennya mengambil nama dari data induk, tidak menyimpannya sendiri
     */
    public function __construct(
        public string $table,
        public array $links,
        public array $columns,
        public ?string $model = null,
        public array $logKeys = [],
        public ?string $keepReason = null,
        public bool $deletesRows = false,
        public bool $identity = false,
        public bool $printsMasterData = false,
        public string $primaryKey = 'id',
    ) {}

    /**
     * @return array<string, PersonalDataColumn>
     */
    public function erasedColumns(): array
    {
        return array_filter($this->columns, static fn (PersonalDataColumn $column): bool => $column->isErased());
    }

    /**
     * @return array<string, PersonalDataColumn>
     */
    public function exportedColumns(): array
    {
        return array_filter($this->columns, static fn (PersonalDataColumn $column): bool => $column->isExported());
    }

    /**
     * Nama kolom data pribadi yang dihapus, tanpa penanda sistem.
     *
     * @return list<string>
     */
    public function erasedPersonalColumns(): array
    {
        return array_keys(array_filter($this->columns, static fn (PersonalDataColumn $column): bool => $column->isErasedPersonalData()));
    }

    /**
     * Kunci yang nilainya diganti di activity_log.
     *
     * @return list<string>
     */
    public function auditKeys(): array
    {
        return array_values(array_unique([...$this->erasedPersonalColumns(), ...$this->logKeys]));
    }
}
