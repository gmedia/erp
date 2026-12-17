<?php

namespace Database\Factories;

use App\Models\CustomerInvoice;
use App\Models\Kontrabon;
use App\Models\KontrabonItem;
use App\Models\SupplierBill;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KontrabonItem>
 */
class KontrabonItemFactory extends Factory
{
    protected $model = KontrabonItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kontrabon_id' => Kontrabon::factory(),
            'customer_invoice_id' => null,
            'supplier_bill_id' => null,
        ];
    }

    public function forInvoice(CustomerInvoice $invoice): static
    {
        return $this->state(fn (): array => [
            'customer_invoice_id' => $invoice->id,
            'supplier_bill_id' => null,
        ]);
    }

    public function forBill(SupplierBill $bill): static
    {
        return $this->state(fn (): array => [
            'customer_invoice_id' => null,
            'supplier_bill_id' => $bill->id,
        ]);
    }
}
