import { BaseEntity } from './entity';

export interface AssetCategory extends BaseEntity {
    ulid: string;
    code: string;
    name: string;
    useful_life_months_default: number | null;
}

export interface AssetCategoryFormData {
    code: string;
    name: string;
    useful_life_months_default: number;
}
