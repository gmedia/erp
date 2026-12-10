<?php

namespace App\Http\Middleware;

use App\Support\BrandingStorage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ContentSecurityPolicy
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Content-Security-Policy', $this->buildPolicy());

        return $response;
    }

    /**
     * Build the Content-Security-Policy header value.
     */
    protected function buildPolicy(): string
    {
        $connectSrc = "'self'";
        $scriptSrc = "'self' 'unsafe-inline'";

        if (app()->environment('local', 'testing')) {
            $connectSrc .= ' ws: http://localhost:*';
            $scriptSrc .= ' http://localhost:*';
        }

        return implode('; ', [
            "default-src 'self'",
            "script-src {$scriptSrc}",
            "style-src 'self' 'unsafe-inline'",
            'img-src ' . implode(' ', array_filter([
                "'self'",
                'data:',
                ...$this->storageImageOrigins(),
            ])),
            "font-src 'self' data:",
            "connect-src {$connectSrc}",
            "frame-src 'none'",
            "frame-ancestors 'none'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "manifest-src 'self'",
        ]);
    }

    /**
     * Unique origins (scheme://host[:port]) of the URLs the default disk and the
     * branding disk really generate, so images served from object storage
     * (S3/MinIO, or a separate public bucket/CDN) are allowed without a wildcard.
     * Uses Storage::url() only (no network I/O).
     *
     * @return list<string>
     */
    protected function storageImageOrigins(): array
    {
        $diskNames = [
            (string) config('filesystems.default', 'local'),
            BrandingStorage::diskName(),
        ];

        $origins = [];

        foreach (array_unique($diskNames) as $diskName) {
            $origin = $this->diskImageOrigin($diskName);

            if ($origin !== null) {
                $origins[$origin] = $origin;
            }
        }

        return array_values($origins);
    }

    /**
     * Returns null when the disk cannot be built or produces no http(s) URL.
     */
    protected function diskImageOrigin(string $diskName): ?string
    {
        try {
            $url = Storage::disk($diskName)->url('csp-origin-probe');
        } catch (Throwable) {
            return null;
        }

        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);

        if (
            ! is_array($parts)
            || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || empty($parts['host'])
        ) {
            return null;
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return "{$parts['scheme']}://{$parts['host']}{$port}";
    }
}
