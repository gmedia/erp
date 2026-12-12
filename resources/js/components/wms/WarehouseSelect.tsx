import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

import type { WarehouseOption } from './wms-types';

type WarehouseSelectProps = {
    value: string;
    onChange: (value: string) => void;
    warehouses: WarehouseOption[];
    placeholder: string;
    allLabel: string;
    triggerClassName?: string;
};

export function WarehouseSelect({
    value,
    onChange,
    warehouses,
    placeholder,
    allLabel,
    triggerClassName,
}: Readonly<WarehouseSelectProps>) {
    return (
        <Select
            value={value || 'all'}
            onValueChange={(next) => onChange(next === 'all' ? '' : next)}
        >
            <SelectTrigger className={triggerClassName}>
                <SelectValue placeholder={placeholder} />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="all">{allLabel}</SelectItem>
                {warehouses.map((warehouse) => (
                    <SelectItem key={warehouse.id} value={String(warehouse.id)}>
                        {warehouse.code
                            ? `${warehouse.code} — ${warehouse.name}`
                            : warehouse.name}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}
