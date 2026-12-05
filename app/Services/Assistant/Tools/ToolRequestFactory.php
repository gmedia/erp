<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Membangun FormRequest untuk dipakai tool asisten tanpa HTTP request ambient (B4).
 *
 * - Instance baru via create(), bukan createFrom(request()), agar tidak mewarisi
 *   query/header/input dari request global (mis. di queue worker).
 * - validateResolved() menjalankan prepareForValidation(), authorize(), dan rules
 *   secara sah. Method itu protected, sehingga tidak boleh dipanggil langsung.
 * - Tidak bergantung pada Auth::user(); user diikat lewat setUserResolver().
 *
 * @throws ValidationException bila input tidak valid
 */
class ToolRequestFactory
{
    private const INTERNAL_URI = '/internal/assistant';

    /**
     * @param  array<string, mixed>  $args
     *
     * @throws InvalidArgumentException bila $requestClass bukan FormRequest
     * @throws ValidationException bila validasi gagal
     */
    public function make(string $requestClass, array $args, User $user): FormRequest
    {
        if (! is_subclass_of($requestClass, FormRequest::class)) {
            throw new InvalidArgumentException("[{$requestClass}] bukan turunan FormRequest.");
        }

        $request = $requestClass::create(self::INTERNAL_URI, 'GET', $args);

        $request->setContainer(app())
            ->setRedirector(app('redirect'))
            ->setUserResolver(static fn (): User => $user);

        $request->validateResolved();

        return $request;
    }
}
