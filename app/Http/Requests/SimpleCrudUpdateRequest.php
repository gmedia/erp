<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rules\Unique;

abstract class SimpleCrudUpdateRequest extends SimpleCrudNameRequest
{
    public function rules(): array
    {
        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                $this->uniqueNameRule(),
            ],
        ];
    }

    /**
     * Nama unik di semua perusahaan. Modul yang datanya milik satu perusahaan meng-override ini.
     */
    protected function uniqueNameRule(): string|Unique
    {
        return 'unique:' . $this->modelTable() . ',name,' . $this->routeResourceId();
    }
}
