<?php

namespace App\Support\Uploads;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Validator SVG ketat bersama (fail-closed) untuk logo/favicon (CWE-79).
 *
 * SVG di-parse dengan DOMDocument (LIBXML_NONET, tanpa DTD/entity eksternal). Nilai atribut
 * diperiksa dari hasil decode DOM (entity sudah di-resolve), sehingga `&#100;ata:` atau
 * `java&#x73;cript:` tidak lolos. Dokumen tidak valid, memiliki DOCTYPE/ENTITY, atau memuat
 * elemen/atribut aktif ditolak.
 */
final class SafeSvgValidator
{
    private const FORBIDDEN_ELEMENTS = [
        'script', 'foreignobject', 'iframe', 'object', 'embed', 'link', 'meta',
        'animate', 'animatetransform', 'animatemotion', 'animatecolor', 'set',
        'handler', 'listener', 'audio', 'video', 'canvas',
        'frame', 'frameset', 'applet', 'base', 'form', 'input', 'button', 'textarea',
    ];

    private const URL_ATTRIBUTES = ['href', 'xlink:href', 'src', 'action', 'formaction'];

    private const PRESENTATION_URL_ATTRIBUTES = [
        'fill', 'stroke', 'filter', 'mask', 'cursor', 'clip-path', 'marker-start', 'marker-mid', 'marker-end',
    ];

    /**
     * Namespace elemen yang diizinkan: SVG, XLink, tanpa namespace, serta metadata editor vektor
     * yang tidak dirender (Inkscape/Sodipodi/RDF/Dublin Core/CC). Selain itu (XSLT, XHTML, XBL,
     * XML Events, ...) ditolak.
     */
    private const ALLOWED_NAMESPACES = [
        '',
        'http://www.w3.org/2000/svg',
        'http://www.w3.org/1999/xlink',
        'http://www.inkscape.org/namespaces/inkscape',
        'http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd',
        'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
        'http://purl.org/dc/elements/1.1/',
        'http://creativecommons.org/ns#',
    ];

    private const CSS_FORBIDDEN_PATTERN = '/url\(|expression\(|@import|behavior:|-moz-binding|javascript:/';

    public static function isSafe(string $contents): bool
    {
        return self::violation($contents) === null;
    }

    /**
     * Alasan penolakan pertama, atau null bila SVG aman.
     */
    public static function violation(string $contents): ?string
    {
        if (trim($contents) === '') {
            return 'empty';
        }

        // Logo/favicon wajib UTF-8 murni: UTF-16/NUL menyembunyikan DOCTYPE/ENTITY dari pra-pemeriksaan regex
        // tetapi tetap di-decode oleh libxml.
        if (str_contains($contents, "\0") || ! mb_check_encoding($contents, 'UTF-8')) {
            return 'malformed';
        }

        // Pra-pemeriksaan mentah: DTD/ENTITY/instruksi PHP tidak pernah dibutuhkan logo.
        if (preg_match('/<!DOCTYPE|<!ENTITY|<\?php/i', $contents) === 1) {
            return 'doctype';
        }

        $document = self::parse($contents);

        if ($document === null || ! $document->documentElement instanceof DOMElement) {
            return 'malformed';
        }

        if ($document->doctype !== null) {
            return 'doctype';
        }

        if (strtolower($document->documentElement->localName ?? '') !== 'svg') {
            return 'not_svg';
        }

        $xpath = new DOMXPath($document);

        // Deklarasi XML standar bukan node PI; xml-stylesheet (XSLT/CSS eksternal) dan
        // instruksi pemrosesan lain tidak pernah dibutuhkan logo.
        $instructions = $xpath->query('//processing-instruction()');

        if ($instructions === false || $instructions->length > 0) {
            return 'processing_instruction';
        }

        $nodes = $xpath->query('//*');

        if ($nodes === false) {
            return 'malformed';
        }

        foreach ($nodes as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }

            $violation = self::elementViolation($element);

            if ($violation !== null) {
                return $violation;
            }
        }

        return null;
    }

    private static function parse(string $contents): ?DOMDocument
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument;
            $loaded = $document->loadXML($contents, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }

        return $loaded ? $document : null;
    }

    private static function elementViolation(DOMElement $element): ?string
    {
        $name = strtolower($element->localName ?? $element->nodeName);

        if (in_array($name, self::FORBIDDEN_ELEMENTS, true)) {
            return 'element:' . $name;
        }

        if (! in_array((string) $element->namespaceURI, self::ALLOWED_NAMESPACES, true)) {
            return 'namespace:' . $element->namespaceURI;
        }

        // Elemen <style> diizinkan (editor vektor memakainya), tetapi tanpa url()/@import/expression()
        // dan tanpa escape backslash CSS (`@\69 mport`, `\75 rl(`).
        if ($name === 'style' && self::cssViolation($element->textContent)) {
            return 'style';
        }

        foreach ($element->attributes as $attribute) {
            $violation = self::attributeViolation($attribute);

            if ($violation !== null) {
                return $violation;
            }
        }

        return null;
    }

    /**
     * Normalkan isi CSS (hapus komentar, whitespace, dan karakter kontrol) lalu cek konstruk aktif.
     */
    private static function cssViolation(string $css): bool
    {
        // Komentar CSS ditolak mentah: string-quoted `"/*"` dapat menipu penghapus komentar sehingga
        // `url(` di antara dua komentar palsu ikut terhapus dari hasil normalisasi.
        if (str_contains($css, '\\') || str_contains($css, '/*')) {
            return true;
        }

        $normalized = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $css));

        return preg_match(self::CSS_FORBIDDEN_PATTERN, $normalized) === 1;
    }

    private static function attributeViolation(DOMAttr $attribute): ?string
    {
        $name = strtolower($attribute->nodeName);
        $local = strtolower($attribute->localName ?? $name);
        // Nilai hasil decode DOM; hapus whitespace/kontrol yang dipakai untuk menyamarkan skema.
        $value = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $attribute->value));

        if (str_starts_with($local, 'on')) {
            return 'attribute:' . $name;
        }

        if (preg_match('/(?:javascript|vbscript|livescript):|^data:/', $value) === 1) {
            return 'scheme:' . $name;
        }

        // cssViolation menolak backslash (escape CSS `\75 rl(`) dan konstruk aktif pada style inline.
        if (($local === 'style' || $name === 'style') && self::cssViolation($attribute->value)) {
            return 'style';
        }

        // Escape backslash CSS (`fill="\75 rl(...)"`) pada atribut presentasi yang menerima url().
        if (in_array($local, self::PRESENTATION_URL_ATTRIBUTES, true) && str_contains($attribute->value, '\\')) {
            return 'attribute:' . $name;
        }

        if (in_array($name, self::URL_ATTRIBUTES, true) || in_array($local, self::URL_ATTRIBUTES, true)) {
            // Hanya referensi fragmen internal (#id) yang diizinkan.
            if ($value !== '' && ! str_starts_with($value, '#')) {
                return 'href';
            }
        }

        // `url(...)` pada atribut presentasi (fill, stroke, filter, ...) hanya boleh ke fragmen lokal.
        if (preg_match_all('/url\((?:&quot;|["\'])?([^)"\']*)/', $value, $matches) > 0) {
            foreach ($matches[1] as $target) {
                if (! str_starts_with($target, '#')) {
                    return 'url';
                }
            }
        }

        return null;
    }
}
