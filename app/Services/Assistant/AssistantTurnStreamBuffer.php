<?php

namespace App\Services\Assistant;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Buffer event giliran Asisten (F0b-2a, rancangan v4 §3.2).
 *
 * Event tersimpan berurutan per pesan (`seq` mulai 1) dengan TTL pendek, lalu
 * dibaca klien lewat `since()`. Store mengikuti `assistant.lock_store` seperti
 * AssistantTurnLock; bila kosong memakai cache store default aplikasi.
 */
class AssistantTurnStreamBuffer
{
    private const KEY = 'assistant:stream:%s';

    private const TTL_SECONDS = 600;

    /**
     * Tambahkan event baru dan kembalikan nomor urut (seq) yang dialokasikan.
     *
     * @param  array<string, mixed>  $payload
     */
    public function append(string $messageUlid, string $type, array $payload = []): int
    {
        $store = $this->store();
        $key = $this->key($messageUlid);
        /** @var list<array{seq: int, type: string, payload: array<string, mixed>, ts: string}> $events */
        $events = $store->get($key, []);

        $seq = $events === [] ? 1 : (int) end($events)['seq'] + 1;

        $events[] = [
            'seq' => $seq,
            'type' => $type,
            'payload' => $payload,
            'ts' => Carbon::now()->toIso8601String(),
        ];

        $store->put($key, $events, self::TTL_SECONDS);

        return $seq;
    }

    /**
     * Event dengan seq lebih besar dari $afterSeq, terurut naik.
     *
     * @return list<array{seq: int, type: string, payload: array<string, mixed>, ts: string}>
     */
    public function since(string $messageUlid, int $afterSeq = 0): array
    {
        /** @var list<array{seq: int, type: string, payload: array<string, mixed>, ts: string}> $events */
        $events = $this->store()->get($this->key($messageUlid), []);

        return array_values(array_filter(
            $events,
            fn (array $event): bool => $event['seq'] > $afterSeq,
        ));
    }

    public function forget(string $messageUlid): void
    {
        $this->store()->forget($this->key($messageUlid));
    }

    private function key(string $messageUlid): string
    {
        return sprintf(self::KEY, $messageUlid);
    }

    private function store(): Repository
    {
        $name = (string) config('assistant.lock_store', '');

        return $name === '' ? Cache::store() : Cache::store($name);
    }
}
