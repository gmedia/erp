<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use App\Models\Setting;

/**
 * Pengaturan permintaan data pribadi (#2263), berlaku untuk seluruh perusahaan di instalasi ini.
 */
final class PersonalDataRequestSettings
{
    public const KEY_DEADLINE_HOURS = 'personal_data_deadline_hours';

    /** 3 x 24 jam sejak permintaan diterima: UU 27/2022 pasal 30 ayat 1 dan pasal 32 ayat 2. */
    public const DEFAULT_DEADLINE_HOURS = 72;

    public const MAX_DEADLINE_HOURS = 720;

    /** Permintaan ditandai mendekati batas waktu mulai sekian jam sebelumnya. */
    public const DUE_SOON_HOURS = 24;

    /** Pemberitahuan penghapusan paling lama 3 x 24 jam sebelum atau sesudahnya: PP 33/2026 pasal 87 ayat 5. */
    public const NOTIFICATION_HOURS = 72;

    public static function deadlineHours(): int
    {
        $hours = (int) Setting::get(self::KEY_DEADLINE_HOURS, self::DEFAULT_DEADLINE_HOURS);

        return $hours >= 1 && $hours <= self::MAX_DEADLINE_HOURS ? $hours : self::DEFAULT_DEADLINE_HOURS;
    }
}
