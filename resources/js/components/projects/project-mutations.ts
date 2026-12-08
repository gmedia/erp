import axios from '@/lib/axios';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { PROJECTS_ENDPOINT, PROJECTS_QUERY_KEY } from './project-api';

/** Pesan galat API (422 WBS siklus/kedalaman, dll.) untuk banner inline di dialog. */
export function extractApiErrorMessage(error: unknown): string | null {
    const data = (
        error as {
            response?: {
                data?: { message?: string; errors?: Record<string, string[]> };
            };
        }
    )?.response?.data;

    if (!data) {
        return null;
    }

    const firstFieldError = data.errors
        ? Object.values(data.errors).flat()[0]
        : undefined;

    return data.message ?? firstFieldError ?? null;
}

type ChildResource = 'tasks' | 'members' | 'milestones';

interface SaveVars {
    /** ULID baris yang diubah; kosong = tambah. */
    ulid?: string;
    payload?: Record<string, unknown>;
}

/** Simpan/hapus anak proyek (tugas, anggota, milestone) lalu segarkan seluruh data proyek. */
export function useProjectChildMutations(
    projectUlid: string,
    resource: ChildResource,
) {
    const queryClient = useQueryClient();
    const base = `${PROJECTS_ENDPOINT}/${projectUlid}/${resource}`;
    const refresh = () =>
        queryClient.invalidateQueries({
            queryKey: [...PROJECTS_QUERY_KEY, projectUlid],
        });

    const save = useMutation({
        mutationFn: async ({ ulid, payload }: SaveVars) => {
            const response = ulid
                ? await axios.put(`${base}/${ulid}`, payload)
                : await axios.post(base, payload);

            return response.data;
        },
        onSuccess: refresh,
    });

    const remove = useMutation({
        mutationFn: async (ulid: string) => {
            await axios.delete(`${base}/${ulid}`);
        },
        onSuccess: refresh,
    });

    return { save, remove };
}
