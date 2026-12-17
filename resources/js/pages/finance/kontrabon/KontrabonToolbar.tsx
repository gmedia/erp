'use client';

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { Plus, RotateCcw, Search } from 'lucide-react';

export function KontrabonToolbar({
    search,
    onSearchChange,
    direction,
    onDirectionChange,
    status,
    onStatusChange,
    dateFrom,
    onDateFromChange,
    dateTo,
    onDateToChange,
    onReset,
    onCreate,
    canCreate,
}: Readonly<{
    search: string;
    onSearchChange: (value: string) => void;
    direction: string;
    onDirectionChange: (value: string) => void;
    status: string;
    onStatusChange: (value: string) => void;
    dateFrom: string;
    onDateFromChange: (value: string) => void;
    dateTo: string;
    onDateToChange: (value: string) => void;
    onReset: () => void;
    onCreate: () => void;
    canCreate: boolean;
}>) {
    const { t } = useTranslation();
    const hasFilters =
        search !== '' ||
        direction !== '' ||
        status !== '' ||
        dateFrom !== '' ||
        dateTo !== '';

    return (
        <div
            className="flex flex-wrap items-center gap-2"
            data-testid="kontrabon-toolbar"
        >
            <div className="relative min-w-[14rem] flex-1 sm:max-w-sm">
                <Search
                    aria-hidden="true"
                    className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    value={search}
                    onChange={(event) => onSearchChange(event.target.value)}
                    placeholder={t('page.kontrabon.search_placeholder')}
                    aria-label={t('common.search')}
                    className="rounded-lg pl-8"
                    data-testid="kontrabon-search"
                />
            </div>

            <div className="w-[10rem] shrink-0">
                <Select
                    value={direction === '' ? 'all' : direction}
                    onValueChange={(value) =>
                        onDirectionChange(value === 'all' ? '' : value)
                    }
                >
                    <SelectTrigger
                        aria-label={t('page.kontrabon.direction')}
                        data-testid="kontrabon-direction-filter"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">
                            {t('page.kontrabon.all_directions')}
                        </SelectItem>
                        <SelectItem value="receivable">
                            {t('page.kontrabon.direction.receivable')}
                        </SelectItem>
                        <SelectItem value="payable">
                            {t('page.kontrabon.direction.payable')}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <div className="w-[10rem] shrink-0">
                <Select
                    value={status === '' ? 'all' : status}
                    onValueChange={(value) =>
                        onStatusChange(value === 'all' ? '' : value)
                    }
                >
                    <SelectTrigger
                        aria-label={t('page.kontrabon.status')}
                        data-testid="kontrabon-status-filter"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">
                            {t('page.kontrabon.all_statuses')}
                        </SelectItem>
                        <SelectItem value="draft">
                            {t('page.kontrabon.status.draft')}
                        </SelectItem>
                        <SelectItem value="submitted">
                            {t('page.kontrabon.status.submitted')}
                        </SelectItem>
                        <SelectItem value="acknowledged">
                            {t('page.kontrabon.status.acknowledged')}
                        </SelectItem>
                        <SelectItem value="completed">
                            {t('page.kontrabon.status.completed')}
                        </SelectItem>
                        <SelectItem value="cancelled">
                            {t('page.kontrabon.status.cancelled')}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <div className="w-[10.5rem] shrink-0">
                <FilterDatePicker
                    inlineLabel
                    label={t('page.kontrabon.date_from')}
                    value={dateFrom}
                    onChange={(event) => onDateFromChange(event.target.value)}
                    testId="kontrabon-date-from"
                />
            </div>

            <div className="w-[10.5rem] shrink-0">
                <FilterDatePicker
                    inlineLabel
                    label={t('page.kontrabon.date_to')}
                    value={dateTo}
                    onChange={(event) => onDateToChange(event.target.value)}
                    testId="kontrabon-date-to"
                />
            </div>

            {hasFilters ? (
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={onReset}
                >
                    <RotateCcw className="size-3.5" />
                    {t('page.kontrabon.reset_filters')}
                </Button>
            ) : null}

            <Button
                type="button"
                className="ml-auto"
                onClick={onCreate}
                disabled={!canCreate}
                data-testid="kontrabon-create"
            >
                <Plus className="size-3.5" />
                {t('page.kontrabon.create')}
            </Button>
        </div>
    );
}
