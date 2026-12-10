import { BaseEntity } from './entity';
import type {
    BranchTaxIdentity,
    BranchTaxIdentityFormData,
} from './tax-identity';

export interface Branch extends BaseEntity, BranchTaxIdentity {
    ulid: string;
    name: string;
    company_id: number | null;
}

export interface BranchFormData extends BranchTaxIdentityFormData {
    name: string;
}
