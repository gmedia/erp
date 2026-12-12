'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { useTranslation } from '@/contexts/i18n-context';
import type { ReactNode } from 'react';

type BranchOption = {
    id: number;
    name: string;
};

type WorkCenterOption = {
    id: number;
    code: string;
    name: string;
};

export function ManufacturingBranchFilter({
    value,
    onChange,
}: Readonly<{
    value: string;
    onChange: (value: string) => void;
}>) {
    const { t } = useTranslation();

    return (
        <AsyncSelect<BranchOption>
            value={value}
            onValueChange={onChange}
            url="/api/branches"
            labelFn={(branch) => branch.name}
            placeholder={t('common.all_branches')}
            leadingOption={{ value: '', label: t('common.all_branches') }}
            label={t('common.branch')}
        />
    );
}

export function ManufacturingWorkCenterFilter({
    value,
    onChange,
}: Readonly<{
    value: string;
    onChange: (value: string) => void;
}>) {
    const { t } = useTranslation();

    return (
        <AsyncSelect<WorkCenterOption>
            value={value}
            onValueChange={onChange}
            url="/api/work-centers?is_active=1"
            labelFn={(center) => `${center.code} — ${center.name}`}
            placeholder={t('common.all_work_centers')}
            leadingOption={{ value: '', label: t('common.all_work_centers') }}
            label={t('common.work_center')}
        />
    );
}

export function ManufacturingReportFilterBar({
    startDate,
    endDate,
    onStartChange,
    onEndChange,
    branchId,
    onBranchChange,
    extra,
}: Readonly<{
    startDate: string;
    endDate: string;
    onStartChange: (value: string) => void;
    onEndChange: (value: string) => void;
    branchId: string;
    onBranchChange: (value: string) => void;
    extra?: ReactNode;
}>) {
    return (
        <div className="flex flex-col gap-3 lg:flex-row lg:flex-wrap lg:items-end">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:w-[28rem]">
                <ManufacturingDateRangeFilter
                    startDate={startDate}
                    endDate={endDate}
                    onStartChange={onStartChange}
                    onEndChange={onEndChange}
                />
            </div>
            <div className="w-full lg:w-64">
                <ManufacturingBranchFilter
                    value={branchId}
                    onChange={onBranchChange}
                />
            </div>
            {extra}
        </div>
    );
}

export function ManufacturingDateRangeFilter({
    startDate,
    endDate,
    onStartChange,
    onEndChange,
}: Readonly<{
    startDate: string;
    endDate: string;
    onStartChange: (value: string) => void;
    onEndChange: (value: string) => void;
}>) {
    const { t } = useTranslation();

    return (
        <>
            <FilterDatePicker
                label={t('common.start_date')}
                value={startDate}
                onChange={(event) => onStartChange(event.target.value)}
                className="w-full"
            />
            <FilterDatePicker
                label={t('common.end_date')}
                value={endDate}
                onChange={(event) => onEndChange(event.target.value)}
                className="w-full"
            />
        </>
    );
}
