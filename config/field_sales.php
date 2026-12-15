<?php

// Konfigurasi Field Sales Visit (T6C-FS-PR2, #1457).
//
// `retention_months` menentukan `retention_until` default saat check-in: tanggal check-in
// ditambah sejumlah bulan ini. Koordinat GPS dan foto kunjungan adalah data pribadi
// (UU PDP), sehingga masa retensi harus dapat dikonfigurasi per instalasi.
return [
    'retention_months' => (int) env('FIELD_SALES_RETENTION_MONTHS', 24),
];
