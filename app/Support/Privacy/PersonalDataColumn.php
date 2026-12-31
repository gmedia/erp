<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Perlakuan satu kolom data pribadi saat ekspor dan anonimisasi (#2263).
 *
 * Nilai pengganti hanya dibentuk dari id baris atau angka acak, tidak pernah dari nilai lama, sehingga tidak bisa
 * dibalik menjadi data asli.
 */
final readonly class PersonalDataColumn
{
    /** Teks pengganti untuk kolom yang tidak boleh kosong. */
    public const PLACEHOLDER = '[anonymised]';

    /** Domain `.invalid` tidak pernah bisa menerima email (RFC 2606). */
    public const EMAIL_DOMAIN = 'anonymised.invalid';

    /** Nama umum yang terlalu sering muncul di kalimat lain untuk dianggap pengenal. */
    private const GENERIC_NAME_TOKENS = ['user', 'admin', 'guest', 'umum', 'pelanggan', 'customer', 'anonim'];

    private function __construct(
        private string $rule,
        private string|int|bool|null $value = null,
        public bool $encrypted = false,
        public ?string $filePurpose = null,
    ) {}

    /** Diekspor, tidak diubah. */
    public static function keep(): self
    {
        return new self('keep');
    }

    /** Dikosongkan. */
    public static function clear(): self
    {
        return new self('set');
    }

    /** Terenkripsi di database: dibuka untuk ekspor, lalu dikosongkan. */
    public static function encrypted(): self
    {
        return new self('set', encrypted: true);
    }

    /** Kolom wajib isi: diganti teks tetap. */
    public static function blank(): self
    {
        return new self('set', self::PLACEHOLDER);
    }

    /** Data pribadi yang diganti nilai baku. */
    public static function set(string|int|bool $value): self
    {
        return new self('set', $value);
    }

    /** Penanda sistem yang dimatikan, mis. akun nonaktif. Bukan data pribadi. */
    public static function flag(string|bool $value): self
    {
        return new self('flag', $value);
    }

    /** Diganti kode dari id baris, mis. `ANON-CUSTOMERS-12`. */
    public static function alias(): self
    {
        return new self('alias');
    }

    public static function email(): self
    {
        return new self('email');
    }

    /** Rahasia atau sidik nilai (hash, 4 digit terakhir): dikosongkan dan tidak pernah diekspor. */
    public static function secret(): self
    {
        return new self('secret');
    }

    /** Hash wajib isi: diganti nilai acak dan tidak pernah diekspor. */
    public static function randomHash(): self
    {
        return new self('random_hash');
    }

    /** Kata sandi wajib isi: diganti kata sandi acak yang tidak diketahui siapa pun. */
    public static function randomPassword(): self
    {
        return new self('random_password');
    }

    /** Teks petugas: hanya nilai data pribadi yang dihapus dari dalamnya. */
    public static function scrub(): self
    {
        return new self('scrub');
    }

    /** Lokasi berkas unggahan: kolom diganti, berkasnya dihapus setelah commit. */
    public static function file(string $purpose, bool $nullable = true): self
    {
        return new self('set', $nullable ? null : self::PLACEHOLDER, filePurpose: $purpose);
    }

    public function isErased(): bool
    {
        return $this->rule !== 'keep';
    }

    /** Data pribadi yang dihapus: tampil di pratinjau dan berita acara, dan nilainya diganti di audit log. */
    public function isErasedPersonalData(): bool
    {
        return ! in_array($this->rule, ['keep', 'flag'], true);
    }

    public function isExported(): bool
    {
        return ! in_array($this->rule, ['secret', 'random_hash', 'random_password'], true);
    }

    public function isScrubbed(): bool
    {
        return $this->rule === 'scrub';
    }

    /** Nilai penggantinya berbeda per baris. */
    public function isPerRow(): bool
    {
        return ! in_array($this->rule, ['set', 'flag', 'secret'], true);
    }

    /**
     * Nilai lama yang benar-benar mengenali orangnya, jadi dicari di teks deskripsi audit log.
     *
     * Kolom bebas (alamat, catatan, deskripsi) dan nomor telepon pendek tidak dicari di teks bebas karena bisa
     * merupakan bagian dari nomor dokumen atau kalimat milik orang lain.
     */
    public function holdsIdentifyingText(string $table, string $column, string $value): bool
    {
        if (! $this->isErasedPersonalData() || $this->encrypted) {
            return false;
        }

        $text = trim($value);
        $length = mb_strlen($text);

        if ($table === 'personal_data_requests') {
            return match ($column) {
                'requester_name' => $this->isIdentifyingName($text),
                'requester_contact' => ($length >= 4 && str_contains($text, '@')) || $this->digitCount($text) >= 8,
                default => false,
            };
        }

        return match (true) {
            $column === 'name' => $this->isIdentifyingName($text),
            $this->rule === 'email' || $column === 'email' => $length >= 4 && str_contains($text, '@'),
            in_array($column, ['phone', 'npwp_16', 'nik'], true) => $this->digitCount($text) >= 8,
            default => false,
        };
    }

    public function replacement(string $table, int|string $rowId): string|int|bool|null
    {
        return match ($this->rule) {
            'alias' => sprintf('ANON-%s-%s', strtoupper(str_replace('_', '-', $table)), $rowId),
            'email' => sprintf('anon-%s-%s@%s', str_replace('_', '-', $table), $rowId, self::EMAIL_DOMAIN),
            'random_hash' => bin2hex(random_bytes(32)),
            'random_password' => Hash::make(Str::random(64)),
            default => $this->value,
        };
    }

    private function isIdentifyingName(string $text): bool
    {
        return mb_strlen($text) >= 4
            && preg_match('/\p{L}/u', $text) === 1
            && ! str_contains($text, '@')
            && ! in_array(mb_strtolower($text), self::GENERIC_NAME_TOKENS, true);
    }

    private function digitCount(string $text): int
    {
        return (int) preg_match_all('/\d/', $text);
    }
}
