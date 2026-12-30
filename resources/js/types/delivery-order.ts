import { BaseEntity, SimpleEntity } from './entity';

export type DeliveryOrderStatus =
    'draft' | 'dispatched' | 'delivered' | 'cancelled';

export interface DeliveryOrderItem {
    id: number;
    sales_order_item_id: number;
    product: SimpleEntity | null;
    unit: SimpleEntity | null;
    quantity_ordered: string;
    quantity_delivered: string;
    unit_cost: string;
    cogs_amount: string;
    notes: string | null;
}

/**
 * Surat jalan. URL & aksi memakai `ulid` (Rule 10), bukan `id`.
 */
export interface DeliveryOrder extends BaseEntity {
    ulid: string;
    delivery_number: string;
    sales_order: { id: number; ulid: string; order_number: string } | null;
    customer: SimpleEntity | null;
    branch: SimpleEntity | null;
    warehouse: (SimpleEntity & { branch_id?: number }) | null;
    company: SimpleEntity | null;
    journal_entry: { id: number; entry_number: string } | null;
    delivery_date: string;
    shipping_address: string | null;
    driver_name: string | null;
    vehicle_number: string | null;
    tracking_number: string | null;
    status: DeliveryOrderStatus;
    total_cogs: string;
    notes: string | null;
    dispatched_at: string | null;
    items: DeliveryOrderItem[];
}

export interface DeliveryOrderSalesOrderOption {
    id: number;
    ulid: string;
    name: string;
    order_number: string;
    customer: SimpleEntity | null;
    branch_id: number;
    default_warehouse_id: number | null;
    status: string;
}

export interface DeliveryOrderSalesOrderItemOption {
    id: number;
    product: SimpleEntity | null;
    unit: SimpleEntity | null;
    quantity: string;
    delivered_quantity: string;
    remaining_quantity: string;
}

export interface DeliveryOrderFormItem {
    sales_order_item_id: string;
    product_label: string;
    unit_label?: string;
    remaining_quantity: string;
    quantity_delivered: number;
    notes: string;
}

export interface DeliveryOrderFormData {
    sales_order_id: string;
    sales_order_label: string;
    warehouse_id: string;
    warehouse_label: string;
    delivery_date: string;
    shipping_address: string;
    driver_name: string;
    vehicle_number: string;
    tracking_number: string;
    notes: string;
    items: DeliveryOrderFormItem[];
}
