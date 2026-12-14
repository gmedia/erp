<?php

namespace App\Http\Middleware;

use App\Models\BiometricDevice;
use App\Support\Biometric\BiometricDeviceToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentikasi perangkat biometrik (T6D-PR7, #1397) lewat token bearer. Token dicari dengan hash SHA-256 lalu
 * dibandingkan konstan-waktu. Perangkat nonaktif atau token salah -> 401 seragam (tanpa membedakan penyebab).
 */
class AuthenticateBiometricDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();

        $device = $token === ''
            ? null
            : BiometricDevice::query()
                ->where('token_hash', BiometricDeviceToken::hash($token))
                ->where('is_active', true)
                ->first();

        if ($device === null || ! BiometricDeviceToken::matches($token, (string) $device->token_hash)) {
            return response()->json(['message' => __('biometric.device_unauthenticated'), 'error_code' => 'biometric.device_unauthenticated'], 401);
        }

        $request->attributes->set('biometric_device', $device);

        return $next($request);
    }
}
