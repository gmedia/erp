<?php

use App\Http\Controllers\Biometric\BiometricAttendanceIngestController;
use Illuminate\Support\Facades\Route;

// Ingest perangkat absensi biometrik (T6D-PR7, #1397). Endpoint MESIN (ADMS/ZKTeco-class push), bukan user:
// tidak memakai Sanctum maupun permission user. Diautentikasi token perangkat (`biometric.device`, hash SHA-256,
// dicocokkan konstan-waktu) dan dibatasi `biometric-ingest`, seperti webhook pembayaran (lihat api.php).
// Pemindai permission non-GET mengecualikan rute ini secara eksplisit (lihat BiometricAttendanceTest).
Route::post('biometric/attendance', [BiometricAttendanceIngestController::class, 'store'])
    ->middleware(['biometric.device', 'throttle:biometric-ingest']);
