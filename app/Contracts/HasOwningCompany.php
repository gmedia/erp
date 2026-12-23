<?php

namespace App\Contracts;

/**
 * Record tanpa kolom `company_id` yang perusahaannya diturunkan dari data lain (mis. aset, cabang, gudang).
 * Middleware ResolvesCompanyScope memakainya untuk menolak record route-bound milik perusahaan lain.
 */
interface HasOwningCompany
{
    public function owningCompanyId(): ?int;
}
