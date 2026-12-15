'use client';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import { MapPin } from 'lucide-react';
import { useState } from 'react';

type LocationStatus = 'captured' | 'failed' | 'unsupported' | null;

type CoordinateFieldsProps = {
    idPrefix: string;
    latitude: string;
    longitude: string;
    accuracy?: string;
    onLatitudeChange: (value: string) => void;
    onLongitudeChange: (value: string) => void;
    onAccuracyChange?: (value: string) => void;
    disabled?: boolean;
};

export function CoordinateFields({
    idPrefix,
    latitude,
    longitude,
    accuracy,
    onLatitudeChange,
    onLongitudeChange,
    onAccuracyChange,
    disabled = false,
}: Readonly<CoordinateFieldsProps>) {
    const { t } = useTranslation();
    const [locating, setLocating] = useState(false);
    const [status, setStatus] = useState<LocationStatus>(null);

    const captureLocation = () => {
        if (!navigator.geolocation) {
            setStatus('unsupported');
            return;
        }

        setLocating(true);
        setStatus(null);

        navigator.geolocation.getCurrentPosition(
            (position) => {
                onLatitudeChange(position.coords.latitude.toFixed(7));
                onLongitudeChange(position.coords.longitude.toFixed(7));
                onAccuracyChange?.(position.coords.accuracy.toFixed(2));
                setStatus('captured');
                setLocating(false);
            },
            () => {
                setStatus('failed');
                setLocating(false);
            },
            {
                enableHighAccuracy: true,
                timeout: 10000,
                maximumAge: 0,
            },
        );
    };

    return (
        <div className="grid gap-2 rounded-md border border-border p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="text-sm font-medium">
                    {t('field_sales.page.check_in.coordinates')}
                </div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={disabled || locating}
                    onClick={captureLocation}
                >
                    <MapPin className="size-4" aria-hidden="true" />
                    {locating
                        ? t('field_sales.page.check_in.locating')
                        : t('field_sales.page.check_in.capture_location')}
                </Button>
            </div>

            {status === 'captured' && (
                <p className="text-xs text-muted-foreground">
                    {t('field_sales.page.check_in.location_captured')}
                </p>
            )}
            {status === 'failed' && (
                <p role="alert" className="text-xs text-destructive-foreground">
                    {t('field_sales.page.check_in.location_failed')}
                </p>
            )}
            {status === 'unsupported' && (
                <p role="alert" className="text-xs text-destructive-foreground">
                    {t('field_sales.page.check_in.location_unsupported')}
                </p>
            )}

            <div className="grid gap-2 sm:grid-cols-2">
                <div className="grid gap-1">
                    <Label htmlFor={`${idPrefix}-latitude`}>
                        {t('field_sales.page.check_in.latitude')}
                    </Label>
                    <Input
                        id={`${idPrefix}-latitude`}
                        type="number"
                        step="any"
                        min={-90}
                        max={90}
                        value={latitude}
                        onChange={(event) =>
                            onLatitudeChange(event.target.value)
                        }
                        disabled={disabled}
                    />
                </div>
                <div className="grid gap-1">
                    <Label htmlFor={`${idPrefix}-longitude`}>
                        {t('field_sales.page.check_in.longitude')}
                    </Label>
                    <Input
                        id={`${idPrefix}-longitude`}
                        type="number"
                        step="any"
                        min={-180}
                        max={180}
                        value={longitude}
                        onChange={(event) =>
                            onLongitudeChange(event.target.value)
                        }
                        disabled={disabled}
                    />
                </div>
                {onAccuracyChange && (
                    <div className="grid gap-1 sm:col-span-2">
                        <Label htmlFor={`${idPrefix}-accuracy`}>
                            {t('field_sales.page.check_in.accuracy')}
                        </Label>
                        <Input
                            id={`${idPrefix}-accuracy`}
                            type="number"
                            step="any"
                            min={0}
                            value={accuracy ?? ''}
                            onChange={(event) =>
                                onAccuracyChange(event.target.value)
                            }
                            disabled={disabled}
                        />
                    </div>
                )}
            </div>
        </div>
    );
}
