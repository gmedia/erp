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

        // Pra-pemeriksaan mentah: DTD/ENTITY/instruksi PHP tidak pernah dibutuhkan logo.
        if (preg_match('/<!DOCTYPE|<!ENTITY|<\?php/i', $contents) === 1) {
            return 'doctype';
        }

        $document = self::parse($contents);

        if ($document === null || ! $document->documentElement instanceof DOMElement) {
            return 'malformed';
        }

        if (strtolower($document->documentElement->localName ?? '') !== 'svg') {
            return 'not_svg';
        }

        $nodes = (new DOMXPath($document))->query('//*');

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

        // Elemen <style> diizinkan (editor vektor memakainya), tetapi tanpa url()/@import/expression().
        if ($name === 'style' && preg_match('/url\(|expression\(|@import|behavior:|-moz-binding|javascript:/i', $element->textContent) === 1) {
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

        if ($local === 'style' || $name === 'style') {
            if (preg_match('/url\(|expression\(|@import|behavior:|-moz-binding/', $value) === 1) {
                return 'style';
            }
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
