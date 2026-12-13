<?php

use App\Support\I18n\LocaleCatalog;

/**
 * Peta terjemahan lengkap satu locale: `lang/{locale}.json` digabung dengan
 * setiap `lang/{locale}/*.json` (Issue #1364), memakai jalur runtime yang sama
 * dengan `LocaleCatalog::load()`.
 *
 * Test yang dulu membaca root JSON langsung wajib memakai helper ini; root saja
 * sudah tidak memuat kunci modul.
 *
 * @return array<string, mixed>
 */
function translationsAll(string $locale): array
{
    return LocaleCatalog::load($locale);
}
