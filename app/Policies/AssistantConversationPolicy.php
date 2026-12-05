<?php

namespace App\Policies;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;

/**
 * Aturan akses percakapan Asisten (rancangan v4 §3.5, §6.6).
 *
 * Hanya pemilik percakapan/pesan yang boleh membaca atau mengubah isinya.
 * Izin `assistant.admin` sengaja TIDAK dihormati di sini: admin hanya melihat
 * metadata & statistik tool lewat `GET /api/assistant/admin/usage`, bukan isi.
 */
class AssistantConversationPolicy
{
    public function view(User $user, AssistantConversation $conversation): bool
    {
        return $this->isOwner($user, $conversation);
    }

    public function delete(User $user, AssistantConversation $conversation): bool
    {
        return $this->isOwner($user, $conversation);
    }

    public function postMessage(User $user, AssistantConversation $conversation): bool
    {
        return $this->isOwner($user, $conversation);
    }

    public function accessMessage(User $user, AssistantMessage $message): bool
    {
        return $message->user_id === $user->id
            || $message->conversation->user_id === $user->id;
    }

    private function isOwner(User $user, AssistantConversation $conversation): bool
    {
        return $conversation->user_id === $user->id;
    }
}
