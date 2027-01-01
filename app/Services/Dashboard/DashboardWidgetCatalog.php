<?php

namespace App\Services\Dashboard;

/**
 * Katalog widget dasbor yang diizinkan (#2308).
 *
 * Allowlist tetap: widget_key dari klien tidak pernah menjadi identifier dinamis.
 * Layout tersimpan dinormalisasi terhadap katalog ini sehingga widget baru otomatis
 * ditambahkan di akhir dan widget tak dikenal diabaikan dengan aman.
 */
final class DashboardWidgetCatalog
{
    public const SIZE_SM = 'sm';

    public const SIZE_MD = 'md';

    public const SIZE_LG = 'lg';

    /** @var list<string> */
    public const SIZES = [self::SIZE_SM, self::SIZE_MD, self::SIZE_LG];

    /**
     * Urutan array = urutan default widget di dasbor.
     *
     * @var array<string, array{label: string, default_size: string}>
     */
    private const WIDGETS = [
        'revenue_summary' => ['label' => 'Revenue Summary', 'default_size' => self::SIZE_MD],
        'expense_summary' => ['label' => 'Expense Summary', 'default_size' => self::SIZE_MD],
        'cash_balance' => ['label' => 'Cash Balance', 'default_size' => self::SIZE_SM],
        'ar_aging' => ['label' => 'AR Aging', 'default_size' => self::SIZE_MD],
        'ap_aging' => ['label' => 'AP Aging', 'default_size' => self::SIZE_MD],
        'pending_approvals' => ['label' => 'Pending Approvals', 'default_size' => self::SIZE_SM],
        'low_stock_alerts' => ['label' => 'Low Stock Alerts', 'default_size' => self::SIZE_SM],
        'recent_journals' => ['label' => 'Recent Journals', 'default_size' => self::SIZE_LG],
        'sales_pipeline' => ['label' => 'Sales Pipeline', 'default_size' => self::SIZE_MD],
        'pivot_snapshot' => ['label' => 'Pivot Snapshot', 'default_size' => self::SIZE_LG],
    ];

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::WIDGETS);
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, self::WIDGETS);
    }

    /**
     * @return list<string>
     */
    public static function sizes(): array
    {
        return self::SIZES;
    }

    /**
     * Katalog publik untuk UI pengaturan widget.
     *
     * @return list<array{widget_key: string, label: string, default_size: string}>
     */
    public static function catalog(): array
    {
        $rows = [];

        foreach (self::WIDGETS as $key => $widget) {
            $rows[] = [
                'widget_key' => $key,
                'label' => $widget['label'],
                'default_size' => $widget['default_size'],
            ];
        }

        return $rows;
    }

    /**
     * Layout default: semua widget tampil dengan ukuran default dan posisi berurutan.
     *
     * @return list<array{widget_key: string, visible: bool, size: string, position: int}>
     */
    public static function defaultWidgets(): array
    {
        $widgets = [];
        $position = 0;

        foreach (self::WIDGETS as $key => $widget) {
            $widgets[] = [
                'widget_key' => $key,
                'visible' => true,
                'size' => $widget['default_size'],
                'position' => $position++,
            ];
        }

        return $widgets;
    }

    /**
     * Normalisasi layout tersimpan terhadap katalog:
     * - kunci tak dikenal dibuang, duplikat diambil kemunculan pertama;
     * - ukuran tak valid kembali ke ukuran default;
     * - urutan mengikuti `position` lalu kemunculan awal;
     * - widget katalog yang belum ada ditambahkan di akhir;
     * - posisi dinomori ulang 0..n-1 agar deterministik.
     *
     * @param  array<mixed>  $stored
     * @return list<array{widget_key: string, visible: bool, size: string, position: int}>
     */
    public static function normalize(array $stored): array
    {
        $entries = [];
        $seen = [];
        $index = 0;

        foreach ($stored as $item) {
            if (! is_array($item)) {
                continue;
            }

            $key = $item['widget_key'] ?? null;

            if (! is_string($key) || ! self::has($key) || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $size = $item['size'] ?? null;
            $visible = $item['visible'] ?? true;
            $position = $item['position'] ?? PHP_INT_MAX;

            $entries[] = [
                'widget_key' => $key,
                'visible' => is_bool($visible) ? $visible : (bool) $visible,
                'size' => is_string($size) && in_array($size, self::SIZES, true)
                    ? $size
                    : self::WIDGETS[$key]['default_size'],
                'position' => is_int($position) ? $position : (int) $position,
                'order' => $index++,
            ];
        }

        usort($entries, static function (array $a, array $b): int {
            $byPosition = $a['position'] <=> $b['position'];

            return $byPosition !== 0 ? $byPosition : $a['order'] <=> $b['order'];
        });

        foreach (self::WIDGETS as $key => $widget) {
            if (isset($seen[$key])) {
                continue;
            }

            $entries[] = [
                'widget_key' => $key,
                'visible' => true,
                'size' => $widget['default_size'],
                'position' => PHP_INT_MAX,
                'order' => $index++,
            ];
        }

        $widgets = [];
        $position = 0;

        foreach ($entries as $entry) {
            $widgets[] = [
                'widget_key' => $entry['widget_key'],
                'visible' => $entry['visible'],
                'size' => $entry['size'],
                'position' => $position++,
            ];
        }

        return $widgets;
    }
}
