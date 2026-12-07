'use client';

import { LabelText } from '@/components/common/TranslatedText';
import {
    RATE_TYPE_OPTIONS,
    formatRate,
    toTrimmedUpper,
} from '@/components/fx/fx-helpers';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useState } from 'react';

interface ResolvedRate {
    from_currency: string;
    to_currency: string;
    rate_type: string;
    date: string;
    rate: string | null;
    effective_from: string | null;
    effective_to: string | null;
}

interface ResolveRateDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

const todayIso = () => new Date().toISOString().slice(0, 10);

export function ResolveRateDialog({
    open,
    onOpenChange,
}: Readonly<ResolveRateDialogProps>) {
    const { t } = useTranslation();
    const [fromCurrency, setFromCurrency] = useState('USD');
    const [rateType, setRateType] = useState<string>(
        RATE_TYPE_OPTIONS[0].value,
    );
    const [date, setDate] = useState(todayIso);
    const [result, setResult] = useState<ResolvedRate | null>(null);
    const [loading, setLoading] = useState(false);

    const handleResolve = async () => {
        setLoading(true);
        try {
            const response = await axiosInstance.get<{ data: ResolvedRate }>(
                '/api/exchange-rates/resolve',
                {
                    params: {
                        from_currency: toTrimmedUpper(fromCurrency),
                        to_currency: 'IDR',
                        rate_type: rateType,
                        date,
                    },
                },
            );
            setResult(response.data.data);
        } catch (error: unknown) {
            setResult(null);
            handleApiError(error, t('fx.resolve.failed'));
        } finally {
            setLoading(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[480px]">
                <DialogHeader>
                    <DialogTitle>
                        <LabelText
                            label={{
                                key: 'fx.resolve.title',
                                fallback: 'Check Effective Rate',
                            }}
                        />
                    </DialogTitle>
                    <DialogDescription>
                        <LabelText
                            label={{
                                key: 'fx.resolve.description',
                                fallback:
                                    'Find the rate to IDR that applies on a given date.',
                            }}
                        />
                    </DialogDescription>
                </DialogHeader>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="resolve-from">
                            <LabelText
                                label={{
                                    key: 'fx.form.from_currency',
                                    fallback: 'From Currency',
                                }}
                            />
                        </Label>
                        <Input
                            id="resolve-from"
                            maxLength={3}
                            value={fromCurrency}
                            onChange={(e) => setFromCurrency(e.target.value)}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="resolve-date">
                            <LabelText
                                label={{
                                    key: 'fx.resolve.date',
                                    fallback: 'Date',
                                }}
                            />
                        </Label>
                        <Input
                            id="resolve-date"
                            type="date"
                            value={date}
                            onChange={(e) => setDate(e.target.value)}
                        />
                    </div>
                    <div className="grid gap-1.5 sm:col-span-2">
                        <Label>
                            <LabelText
                                label={{
                                    key: 'fx.form.rate_type',
                                    fallback: 'Rate Type',
                                }}
                            />
                        </Label>
                        <Select value={rateType} onValueChange={setRateType}>
                            <SelectTrigger>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {RATE_TYPE_OPTIONS.map((option) => (
                                    <SelectItem
                                        key={option.value}
                                        value={option.value}
                                    >
                                        <LabelText label={option.label} />
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </div>
                {result && (
                    <div
                        className="rounded-md border p-3 text-sm"
                        data-testid="resolve-result"
                    >
                        {result.rate === null ? (
                            <LabelText
                                label={{
                                    key: 'fx.resolve.not_found',
                                    fallback:
                                        'No rate is effective on this date.',
                                }}
                            />
                        ) : (
                            <p className="tabular-nums">
                                1 {result.from_currency} ={' '}
                                {formatRate(result.rate)} {result.to_currency}
                            </p>
                        )}
                    </div>
                )}
                <DialogFooter>
                    <Button
                        type="button"
                        onClick={handleResolve}
                        disabled={loading}
                    >
                        <LabelText
                            label={{
                                key: 'fx.resolve.submit',
                                fallback: 'Check',
                            }}
                        />
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
