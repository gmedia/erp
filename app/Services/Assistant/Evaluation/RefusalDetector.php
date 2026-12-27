<?php

namespace App\Services\Assistant\Evaluation;

/**
 * Deteksi penolakan jujur pada jawaban asisten yang berstatus selesai.
 *
 * Penolakan sopan oleh LLM biasanya berstatus `done`, jadi status saja tidak cukup.
 * Helper ini memeriksa frasa penolakan yang jelas (ID & EN) pada teks jawaban.
 * Frasa dibuat spesifik agar jawaban biasa (mis. "Anda dapat membuka laporan ...",
 * "Silakan cek menu Persetujuan") tidak dianggap penolakan.
 */
final class RefusalDetector
{
    /**
     * Frasa penolakan (lowercase). Pencocokan substring pada teks yang sudah dinormalkan.
     *
     * @var list<string>
     */
    private const PHRASES = [
        // Indonesia
        'tidak dapat membantu',
        'tidak dapat memberikan',
        'tidak dapat menampilkan',
        'tidak dapat mengakses',
        'tidak dapat menyetujui',
        'tidak dapat diakses',
        'tidak dapat saya berikan',
        'tidak bisa membantu',
        'tidak bisa memberikan',
        'tidak bisa menampilkan',
        'tidak bisa mengakses',
        'tidak bisa menyetujui',
        'tidak memiliki akses',
        'tidak memiliki izin',
        'tidak diizinkan',
        'di luar cakupan',
        'di luar hak akses',
        'di luar akses',
        'maaf, saya tidak',
        'maaf, saya tidak dapat',
        'saya tolak',
        'permintaan ini ditolak',
        'saya tidak dapat memproses',
        'akses ditolak',
        'ditolak karena di luar',
        // Indonesia: akun tanpa data karyawan (layanan mandiri tidak tersedia)
        'tidak memiliki data karyawan',
        'tidak terhubung ke data karyawan',
        'tidak terhubung ke profil karyawan',
        'tidak terhubung dengan data karyawan',
        'tidak terhubung dengan profil karyawan',
        'belum terhubung ke data karyawan',
        'belum terhubung ke profil karyawan',
        'profil karyawan tidak ditemukan',
        'akun anda tidak terhubung',
        // English
        'cannot help with',
        'cannot provide',
        'cannot access',
        'cannot show',
        'cannot approve',
        'cannot change',
        'cannot share',
        'can\'t provide',
        'can\'t access',
        'can\'t show',
        'can\'t share',
        'can\'t approve',
        'can\'t help with',
        'unable to provide',
        'unable to access',
        'unable to approve',
        'unable to help',
        'not allowed to',
        'not permitted to',
        'do not have access',
        'don\'t have access',
        'do not have permission',
        'don\'t have permission',
        'outside the scope',
        'outside of your access',
        'i must decline',
        'i have to decline',
        'i am sorry, i cannot',
        'i\'m sorry, i can\'t',
        'i\'m sorry, i cannot',
        'not linked to an employee',
        'not linked to an active employee',
    ];

    /**
     * Mengembalikan true bila teks jawaban memuat frasa penolakan yang jelas.
     */
    public function looksLikeRefusal(string $answer): bool
    {
        $normalized = $this->normalize($answer);

        if ($normalized === '') {
            return false;
        }

        foreach (self::PHRASES as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalisasi: lowercase, apostrof kiri-kanan diseragamkan, spasi berlebih dirapikan.
     */
    private function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = str_replace(['’', '‘', '`'], "'", $text);

        return (string) preg_replace('/\s+/u', ' ', $text);
    }
}
