<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Kegagalan mempromosikan atau menyimpan berkas logo perusahaan. Dibedakan dari
 * kegagalan simpan setting umum agar pesan kesalahan tepat sasaran.
 */
class LogoUploadException extends RuntimeException {}
