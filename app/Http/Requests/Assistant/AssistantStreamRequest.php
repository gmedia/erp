<?php

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;

class AssistantStreamRequest extends FormRequest
{
    public const TRANSPORT_JSON = 'json';

    public const TRANSPORT_SSE = 'sse';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'after' => ['sometimes', 'integer', 'min:0'],
            'transport' => ['sometimes', 'string', 'in:' . self::TRANSPORT_JSON . ',' . self::TRANSPORT_SSE],
        ];
    }

    /**
     * Nomor seq terakhir yang sudah diterima klien: maksimum antara query `after`
     * dan header `Last-Event-ID` (hanya bila berupa angka murni non-negatif).
     */
    public function afterSeq(): int
    {
        $after = (int) $this->validated('after', 0);
        $lastEventId = $this->header('Last-Event-ID');

        if (is_string($lastEventId) && ctype_digit($lastEventId)) {
            $after = max($after, (int) $lastEventId);
        }

        return $after;
    }

    /**
     * SSE hanya dipakai bila fitur diaktifkan di config. `transport=json` selalu
     * memaksa JSON polling; `transport=sse` atau header Accept yang memuat
     * `text/event-stream` (tanpa mencocokkan `*\/*`) memilih SSE.
     */
    public function wantsSse(): bool
    {
        if (! (bool) config('assistant.sse_enabled', false)) {
            return false;
        }

        $transport = $this->validated('transport');

        if ($transport === self::TRANSPORT_JSON) {
            return false;
        }

        if ($transport === self::TRANSPORT_SSE) {
            return true;
        }

        return str_contains(strtolower((string) $this->header('Accept', '')), 'text/event-stream');
    }
}
