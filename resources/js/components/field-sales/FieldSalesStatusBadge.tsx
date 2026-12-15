'use client';

import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';

import {
    fieldSalesStatusLabelKey,
    fieldSalesStatusVariant,
} from './field-sales-helpers';

type FieldSalesStatusBadgeProps = {
    status: string | null | undefined;
};

export function FieldSalesStatusBadge({
    status,
}: Readonly<FieldSalesStatusBadgeProps>) {
    const { t } = useTranslation();

    return (
        <Badge variant={fieldSalesStatusVariant(status)}>
            {t(fieldSalesStatusLabelKey(status))}
        </Badge>
    );
}
