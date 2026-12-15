<?php

namespace App\Http\Requests\Crm;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\OmnichannelChannel;
use Illuminate\Validation\Rule;

/**
 * Validasi bersama store & update kanal omnichannel (T6C-CRM-PR3, #1454).
 *
 * Kredensial bersifat write-only: diterima sebagai array, tidak pernah divalidasi
 * sebagai output. Nama kanal unik per perusahaan aktif.
 */
class SaveOmnichannelChannelRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate, int $companyId, ?int $ignoreChannelId = null): array
    {
        $presence = $isCreate ? ['required'] : ['sometimes', 'required'];

        $nameRule = Rule::unique('omnichannel_channels', 'name')
            ->where(fn ($query) => $query->where('company_id', $companyId));

        if ($ignoreChannelId !== null) {
            $nameRule->ignore($ignoreChannelId);
        }

        return [
            'name' => [...$presence, 'string', 'max:255', $nameRule],
            'channel_type' => [...$presence, 'string', Rule::in(OmnichannelChannel::TYPES)],
            'branch_id' => $isCreate
                ? ['nullable', 'integer', 'exists:branches,id']
                : ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'credentials' => ['sometimes', 'nullable', 'array'],
            'config' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $channel = $this->route('channel');
        $ignoreChannelId = $channel instanceof OmnichannelChannel ? (int) $channel->getKey() : null;
        $companyId = app(CompanyScopeResolver::class)->resolve($this) ?? 0;

        return self::rulesFor($this->isMethod('POST'), $companyId, $ignoreChannelId);
    }
}
