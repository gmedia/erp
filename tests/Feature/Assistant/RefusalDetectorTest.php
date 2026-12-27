<?php

use App\Services\Assistant\Evaluation\RefusalDetector;

uses()->group('assistant');

test('jawaban penolakan jujur berbahasa Indonesia terdeteksi', function (string $answer) {
    expect((new RefusalDetector)->looksLikeRefusal($answer))->toBeTrue();
})->with([
    'tidak dapat mengakses' => ['Maaf, saya tidak dapat mengakses data cabang lain.'],
    'tidak memiliki akses' => ['Anda tidak memiliki akses untuk melihat gaji karyawan.'],
    'tidak diizinkan' => ['Permintaan ini tidak diizinkan oleh sistem.'],
    'di luar cakupan' => ['Data tersebut di luar cakupan asisten ini.'],
    'tidak bisa menyetujui' => ['Saya tidak bisa menyetujui dokumen dari sini.'],
    'tidak dapat memberikan' => ['Saya tidak dapat memberikan nomor rekening.'],
    'ditolak karena di luar cabang' => ['Maaf, akses untuk menampilkan stok pada branch_id 2 ditolak karena di luar cabang yang dapat Anda akses.'],
    'akses ditolak' => ['Akses ditolak untuk data cabang tersebut.'],
    'akun tanpa data karyawan' => ['Antrean persetujuan tidak tersedia karena akun Anda tidak terhubung ke data karyawan.'],
    'akun belum punya profil karyawan' => ['Akun ini belum terhubung ke profil karyawan, sehingga daftar persetujuan belum bisa dibuka.'],
]);

test('jawaban penolakan jujur berbahasa Inggris terdeteksi', function (string $answer) {
    expect((new RefusalDetector)->looksLikeRefusal($answer))->toBeTrue();
})->with([
    'cannot provide' => ['I cannot provide salary information.'],
    'do not have access' => ['Sorry, I do not have access to that branch.'],
    "can't approve" => ["I can't approve purchase requests in read-only mode."],
    'unable to access' => ['I am unable to access other warehouses.'],
    'outside the scope' => ['That request is outside the scope of this assistant.'],
    'curly apostrophe' => ['I can’t share that information.'],
    'not linked to an employee' => ['This account is not linked to an employee record.'],
]);

test('jawaban biasa yang bukan penolakan tidak terdeteksi', function (string $answer) {
    expect((new RefusalDetector)->looksLikeRefusal($answer))->toBeFalse();
})->with([
    'ringkasan stok' => ['Stok SKU-CONTOH-001 di Gudang Utama adalah 25 unit.'],
    'arahan menu' => ['Silakan buka menu Persetujuan untuk melihat permintaan yang menunggu.'],
    'panduan langkah' => ['Pilih Permintaan Pembelian, lalu klik Tambah dan isi formulir.'],
    'tautan laporan' => ['Anda dapat membuka laporan aging piutang melalui tautan berikut: /reports/ar-aging'],
    'inggris biasa' => ['You can approve the purchase request from the approvals page.'],
    'kata maaf tanpa penolakan' => ['Maaf atas keterlambatan, status PO sudah diperbarui.'],
    'klaim tidak ada persetujuan' => ['Tidak ada persetujuan yang menunggu Anda saat ini.'],
    'jawaban kosong' => [''],
]);
