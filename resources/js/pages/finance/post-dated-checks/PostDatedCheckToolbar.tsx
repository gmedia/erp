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

export function PostDatedCheckToolbar({
    search,
    onSearchChange,
    direction,
    onDirectionChange,
    status,
    onStatusChange,
    maturityDate,
    onMaturityDateChange,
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
    maturityDate: string;
    onMaturityDateChange: (value: string) => void;
    onReset: () => void;
    onCreate: () => void;
    canCreate: boolean;
}>) {
    const { t } = useTranslation();
    const hasFilters =
        search !== '' ||
        direction !== '' ||
        status !== '' ||
        maturityDate !== '';

    return (
        <div
            className="flex flex-wrap items-center gap-2"
            data-testid="post-dated-checks-toolbar"
        >
            <div className="relative min-w-[14rem] flex-1 sm:max-w-sm">
                <Search
                    aria-hidden="true"
                    className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    value={search}
                    onChange={(event) => onSearchChange(event.target.value)}
                    placeholder={t('page.post_dated_checks.search_placeholder')}
                    aria-label={t('common.search')}
                    className="rounded-lg pl-8"
                    data-testid="post-dated-checks-search"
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
                        aria-label={t('page.post_dated_checks.direction')}
                        data-testid="post-dated-checks-direction-filter"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">
                            {t('page.post_dated_checks.all_directions')}
                        </SelectItem>
                        <SelectItem value="receivable">
                            {t('page.post_dated_checks.direction.receivable')}
                        </SelectItem>
                        <SelectItem value="payable">
                            {t('page.post_dated_checks.direction.payable')}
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
                        aria-label={t('page.post_dated_checks.status')}
                        data-testid="post-dated-checks-status-filter"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">
                            {t('page.post_dated_checks.all_statuses')}
                        </SelectItem>
                        <SelectItem value="received">
                            {t('page.post_dated_checks.status.received')}
                        </SelectItem>
                        <SelectItem value="deposited">
                            {t('page.post_dated_checks.status.deposited')}
                        </SelectItem>
                        <SelectItem value="cleared">
                            {t('page.post_dated_checks.status.cleared')}
                        </SelectItem>
                        <SelectItem value="bounced">
                            {t('page.post_dated_checks.status.bounced')}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <div className="w-[12rem] shrink-0">
                <FilterDatePicker
                    inlineLabel
                    label={t('page.post_dated_checks.maturity_date')}
                    value={maturityDate}
                    onChange={(event) =>
                        onMaturityDateChange(event.target.value)
                    }
                    testId="post-dated-checks-maturity-date"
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
                    {t('page.post_dated_checks.reset_filters')}
                </Button>
            ) : null}

            <Button
                type="button"
                className="ml-auto"
                onClick={onCreate}
                disabled={!canCreate}
                data-testid="post-dated-checks-create"
            >
                <Plus className="size-3.5" />
                {t('page.post_dated_checks.create')}
            </Button>
        </div>
    );
}
