'use client';

import { useOptionalTranslation } from '@/contexts/i18n-context';
import { getActiveCompanyId, setActiveCompanyId } from '@/lib/active-company';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useCallback, useState } from 'react';
import { toast } from 'sonner';

export type SecretRevealMode = 'created' | 'rotated';

export interface SecretReveal {
    secret: string;
    mode: SecretRevealMode;
}

/** Plaintext secret hanya di memori komponen; menutup dialog langsung menghapusnya. */
export function useSecretReveal() {
    const [reveal, setReveal] = useState<SecretReveal | null>(null);
    const show = useCallback(
        (secret: string, mode: SecretRevealMode) => setReveal({ secret, mode }),
        [],
    );
    const clear = useCallback(() => setReveal(null), []);

    return { reveal, show, clear };
}

/** Pisahkan plaintext secret dari body respons agar sisanya aman disimpan di cache query. */
export function splitSecret(
    body: unknown,
    secretKey: string,
): { secret: string | null; rest: Record<string, unknown> } {
    const { [secretKey]: secret, ...rest } = (body ?? {}) as Record<
        string,
        unknown
    >;

    return { secret: typeof secret === 'string' ? secret : null, rest };
}

interface SubmitVariables<TPayload> {
    payload: TPayload;
    /** ULID record yang diubah; null = buat baru. */
    ulid: string | null;
    /** Perusahaan tujuan create; dikirim sebagai `X-Company-Id` (header menang atas `?company_id=`). */
    companyId?: string;
}

interface UseSecretSubmitOptions {
    endpoint: string;
    queryKey: string[];
    /** Nama field plaintext pada respons create (`plain_text_key` / `signing_secret`). */
    secretKey: string;
    entityName: string;
    onSaved: () => void;
    onReveal: (secret: string, mode: SecretRevealMode) => void;
}

/** Create/update CRUD yang memunculkan secret sekali pada respons create. */
export function useSecretSubmit<TPayload extends object>({
    endpoint,
    queryKey,
    secretKey,
    entityName,
    onSaved,
    onReveal,
}: Readonly<UseSecretSubmitOptions>) {
    const queryClient = useQueryClient();
    const { t } = useOptionalTranslation();
    const entity = { entity: entityName };

    return useMutation({
        mutationFn: async ({
            payload,
            ulid,
            companyId,
        }: SubmitVariables<TPayload>) => {
            const response = ulid
                ? await axios.put(`${endpoint}/${ulid}`, payload)
                : await axios.post(endpoint, payload, {
                      headers: companyId
                          ? { 'X-Company-Id': companyId }
                          : undefined,
                  });
            const { secret, rest } = splitSecret(response.data, secretKey);

            // Plaintext secret hanya diteruskan ke dialog reveal; tidak boleh tersimpan di
            // `MutationCache` TanStack Query (`mutation.data`).
            if (!ulid && secret !== null) {
                onReveal(secret, 'created');
            }

            return rest;
        },
        onSuccess: (_data, variables) => {
            const created = variables.ulid === null;
            // Create untuk perusahaan lain: jadikan aktif agar tabel/switcher menampilkan record baru.
            if (
                created &&
                variables.companyId &&
                variables.companyId !== getActiveCompanyId()
            ) {
                setActiveCompanyId(variables.companyId);
                void queryClient.invalidateQueries();
            } else {
                void queryClient.invalidateQueries({ queryKey });
            }
            toast.success(
                created
                    ? translateOr(
                          t,
                          'crud_toast.created',
                          `${entityName} created successfully`,
                          entity,
                      )
                    : translateOr(
                          t,
                          'crud_toast.updated',
                          `${entityName} updated successfully`,
                          entity,
                      ),
            );
            onSaved();
        },
        onError: (error, variables) => {
            handleApiError(
                error,
                translateOr(
                    t,
                    variables.ulid === null
                        ? 'crud_toast.create_failed'
                        : 'crud_toast.update_failed',
                    `Failed to save ${entityName}`,
                    entity,
                ),
            );
        },
    });
}

/** Handler `onSubmit` form: ulid null = create, `companyId` hanya dikirim sebagai `X-Company-Id`. */
export function createSecretFormSubmit<TPayload extends object>(
    mutate: (variables: SubmitVariables<TPayload>) => void,
    ulid: string | null | undefined,
) {
    return (payload: TPayload, companyId?: string) =>
        mutate({
            payload,
            ulid: ulid ?? null,
            companyId: companyId || undefined,
        });
}

interface UseApiActionOptions<TVars> {
    queryKey: string[];
    request: (vars: TVars) => Promise<unknown>;
    successMessage: (vars: TVars, data: unknown) => string;
    errorMessage: string;
    onSuccess?: (vars: TVars, data: unknown) => void;
}

/** Aksi POST/PUT tunggal (rotate, revoke, ping, replay) dengan toast + invalidasi daftar. */
export function useApiAction<TVars>({
    queryKey,
    request,
    successMessage,
    errorMessage,
    onSuccess,
}: Readonly<UseApiActionOptions<TVars>>) {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: request,
        onSuccess: (data, vars) => {
            void queryClient.invalidateQueries({ queryKey });
            toast.success(successMessage(vars, data));
            onSuccess?.(vars, data);
        },
        onError: (error) => {
            handleApiError(error, errorMessage);
        },
    });
}
