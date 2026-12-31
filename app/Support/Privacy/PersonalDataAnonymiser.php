<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use Illuminate\Support\Facades\DB;

/**
 * Menganonimkan semua baris seorang subjek menurut {@see PersonalDataMap} (#2263).
 *
 * Wajib dipanggil di dalam transaksi, setelah baris subjek dikunci. Semua tulisan memakai query builder, jadi tidak ada
 * event model: nilai lama tidak masuk audit log dan tidak dikirim ke webhook.
 */
final class PersonalDataAnonymiser
{
    private const CHUNK = 500;

    /** Nama sependek ini terlalu umum untuk dicari di dalam teks. */
    private const MIN_TEXT_LENGTH = 3;

    public function __construct(
        private readonly PersonalDataRows $rows,
        private readonly PersonalDataInventory $inventory,
    ) {}

    /**
     * @param  int|null  $keepContactOfRequestId  permintaan yang pemohonnya masih harus diberi tahu
     * @return list<array{disk: string, path: string}> berkas yang harus dihapus setelah commit
     */
    public function anonymise(string $subjectType, int $subjectId, ?int $keepContactOfRequestId = null): array
    {
        $sources = PersonalDataMap::sources($subjectType);
        $ids = [];
        $files = [];

        // Semua id, berkas, dan teks lama dibaca sebelum ada yang diubah, karena sebagian tabel dicari lewat kolom yang akan
        // dikosongkan (mis. token reset kata sandi lewat email).
        foreach ($sources as $table => $source) {
            $ids[$table] = $this->rows->query($subjectType, $subjectId, $source)
                ->lockForUpdate()
                ->pluck($table . '.' . $source->primaryKey)
                ->all();
            $files = [...$files, ...$this->inventory->files($subjectType, $subjectId, $source)];
        }

        $texts = $this->identifyingTexts($sources, $ids);

        foreach ($sources as $table => $source) {
            foreach (array_chunk($ids[$table], self::CHUNK) as $chunk) {
                $this->cleanAuditLog($source, $chunk, $texts);

                if ($source->deletesRows) {
                    DB::table($table)->whereIn($source->primaryKey, $chunk)->delete();
                } else {
                    $this->eraseRows($source, $chunk, $texts, $keepContactOfRequestId);
                }
            }
        }

        return $files;
    }

    /**
     * @param  list<int|string>  $ids
     * @param  list<string>  $texts
     */
    private function eraseRows(PersonalDataSource $source, array $ids, array $texts, ?int $keepContactOfRequestId): void
    {
        $table = $source->table;
        $fixed = [];
        $perRow = [];

        foreach ($source->erasedColumns() as $name => $column) {
            if ($column->isPerRow()) {
                $perRow[$name] = $column;
            } else {
                $fixed[$name] = $column->replacement($table, '');
            }
        }

        if ($table === 'personal_data_requests' && $keepContactOfRequestId !== null && in_array($keepContactOfRequestId, $ids, true)) {
            $own = $fixed;
            unset($own['requester_name'], $own['requester_contact']);
            DB::table($table)->where('id', $keepContactOfRequestId)->update($own);
            $fixedIds = array_values(array_diff($ids, [$keepContactOfRequestId]));
        } else {
            $fixedIds = $ids;
        }

        if ($fixed !== []) {
            if ($source->identity) {
                $fixed['updated_at'] = now();
            }

            DB::table($table)->whereIn($source->primaryKey, $fixedIds)->update($fixed);
        }

        if ($perRow === []) {
            return;
        }

        $scrubbed = array_keys(array_filter($perRow, static fn (PersonalDataColumn $column): bool => $column->isScrubbed()));

        foreach (DB::table($table)->whereIn($source->primaryKey, $ids)->get([$source->primaryKey, ...$scrubbed]) as $row) {
            $rowId = $row->{$source->primaryKey};
            $values = [];

            foreach ($perRow as $name => $column) {
                $values[$name] = $column->isScrubbed()
                    ? ($row->{$name} === null ? null : $this->withoutTexts((string) $row->{$name}, $texts))
                    : $column->replacement($table, $rowId);
            }

            DB::table($table)->where($source->primaryKey, $rowId)->update($values);
        }
    }

    /**
     * Baris, pelaku, waktu, dan nama kolom yang berubah tetap ada; hanya nilainya yang diganti.
     *
     * @param  list<int|string>  $ids
     * @param  list<string>  $texts
     */
    private function cleanAuditLog(PersonalDataSource $source, array $ids, array $texts): void
    {
        if ($source->model === null) {
            return;
        }

        $keys = $source->auditKeys();
        $entries = PersonalDataInventory::auditLog($source, $ids)
            ->select(['id', 'description', 'attribute_changes', 'properties'])
            ->lazyById(self::CHUNK);

        foreach ($entries as $entry) {
            $clean = ['description' => $this->withoutTexts((string) $entry->description, $texts)];

            foreach (['attribute_changes', 'properties'] as $column) {
                $value = $entry->{$column} === null ? null : json_decode((string) $entry->{$column}, true);
                $clean[$column] = is_array($value)
                    ? json_encode($this->withoutValues($value, $keys, $texts), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                    : $entry->{$column};
            }

            DB::table('activity_log')->where('id', $entry->id)->update($clean);
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $keys
     * @param  list<string>  $texts
     * @return array<array-key, mixed>
     */
    private function withoutValues(array $values, array $keys, array $texts): array
    {
        foreach ($values as $key => $value) {
            if ($value === null) {
                continue;
            }

            $values[$key] = match (true) {
                is_string($key) && in_array($key, $keys, true) => PersonalDataColumn::PLACEHOLDER,
                is_array($value) => $this->withoutValues($value, $keys, $texts),
                is_string($value) => $this->withoutTexts($value, $texts),
                default => $value,
            };
        }

        return $values;
    }

    /**
     * @param  list<string>  $texts
     */
    private function withoutTexts(string $value, array $texts): string
    {
        foreach ($texts as $text) {
            // Hanya kata utuh: nama "Ani" tidak boleh mengubah "Aniaya".
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($text, '/') . '(?![\p{L}\p{N}])/iu';
            $value = preg_replace($pattern, PersonalDataColumn::PLACEHOLDER, $value) ?? $value;
        }

        return $value;
    }

    /**
     * Nama, kontak, dan nomor identitas lama, yang terpanjang lebih dulu.
     *
     * @param  array<string, PersonalDataSource>  $sources
     * @param  array<string, list<int|string>>  $ids
     * @return list<string>
     */
    private function identifyingTexts(array $sources, array $ids): array
    {
        $texts = [];

        foreach ($sources as $table => $source) {
            $columns = array_keys(array_filter(
                $source->columns,
                static fn (PersonalDataColumn $column): bool => $column->holdsIdentifyingText(),
            ));

            if (! $source->identity || $columns === []) {
                continue;
            }

            foreach (array_chunk($ids[$table], self::CHUNK) as $chunk) {
                foreach (DB::table($table)->whereIn($source->primaryKey, $chunk)->get($columns) as $row) {
                    foreach ((array) $row as $value) {
                        $text = is_string($value) ? trim($value) : '';

                        // Tanggal bukan pengenal, dan menggantinya akan merusak tanggal dokumen di audit log.
                        if (mb_strlen($text) >= self::MIN_TEXT_LENGTH && preg_match('/\A\d{4}-\d{2}-\d{2}/', $text) !== 1) {
                            $texts[$text] = mb_strlen($text);
                        }
                    }
                }
            }
        }

        arsort($texts);

        // Kunci array berisi angka saja (mis. NIK) berubah menjadi integer.
        return array_map(strval(...), array_keys($texts));
    }
}
