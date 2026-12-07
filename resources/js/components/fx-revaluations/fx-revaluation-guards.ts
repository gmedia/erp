import type { FxRevaluation } from './FxRevaluationColumns';

type CanFn = (permission: string) => boolean;

export const canPostRevaluation = (item: FxRevaluation, can: CanFn): boolean =>
    can('fx_revaluation.post') && item.status === 'draft';

export const canReverseRevaluation = (
    item: FxRevaluation,
    can: CanFn,
): boolean => can('fx_revaluation.reverse') && item.status === 'posted';

export const canDeleteRevaluation = (
    item: FxRevaluation,
    can: CanFn,
): boolean => can('fx_revaluation.create') && item.status === 'draft';
