<?php

namespace App\Actions\Pos\Concerns;

use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\PosTerminal;
use Illuminate\Validation\ValidationException;

/**
 * Penulisan konten pesanan POS native (T6C-POS-PR7, #1256): validasi pelanggan milik perusahaan
 * terminal dan penggantian baris pesanan. Dipakai bersama oleh pembuatan dan pembaruan open bill.
 */
trait WritesPosOrderItems
{
    /**
     * Pelanggan eksplisit atau walk-in default terminal. Pelanggan perusahaan lain ditolak 422
     * (bukan 404) karena ini referensi body, bukan resource pada URL.
     */
    private function resolvePosCustomerId(PosTerminal $terminal, mixed $input): ?int
    {
        $candidate = $input ?? $terminal->default_walkin_customer_id;

        if ($candidate === null || $candidate === '') {
            return null;
        }

        if (! is_numeric($candidate) || (int) $candidate <= 0) {
            throw ValidationException::withMessages([
                'customer_id' => __('pos.customer_not_found'),
            ]);
        }

        $exists = Customer::query()
            ->whereKey((int) $candidate)
            ->where(fn ($query) => $query->where('company_id', $terminal->company_id)->orWhereNull('company_id'))
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'customer_id' => __('pos.customer_not_found'),
            ]);
        }

        return (int) $candidate;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function replacePosOrderItems(PosOrder $order, array $lines): void
    {
        $order->items()->delete();

        foreach ($lines as $line) {
            $order->items()->create($line);
        }
    }

    /**
     * @return list<string>
     */
    private function posOrderRelations(): array
    {
        return ['items.product', 'payments.paymentIntent', 'paymentIntents', 'posShift', 'customer', 'posTerminal'];
    }
}
