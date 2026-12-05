<?php

namespace App\Services\Assistant\Guard;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Lock giliran Asisten (F0b-3, rancangan v4 §3.2, §6.5, temuan B2).
 *
 * - Satu giliran aktif per pengguna (`assistant:user:{userId}`).
 * - Pembatasan N giliran aktif per instalasi memakai key terstruktur per slot
 *   (`assistant:slot:{n}`) sehingga bersih untuk store database maupun redis.
 * - Lock dimiliki oleh owner token (message ulid); hanya pemilik yang dapat melepas.
 * - Flag pembatalan (`assistant:cancel:{messageUlid}`) bebas race.
 *
 * Store diambil dari `assistant.lock_store` bila diisi; bila kosong memakai
 * cache store default aplikasi (CACHE_STORE).
 */
class AssistantTurnLock
{
    private const USER_KEY = 'assistant:user:%d';

    private const SLOT_KEY = 'assistant:slot:%d';

    private const CANCEL_KEY = 'assistant:cancel:%s';

    private const CANCEL_TTL_SECONDS = 300;

    public function acquireForUser(int $userId, string $ownerToken, int $ttlSeconds = 180): bool
    {
        return $this->store()->add(
            sprintf(self::USER_KEY, $userId),
            $ownerToken,
            $ttlSeconds,
        );
    }

    public function releaseForUser(int $userId, string $ownerToken): void
    {
        $key = sprintf(self::USER_KEY, $userId);
        $store = $this->store();

        if ($store->get($key) === $ownerToken) {
            $store->forget($key);
        }
    }

    public function isUserBusy(int $userId): bool
    {
        return $this->store()->has(sprintf(self::USER_KEY, $userId));
    }

    /**
     * Ambil satu slot instalasi dari N slot yang tersedia. Slot kosong pertama dipakai.
     */
    public function acquireInstallationSlot(string $ownerToken, int $maxConcurrent = 4, int $ttlSeconds = 180): bool
    {
        $store = $this->store();

        for ($slot = 1; $slot <= $maxConcurrent; $slot++) {
            if ($store->add(sprintf(self::SLOT_KEY, $slot), $ownerToken, $ttlSeconds)) {
                return true;
            }
        }

        return false;
    }

    public function releaseInstallationSlot(string $ownerToken): void
    {
        $store = $this->store();

        for ($slot = 1; $slot <= $this->maxSlotScan(); $slot++) {
            $key = sprintf(self::SLOT_KEY, $slot);

            if ($store->get($key) === $ownerToken) {
                $store->forget($key);

                return;
            }
        }
    }

    public function markCancelled(string $messageUlid): void
    {
        $this->store()->put(sprintf(self::CANCEL_KEY, $messageUlid), true, self::CANCEL_TTL_SECONDS);
    }

    public function isCancelled(string $messageUlid): bool
    {
        return $this->store()->has(sprintf(self::CANCEL_KEY, $messageUlid));
    }

    public function clearCancelled(string $messageUlid): void
    {
        $this->store()->forget(sprintf(self::CANCEL_KEY, $messageUlid));
    }

    /**
     * Batas pemindaian slot saat release: mengikuti batas maksimum yang dikonfigurasi
     * (default 4) agar slot yang dipakai di atas default tetap dapat dilepas.
     */
    private function maxSlotScan(): int
    {
        return max(4, (int) config('assistant.max_installation_slots', 4));
    }

    private function store(): Repository
    {
        $name = (string) config('assistant.lock_store', '');

        return $name === '' ? Cache::store() : Cache::store($name);
    }
}
