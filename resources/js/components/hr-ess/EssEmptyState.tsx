'use client';

import { Card, CardContent } from '@/components/ui/card';
import { type LucideIcon } from 'lucide-react';

interface EssEmptyStateProps {
    icon: LucideIcon;
    title: string;
    description: string;
    testId?: string;
}

/** Keadaan kosong informatif ESS (akun belum terhubung ke karyawan, tanpa izin, atau tanpa penempatan). */
export function EssEmptyState({
    icon: Icon,
    title,
    description,
    testId,
}: Readonly<EssEmptyStateProps>) {
    return (
        <Card data-testid={testId}>
            <CardContent className="flex flex-col items-center gap-2 py-8 text-center">
                <Icon
                    aria-hidden="true"
                    className="size-10 text-muted-foreground"
                />
                <h2 className="text-base font-semibold text-foreground">
                    {title}
                </h2>
                <p className="max-w-md text-sm text-muted-foreground">
                    {description}
                </p>
            </CardContent>
        </Card>
    );
}
