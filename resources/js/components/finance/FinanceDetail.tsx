'use client';

import { Skeleton } from '@/components/ui/skeleton';
import axios from '@/lib/axios';
import { useQuery, type UseQueryResult } from '@tanstack/react-query';
import type { ReactNode } from 'react';

/** Muat detail satu dokumen (`GET <endpoint>/<ulid>`); tidak aktif saat `ulid` null. */
export function useFinanceDetail<T>(
    endpoint: string,
    queryKey: readonly string[],
    ulid: string | null,
) {
    return useQuery<T>({
        queryKey: [...queryKey, 'detail', ulid],
        enabled: ulid !== null,
        queryFn: async () => {
            const response = await axios.get<{ data: T }>(
                `${endpoint}/${ulid}`,
            );

            return response.data.data;
        },
    });
}

/** Tampilkan galat, kerangka memuat, atau isi detail (`children`) sesuai status query. */
export function FinanceDetailState<T>({
    query,
    errorMessage,
    children,
}: Readonly<{
    query: UseQueryResult<T>;
    errorMessage: string;
    children: (item: T) => ReactNode;
}>) {
    const item = query.data;

    if (query.isError) {
        return (
            <p role="alert" className="text-sm text-destructive">
                {errorMessage}
            </p>
        );
    }

    if (query.isLoading || !item) {
        return (
            <div className="space-y-2">
                <Skeleton className="h-4 w-full" />
                <Skeleton className="h-4 w-2/3" />
                <Skeleton className="h-4 w-1/2" />
            </div>
        );
    }

    return <>{children(item)}</>;
}
