// Pure helpers for permission presets. Keep this module free of imports: it is
// bundled on its own by tests/frontend-unit/permission-presets.test.mjs.

export type PresetApplicationMode = 'merge' | 'replace';

export interface PresetApplicationSummary {
    /** Preset permissions the employee does not hold yet. */
    added: number[];
    /** Held permissions that are taken away (replace mode only). */
    removed: number[];
    /** Preset permissions the employee already holds. */
    unchanged: number[];
    /** Permissions held after applying. */
    result: number[];
}

export const PRESET_CODE_PATTERN = /^[a-z0-9_]+$/;
export const PRESET_CODE_MAX_LENGTH = 64;
export const PRESET_NAME_MAX_LENGTH = 120;
export const PRESET_DESCRIPTION_MAX_LENGTH = 500;

export function summarizePresetApplication(
    currentIds: readonly number[],
    presetIds: readonly number[],
    mode: PresetApplicationMode,
): PresetApplicationSummary {
    const current = new Set(currentIds);
    const preset = new Set(presetIds);
    const added = [...preset].filter((id) => !current.has(id));
    const unchanged = [...preset].filter((id) => current.has(id));

    if (mode === 'replace') {
        return {
            added,
            removed: [...current].filter((id) => !preset.has(id)),
            unchanged,
            result: [...preset],
        };
    }

    return { added, removed: [], unchanged, result: [...current, ...added] };
}

/** Order and duplicates are ignored: the tree reorders ids when toggled. */
export function haveSamePermissionIds(
    left: readonly number[],
    right: readonly number[],
): boolean {
    const leftSet = new Set(left);
    const rightSet = new Set(right);

    return (
        leftSet.size === rightSet.size &&
        [...leftSet].every((id) => rightSet.has(id))
    );
}

/** Suggests a preset code matching `PRESET_CODE_PATTERN`; empty when the name has no usable character. */
export function presetCodeFromName(name: string): string {
    return (
        name
            .normalize('NFKD')
            .replaceAll(/\p{M}/gu, '')
            .toLowerCase()
            // Runs collapse into one "_", so at most one is left at each end.
            .replaceAll(/[^a-z0-9]+/g, '_')
            .replace(/^_/, '')
            .slice(0, PRESET_CODE_MAX_LENGTH)
            .replace(/_$/, '')
    );
}
