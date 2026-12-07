'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { useQueryClient } from '@tanstack/react-query';

export interface TreasuryActionDefinition<A extends string> {
    /** Segmen rute backend, mis. `return-excess`. */
    action: A;
    /** Izin granular yang diwajibkan (sinkron dengan middleware rute). */
    permission: string;
    statuses: readonly string[];
    /** Aksi butuh masukan tambahan: dialog formulir, bukan konfirmasi sederhana. */
    input?: boolean;
    /** Tersedia di tab ESS (API ESS hanya punya `submit` dan `cancel`). */
    ess?: boolean;
    /** Status yang diizinkan di tab ESS bila berbeda dari `statuses`. */
    essStatuses?: readonly string[];
}

interface TreasuryDocumentFlowOptions<A extends string> {
    /** Awalan kunci i18n halaman, mis. `page.cash_advances`. */
    i18nPrefix: string;
    endpoint: string;
    essEndpoint: string;
    /** Kunci query daftar dokumen ini (disegarkan setelah aksi sukses). */
    queryKey: string;
    /** Kunci query tambahan yang ikut disegarkan (mis. sisa uang muka setelah klaim diposting). */
    invalidateKeys?: readonly string[];
    definitions: readonly TreasuryActionDefinition<A>[];
    numberOf: (item: never) => string;
}

type TreasuryDocument = { id: number; ulid: string; status: string };

const keySegment = (action: string) => action.replaceAll('-', '_');

/**
 * Alur status dokumen Treasury (uang muka, klaim beban): daftar aksi yang boleh dilakukan
 * berdasarkan status + izin, konfigurasi dialog konfirmasi, dan eksekusi aksi (jalur biasa atau ESS).
 */
export function useTreasuryDocumentFlow<
    T extends TreasuryDocument,
    A extends string,
>({
    i18nPrefix,
    endpoint,
    essEndpoint,
    queryKey,
    invalidateKeys = [],
    definitions,
    numberOf,
}: Readonly<TreasuryDocumentFlowOptions<A>>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();

    const text = (action: A, part: string, params?: Record<string, string>) =>
        t(`${i18nPrefix}.action_${keySegment(action)}${part}`, params);

    const messages = (part: string) =>
        Object.fromEntries(
            definitions.map(({ action }) => [action, text(action, part)]),
        ) as Record<A, string>;

    const shared = {
        queryKey,
        routeKey: 'ulid',
        successMessages: messages('_done'),
        failedMessage: t(`${i18nPrefix}.action_failed`),
        failedMessages: messages('_failed'),
        onSuccess: () => {
            invalidateKeys.forEach((key) => {
                void queryClient.invalidateQueries({ queryKey: [key] });
            });
        },
    };

    const own = useEntityStatusAction<T, A>({ endpoint, ...shared });
    const ess = useEntityStatusAction<T, A>({
        endpoint: essEndpoint,
        ...shared,
    });

    const availableFor = (item: T, viaEss: boolean) =>
        definitions.filter((definition) => {
            if (viaEss) {
                return (
                    definition.ess === true &&
                    can('ess') &&
                    (definition.essStatuses ?? definition.statuses).includes(
                        item.status,
                    )
                );
            }

            return (
                can(definition.permission) &&
                definition.statuses.includes(item.status)
            );
        });

    const confirmConfig = (
        item: T,
        action: A,
    ): StatusActionConfig<A> | undefined => {
        if (!definitions.some((definition) => definition.action === action)) {
            return undefined;
        }

        const number = numberOf(item as never);

        return {
            action,
            label: text(action, ''),
            title: text(action, '_title'),
            description: text(action, '_description', { number }),
            confirmLabel: text(action, '_confirm'),
        };
    };

    return {
        processing: own.processing || ess.processing,
        availableFor,
        confirmConfig,
        labelOf: (action: A) => text(action, ''),
        titleOf: (action: A) => text(action, '_title'),
        confirmOf: (action: A) => text(action, '_confirm'),
        processingLabelOf: (action: A) => text(action, '_processing'),
        run: (item: T, action: A, viaEss: boolean, body?: object) =>
            (viaEss ? ess : own).run(item, action, body),
    };
}

export type TreasuryDocumentFlow<
    T extends TreasuryDocument,
    A extends string,
> = ReturnType<typeof useTreasuryDocumentFlow<T, A>>;
