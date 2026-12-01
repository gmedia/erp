<?php

namespace App\Http\Requests;

use Closure;
use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Validates a company browser-favicon upload (issue #733).
 *
 * Size and type are enforced by the framework rules; the closure adds a
 * content check so a renamed executable or an SVG with active content cannot
 * be stored as a favicon.
 */
class CompanyFaviconRequest extends AuthorizedFormRequest
{
    /** Hard size limit shown in the admin UI, in kilobytes. */
    public const MAX_KB = 512;

    /** Extensions accepted by the file picker. */
    public const ACCEPT = '.png,.ico,.svg,.webp';

    /**
     * Content-detected MIME types accepted for a favicon.
     *
     * @var list<string>
     */
    public const MIME_TYPES = [
        'image/png',
        'image/x-icon',
        'image/vnd.microsoft.icon',
        'image/svg+xml',
        'image/webp',
    ];

    /** Raster icons larger than this on either side are rejected. */
    public const MAX_DIMENSION = 1024;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'company_favicon' => [
                'required',
                'file',
                'max:' . self::MAX_KB,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        $fail(__('admin_settings.favicon_invalid_file'));

                        return;
                    }

                    $error = $this->contentError($value);

                    if ($error !== null) {
                        $fail($error);
                    }
                },
            ],
        ];
    }

    /**
     * Return a translated validation message when the file content is unsafe,
     * or null when the file is an acceptable favicon.
     */
    private function contentError(UploadedFile $file): ?string
    {
        $mimeType = $file->getMimeType();
        $path = $file->getRealPath();

        if (! is_string($path) || ! in_array($mimeType, self::MIME_TYPES, true)) {
            return __('admin_settings.favicon_invalid_type');
        }

        if ($mimeType === 'image/svg+xml') {
            $contents = file_get_contents($path);

            if (! is_string($contents) || ! $this->isSafeSvg($contents)) {
                return __('admin_settings.favicon_active_svg');
            }

            return null;
        }

        $imageInfo = @getimagesize($path);

        if ($imageInfo === false) {
            return __('admin_settings.favicon_invalid_content');
        }

        [$width, $height] = $imageInfo;

        if (
            $width < 1
            || $height < 1
            || $width > self::MAX_DIMENSION
            || $height > self::MAX_DIMENSION
        ) {
            return __('admin_settings.favicon_invalid_dimensions');
        }

        return null;
    }

    /**
     * Reject SVG documents that can execute script or fetch remote content.
     */
    private function isSafeSvg(string $contents): bool
    {
        if (trim($contents) === '') {
            return false;
        }

        $patterns = [
            '/<\s*script\b/i',
            '/<\s*foreignObject\b/i',
            '/<\s*iframe\b/i',
            '/<\s*object\b/i',
            '/<\s*embed\b/i',
            '/<!DOCTYPE/i',
            '/<!ENTITY/i',
            '/<\?php/i',
            '/\bon[a-z]+\s*=/i',
            '/javascript\s*:/i',
            '/data\s*:\s*text\/html/i',
            '/(?:xlink:)?href\s*=\s*["\']\s*(?:https?:|\/\/|data:)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $contents) === 1) {
                return false;
            }
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $loaded = $document->loadXML($contents, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (
            ! $loaded
            || ! $document->documentElement instanceof DOMElement
            || strtolower($document->documentElement->nodeName) !== 'svg'
        ) {
            return false;
        }

        $xpath = new DOMXPath($document);
        $nodes = $xpath->query('//*');

        if ($nodes === false) {
            return false;
        }

        foreach ($nodes as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }

            $name = strtolower($element->nodeName);

            if (in_array($name, ['script', 'foreignobject', 'iframe', 'object', 'embed'], true)) {
                return false;
            }

            foreach ($element->attributes as $attribute) {
                if (! $attribute instanceof DOMAttr) {
                    continue;
                }

                $attributeName = strtolower($attribute->nodeName);
                $attributeValue = strtolower(trim((string) $attribute->nodeValue));

                if (
                    str_starts_with($attributeName, 'on')
                    || str_contains($attributeValue, 'javascript:')
                ) {
                    return false;
                }

                if (
                    in_array($attributeName, ['href', 'xlink:href', 'src'], true)
                    && preg_match('#^(?:https?:)?//#', $attributeValue) === 1
                ) {
                    return false;
                }
            }
        }

        return true;
    }
}
