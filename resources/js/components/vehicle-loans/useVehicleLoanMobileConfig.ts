import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';

export interface VehicleLoanMobileConfig {
    public_base_url: string;
    deep_link_scheme: string | null;
    deep_link_paths: Record<string, string>;
    web_paths: Record<string, string>;
    qr_paths: Record<string, string>;
    photo_max_mb: number;
}

export const VEHICLE_LOAN_MOBILE_CONFIG_QUERY_KEY = [
    'vehicle-loans',
    'mobile-config',
] as const;

export function useVehicleLoanMobileConfig() {
    return useQuery({
        queryKey: VEHICLE_LOAN_MOBILE_CONFIG_QUERY_KEY,
        queryFn: async () => {
            const response = await axios.get<VehicleLoanMobileConfig>(
                '/api/vehicle-loans/mobile-config',
            );

            return response.data;
        },
        staleTime: 60 * 60 * 1000,
    });
}
