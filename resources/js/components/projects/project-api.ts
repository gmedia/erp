import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import type {
    BillableItems,
    ContractPosition,
    ProjectItem,
    ProjectMemberItem,
    ProjectMilestoneItem,
    ProjectTaskItem,
    RevenueRecognitionItem,
    TaxGroupOption,
} from './project-types';

export const PROJECTS_ENDPOINT = '/api/projects';
export const PROJECTS_QUERY_KEY = ['projects'];

const PAGE_SIZE = 100;
const MAX_PAGES = 20;

interface PagedResponse<T> {
    data: T[];
    meta?: { last_page?: number; total?: number };
}

/** Ambil seluruh halaman daftar (per_page maksimum backend 100). */
export async function fetchAllPages<T>(
    endpoint: string,
    params: Record<string, string | number> = {},
): Promise<T[]> {
    const rows: T[] = [];
    let page = 1;
    let lastPage = 1;

    do {
        const response = await axios.get<PagedResponse<T>>(endpoint, {
            params: { ...params, per_page: PAGE_SIZE, page },
        });
        rows.push(...(response.data.data ?? []));
        lastPage = response.data.meta?.last_page ?? 1;
        page += 1;
    } while (page <= lastPage && page <= MAX_PAGES);

    return rows;
}

export interface ProjectKpis {
    total: number;
    active: number;
    completed: number;
    onHold: number;
    activeContractValue: number;
}

export function useProjectKpis() {
    return useQuery<ProjectKpis>({
        queryKey: [...PROJECTS_QUERY_KEY, 'kpis'],
        queryFn: async () => {
            const projects =
                await fetchAllPages<ProjectItem>(PROJECTS_ENDPOINT);
            const active = projects.filter((p) => p.status === 'active');

            return {
                total: projects.length,
                active: active.length,
                completed: projects.filter((p) => p.status === 'completed')
                    .length,
                onHold: projects.filter((p) => p.status === 'on_hold').length,
                activeContractValue: active.reduce(
                    (sum, p) => sum + Number(p.contract_value || 0),
                    0,
                ),
            };
        },
    });
}

export function useProject(ulid: string) {
    return useQuery<ProjectItem>({
        queryKey: [...PROJECTS_QUERY_KEY, ulid],
        queryFn: async () => {
            const response = await axios.get<{ data: ProjectItem }>(
                `${PROJECTS_ENDPOINT}/${ulid}`,
            );

            return response.data.data;
        },
    });
}

export function projectTasksQueryKey(ulid: string) {
    return [...PROJECTS_QUERY_KEY, ulid, 'tasks'];
}

export function useProjectTasks(ulid: string) {
    return useQuery<ProjectTaskItem[]>({
        queryKey: projectTasksQueryKey(ulid),
        queryFn: () =>
            fetchAllPages<ProjectTaskItem>(
                `${PROJECTS_ENDPOINT}/${ulid}/tasks`,
            ),
    });
}

export function useProjectMembers(ulid: string) {
    return useQuery<ProjectMemberItem[]>({
        queryKey: [...PROJECTS_QUERY_KEY, ulid, 'members'],
        queryFn: () =>
            fetchAllPages<ProjectMemberItem>(
                `${PROJECTS_ENDPOINT}/${ulid}/members`,
            ),
    });
}

export function useProjectMilestones(ulid: string) {
    return useQuery<ProjectMilestoneItem[]>({
        queryKey: [...PROJECTS_QUERY_KEY, ulid, 'milestones'],
        queryFn: () =>
            fetchAllPages<ProjectMilestoneItem>(
                `${PROJECTS_ENDPOINT}/${ulid}/milestones`,
            ),
    });
}

export interface ProjectSummary {
    memberCount: number;
    milestones: ProjectMilestoneItem[];
}

/** Ringkasan KPI header detail: jumlah anggota (meta.total) + semua milestone. */
export function useProjectSummary(ulid: string) {
    return useQuery<ProjectSummary>({
        queryKey: [...PROJECTS_QUERY_KEY, ulid, 'summary'],
        queryFn: async () => {
            const [members, milestones] = await Promise.all([
                axios.get<PagedResponse<unknown>>(
                    `${PROJECTS_ENDPOINT}/${ulid}/members`,
                    { params: { per_page: 1 } },
                ),
                fetchAllPages<ProjectMilestoneItem>(
                    `${PROJECTS_ENDPOINT}/${ulid}/milestones`,
                ),
            ]);

            return {
                memberCount: members.data.meta?.total ?? 0,
                milestones,
            };
        },
    });
}

export function useBillableItems(ulid: string, enabled: boolean) {
    return useQuery<BillableItems>({
        queryKey: [...PROJECTS_QUERY_KEY, ulid, 'billable-items'],
        enabled,
        // Daftar layak tagih berubah setelah tiap faktur; selalu ambil ulang saat wizard dibuka.
        staleTime: 0,
        queryFn: async () => {
            const response = await axios.get<{ data: BillableItems }>(
                `${PROJECTS_ENDPOINT}/${ulid}/billable-items`,
            );

            return response.data.data;
        },
    });
}

export function useContractPosition(ulid: string, enabled: boolean) {
    return useQuery<ContractPosition>({
        queryKey: [...PROJECTS_QUERY_KEY, ulid, 'contract-position'],
        enabled,
        staleTime: 0,
        queryFn: async () => {
            const response = await axios.get<{ data: ContractPosition }>(
                `${PROJECTS_ENDPOINT}/${ulid}/contract-position`,
            );

            return response.data.data;
        },
    });
}

export function useRevenueRecognitions(ulid: string, enabled: boolean) {
    return useQuery<RevenueRecognitionItem[]>({
        queryKey: [...PROJECTS_QUERY_KEY, ulid, 'revenue-recognitions'],
        enabled,
        staleTime: 0,
        queryFn: () =>
            fetchAllPages<RevenueRecognitionItem>(
                `${PROJECTS_ENDPOINT}/${ulid}/revenue-recognitions`,
            ),
    });
}

export function useTaxGroups(enabled: boolean) {
    return useQuery<TaxGroupOption[]>({
        queryKey: ['tax-groups', 'options'],
        enabled,
        queryFn: () =>
            fetchAllPages<TaxGroupOption>('/api/tax-groups', {
                owned: 1,
                is_active: 1,
            }),
    });
}
