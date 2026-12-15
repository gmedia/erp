<?php

declare(strict_types=1);

namespace App\Services\Omnichannel\Contracts;

use App\DTOs\Omnichannel\InboundMessage;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use Illuminate\Http\Request;

/**
 * Kontrak adapter kanal omnichannel (T6C-CRM-PR2, #1453).
 *
 * Setiap adapter menerjemahkan protokol penyedia ke bentuk kanonis ERP:
 * verifikasi webhook, parsing pesan masuk, pengiriman pesan keluar, dan uji koneksi.
 * Kredensial selalu dibaca dari channel milik perusahaan, tidak pernah global.
 */
interface OmnichannelChannelAdapter
{
    /**
     * Memverifikasi webhook masuk. Untuk WhatsApp GET challenge, adapter juga
     * menyediakan webhookChallenge() untuk mengembalikan nilai hub.challenge.
     *
     * Kontrak fail-closed: adapter WAJIB mengembalikan false bila rahasia/token
     * verifikasi tidak dikonfigurasi, kosong, hilang, atau tidak cocok. Jangan pernah
     * mengembalikan true secara default. Verifikasi POST harus memakai HMAC atas
     * body mentah (mis. X-Hub-Signature-256) dengan perbandingan timing-safe.
     */
    public function verifyWebhook(Request $request, OmnichannelChannel $channel): bool;

    /**
     * Mengubah payload webhook mentah menjadi daftar pesan masuk kanonis.
     *
     * @param  array<string, mixed>  $payload
     * @return list<InboundMessage>
     */
    public function parseInbound(array $payload): array;

    /**
     * Mengirim pesan keluar melalui penyedia.
     *
     * @param  array<int, mixed>  $attachments
     * @return array{external_message_id: string|null, sent_at: mixed, status: string, metadata?: array<string, mixed>}
     */
    public function sendMessage(
        OmnichannelChannel $channel,
        OmnichannelConversation $conversation,
        string $body,
        array $attachments = [],
    ): array;

    /**
     * Menguji apakah konfigurasi/koneksi kanal dapat digunakan.
     */
    public function testConnection(OmnichannelChannel $channel): bool;
}
