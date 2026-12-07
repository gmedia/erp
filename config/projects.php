<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Absensi ketat pada timesheet proyek (T4C-PR2, #1083)
    |--------------------------------------------------------------------------
    |
    | false (default): jam timesheet yang melebihi jam absensi, atau hari tanpa data absensi,
    | hanya menghasilkan peringatan lunak (`attendance_warnings`). true: ditolak 422.
    | Klien juga dapat meminta mode ketat per permintaan lewat `strict_attendance`.
    |
    */
    'timesheet_strict_attendance' => (bool) env('PROJECT_TIMESHEET_STRICT_ATTENDANCE', false),

];
