'use client';

import axios from '@/lib/axios';
import {
    type CoretaxExportBatch,
    type CoretaxXmlValidationResult,
} from '@/types/tax';
import { useMutation } from '@tanstack/react-query';

export function useValidateCoretaxBatch() {
    return useMutation<CoretaxXmlValidationResult, Error, CoretaxExportBatch>({
        mutationFn: async (batch) => {
            const response = await axios.post(
                `/api/coretax-exports/${encodeURIComponent(batch.ulid)}/validate`,
            );

            return response.data.data as CoretaxXmlValidationResult;
        },
    });
}
