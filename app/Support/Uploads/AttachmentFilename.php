<?php

namespace App\Support\Uploads;

use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Nama berkas asli dari klien, aman untuk disimpan, ditampilkan, dan dipakai di header unduhan.
 */
final class AttachmentFilename
{
    private const FALLBACK = 'attachment';

    /**
     * Mengganti karakter kontrol (termasuk CR/LF), penanda arah teks, tanda kutip, dan pemisah path.
     */
    public static function sanitize(string $name): string
    {
        $clean = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}"\/\\\\]+/u', '_', mb_scrub($name, 'UTF-8'));
        $clean = ltrim(trim($clean), '. ');

        return $clean === '' ? self::FALLBACK : $clean;
    }

    /**
     * Nilai header `Content-Disposition: attachment`. Cadangan ASCII disanitasi lagi karena transliterasi
     * bisa menghasilkan karakter terlarang (mis. "½" menjadi "1/2").
     */
    public static function contentDisposition(string $name): string
    {
        $filename = self::sanitize($name);

        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $filename,
            self::sanitize(str_replace('%', '_', Str::ascii($filename))),
        );
    }
}
