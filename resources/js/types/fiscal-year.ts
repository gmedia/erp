import { type BaseEntity } from './entity';

export interface FiscalYear extends BaseEntity {
    ulid: string;
    name: string;
    start_date: string;
    end_date: string;
    status: 'open' | 'closed' | 'locked';
}

export interface FiscalYearFormData {
    name: string;
    start_date: string;
    end_date: string;
    status: 'open' | 'closed' | 'locked';
}

export interface FiscalYearFilters {
    search: string;
    status: string;
}
