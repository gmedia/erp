<?php

return [
    'h2h_self_approval_forbidden' => 'Pembuat batch tidak boleh menyetujui batch pembayaran H2H miliknya sendiri.',
    'h2h_batch_not_draft' => 'Hanya batch pembayaran H2H berstatus draft yang dapat disetujui.',
    'h2h_batch_not_approved' => 'Hanya batch pembayaran H2H yang sudah disetujui yang dapat diekspor.',
    'h2h_batch_not_exported' => 'Batch pembayaran H2H belum diekspor.',
    'h2h_batch_not_cancellable' => 'Hanya batch pembayaran H2H berstatus draft atau disetujui yang dapat dibatalkan.',
    'h2h_file_missing' => 'Berkas instruksi bank yang dihasilkan tidak ditemukan di penyimpanan privat.',
    'h2h_driver_not_registered' => 'Driver ekspor pembayaran bank :driver tidak terdaftar.',
    'h2h_payment_not_found' => 'Satu atau lebih pembayaran AP yang dipilih tidak ditemukan.',
    'h2h_payment_not_confirmed' => 'Hanya pembayaran AP berstatus confirmed yang dapat dimasukkan ke batch pembayaran H2H.',
    'h2h_payment_currency_mismatch' => 'Semua pembayaran AP yang dipilih harus memakai mata uang yang sama.',
    'h2h_payment_account_mismatch' => 'Semua pembayaran AP yang dipilih harus memakai akun bank sumber yang dipilih.',
    'h2h_payment_company_mismatch' => 'Semua pembayaran AP yang dipilih harus milik perusahaan aktif.',
    'h2h_payment_already_batched' => 'Satu atau lebih pembayaran AP yang dipilih sudah masuk batch pembayaran H2H yang aktif.',
    'h2h_payment_amount_invalid' => 'Nominal pembayaran AP harus lebih besar dari nol.',
];
