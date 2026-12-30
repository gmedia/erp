<?php

namespace App\DTOs\Customers;

use App\DTOs\Concerns\FiltersNullUpdateData;

readonly class UpdateCustomerData
{
    use FiltersNullUpdateData;

    /** @var list<string> */
    private const TAX_IDENTITY_FIELDS = [
        'npwp_16',
        'nik',
        'nitku_22',
        'is_pkp',
        'pkp_number',
        'pkp_registered_at',
        'tax_address',
    ];

    /**
     * @param  array<string, mixed>  $taxIdentity  Only keys present in the request; an explicit null clears the value.
     */
    public function __construct(
        public ?string $name = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $address = null,
        public ?int $branch_id = null,
        public ?int $category_id = null,
        public ?string $status = null,
        public ?string $notes = null,
        public int|float|string|null $credit_limit = null,
        public array $taxIdentity = [],
        public ?bool $payment_reminders_enabled = null,
    ) {}

    /**
     * Create DTO from request array.
     *
     * @param  array{
     *     name?: string,
     *     email?: string,
     *     phone?: string,
     *     address?: string,
     *     branch_id?: int,
     *     category_id?: int,
     *     status?: string,
     *     notes?: string|null,
     *     credit_limit?: int|float|string,
     *     payment_reminders_enabled?: bool|int|string
     * }  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'] ?? null,
            email: $data['email'] ?? null,
            phone: $data['phone'] ?? null,
            address: $data['address'] ?? null,
            branch_id: $data['branch_id'] ?? null,
            category_id: $data['category_id'] ?? null,
            status: $data['status'] ?? null,
            notes: array_key_exists('notes', $data) ? $data['notes'] : null, // Handle nullable notes specifically
            credit_limit: $data['credit_limit'] ?? null,
            taxIdentity: array_intersect_key($data, array_flip(self::TAX_IDENTITY_FIELDS)),
            payment_reminders_enabled: isset($data['payment_reminders_enabled']) ? (bool) $data['payment_reminders_enabled'] : null,
        );
    }

    /**
     * Convert DTO to array for model update, filtering out null values specific to logic.
     * Note: "notes" can be explicitly nullified, but others usually partial update.
     */
    public function toArray(): array
    {
        return array_merge(
            $this->filterNullUpdateData([
                'name' => $this->name,
                'email' => $this->email,
                'phone' => $this->phone,
                'address' => $this->address,
                'branch_id' => $this->branch_id,
                'category_id' => $this->category_id,
                'status' => $this->status,
                'notes' => $this->notes,
                'credit_limit' => $this->credit_limit,
                'payment_reminders_enabled' => $this->payment_reminders_enabled,
            ]),
            $this->taxIdentity,
        );
    }
}
