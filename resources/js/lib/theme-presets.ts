export const THEME_PRESETS = [
    'neutral',
    'blue',
    'green',
    'maroon',
    'orange',
    'purple',
    'teal',
] as const;

export type ThemePreset = (typeof THEME_PRESETS)[number];

export const DEFAULT_THEME_PRESET: ThemePreset = 'neutral';

export function normalizeThemePreset(value: unknown): ThemePreset {
    return typeof value === 'string' &&
        (THEME_PRESETS as readonly string[]).includes(value)
        ? (value as ThemePreset)
        : DEFAULT_THEME_PRESET;
}

/**
 * Apply the preset to <html>. `neutral` removes the attribute so the base
 * :root / .dark tokens in app.css take over.
 */
export function applyThemePreset(value: unknown): ThemePreset {
    const preset = normalizeThemePreset(value);

    if (typeof document === 'undefined') {
        return preset;
    }

    if (preset === DEFAULT_THEME_PRESET) {
        document.documentElement.removeAttribute('data-theme-preset');
    } else {
        document.documentElement.dataset.themePreset = preset;
    }

    return preset;
}
