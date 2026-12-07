'use client';

import { useOptionalTranslation } from '@/contexts/i18n-context';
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

interface SubmitVariables<TPayload> {
    payload: TPayload;
    /** ULID record yang diubah; null = buat baru. */
    ulid: string | null;
    /** Query string tambahan (mis. `company_id`) hanya untuk create. */
    params?: Record<string, string>;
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
            params,
        }: SubmitVariables<TPayload>) => {
            const response = ulid
                ? await axios.put(`${endpoint}/${ulid}`, payload)
                : await axios.post(endpoint, payload, { params });

            return response.data as Record<string, unknown>;
        },
        onSuccess: (data, variables) => {
            void queryClient.invalidateQueries({ queryKey });
            const created = variables.ulid === null;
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
            const secret = data[secretKey];
            if (created && typeof secret === 'string') {
                onReveal(secret, 'created');
            }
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
