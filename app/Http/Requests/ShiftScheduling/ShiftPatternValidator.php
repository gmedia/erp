<?php

namespace App\Http\Requests\ShiftScheduling;

use Illuminate\Validation\Validator;

/**
 * Validasi silang bentuk pola rotasi (T6D-PR5, #1395): tepat satu entri per hari 1..cycle_days,
 * tanpa duplikat, dan hari libur tidak boleh membawa `work_shift_id`.
 */
final class ShiftPatternValidator
{
    /**
     * @param  array<int|string, mixed>  $pattern
     */
    public static function check(Validator $validator, int $cycleDays, array $pattern): void
    {
        $days = [];

        foreach ($pattern as $index => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $day = (int) ($entry['day'] ?? 0);
            $isOff = (bool) ($entry['is_off'] ?? false);
            $shiftId = $entry['work_shift_id'] ?? null;

            if ($day > $cycleDays) {
                $validator->errors()->add("pattern.{$index}.day", __('shift_scheduling.pattern_day_out_of_cycle'));

                continue;
            }

            if (isset($days[$day])) {
                $validator->errors()->add("pattern.{$index}.day", __('shift_scheduling.pattern_day_duplicate'));

                continue;
            }

            $days[$day] = true;

            if ($isOff && $shiftId !== null) {
                $validator->errors()->add("pattern.{$index}.work_shift_id", __('shift_scheduling.pattern_off_day_has_shift'));
            }

            if (! $isOff && $shiftId === null) {
                $validator->errors()->add("pattern.{$index}.work_shift_id", __('shift_scheduling.pattern_work_day_needs_shift'));
            }
        }

        if (count($days) !== $cycleDays) {
            $validator->errors()->add('pattern', __('shift_scheduling.pattern_incomplete_cycle'));
        }
    }
}
