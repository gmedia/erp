<?php

namespace App\Http\Controllers\Assistant\Concerns;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;
use App\Policies\AssistantConversationPolicy;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Pemeriksaan akses Asisten yang memanggil AssistantConversationPolicy secara
 * langsung. Policy ini hanya terikat ke model percakapan lewat konvensi nama,
 * sehingga `$this->authorize()` untuk `AssistantMessage` tidak menemukan policy-nya.
 */
trait AuthorizesAssistantAccess
{
    protected function authorizeAssistantConversation(string $ability, AssistantConversation $conversation): void
    {
        $user = $this->assistantUser();
        $policy = app(AssistantConversationPolicy::class);

        $allowed = match ($ability) {
            'view' => $policy->view($user, $conversation),
            'delete' => $policy->delete($user, $conversation),
            'postMessage' => $policy->postMessage($user, $conversation),
            default => false,
        };

        if (! $allowed) {
            throw new AuthorizationException;
        }
    }

    protected function authorizeAssistantMessage(AssistantMessage $message): void
    {
        if (! app(AssistantConversationPolicy::class)->accessMessage($this->assistantUser(), $message)) {
            throw new AuthorizationException;
        }
    }

    private function assistantUser(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
