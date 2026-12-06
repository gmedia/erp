<?php

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\AcceptHeader;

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
        $lastEventId = $this->lastEventIdSeq();

        if ($lastEventId !== null) {
            $after = max($after, $lastEventId);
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

        foreach (AcceptHeader::fromString((string) $this->header('Accept', ''))->all() as $item) {
            if (strtolower($item->getValue()) === 'text/event-stream' && $item->getQuality() > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Header Last-Event-ID sebagai seq valid. Nilai non-digit atau di luar rentang
     * int (mis. melebihi PHP_INT_MAX) diabaikan, bukan dipotong.
     */
    private function lastEventIdSeq(): ?int
    {
        $raw = $this->header('Last-Event-ID');

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return null;
        }

        $normalized = ltrim($trimmed, '0');
        $value = filter_var($normalized === '' ? '0' : $normalized, FILTER_VALIDATE_INT);

        return is_int($value) ? $value : null;
    }
}
