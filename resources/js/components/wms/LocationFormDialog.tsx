'use client';

import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';

import type {
    PaginatedResponse,
    WarehouseOption,
    WmsBin,
    WmsRack,
    WmsZone,
} from './wms-types';

export type WmsLocationEntity = 'zone' | 'rack' | 'bin';

type LocationRecord = WmsZone | WmsRack | WmsBin;

type LocationFormState = {
    warehouse_id: string;
    warehouse_zone_id: string;
    warehouse_rack_id: string;
    code: string;
    name: string;
    barcode: string;
    level: string;
    position: string;
    zone_type: string;
    temperature_class: string;
    bin_type: string;
    aisle: string;
    max_weight_kg: string;
    max_volume_m3: string;
    max_units: string;
    pick_sequence: string;
    is_active: boolean;
    is_pickable: boolean;
    is_putaway_allowed: boolean;
};

const ZONE_TYPES = [
    'receiving',
    'storage',
    'picking',
    'staging',
    'quarantine',
    'returns',
];
const TEMPERATURE_CLASSES = ['ambient', 'chilled', 'frozen', 'hazmat'];
const BIN_TYPES = [
    'receiving',
    'storage',
    'pick_face',
    'staging',
    'quarantine',
];

function initialState(
    entity: WmsLocationEntity,
    record: LocationRecord | null,
): LocationFormState {
    return {
        warehouse_id: record ? String(record.warehouse_id) : '',
        warehouse_zone_id:
            entity === 'zone' || !record || !('warehouse_zone_id' in record)
                ? ''
                : String(record.warehouse_zone_id),
        warehouse_rack_id:
            !record ||
            !('warehouse_rack_id' in record) ||
            record.warehouse_rack_id === null
                ? ''
                : String(record.warehouse_rack_id),
        code: record?.code ?? '',
        name: record && 'name' in record ? record.name : '',
        barcode: record && 'barcode' in record ? (record.barcode ?? '') : '',
        level: record && 'level' in record ? (record.level ?? '') : '',
        position: record && 'position' in record ? (record.position ?? '') : '',
        zone_type:
            record && 'zone_type' in record ? record.zone_type : 'storage',
        temperature_class:
            record && 'temperature_class' in record
                ? record.temperature_class
                : 'ambient',
        bin_type: record && 'bin_type' in record ? record.bin_type : 'storage',
        aisle: record && 'aisle' in record ? (record.aisle ?? '') : '',
        max_weight_kg:
            record && 'max_weight_kg' in record
                ? (record.max_weight_kg ?? '')
                : '',
        max_volume_m3:
            record && 'max_volume_m3' in record
                ? (record.max_volume_m3 ?? '')
                : '',
        max_units:
            record && 'max_units' in record ? (record.max_units ?? '') : '',
        pick_sequence:
            record && 'pick_sequence' in record
                ? String(record.pick_sequence)
                : '100',
        is_active: record?.is_active ?? true,
        is_pickable:
            record && 'is_pickable' in record ? record.is_pickable : true,
        is_putaway_allowed:
            record && 'is_putaway_allowed' in record
                ? record.is_putaway_allowed
                : true,
    };
}

function optional(value: string): string | null {
    return value.trim() === '' ? null : value.trim();
}

export function LocationFormDialog({
    entity,
    record,
    warehouses,
    zones,
    racks,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    entity: WmsLocationEntity;
    record: LocationRecord | null;
    warehouses: WarehouseOption[];
    zones: WmsZone[];
    racks: WmsRack[];
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<LocationFormState>(() =>
        initialState(entity, record),
    );

    const zonesQuery = useQuery({
        queryKey: ['wms-location-form', 'zones', form.warehouse_id],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<WmsZone>>(
                '/api/warehouse-zones',
                {
                    params: {
                        warehouse_id: Number(form.warehouse_id),
                        per_page: 200,
                    },
                },
            );

            return data.data;
        },
        enabled: form.warehouse_id !== '',
    });

    const racksQuery = useQuery({
        queryKey: [
            'wms-location-form',
            'racks',
            form.warehouse_id,
            form.warehouse_zone_id,
        ],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<WmsRack>>(
                '/api/warehouse-racks',
                {
                    params: {
                        warehouse_id: Number(form.warehouse_id),
                        warehouse_zone_id:
                            form.warehouse_zone_id === ''
                                ? undefined
                                : Number(form.warehouse_zone_id),
                        per_page: 200,
                    },
                },
            );

            return data.data;
        },
        enabled: form.warehouse_id !== '',
    });

    const zoneOptions = zonesQuery.data ?? zones;
    const rackOptions = racksQuery.data ?? racks;

    const filteredZones = useMemo(
        () =>
            zoneOptions.filter(
                (zone) =>
                    form.warehouse_id === '' ||
                    String(zone.warehouse_id) === form.warehouse_id,
            ),
        [zoneOptions, form.warehouse_id],
    );
    const filteredRacks = useMemo(
        () =>
            rackOptions.filter(
                (rack) =>
                    (form.warehouse_id === '' ||
                        String(rack.warehouse_id) === form.warehouse_id) &&
                    (form.warehouse_zone_id === '' ||
                        String(rack.warehouse_zone_id) ===
                            form.warehouse_zone_id),
            ),
        [rackOptions, form.warehouse_id, form.warehouse_zone_id],
    );

    const set = <K extends keyof LocationFormState>(
        key: K,
        value: LocationFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    const canSubmit =
        form.warehouse_id !== '' &&
        form.code.trim() !== '' &&
        (entity === 'zone' || form.warehouse_zone_id !== '') &&
        (entity === 'bin' || form.name.trim() !== '');

    const buildPayload = (): Record<string, unknown> => {
        const base = {
            warehouse_id: Number(form.warehouse_id),
            code: form.code.trim(),
            is_active: form.is_active,
        };

        if (entity === 'zone') {
            return {
                ...base,
                name: form.name.trim(),
                zone_type: form.zone_type,
                temperature_class: form.temperature_class,
            };
        }

        if (entity === 'rack') {
            return {
                ...base,
                warehouse_zone_id: Number(form.warehouse_zone_id),
                name: form.name.trim(),
                aisle: optional(form.aisle),
                max_weight_kg: optional(form.max_weight_kg),
            };
        }

        return {
            ...base,
            warehouse_zone_id: Number(form.warehouse_zone_id),
            warehouse_rack_id:
                form.warehouse_rack_id === ''
                    ? null
                    : Number(form.warehouse_rack_id),
            barcode: optional(form.barcode),
            level: optional(form.level),
            position: optional(form.position),
            bin_type: form.bin_type,
            max_weight_kg: optional(form.max_weight_kg),
            max_volume_m3: optional(form.max_volume_m3),
            max_units: optional(form.max_units),
            pick_sequence: Number(form.pick_sequence || '100'),
            is_pickable: form.is_pickable,
            is_putaway_allowed: form.is_putaway_allowed,
        };
    };

    const titleKey = record === null ? `add_${entity}` : `edit_${entity}`;

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>
                        {t(`page.wms_locations.${titleKey}`)}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.wms_locations.form_description')}
                    </DialogDescription>
                </DialogHeader>

                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (canSubmit) {
                            onSubmit(buildPayload());
                        }
                    }}
                >
                    <div className="space-y-1.5">
                        <Label htmlFor="wms-warehouse">
                            {t('page.wms_locations.warehouse')}
                        </Label>
                        <Select
                            value={form.warehouse_id}
                            onValueChange={(value) => {
                                set('warehouse_id', value);
                                set('warehouse_zone_id', '');
                                set('warehouse_rack_id', '');
                            }}
                        >
                            <SelectTrigger id="wms-warehouse">
                                <SelectValue
                                    placeholder={t(
                                        'page.wms_locations.select_warehouse',
                                    )}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                {warehouses.map((warehouse) => (
                                    <SelectItem
                                        key={warehouse.id}
                                        value={String(warehouse.id)}
                                    >
                                        {warehouse.code
                                            ? `${warehouse.code} — ${warehouse.name}`
                                            : warehouse.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    {entity !== 'zone' && (
                        <div className="space-y-1.5">
                            <Label htmlFor="wms-zone">
                                {t('page.wms_locations.zone')}
                            </Label>
                            <Select
                                value={form.warehouse_zone_id}
                                onValueChange={(value) => {
                                    set('warehouse_zone_id', value);
                                    set('warehouse_rack_id', '');
                                }}
                            >
                                <SelectTrigger id="wms-zone">
                                    <SelectValue
                                        placeholder={t(
                                            'page.wms_locations.select_zone',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {filteredZones.map((zone) => (
                                        <SelectItem
                                            key={zone.id}
                                            value={String(zone.id)}
                                        >
                                            {zone.code} — {zone.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    )}

                    {entity === 'bin' && (
                        <div className="space-y-1.5">
                            <Label htmlFor="wms-rack">
                                {t('page.wms_locations.rack')}
                            </Label>
                            <Select
                                value={
                                    form.warehouse_rack_id === ''
                                        ? 'none'
                                        : form.warehouse_rack_id
                                }
                                onValueChange={(value) =>
                                    set(
                                        'warehouse_rack_id',
                                        value === 'none' ? '' : value,
                                    )
                                }
                            >
                                <SelectTrigger id="wms-rack">
                                    <SelectValue
                                        placeholder={t(
                                            'page.wms_locations.select_rack_optional',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">
                                        {t('page.wms_locations.no_rack')}
                                    </SelectItem>
                                    {filteredRacks.map((rack) => (
                                        <SelectItem
                                            key={rack.id}
                                            value={String(rack.id)}
                                        >
                                            {rack.code} — {rack.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="wms-code">
                                {t('page.wms_locations.code')}
                            </Label>
                            <Input
                                id="wms-code"
                                value={form.code}
                                onChange={(event) =>
                                    set('code', event.target.value)
                                }
                                maxLength={60}
                                required
                            />
                        </div>

                        {entity !== 'bin' && (
                            <div className="space-y-1.5">
                                <Label htmlFor="wms-name">
                                    {t('page.wms_locations.name')}
                                </Label>
                                <Input
                                    id="wms-name"
                                    value={form.name}
                                    onChange={(event) =>
                                        set('name', event.target.value)
                                    }
                                    maxLength={120}
                                    required
                                />
                            </div>
                        )}

                        {entity === 'zone' && (
                            <>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-zone-type">
                                        {t('page.wms_locations.zone_type')}
                                    </Label>
                                    <Select
                                        value={form.zone_type}
                                        onValueChange={(value) =>
                                            set('zone_type', value)
                                        }
                                    >
                                        <SelectTrigger id="wms-zone-type">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {ZONE_TYPES.map((type) => (
                                                <SelectItem
                                                    key={type}
                                                    value={type}
                                                >
                                                    {t(
                                                        `page.wms_locations.zone_type_${type}`,
                                                    )}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-temperature">
                                        {t(
                                            'page.wms_locations.temperature_class',
                                        )}
                                    </Label>
                                    <Select
                                        value={form.temperature_class}
                                        onValueChange={(value) =>
                                            set('temperature_class', value)
                                        }
                                    >
                                        <SelectTrigger id="wms-temperature">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {TEMPERATURE_CLASSES.map((type) => (
                                                <SelectItem
                                                    key={type}
                                                    value={type}
                                                >
                                                    {t(
                                                        `page.wms_locations.temperature_${type}`,
                                                    )}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </>
                        )}

                        {entity === 'rack' && (
                            <>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-aisle">
                                        {t('page.wms_locations.aisle')}
                                    </Label>
                                    <Input
                                        id="wms-aisle"
                                        value={form.aisle}
                                        onChange={(event) =>
                                            set('aisle', event.target.value)
                                        }
                                        maxLength={30}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-rack-weight">
                                        {t('page.wms_locations.max_weight_kg')}
                                    </Label>
                                    <Input
                                        id="wms-rack-weight"
                                        inputMode="decimal"
                                        value={form.max_weight_kg}
                                        onChange={(event) =>
                                            set(
                                                'max_weight_kg',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </>
                        )}

                        {entity === 'bin' && (
                            <>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-barcode">
                                        {t('page.wms_locations.barcode')}
                                    </Label>
                                    <Input
                                        id="wms-barcode"
                                        value={form.barcode}
                                        onChange={(event) =>
                                            set('barcode', event.target.value)
                                        }
                                        maxLength={80}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-bin-type">
                                        {t('page.wms_locations.bin_type')}
                                    </Label>
                                    <Select
                                        value={form.bin_type}
                                        onValueChange={(value) =>
                                            set('bin_type', value)
                                        }
                                    >
                                        <SelectTrigger id="wms-bin-type">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {BIN_TYPES.map((type) => (
                                                <SelectItem
                                                    key={type}
                                                    value={type}
                                                >
                                                    {t(
                                                        `page.wms_locations.bin_type_${type}`,
                                                    )}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-level">
                                        {t('page.wms_locations.level')}
                                    </Label>
                                    <Input
                                        id="wms-level"
                                        value={form.level}
                                        onChange={(event) =>
                                            set('level', event.target.value)
                                        }
                                        maxLength={20}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-position">
                                        {t('page.wms_locations.position')}
                                    </Label>
                                    <Input
                                        id="wms-position"
                                        value={form.position}
                                        onChange={(event) =>
                                            set('position', event.target.value)
                                        }
                                        maxLength={20}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-pick-sequence">
                                        {t('page.wms_locations.pick_sequence')}
                                    </Label>
                                    <Input
                                        id="wms-pick-sequence"
                                        inputMode="numeric"
                                        value={form.pick_sequence}
                                        onChange={(event) =>
                                            set(
                                                'pick_sequence',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-max-units">
                                        {t('page.wms_locations.max_units')}
                                    </Label>
                                    <Input
                                        id="wms-max-units"
                                        inputMode="decimal"
                                        value={form.max_units}
                                        onChange={(event) =>
                                            set('max_units', event.target.value)
                                        }
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-max-weight">
                                        {t('page.wms_locations.max_weight_kg')}
                                    </Label>
                                    <Input
                                        id="wms-max-weight"
                                        inputMode="decimal"
                                        value={form.max_weight_kg}
                                        onChange={(event) =>
                                            set(
                                                'max_weight_kg',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="wms-max-volume">
                                        {t('page.wms_locations.max_volume_m3')}
                                    </Label>
                                    <Input
                                        id="wms-max-volume"
                                        inputMode="decimal"
                                        value={form.max_volume_m3}
                                        onChange={(event) =>
                                            set(
                                                'max_volume_m3',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </>
                        )}
                    </div>

                    <div className="flex flex-wrap gap-6">
                        <label className="flex items-center gap-2 text-sm">
                            <Switch
                                checked={form.is_active}
                                onCheckedChange={(checked) =>
                                    set('is_active', checked)
                                }
                            />
                            {t('page.wms_locations.is_active')}
                        </label>

                        {entity === 'bin' && (
                            <>
                                <label className="flex items-center gap-2 text-sm">
                                    <Switch
                                        checked={form.is_pickable}
                                        onCheckedChange={(checked) =>
                                            set('is_pickable', checked)
                                        }
                                    />
                                    {t('page.wms_locations.is_pickable')}
                                </label>
                                <label className="flex items-center gap-2 text-sm">
                                    <Switch
                                        checked={form.is_putaway_allowed}
                                        onCheckedChange={(checked) =>
                                            set('is_putaway_allowed', checked)
                                        }
                                    />
                                    {t('page.wms_locations.is_putaway_allowed')}
                                </label>
                            </>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={onClose}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={!canSubmit || isSaving}>
                            {isSaving ? t('common.saving') : t('common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
