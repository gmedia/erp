<?php

use App\Theme\ThemePresets;

uses()->group('admin-settings');

/**
 * WCAG 2.x relative luminance from linear sRGB components.
 */
function themePresetLuminance(float $r, float $g, float $b): float
{
    $clamp = static fn (float $channel): float => max(0.0, min(1.0, $channel));

    return 0.2126 * $clamp($r) + 0.7152 * $clamp($g) + 0.0722 * $clamp($b);
}

/**
 * Convert an OKLCH triplet ("L C H") to linear sRGB components.
 *
 * @return array{0: float, 1: float, 2: float}
 */
function themePresetOklchToLinearRgb(string $oklch): array
{
    [$lightness, $chroma, $hue] = array_map(
        static fn (string $value): float => (float) trim($value),
        preg_split('/\s+/', trim($oklch)) ?: [],
    );

    $radians = deg2rad($hue);
    $a = $chroma * cos($radians);
    $b = $chroma * sin($radians);

    $l = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
    $m = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
    $s = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

    return [
        4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
        -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
        -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
    ];
}

function themePresetContrastRatio(string $foreground, string $background): float
{
    [$r1, $g1, $b1] = themePresetOklchToLinearRgb($foreground);
    [$r2, $g2, $b2] = themePresetOklchToLinearRgb($background);

    $luminance1 = themePresetLuminance($r1, $g1, $b1);
    $luminance2 = themePresetLuminance($r2, $g2, $b2);

    $lighter = max($luminance1, $luminance2);
    $darker = min($luminance1, $luminance2);

    return ($lighter + 0.05) / ($darker + 0.05);
}

/**
 * Extract a single top-level CSS rule body for a selector.
 */
function themePresetCssBlock(string $css, string $selector): string
{
    // CSS is formatted with single quotes (Prettier `singleQuote`); normalise both
    // sides so attribute-selector quoting never breaks the lookup.
    $css = str_replace('"', "'", $css);
    $selector = str_replace('"', "'", $selector);

    $pattern = '/' . preg_quote($selector, '/') . '\s*\{(.*?)\}/s';

    if (preg_match($pattern, $css, $matches) !== 1) {
        throw new RuntimeException("CSS block [{$selector}] not found in app.css.");
    }

    return $matches[1];
}

function themePresetCssVariable(string $block, string $variable): string
{
    $pattern = '/' . preg_quote($variable, '/') . ':\s*oklch\(([^)]+)\)/';

    if (preg_match($pattern, $block, $matches) !== 1) {
        throw new RuntimeException("CSS variable [{$variable}] not found.");
    }

    return trim($matches[1]);
}

/**
 * Selectors that hold the light and dark accent tokens for each preset.
 *
 * @return array<string, array{light: string, dark: string}>
 */
function themePresetSelectors(): array
{
    $selectors = [
        'neutral' => ['light' => ':root', 'dark' => '.dark'],
    ];

    foreach (ThemePresets::all() as $preset) {
        if ($preset === ThemePresets::DEFAULT) {
            continue;
        }

        $selectors[$preset] = [
            'light' => "[data-theme-preset='{$preset}']",
            'dark' => ".dark[data-theme-preset='{$preset}']",
        ];
    }

    return $selectors;
}

test('app.css defines every non-neutral preset for light and dark', function () {
    $css = file_get_contents(base_path('resources/css/app.css'));

    $requiredVariables = [
        '--primary',
        '--primary-foreground',
        '--ring',
        '--sidebar-primary',
        '--sidebar-primary-foreground',
        '--sidebar-ring',
        '--chart-1',
    ];

    foreach (themePresetSelectors() as $preset => $selectors) {
        if ($preset === ThemePresets::DEFAULT) {
            continue;
        }

        foreach ($selectors as $mode => $selector) {
            $block = themePresetCssBlock($css, $selector);

            foreach ($requiredVariables as $variable) {
                $this->assertMatchesRegularExpression(
                    '/' . preg_quote($variable, '/') . ':/',
                    $block,
                    "Preset [{$preset}] {$mode} block is missing {$variable}.",
                );
            }
        }
    }
});

test('maroon preset expense series is distinct from revenue and meets AA against the card', function () {
    $css = file_get_contents(base_path('resources/css/app.css'));

    $cases = [
        'light' => [
            'preset' => "[data-theme-preset='maroon']",
            'base' => ':root',
        ],
        'dark' => [
            'preset' => ".dark[data-theme-preset='maroon']",
            'base' => '.dark',
        ],
    ];

    foreach ($cases as $mode => $selectors) {
        $preset = themePresetCssBlock($css, $selectors['preset']);
        $base = themePresetCssBlock($css, $selectors['base']);

        $expense = themePresetCssVariable($preset, '--chart-expense');
        $revenue = themePresetCssVariable($preset, '--chart-1');
        $card = themePresetCssVariable($base, '--card');

        $expenseHue = (float) (preg_split('/\s+/', $expense)[2] ?? 0);
        $revenueHue = (float) (preg_split('/\s+/', $revenue)[2] ?? 0);
        $hueDistance = abs($expenseHue - $revenueHue);
        $hueDistance = min($hueDistance, 360 - $hueDistance);

        expect($hueDistance)->toBeGreaterThanOrEqual(
            90.0,
            "Maroon {$mode} expense hue is only {$hueDistance}° from revenue.",
        );

        expect(themePresetContrastRatio($expense, $card))->toBeGreaterThanOrEqual(
            4.5,
            "Maroon {$mode} expense series contrast against card is below 4.5:1.",
        );
    }
});

test('every theme preset meets WCAG AA contrast in light and dark', function () {
    $css = file_get_contents(base_path('resources/css/app.css'));

    foreach (themePresetSelectors() as $preset => $selectors) {
        foreach ($selectors as $mode => $selector) {
            $block = themePresetCssBlock($css, $selector);

            $ratio = themePresetContrastRatio(
                themePresetCssVariable($block, '--primary-foreground'),
                themePresetCssVariable($block, '--primary'),
            );

            $this->assertGreaterThanOrEqual(
                4.5,
                $ratio,
                sprintf(
                    'Preset [%s] %s contrast is %.2f:1, expected >= 4.5:1.',
                    $preset,
                    $mode,
                    $ratio,
                ),
            );
        }
    }
});
