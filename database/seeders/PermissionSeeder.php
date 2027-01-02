<?php

namespace Database\Seeders;

use App\Models\Permission;
use Database\Seeders\Concerns\LoadsModularDefinitions;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    use LoadsModularDefinitions;

    public function run(): void
    {
        $permissions = [
            [
                'name' => 'department',
                'display_name' => 'Department',
                'child' => [
                    [
                        'name' => 'department.create',
                        'display_name' => 'Create Department',
                        'child' => [],
                    ],
                    [
                        'name' => 'department.edit',
                        'display_name' => 'Edit Department',
                        'child' => [],
                    ],
                    [
                        'name' => 'department.delete',
                        'display_name' => 'Delete Department',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'position',
                'display_name' => 'Position',
                'child' => [
                    [
                        'name' => 'position.create',
                        'display_name' => 'Create Position',
                        'child' => [],
                    ],
                    [
                        'name' => 'position.edit',
                        'display_name' => 'Edit Position',
                        'child' => [],
                    ],
                    [
                        'name' => 'position.delete',
                        'display_name' => 'Delete Position',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'branch',
                'display_name' => 'Branch',
                'child' => [
                    [
                        'name' => 'branch.create',
                        'display_name' => 'Create Branch',
                        'child' => [],
                    ],
                    [
                        'name' => 'branch.edit',
                        'display_name' => 'Edit Branch',
                        'child' => [],
                    ],
                    [
                        'name' => 'branch.delete',
                        'display_name' => 'Delete Branch',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'warehouse',
                'display_name' => 'Warehouse',
                'child' => [
                    [
                        'name' => 'warehouse.create',
                        'display_name' => 'Create Warehouse',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse.edit',
                        'display_name' => 'Edit Warehouse',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse.delete',
                        'display_name' => 'Delete Warehouse',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'warehouse_location',
                'display_name' => 'Warehouse Location (Zone/Rack/Bin)',
                'child' => [
                    [
                        'name' => 'warehouse_location.create',
                        'display_name' => 'Create Warehouse Location',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_location.edit',
                        'display_name' => 'Edit Warehouse Location',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_location.delete',
                        'display_name' => 'Delete Warehouse Location',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'warehouse_putaway_rule',
                'display_name' => 'Warehouse Putaway Rule',
                'child' => [
                    [
                        'name' => 'warehouse_putaway_rule.create',
                        'display_name' => 'Create Warehouse Putaway Rule',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_putaway_rule.edit',
                        'display_name' => 'Edit Warehouse Putaway Rule',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_putaway_rule.delete',
                        'display_name' => 'Delete Warehouse Putaway Rule',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'warehouse_pick_wave',
                'display_name' => 'Warehouse Pick Wave',
                'child' => [
                    [
                        'name' => 'warehouse_pick_wave.create',
                        'display_name' => 'Create Warehouse Pick Wave',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_pick_wave.release',
                        'display_name' => 'Release Warehouse Pick Wave',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_pick_wave.confirm_pick',
                        'display_name' => 'Confirm Warehouse Pick Task',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_pick_wave.confirm_sortation',
                        'display_name' => 'Confirm Warehouse Pick Sortation',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_pick_wave.cancel',
                        'display_name' => 'Cancel Warehouse Pick Wave',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'wms_bin_occupancy_report',
                'display_name' => 'WMS Bin Occupancy Report',
                'child' => [],
            ],
            [
                'name' => 'purchase_request',
                'display_name' => 'Purchase Request',
                'child' => [
                    [
                        'name' => 'purchase_request.create',
                        'display_name' => 'Create Purchase Request',
                        'child' => [],
                    ],
                    [
                        'name' => 'purchase_request.edit',
                        'display_name' => 'Edit Purchase Request',
                        'child' => [],
                    ],
                    [
                        'name' => 'purchase_request.delete',
                        'display_name' => 'Delete Purchase Request',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'purchase_order',
                'display_name' => 'Purchase Order',
                'child' => [
                    [
                        'name' => 'purchase_order.create',
                        'display_name' => 'Create Purchase Order',
                        'child' => [],
                    ],
                    [
                        'name' => 'purchase_order.edit',
                        'display_name' => 'Edit Purchase Order',
                        'child' => [],
                    ],
                    [
                        'name' => 'purchase_order.delete',
                        'display_name' => 'Delete Purchase Order',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'goods_receipt',
                'display_name' => 'Goods Receipt',
                'child' => [
                    [
                        'name' => 'goods_receipt.create',
                        'display_name' => 'Create Goods Receipt',
                        'child' => [],
                    ],
                    [
                        'name' => 'goods_receipt.edit',
                        'display_name' => 'Edit Goods Receipt',
                        'child' => [],
                    ],
                    [
                        'name' => 'goods_receipt.delete',
                        'display_name' => 'Delete Goods Receipt',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'supplier_return',
                'display_name' => 'Supplier Return',
                'child' => [
                    [
                        'name' => 'supplier_return.create',
                        'display_name' => 'Create Supplier Return',
                        'child' => [],
                    ],
                    [
                        'name' => 'supplier_return.edit',
                        'display_name' => 'Edit Supplier Return',
                        'child' => [],
                    ],
                    [
                        'name' => 'supplier_return.delete',
                        'display_name' => 'Delete Supplier Return',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'stock_transfer',
                'display_name' => 'Stock Transfer',
                'child' => [
                    [
                        'name' => 'stock_transfer.create',
                        'display_name' => 'Create Stock Transfer',
                        'child' => [],
                    ],
                    [
                        'name' => 'stock_transfer.edit',
                        'display_name' => 'Edit Stock Transfer',
                        'child' => [],
                    ],
                    [
                        'name' => 'stock_transfer.delete',
                        'display_name' => 'Delete Stock Transfer',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'inventory_stocktake',
                'display_name' => 'Inventory Stocktake',
                'child' => [
                    [
                        'name' => 'inventory_stocktake.create',
                        'display_name' => 'Create Inventory Stocktake',
                        'child' => [],
                    ],
                    [
                        'name' => 'inventory_stocktake.edit',
                        'display_name' => 'Edit Inventory Stocktake',
                        'child' => [],
                    ],
                    [
                        'name' => 'inventory_stocktake.delete',
                        'display_name' => 'Delete Inventory Stocktake',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'stock_adjustment',
                'display_name' => 'Stock Adjustment',
                'child' => [
                    [
                        'name' => 'stock_adjustment.create',
                        'display_name' => 'Create Stock Adjustment',
                        'child' => [],
                    ],
                    [
                        'name' => 'stock_adjustment.edit',
                        'display_name' => 'Edit Stock Adjustment',
                        'child' => [],
                    ],
                    [
                        'name' => 'stock_adjustment.delete',
                        'display_name' => 'Delete Stock Adjustment',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'stock_movement',
                'display_name' => 'Stock Movement',
                'child' => [],
            ],
            [
                'name' => 'stock_monitor',
                'display_name' => 'Stock Monitor',
                'child' => [],
            ],
            [
                'name' => 'employee',
                'display_name' => 'Employee',
                'child' => [
                    [
                        'name' => 'employee.create',
                        'display_name' => 'Create Employee',
                        'child' => [],
                    ],
                    [
                        'name' => 'employee.edit',
                        'display_name' => 'Edit Employee',
                        'child' => [],
                    ],
                    [
                        'name' => 'employee.delete',
                        'display_name' => 'Delete Employee',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'performance',
                'display_name' => 'Performance Appraisal',
                'child' => [
                    ['name' => 'performance.cycle.create', 'display_name' => 'Create Appraisal Cycle', 'child' => []],
                    ['name' => 'performance.cycle.edit', 'display_name' => 'Edit Appraisal Cycle', 'child' => []],
                    ['name' => 'performance.cycle.delete', 'display_name' => 'Delete Appraisal Cycle', 'child' => []],
                    ['name' => 'performance.appraisal.create', 'display_name' => 'Create Employee Appraisal', 'child' => []],
                    ['name' => 'performance.appraisal.edit', 'display_name' => 'Edit Employee Appraisal', 'child' => []],
                    ['name' => 'performance.appraisal.delete', 'display_name' => 'Delete Employee Appraisal', 'child' => []],
                    ['name' => 'performance.indicator.create', 'display_name' => 'Create KPI Indicator', 'child' => []],
                    ['name' => 'performance.indicator.edit', 'display_name' => 'Edit KPI Indicator', 'child' => []],
                    ['name' => 'performance.indicator.delete', 'display_name' => 'Delete KPI Indicator', 'child' => []],
                ],
            ],
            [
                'name' => 'customer',
                'display_name' => 'Customer',
                'child' => [
                    [
                        'name' => 'customer.create',
                        'display_name' => 'Create Customer',
                        'child' => [],
                    ],
                    [
                        'name' => 'customer.edit',
                        'display_name' => 'Edit Customer',
                        'child' => [],
                    ],
                    [
                        'name' => 'customer.delete',
                        'display_name' => 'Delete Customer',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'supplier',
                'display_name' => 'Supplier',
                'child' => [
                    [
                        'name' => 'supplier.create',
                        'display_name' => 'Create Supplier',
                        'child' => [],
                    ],
                    [
                        'name' => 'supplier.edit',
                        'display_name' => 'Edit Supplier',
                        'child' => [],
                    ],
                    [
                        'name' => 'supplier.delete',
                        'display_name' => 'Delete Supplier',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'journal_entry',
                'display_name' => 'Journal Entry',
                'child' => [
                    [
                        'name' => 'journal_entry.create',
                        'display_name' => 'Create Journal Entry',
                        'child' => [],
                    ],
                    [
                        'name' => 'journal_entry.edit',
                        'display_name' => 'Edit Journal Entry',
                        'child' => [],
                    ],
                    [
                        'name' => 'journal_entry.delete',
                        'display_name' => 'Delete Journal Entry',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'posting_journal',
                'display_name' => 'Posting Journal',
                'child' => [
                    [
                        'name' => 'posting_journal.edit',
                        'display_name' => 'Edit Posting Journal',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'recurring_journal',
                'display_name' => 'Recurring Journal',
                'child' => [
                    [
                        'name' => 'recurring_journal.create',
                        'display_name' => 'Create Recurring Journal',
                        'child' => [],
                    ],
                    [
                        'name' => 'recurring_journal.edit',
                        'display_name' => 'Edit Recurring Journal',
                        'child' => [],
                    ],
                    [
                        'name' => 'recurring_journal.delete',
                        'display_name' => 'Delete Recurring Journal',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'bank_reconciliation',
                'display_name' => 'Bank Reconciliation',
                'child' => [
                    [
                        'name' => 'bank_reconciliation.create',
                        'display_name' => 'Create Bank Reconciliation',
                        'child' => [],
                    ],
                    [
                        'name' => 'bank_reconciliation.edit',
                        'display_name' => 'Edit Bank Reconciliation',
                        'child' => [],
                    ],
                    [
                        'name' => 'bank_reconciliation.delete',
                        'display_name' => 'Delete Bank Reconciliation',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'ap_disbursement_batches',
                'display_name' => 'AP Disbursement Batches (Bank H2H)',
                'child' => [
                    [
                        'name' => 'ap_disbursement_batches.create',
                        'display_name' => 'Create AP Disbursement Batch',
                        'child' => [],
                    ],
                    [
                        'name' => 'ap_disbursement_batches.approve',
                        'display_name' => 'Approve AP Disbursement Batch',
                        'child' => [],
                    ],
                    [
                        'name' => 'ap_disbursement_batches.export',
                        'display_name' => 'Export AP Disbursement Batch',
                        'child' => [],
                    ],
                    [
                        'name' => 'ap_disbursement_batches.cancel',
                        'display_name' => 'Cancel AP Disbursement Batch',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'budget',
                'display_name' => 'Budget',
                'child' => [
                    [
                        'name' => 'budget.create',
                        'display_name' => 'Create Budget',
                        'child' => [],
                    ],
                    [
                        'name' => 'budget.edit',
                        'display_name' => 'Edit Budget',
                        'child' => [],
                    ],
                    [
                        'name' => 'budget.delete',
                        'display_name' => 'Delete Budget',
                        'child' => [],
                    ],
                    [
                        'name' => 'budget.approve',
                        'display_name' => 'Approve Budget',
                        'child' => [],
                    ],
                    [
                        'name' => 'budget.revise',
                        'display_name' => 'Revise Budget',
                        'child' => [],
                    ],
                    [
                        'name' => 'budget.approve_revision',
                        'display_name' => 'Approve Budget Revision',
                        'child' => [],
                    ],
                    [
                        'name' => 'budget.view_alerts',
                        'display_name' => 'View Budget Alerts',
                        'child' => [],
                    ],
                    [
                        'name' => 'budget.acknowledge_alert',
                        'display_name' => 'Acknowledge Budget Alert',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'budget_variance_report',
                'display_name' => 'Budget Variance Report',
                'child' => [],
            ],
            [
                'name' => 'period_closing',
                'display_name' => 'Period Closing',
                'child' => [
                    [
                        'name' => 'period_closing.create',
                        'display_name' => 'Create Period Closing',
                        'child' => [],
                    ],
                    [
                        'name' => 'period_closing.edit',
                        'display_name' => 'Edit Period Closing',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'general_ledger_report',
                'display_name' => 'General Ledger Report',
                'child' => [],
            ],
            [
                'name' => 'report_configuration',
                'display_name' => 'Report Configuration',
                'child' => [
                    [
                        'name' => 'report_configuration.create',
                        'display_name' => 'Create Report Configuration',
                        'child' => [],
                    ],
                    [
                        'name' => 'report_configuration.edit',
                        'display_name' => 'Edit Report Configuration',
                        'child' => [],
                    ],
                    [
                        'name' => 'report_configuration.delete',
                        'display_name' => 'Delete Report Configuration',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'asset',
                'display_name' => 'Asset',
                'child' => [
                    [
                        'name' => 'asset.create',
                        'display_name' => 'Create Asset',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset.edit',
                        'display_name' => 'Edit Asset',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset.delete',
                        'display_name' => 'Delete Asset',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'financial_dashboard',
                'display_name' => 'Financial Dashboard',
                'child' => [],
            ],
            [
                'name' => 'aging_dashboard',
                'display_name' => 'Aging Dashboard',
                'child' => [],
            ],
            [
                'name' => 'asset_dashboard',
                'display_name' => 'Asset Dashboard',
                'child' => [],
            ],
            [
                'name' => 'asset_profile',
                'display_name' => 'Asset Profile',
                'child' => [],
            ],
            [
                'name' => 'asset_movement',
                'display_name' => 'Asset Movement',
                'child' => [
                    [
                        'name' => 'asset_movement.create',
                        'display_name' => 'Create Asset Movement',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_movement.edit',
                        'display_name' => 'Edit Asset Movement',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_movement.delete',
                        'display_name' => 'Delete Asset Movement',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'asset_maintenance',
                'display_name' => 'Asset Maintenance',
                'child' => [
                    [
                        'name' => 'asset_maintenance.create',
                        'display_name' => 'Create Asset Maintenance',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_maintenance.edit',
                        'display_name' => 'Edit Asset Maintenance',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_maintenance.delete',
                        'display_name' => 'Delete Asset Maintenance',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'trial_balance_report',
                'display_name' => 'Trial Balance Report',
                'child' => [],
            ],
            [
                'name' => 'balance_sheet_report',
                'display_name' => 'Balance Sheet Report',
                'child' => [],
            ],
            [
                'name' => 'income_statement_report',
                'display_name' => 'Income Statement Report',
                'child' => [],
            ],
            [
                'name' => 'cash_flow_report',
                'display_name' => 'Cash Flow Report',
                'child' => [],
            ],
            [
                'name' => 'cash_flow_forecast_report',
                'display_name' => 'Cash Flow Forecast Report',
                'child' => [
                    [
                        'name' => 'cash_flow_forecast_report.create',
                        'display_name' => 'Create Cash Flow Forecast Adjustment',
                        'child' => [],
                    ],
                    [
                        'name' => 'cash_flow_forecast_report.edit',
                        'display_name' => 'Edit Cash Flow Forecast Adjustment',
                        'child' => [],
                    ],
                    [
                        'name' => 'cash_flow_forecast_report.delete',
                        'display_name' => 'Delete Cash Flow Forecast Adjustment',
                        'child' => [],
                    ],
                    [
                        'name' => 'cash_flow_forecast_report.export',
                        'display_name' => 'Export Cash Flow Forecast',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'comparative_report',
                'display_name' => 'Comparative Report',
                'child' => [],
            ],
            [
                'name' => 'inventory_valuation_report',
                'display_name' => 'Inventory Valuation Report',
                'child' => [],
            ],
            [
                'name' => 'stock_movement_report',
                'display_name' => 'Stock Movement Report',
                'child' => [],
            ],
            [
                'name' => 'inventory_stocktake_variance_report',
                'display_name' => 'Inventory Stocktake Variance Report',
                'child' => [],
            ],
            [
                'name' => 'stock_adjustment_report',
                'display_name' => 'Stock Adjustment Report',
                'child' => [],
            ],
            [
                'name' => 'purchase_order_status_report',
                'display_name' => 'Purchase Order Status Report',
                'child' => [],
            ],
            [
                'name' => 'purchase_history_report',
                'display_name' => 'Purchase History Report',
                'child' => [],
            ],
            [
                'name' => 'goods_receipt_report',
                'display_name' => 'Goods Receipt Report',
                'child' => [],
            ],
            [
                'name' => 'supplier_bill',
                'display_name' => 'Supplier Bill',
                'child' => [
                    ['name' => 'supplier_bill.create', 'display_name' => 'Create Supplier Bill', 'child' => []],
                    ['name' => 'supplier_bill.edit', 'display_name' => 'Edit Supplier Bill', 'child' => []],
                    ['name' => 'supplier_bill.delete', 'display_name' => 'Delete Supplier Bill', 'child' => []],
                ],
            ],
            [
                'name' => 'ap_payment',
                'display_name' => 'AP Payment',
                'child' => [
                    ['name' => 'ap_payment.create', 'display_name' => 'Create AP Payment', 'child' => []],
                    ['name' => 'ap_payment.edit', 'display_name' => 'Edit AP Payment', 'child' => []],
                    ['name' => 'ap_payment.delete', 'display_name' => 'Delete AP Payment', 'child' => []],
                ],
            ],
            [
                'name' => 'ap_aging_report',
                'display_name' => 'AP Aging Report',
                'child' => [],
            ],
            [
                'name' => 'ap_outstanding_report',
                'display_name' => 'AP Outstanding Report',
                'child' => [],
            ],
            [
                'name' => 'ap_payment_history_report',
                'display_name' => 'AP Payment History Report',
                'child' => [],
            ],
            [
                'name' => 'customer_invoice',
                'display_name' => 'Customer Invoice',
                'child' => [
                    ['name' => 'customer_invoice.create', 'display_name' => 'Create Customer Invoice', 'child' => []],
                    ['name' => 'customer_invoice.edit', 'display_name' => 'Edit Customer Invoice', 'child' => []],
                    ['name' => 'customer_invoice.delete', 'display_name' => 'Delete Customer Invoice', 'child' => []],
                ],
            ],
            [
                'name' => 'ar_receipt',
                'display_name' => 'AR Receipt',
                'child' => [
                    ['name' => 'ar_receipt.create', 'display_name' => 'Create AR Receipt', 'child' => []],
                    ['name' => 'ar_receipt.edit', 'display_name' => 'Edit AR Receipt', 'child' => []],
                    ['name' => 'ar_receipt.delete', 'display_name' => 'Delete AR Receipt', 'child' => []],
                ],
            ],
            [
                'name' => 'credit_note',
                'display_name' => 'Credit Note',
                'child' => [
                    ['name' => 'credit_note.create', 'display_name' => 'Create Credit Note', 'child' => []],
                    ['name' => 'credit_note.edit', 'display_name' => 'Edit Credit Note', 'child' => []],
                    ['name' => 'credit_note.delete', 'display_name' => 'Delete Credit Note', 'child' => []],
                ],
            ],
            [
                'name' => 'ar_aging_report',
                'display_name' => 'AR Aging Report',
                'child' => [],
            ],
            [
                'name' => 'ar_outstanding_report',
                'display_name' => 'AR Outstanding Report',
                'child' => [],
            ],
            [
                'name' => 'customer_statement_report',
                'display_name' => 'Customer Statement Report',
                'child' => [],
            ],
            [
                'name' => 'supplier_category',
                'display_name' => 'Supplier Category',
                'child' => [
                    [
                        'name' => 'supplier_category.create',
                        'display_name' => 'Create Supplier Category',
                        'child' => [],
                    ],
                    [
                        'name' => 'supplier_category.edit',
                        'display_name' => 'Edit Supplier Category',
                        'child' => [],
                    ],
                    [
                        'name' => 'supplier_category.delete',
                        'display_name' => 'Delete Supplier Category',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'customer_category',
                'display_name' => 'Customer Category',
                'child' => [
                    [
                        'name' => 'customer_category.create',
                        'display_name' => 'Create Customer Category',
                        'child' => [],
                    ],
                    [
                        'name' => 'customer_category.edit',
                        'display_name' => 'Edit Customer Category',
                        'child' => [],
                    ],
                    [
                        'name' => 'customer_category.delete',
                        'display_name' => 'Delete Customer Category',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'product_category',
                'display_name' => 'Product Category',
                'child' => [
                    [
                        'name' => 'product_category.create',
                        'display_name' => 'Create Product Category',
                        'child' => [],
                    ],
                    [
                        'name' => 'product_category.edit',
                        'display_name' => 'Edit Product Category',
                        'child' => [],
                    ],
                    [
                        'name' => 'product_category.delete',
                        'display_name' => 'Delete Product Category',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'unit',
                'display_name' => 'Unit',
                'child' => [
                    [
                        'name' => 'unit.create',
                        'display_name' => 'Create Unit',
                        'child' => [],
                    ],
                    [
                        'name' => 'unit.edit',
                        'display_name' => 'Edit Unit',
                        'child' => [],
                    ],
                    [
                        'name' => 'unit.delete',
                        'display_name' => 'Delete Unit',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'document_sequence',
                'display_name' => 'Document Sequence',
                'child' => [
                    [
                        'name' => 'document_sequence.create',
                        'display_name' => 'Create Document Sequence',
                        'child' => [],
                    ],
                    [
                        'name' => 'document_sequence.edit',
                        'display_name' => 'Edit Document Sequence',
                        'child' => [],
                    ],
                    [
                        'name' => 'document_sequence.delete',
                        'display_name' => 'Delete Document Sequence',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'product',
                'display_name' => 'Product',
                'child' => [
                    [
                        'name' => 'product.create',
                        'display_name' => 'Create Product',
                        'child' => [],
                    ],
                    [
                        'name' => 'product.edit',
                        'display_name' => 'Edit Product',
                        'child' => [],
                    ],
                    [
                        'name' => 'product.delete',
                        'display_name' => 'Delete Product',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'sales_quotation',
                'display_name' => 'Sales Quotation',
                'child' => [
                    [
                        'name' => 'sales_quotation.create',
                        'display_name' => 'Create Sales Quotation',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_quotation.edit',
                        'display_name' => 'Edit Sales Quotation',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_quotation.delete',
                        'display_name' => 'Delete Sales Quotation',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_quotation.approve',
                        'display_name' => 'Approve Sales Quotation',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_quotation.convert',
                        'display_name' => 'Convert Sales Quotation',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'sales_order',
                'display_name' => 'Sales Order',
                'child' => [
                    [
                        'name' => 'sales_order.create',
                        'display_name' => 'Create Sales Order',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_order.edit',
                        'display_name' => 'Edit Sales Order',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_order.delete',
                        'display_name' => 'Delete Sales Order',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_order.approve',
                        'display_name' => 'Approve Sales Order',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_order.override_credit',
                        'display_name' => 'Override Sales Order Credit Limit',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'delivery_order',
                'display_name' => 'Delivery Order',
                'child' => [
                    [
                        'name' => 'delivery_order.create',
                        'display_name' => 'Create Delivery Order',
                        'child' => [],
                    ],
                    [
                        'name' => 'delivery_order.edit',
                        'display_name' => 'Edit Delivery Order',
                        'child' => [],
                    ],
                    [
                        'name' => 'delivery_order.delete',
                        'display_name' => 'Delete Delivery Order',
                        'child' => [],
                    ],
                    [
                        'name' => 'delivery_order.dispatch',
                        'display_name' => 'Dispatch Delivery Order',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'product_lot',
                'display_name' => 'Product Lot',
                'child' => [
                    [
                        'name' => 'product_lot.create',
                        'display_name' => 'Create Product Lot',
                        'child' => [],
                    ],
                    [
                        'name' => 'product_lot.edit',
                        'display_name' => 'Edit Product Lot',
                        'child' => [],
                    ],
                    [
                        'name' => 'product_lot.override_expired',
                        'display_name' => 'Override Expired Product Lot',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'product_serial',
                'display_name' => 'Product Serial',
                'child' => [
                    [
                        'name' => 'product_serial.edit',
                        'display_name' => 'Edit Product Serial',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'warehouse_reorder_point',
                'display_name' => 'Warehouse Reorder Point',
                'child' => [
                    [
                        'name' => 'warehouse_reorder_point.create',
                        'display_name' => 'Create Warehouse Reorder Point',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_reorder_point.edit',
                        'display_name' => 'Edit Warehouse Reorder Point',
                        'child' => [],
                    ],
                    [
                        'name' => 'warehouse_reorder_point.delete',
                        'display_name' => 'Delete Warehouse Reorder Point',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'landed_cost',
                'display_name' => 'Landed Cost',
                'child' => [
                    [
                        'name' => 'landed_cost.create',
                        'display_name' => 'Create Landed Cost',
                        'child' => [],
                    ],
                    [
                        'name' => 'landed_cost.edit',
                        'display_name' => 'Edit Landed Cost',
                        'child' => [],
                    ],
                    [
                        'name' => 'landed_cost.post',
                        'display_name' => 'Post Landed Cost',
                        'child' => [],
                    ],
                    [
                        'name' => 'landed_cost.delete',
                        'display_name' => 'Delete Landed Cost',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'sales_return',
                'display_name' => 'Sales Return',
                'child' => [
                    [
                        'name' => 'sales_return.create',
                        'display_name' => 'Create Sales Return',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_return.edit',
                        'display_name' => 'Edit Sales Return',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_return.delete',
                        'display_name' => 'Delete Sales Return',
                        'child' => [],
                    ],
                    [
                        'name' => 'sales_return.confirm',
                        'display_name' => 'Confirm Sales Return',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'product_price',
                'display_name' => 'Product Price',
                'child' => [
                    [
                        'name' => 'product_price.create',
                        'display_name' => 'Create Product Price',
                        'child' => [],
                    ],
                    [
                        'name' => 'product_price.edit',
                        'display_name' => 'Edit Product Price',
                        'child' => [],
                    ],
                    [
                        'name' => 'product_price.delete',
                        'display_name' => 'Delete Product Price',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'fiscal_year',
                'display_name' => 'Fiscal Year',
                'child' => [
                    [
                        'name' => 'fiscal_year.create',
                        'display_name' => 'Create Fiscal Year',
                        'child' => [],
                    ],
                    [
                        'name' => 'fiscal_year.edit',
                        'display_name' => 'Edit Fiscal Year',
                        'child' => [],
                    ],
                    [
                        'name' => 'fiscal_year.delete',
                        'display_name' => 'Delete Fiscal Year',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'coa_version',
                'display_name' => 'COA Version',
                'child' => [
                    [
                        'name' => 'coa_version.create',
                        'display_name' => 'Create COA Version',
                        'child' => [],
                    ],
                    [
                        'name' => 'coa_version.edit',
                        'display_name' => 'Edit COA Version',
                        'child' => [],
                    ],
                    [
                        'name' => 'coa_version.delete',
                        'display_name' => 'Delete COA Version',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'account',
                'display_name' => 'Chart of Accounts',
                'child' => [
                    [
                        'name' => 'account.create',
                        'display_name' => 'Create Chart of Accounts',
                        'child' => [],
                    ],
                    [
                        'name' => 'account.edit',
                        'display_name' => 'Edit Chart of Accounts',
                        'child' => [],
                    ],
                    [
                        'name' => 'account.delete',
                        'display_name' => 'Delete Chart of Accounts',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'account_mapping',
                'display_name' => 'Account Mappings',
                'child' => [
                    [
                        'name' => 'account_mapping.create',
                        'display_name' => 'Create Account Mapping',
                        'child' => [],
                    ],
                    [
                        'name' => 'account_mapping.edit',
                        'display_name' => 'Edit Account Mapping',
                        'child' => [],
                    ],
                    [
                        'name' => 'account_mapping.delete',
                        'display_name' => 'Delete Account Mapping',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'asset_category',
                'display_name' => 'Asset Category',
                'child' => [
                    [
                        'name' => 'asset_category.create',
                        'display_name' => 'Create Asset Category',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_category.edit',
                        'display_name' => 'Edit Asset Category',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_category.delete',
                        'display_name' => 'Delete Asset Category',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'asset_model',
                'display_name' => 'Asset Model',
                'child' => [
                    [
                        'name' => 'asset_model.create',
                        'display_name' => 'Create Asset Model',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_model.edit',
                        'display_name' => 'Edit Asset Model',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_model.delete',
                        'display_name' => 'Delete Asset Model',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'asset_location',
                'display_name' => 'Asset Location',
                'child' => [
                    [
                        'name' => 'asset_location.create',
                        'display_name' => 'Create Asset Location',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_location.edit',
                        'display_name' => 'Edit Asset Location',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_location.delete',
                        'display_name' => 'Delete Asset Location',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'asset_stocktake',
                'display_name' => 'Asset Stocktake',
                'child' => [
                    [
                        'name' => 'asset_stocktake.create',
                        'display_name' => 'Create Asset Stocktake',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_stocktake.edit',
                        'display_name' => 'Edit Asset Stocktake',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_stocktake.delete',
                        'display_name' => 'Delete Asset Stocktake',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'asset_depreciation_run',
                'display_name' => 'Asset Depreciation Run',
                'child' => [
                    [
                        'name' => 'asset_depreciation_run.create',
                        'display_name' => 'Create Asset Depreciation Run',
                        'child' => [],
                    ],
                    [
                        'name' => 'asset_depreciation_run.edit',
                        'display_name' => 'Edit Asset Depreciation Run',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'pipeline',
                'display_name' => 'Pipeline',
                'child' => [
                    [
                        'name' => 'pipeline.create',
                        'display_name' => 'Create Pipeline',
                        'child' => [],
                    ],
                    [
                        'name' => 'pipeline.edit',
                        'display_name' => 'Edit Pipeline',
                        'child' => [],
                    ],
                    [
                        'name' => 'pipeline.delete',
                        'display_name' => 'Delete Pipeline',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'pipeline_dashboard',
                'display_name' => 'Pipeline Dashboard',
                'child' => [],
            ],
            [
                'name' => 'pipeline_audit_trail',
                'display_name' => 'Pipeline Audit Trail',
                'child' => [],
            ],
            [
                'name' => 'approval_flow',
                'display_name' => 'Approval Flow',
                'child' => [
                    [
                        'name' => 'approval_flow.create',
                        'display_name' => 'Create Approval Flow',
                        'child' => [],
                    ],
                    [
                        'name' => 'approval_flow.edit',
                        'display_name' => 'Edit Approval Flow',
                        'child' => [],
                    ],
                    [
                        'name' => 'approval_flow.delete',
                        'display_name' => 'Delete Approval Flow',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'approval_delegation',
                'display_name' => 'Approval Delegation',
                'child' => [
                    [
                        'name' => 'approval_delegation.create',
                        'display_name' => 'Create Approval Delegation',
                        'child' => [],
                    ],
                    [
                        'name' => 'approval_delegation.edit',
                        'display_name' => 'Edit Approval Delegation',
                        'child' => [],
                    ],
                    [
                        'name' => 'approval_delegation.delete',
                        'display_name' => 'Delete Approval Delegation',
                        'child' => [],
                    ],
                    [
                        'name' => 'approval_delegation.export',
                        'display_name' => 'Export Approval Delegation',
                        'child' => [],
                    ],
                    [
                        'name' => 'approval_delegation.manage_all',
                        'display_name' => 'Kelola Semua Delegasi Persetujuan (Perusahaan Aktif)',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'approval_monitoring',
                'display_name' => 'Approval Monitoring',
                'child' => [],
            ],
            [
                'name' => 'approval_audit_trail',
                'display_name' => 'Approval Audit Trail',
                'child' => [
                    [
                        'name' => 'approval_audit_trail.export',
                        'display_name' => 'Export Approval Audit Trail',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'security_log',
                'display_name' => 'Security Log',
                'child' => [
                    [
                        'name' => 'security_log.export',
                        'display_name' => 'Export Security Log',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'audit_log',
                'display_name' => 'Audit Log',
                'child' => [
                    [
                        'name' => 'audit_log.export',
                        'display_name' => 'Export Audit Log',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'mobile_app_release',
                'display_name' => 'Mobile App Release',
                'child' => [],
            ],
            [
                'name' => 'permission',
                'display_name' => 'Permission',
                'child' => [],
            ],
            [
                'name' => 'user',
                'display_name' => 'User',
                'child' => [
                    [
                        'name' => 'user.edit',
                        'display_name' => 'Edit User',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'admin_setting',
                'display_name' => 'Admin Setting',
                'child' => [
                    [
                        'name' => 'admin_setting.edit',
                        'display_name' => 'Edit Admin Setting',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'system_health',
                'display_name' => 'System Health',
                'child' => [
                    [
                        'name' => 'system_health.backup_download',
                        'display_name' => 'Download Backup Archive',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'assistant',
                'display_name' => 'Asisten AI',
                'child' => [
                    [
                        'name' => 'assistant.use',
                        'display_name' => 'Gunakan Asisten AI',
                        'child' => [],
                    ],
                    [
                        'name' => 'assistant.admin',
                        'display_name' => 'Monitoring Asisten AI',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'view_all_branches',
                'display_name' => 'View All Branches (Cross-Branch Admin)',
                'child' => [],
            ],
            [
                'name' => 'vehicle_loan',
                'display_name' => 'Vehicle Loan',
                'child' => [
                    [
                        'name' => 'vehicle_loan.request',
                        'display_name' => 'Request Vehicle Loan',
                        'child' => [],
                    ],
                    [
                        'name' => 'vehicle_loan.pickup',
                        'display_name' => 'Vehicle Loan Pickup',
                        'child' => [],
                    ],
                    [
                        'name' => 'vehicle_loan.return',
                        'display_name' => 'Vehicle Loan Return',
                        'child' => [],
                    ],
                    [
                        'name' => 'vehicle_loan.security',
                        'display_name' => 'Vehicle Loan Security Queue',
                        'child' => [],
                    ],
                    [
                        'name' => 'vehicle_loan.report',
                        'display_name' => 'Vehicle Loan Report',
                        'child' => [],
                    ],
                    [
                        'name' => 'vehicle_loan.master',
                        'display_name' => 'Vehicle Loan Master Data',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'tax_master',
                'display_name' => 'Master Pajak',
                'child' => [
                    [
                        'name' => 'tax_master.create',
                        'display_name' => 'Buat Master Pajak',
                        'child' => [],
                    ],
                    [
                        'name' => 'tax_master.edit',
                        'display_name' => 'Ubah Master Pajak',
                        'child' => [],
                    ],
                    [
                        'name' => 'tax_master.delete',
                        'display_name' => 'Hapus Master Pajak',
                        'child' => [],
                    ],
                    [
                        'name' => 'tax_master.approve_u6',
                        'display_name' => 'Setujui Aturan Pajak (U6)',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'tax_report',
                'display_name' => 'Laporan Pajak',
                'child' => [
                    [
                        'name' => 'tax_report.create',
                        'display_name' => 'Buat Laporan Pajak',
                        'child' => [],
                    ],
                    [
                        'name' => 'tax_report.edit',
                        'display_name' => 'Ubah Laporan Pajak',
                        'child' => [],
                    ],
                    [
                        'name' => 'tax_report.delete',
                        'display_name' => 'Hapus Laporan Pajak',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'coretax_export',
                'display_name' => 'Ekspor Coretax',
                'child' => [
                    [
                        'name' => 'coretax_export.create',
                        'display_name' => 'Buat Ekspor Coretax',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'currency',
                'display_name' => 'Mata Uang',
                'child' => [
                    [
                        'name' => 'currency.edit',
                        'display_name' => 'Ubah Mata Uang',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'exchange_rate',
                'display_name' => 'Kurs',
                'child' => [
                    [
                        'name' => 'exchange_rate.create',
                        'display_name' => 'Buat Kurs',
                        'child' => [],
                    ],
                    [
                        'name' => 'exchange_rate.edit',
                        'display_name' => 'Ubah Kurs',
                        'child' => [],
                    ],
                    [
                        'name' => 'exchange_rate.delete',
                        'display_name' => 'Hapus Kurs',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'fx_revaluation',
                'display_name' => 'Revaluasi Kurs',
                'child' => [
                    [
                        'name' => 'fx_revaluation.create',
                        'display_name' => 'Buat Revaluasi Kurs',
                        'child' => [],
                    ],
                    [
                        'name' => 'fx_revaluation.post',
                        'display_name' => 'Posting Revaluasi Kurs',
                        'child' => [],
                    ],
                    [
                        'name' => 'fx_revaluation.reverse',
                        'display_name' => 'Balik Revaluasi Kurs',
                        'child' => [],
                    ],
                ],
            ],
            [
                'name' => 'bom',
                'display_name' => 'Bill of Materials',
                'child' => [
                    ['name' => 'bom.create', 'display_name' => 'Buat Bill of Materials', 'child' => []],
                    ['name' => 'bom.edit', 'display_name' => 'Ubah Bill of Materials', 'child' => []],
                    ['name' => 'bom.delete', 'display_name' => 'Hapus Bill of Materials', 'child' => []],
                ],
            ],
            [
                'name' => 'production_order',
                'display_name' => 'Perintah Produksi',
                'child' => [
                    ['name' => 'production_order.create', 'display_name' => 'Buat Perintah Produksi', 'child' => []],
                    ['name' => 'production_order.edit', 'display_name' => 'Ubah Perintah Produksi', 'child' => []],
                    ['name' => 'production_order.delete', 'display_name' => 'Hapus Perintah Produksi', 'child' => []],
                    ['name' => 'production_order.release', 'display_name' => 'Rilis Perintah Produksi', 'child' => []],
                    ['name' => 'production_order.approve', 'display_name' => 'Setujui Perintah Produksi', 'child' => []],
                    ['name' => 'production_order.consume', 'display_name' => 'Konsumsi Material Produksi', 'child' => []],
                    ['name' => 'production_order.complete', 'display_name' => 'Selesaikan Perintah Produksi', 'child' => []],
                    ['name' => 'production_order.reverse', 'display_name' => 'Balik Perintah Produksi', 'child' => []],
                ],
            ],
            [
                'name' => 'qc_inspection',
                'display_name' => 'Inspeksi Mutu (QC)',
                'child' => [
                    ['name' => 'qc_inspection.create', 'display_name' => 'Buat Inspeksi Mutu', 'child' => []],
                    ['name' => 'qc_inspection.edit', 'display_name' => 'Ubah Inspeksi Mutu', 'child' => []],
                    ['name' => 'qc_inspection.delete', 'display_name' => 'Hapus Inspeksi Mutu', 'child' => []],
                ],
            ],
            [
                'name' => 'qc_lot_disposition',
                'display_name' => 'Disposisi Status Lot Inspeksi Mutu',
                'child' => [],
            ],
            [
                'name' => 'mrp_run',
                'display_name' => 'Perencanaan Kebutuhan Material (MRP)',
                'child' => [
                    ['name' => 'mrp_run.create', 'display_name' => 'Buat MRP Run', 'child' => []],
                    ['name' => 'mrp_run.generate', 'display_name' => 'Hasilkan Rekomendasi MRP', 'child' => []],
                ],
            ],
            [
                'name' => 'production_cost_variance_report',
                'display_name' => 'Production Cost Variance Report',
                'child' => [],
            ],
            [
                'name' => 'subcontract_order',
                'display_name' => 'Pesanan Subkontrak',
                'child' => [
                    ['name' => 'subcontract_order.create', 'display_name' => 'Buat Pesanan Subkontrak', 'child' => []],
                    ['name' => 'subcontract_order.edit', 'display_name' => 'Ubah Pesanan Subkontrak', 'child' => []],
                    ['name' => 'subcontract_order.delete', 'display_name' => 'Hapus Pesanan Subkontrak', 'child' => []],
                ],
            ],
            [
                'name' => 'subcontract_component_issue',
                'display_name' => 'Pengeluaran Komponen Subkontrak',
                'child' => [],
            ],
            [
                'name' => 'subcontract_goods_receipt',
                'display_name' => 'Penerimaan Barang Jadi Subkontrak',
                'child' => [],
            ],
            [
                'name' => 'manufacturing_crp_report',
                'display_name' => 'Capacity Requirements Planning (CRP)',
                'child' => [],
            ],
            [
                'name' => 'work_center',
                'display_name' => 'Work Center',
                'child' => [
                    ['name' => 'work_center.create', 'display_name' => 'Buat Work Center', 'child' => []],
                    ['name' => 'work_center.edit', 'display_name' => 'Ubah Work Center', 'child' => []],
                    ['name' => 'work_center.delete', 'display_name' => 'Hapus Work Center', 'child' => []],
                ],
            ],
            [
                'name' => 'bom_routing',
                'display_name' => 'Routing BOM',
                'child' => [
                    ['name' => 'bom_routing.create', 'display_name' => 'Buat Routing BOM', 'child' => []],
                    ['name' => 'bom_routing.edit', 'display_name' => 'Ubah Routing BOM', 'child' => []],
                    ['name' => 'bom_routing.delete', 'display_name' => 'Hapus Routing BOM', 'child' => []],
                ],
            ],
            [
                'name' => 'payment_gateway_config',
                'display_name' => 'Konfigurasi Payment Gateway',
                'child' => [
                    ['name' => 'payment_gateway_config.create', 'display_name' => 'Buat Konfigurasi Payment Gateway', 'child' => []],
                    ['name' => 'payment_gateway_config.edit', 'display_name' => 'Ubah Konfigurasi Payment Gateway', 'child' => []],
                    ['name' => 'payment_gateway_config.delete', 'display_name' => 'Hapus Konfigurasi Payment Gateway', 'child' => []],
                ],
            ],
            [
                'name' => 'payment_intent',
                'display_name' => 'Pembayaran Online (Payment Intent)',
                'child' => [
                    ['name' => 'payment_intent.create', 'display_name' => 'Terbitkan Instruksi Pembayaran Online', 'child' => []],
                    ['name' => 'payment_intent.cancel', 'display_name' => 'Batalkan Instruksi Pembayaran Online', 'child' => []],
                    ['name' => 'payment_intent.inquire', 'display_name' => 'Cek Status Pembayaran Online', 'child' => []],
                    ['name' => 'payment_intent.replay', 'display_name' => 'Replay Pelunasan Pembayaran Online', 'child' => []],
                ],
            ],
            [
                'name' => 'pos',
                'display_name' => 'POS Ritel',
                'child' => [
                    ['name' => 'pos.operate', 'display_name' => 'Operasikan Kasir POS', 'child' => []],
                    ['name' => 'pos.terminal.view', 'display_name' => 'Lihat Terminal POS', 'child' => []],
                    ['name' => 'pos.terminal.manage', 'display_name' => 'Kelola Terminal POS', 'child' => []],
                    ['name' => 'pos.shift.view', 'display_name' => 'Lihat Shift POS', 'child' => []],
                    ['name' => 'pos.shift.approve_variance', 'display_name' => 'Setujui Selisih Kas Shift POS', 'child' => []],
                    ['name' => 'pos.order.view', 'display_name' => 'Lihat Pesanan POS', 'child' => []],
                    ['name' => 'pos.order.approve_void_refund', 'display_name' => 'Setujui Void & Refund Pesanan POS', 'child' => []],
                    ['name' => 'pos.stock_variance.view', 'display_name' => 'Lihat Selisih Stok POS', 'child' => []],
                    ['name' => 'pos.stock_variance.reconcile', 'display_name' => 'Rekonsiliasi Selisih Stok POS', 'child' => []],
                ],
            ],
            [
                'name' => 'crm_lead',
                'display_name' => 'CRM Lead',
                'child' => [
                    ['name' => 'crm_lead.create', 'display_name' => 'Create CRM Lead', 'child' => []],
                    ['name' => 'crm_lead.edit', 'display_name' => 'Edit CRM Lead', 'child' => []],
                    ['name' => 'crm_lead.delete', 'display_name' => 'Delete CRM Lead', 'child' => []],
                    ['name' => 'crm_lead.convert', 'display_name' => 'Convert CRM Lead', 'child' => []],
                ],
            ],
            [
                'name' => 'crm_opportunity',
                'display_name' => 'CRM Opportunity',
                'child' => [
                    ['name' => 'crm_opportunity.create', 'display_name' => 'Create CRM Opportunity', 'child' => []],
                    ['name' => 'crm_opportunity.edit', 'display_name' => 'Edit CRM Opportunity', 'child' => []],
                    ['name' => 'crm_opportunity.delete', 'display_name' => 'Delete CRM Opportunity', 'child' => []],
                    ['name' => 'crm_opportunity.convert', 'display_name' => 'Convert CRM Opportunity', 'child' => []],
                ],
            ],
            [
                'name' => 'crm_activity',
                'display_name' => 'CRM Activity',
                'child' => [
                    ['name' => 'crm_activity.create', 'display_name' => 'Create CRM Activity', 'child' => []],
                    ['name' => 'crm_activity.edit', 'display_name' => 'Edit CRM Activity', 'child' => []],
                    ['name' => 'crm_activity.delete', 'display_name' => 'Delete CRM Activity', 'child' => []],
                ],
            ],
            [
                'name' => 'omnichannel_inbox',
                'display_name' => 'Omnichannel Inbox',
                'child' => [
                    ['name' => 'omnichannel_inbox.create', 'display_name' => 'Create Omnichannel Inbox', 'child' => []],
                    ['name' => 'omnichannel_inbox.edit', 'display_name' => 'Edit Omnichannel Inbox', 'child' => []],
                    ['name' => 'omnichannel_inbox.delete', 'display_name' => 'Delete Omnichannel Inbox', 'child' => []],
                ],
            ],
            [
                'name' => 'field_sales_visit',
                'display_name' => 'Field Sales Visit',
                'child' => [
                    ['name' => 'field_sales_visit.create', 'display_name' => 'Create Field Sales Visit', 'child' => []],
                    ['name' => 'field_sales_visit.edit', 'display_name' => 'Edit Field Sales Visit', 'child' => []],
                    ['name' => 'field_sales_visit.delete', 'display_name' => 'Delete Field Sales Visit', 'child' => []],
                ],
            ],
            [
                'name' => 'hr_attendance',
                'display_name' => 'HR Attendance',
                'child' => [
                    ['name' => 'hr_attendance.create', 'display_name' => 'Create HR Attendance', 'child' => []],
                    ['name' => 'hr_attendance.edit', 'display_name' => 'Edit HR Attendance', 'child' => []],
                    ['name' => 'hr_attendance.delete', 'display_name' => 'Delete HR Attendance', 'child' => []],
                    ['name' => 'hr_attendance.export', 'display_name' => 'Export HR Attendance', 'child' => []],
                ],
            ],
            [
                'name' => 'biometric_device',
                'display_name' => 'Biometric Device',
                'child' => [
                    ['name' => 'biometric_device.create', 'display_name' => 'Create Biometric Device', 'child' => []],
                    ['name' => 'biometric_device.edit', 'display_name' => 'Edit Biometric Device', 'child' => []],
                    ['name' => 'biometric_device.delete', 'display_name' => 'Delete Biometric Device', 'child' => []],
                    ['name' => 'biometric_log', 'display_name' => 'View Biometric Attendance Logs', 'child' => []],
                ],
            ],
            [
                'name' => 'custom_field',
                'display_name' => 'Custom Field',
                'child' => [
                    ['name' => 'custom_field.definition.create', 'display_name' => 'Create Custom Field Definition', 'child' => []],
                    ['name' => 'custom_field.definition.edit', 'display_name' => 'Edit Custom Field Definition', 'child' => []],
                    ['name' => 'custom_field.definition.delete', 'display_name' => 'Delete Custom Field Definition', 'child' => []],
                    ['name' => 'custom_field.value.view', 'display_name' => 'View Custom Field Values', 'child' => []],
                    ['name' => 'custom_field.value.edit', 'display_name' => 'Edit Custom Field Values', 'child' => []],
                ],
            ],
            [
                'name' => 'hr_leave',
                'display_name' => 'HR Leave',
                'child' => [
                    ['name' => 'hr_leave.create', 'display_name' => 'Create HR Leave', 'child' => []],
                    ['name' => 'hr_leave.edit', 'display_name' => 'Edit HR Leave', 'child' => []],
                    ['name' => 'hr_leave.delete', 'display_name' => 'Delete HR Leave', 'child' => []],
                    ['name' => 'hr_leave.approve', 'display_name' => 'Approve HR Leave', 'child' => []],
                ],
            ],
            [
                'name' => 'hr_overtime',
                'display_name' => 'HR Overtime',
                'child' => [
                    ['name' => 'hr_overtime.create', 'display_name' => 'Create HR Overtime', 'child' => []],
                    ['name' => 'hr_overtime.edit', 'display_name' => 'Edit HR Overtime', 'child' => []],
                    ['name' => 'hr_overtime.delete', 'display_name' => 'Delete HR Overtime', 'child' => []],
                    ['name' => 'hr_overtime.approve', 'display_name' => 'Approve HR Overtime', 'child' => []],
                ],
            ],
            [
                'name' => 'shift_schedule',
                'display_name' => 'Shift Schedule',
                'child' => [
                    ['name' => 'shift_schedule.pattern.create', 'display_name' => 'Create Shift Pattern', 'child' => []],
                    ['name' => 'shift_schedule.pattern.edit', 'display_name' => 'Edit Shift Pattern', 'child' => []],
                    ['name' => 'shift_schedule.pattern.delete', 'display_name' => 'Delete Shift Pattern', 'child' => []],
                    ['name' => 'shift_schedule.rotation.create', 'display_name' => 'Create Shift Rotation', 'child' => []],
                    ['name' => 'shift_schedule.rotation.edit', 'display_name' => 'Edit Shift Rotation', 'child' => []],
                    ['name' => 'shift_schedule.rotation.delete', 'display_name' => 'Delete Shift Rotation', 'child' => []],
                    ['name' => 'shift_schedule.swap.create', 'display_name' => 'Create Shift Swap', 'child' => []],
                    ['name' => 'shift_schedule.swap.edit', 'display_name' => 'Edit Shift Swap', 'child' => []],
                    ['name' => 'shift_schedule.swap.delete', 'display_name' => 'Delete Shift Swap', 'child' => []],
                ],
            ],
            [
                'name' => 'hr_payroll',
                'display_name' => 'HR Payroll',
                'child' => [
                    ['name' => 'hr_payroll.create', 'display_name' => 'Create HR Payroll', 'child' => []],
                    ['name' => 'hr_payroll.edit', 'display_name' => 'Edit HR Payroll', 'child' => []],
                    ['name' => 'hr_payroll.delete', 'display_name' => 'Delete HR Payroll', 'child' => []],
                    ['name' => 'hr_payroll.approve', 'display_name' => 'Approve HR Payroll', 'child' => []],
                    ['name' => 'hr_payroll.post', 'display_name' => 'Post HR Payroll', 'child' => []],
                    ['name' => 'hr_payroll.pay', 'display_name' => 'Pay HR Payroll', 'child' => []],
                    ['name' => 'hr_payroll.reverse', 'display_name' => 'Reverse HR Payroll', 'child' => []],
                    ['name' => 'hr_payroll.export', 'display_name' => 'Export HR Payroll', 'child' => []],
                    ['name' => 'hr_payroll.view_sensitive', 'display_name' => 'View Sensitive HR Payroll Data', 'child' => []],
                    ['name' => 'hr_payroll.export_coretax', 'display_name' => 'Export HR Payroll Coretax', 'child' => []],
                    ['name' => 'hr_payroll.calculate', 'display_name' => 'Calculate HR Payroll Run', 'child' => []],
                    ['name' => 'hr_payroll.submit', 'display_name' => 'Submit HR Payroll Run', 'child' => []],
                    ['name' => 'hr_payroll.export_bank', 'display_name' => 'Export HR Payroll Bank Transfer', 'child' => []],
                ],
            ],
            [
                'name' => 'recruitment',
                'display_name' => 'Recruitment',
                'child' => [
                    ['name' => 'recruitment.vacancy.create', 'display_name' => 'Create Recruitment Vacancy', 'child' => []],
                    ['name' => 'recruitment.vacancy.edit', 'display_name' => 'Edit Recruitment Vacancy', 'child' => []],
                    ['name' => 'recruitment.vacancy.delete', 'display_name' => 'Delete Recruitment Vacancy', 'child' => []],
                    ['name' => 'recruitment.applicant.create', 'display_name' => 'Create Recruitment Applicant', 'child' => []],
                    ['name' => 'recruitment.applicant.edit', 'display_name' => 'Edit Recruitment Applicant', 'child' => []],
                    ['name' => 'recruitment.applicant.delete', 'display_name' => 'Delete Recruitment Applicant', 'child' => []],
                    ['name' => 'recruitment.offer.create', 'display_name' => 'Create Recruitment Offer', 'child' => []],
                    ['name' => 'recruitment.offer.edit', 'display_name' => 'Edit Recruitment Offer', 'child' => []],
                    ['name' => 'recruitment.offer.delete', 'display_name' => 'Delete Recruitment Offer', 'child' => []],
                ],
            ],
            [
                'name' => 'cash_advance',
                'display_name' => 'Uang Muka Karyawan',
                'child' => [
                    ['name' => 'cash_advance.create', 'display_name' => 'Buat Uang Muka', 'child' => []],
                    ['name' => 'cash_advance.edit', 'display_name' => 'Ubah Uang Muka', 'child' => []],
                    ['name' => 'cash_advance.delete', 'display_name' => 'Hapus Uang Muka', 'child' => []],
                    ['name' => 'cash_advance.disburse', 'display_name' => 'Cairkan Uang Muka', 'child' => []],
                    ['name' => 'cash_advance.settle', 'display_name' => 'Selesaikan Uang Muka', 'child' => []],
                    ['name' => 'cash_advance.cancel', 'display_name' => 'Batalkan Uang Muka', 'child' => []],
                ],
            ],
            [
                'name' => 'expense_claim',
                'display_name' => 'Klaim Beban',
                'child' => [
                    ['name' => 'expense_claim.create', 'display_name' => 'Buat Klaim Beban', 'child' => []],
                    ['name' => 'expense_claim.edit', 'display_name' => 'Ubah Klaim Beban', 'child' => []],
                    ['name' => 'expense_claim.delete', 'display_name' => 'Hapus Klaim Beban', 'child' => []],
                    ['name' => 'expense_claim.post', 'display_name' => 'Posting Klaim Beban', 'child' => []],
                    ['name' => 'expense_claim.pay', 'display_name' => 'Bayar Klaim Beban', 'child' => []],
                    ['name' => 'expense_claim.cancel', 'display_name' => 'Batalkan Klaim Beban', 'child' => []],
                ],
            ],
            [
                'name' => 'project',
                'display_name' => 'Proyek',
                'child' => [
                    ['name' => 'project.create', 'display_name' => 'Buat Proyek', 'child' => []],
                    ['name' => 'project.edit', 'display_name' => 'Ubah Proyek', 'child' => []],
                    ['name' => 'project.delete', 'display_name' => 'Hapus Proyek', 'child' => []],
                    ['name' => 'project.bill', 'display_name' => 'Tagih Proyek', 'child' => []],
                    ['name' => 'project.recognize_revenue', 'display_name' => 'Akui Pendapatan Proyek', 'child' => []],
                ],
            ],
            [
                'name' => 'project_timesheet',
                'display_name' => 'Timesheet Proyek',
                'child' => [
                    ['name' => 'project_timesheet.create', 'display_name' => 'Buat Timesheet Proyek', 'child' => []],
                    ['name' => 'project_timesheet.edit', 'display_name' => 'Ubah Timesheet Proyek', 'child' => []],
                    ['name' => 'project_timesheet.delete', 'display_name' => 'Hapus Timesheet Proyek', 'child' => []],
                    ['name' => 'project_timesheet.approve', 'display_name' => 'Setujui Timesheet Proyek', 'child' => []],
                ],
            ],
            [
                'name' => 'project_profitability_report',
                'display_name' => 'Laporan Profitabilitas Proyek',
                'child' => [],
            ],
            [
                'name' => 'subscription',
                'display_name' => 'Langganan Pelanggan',
                'child' => [
                    ['name' => 'subscription.create', 'display_name' => 'Buat Langganan', 'child' => []],
                    ['name' => 'subscription.edit', 'display_name' => 'Ubah Langganan', 'child' => []],
                    ['name' => 'subscription.delete', 'display_name' => 'Hapus Langganan', 'child' => []],
                    ['name' => 'subscription.manage_lifecycle', 'display_name' => 'Kelola Siklus Langganan', 'child' => []],
                    ['name' => 'subscription.run_billing', 'display_name' => 'Jalankan Penagihan Langganan', 'child' => []],
                ],
            ],
            [
                'name' => 'subscription_plan',
                'display_name' => 'Paket Langganan',
                'child' => [
                    ['name' => 'subscription_plan.create', 'display_name' => 'Buat Paket Langganan', 'child' => []],
                    ['name' => 'subscription_plan.edit', 'display_name' => 'Ubah Paket Langganan', 'child' => []],
                    ['name' => 'subscription_plan.delete', 'display_name' => 'Hapus Paket Langganan', 'child' => []],
                ],
            ],
            [
                'name' => 'company',
                'display_name' => 'Perusahaan',
                'child' => [
                    ['name' => 'company.create', 'display_name' => 'Buat Perusahaan', 'child' => []],
                    ['name' => 'company.edit', 'display_name' => 'Ubah Perusahaan', 'child' => []],
                    ['name' => 'company.delete', 'display_name' => 'Hapus Perusahaan', 'child' => []],
                ],
            ],
            [
                'name' => 'view_all_companies',
                'display_name' => 'Lihat Semua Perusahaan (Admin Lintas Perusahaan)',
                'child' => [],
            ],
            [
                'name' => 'intercompany_transaction',
                'display_name' => 'Transaksi Antar Perusahaan',
                'child' => [
                    ['name' => 'intercompany_transaction.create', 'display_name' => 'Buat Transaksi Antar Perusahaan', 'child' => []],
                    ['name' => 'intercompany_transaction.edit', 'display_name' => 'Ubah Transaksi Antar Perusahaan', 'child' => []],
                    ['name' => 'intercompany_transaction.delete', 'display_name' => 'Hapus Transaksi Antar Perusahaan', 'child' => []],
                    ['name' => 'intercompany_transaction.approve', 'display_name' => 'Setujui Transaksi Antar Perusahaan', 'child' => []],
                    ['name' => 'intercompany_transaction.post', 'display_name' => 'Posting Transaksi Antar Perusahaan', 'child' => []],
                    ['name' => 'intercompany_transaction.reverse', 'display_name' => 'Balik Transaksi Antar Perusahaan', 'child' => []],
                ],
            ],
            [
                'name' => 'consolidation_report',
                'display_name' => 'Laporan Konsolidasi',
                'child' => [
                    ['name' => 'consolidation_report.run', 'display_name' => 'Jalankan Laporan Konsolidasi', 'child' => []],
                ],
            ],
            [
                'name' => 'business_health_check',
                'display_name' => 'Business Health Check',
                'child' => [
                    ['name' => 'business_health_check.view', 'display_name' => 'Lihat Business Health Check', 'child' => []],
                    ['name' => 'business_health_check.create', 'display_name' => 'Buat Business Health Check', 'child' => []],
                    ['name' => 'business_health_check.export', 'display_name' => 'Ekspor PDF Business Health Check', 'child' => []],
                ],
            ],
            [
                'name' => 'api_key',
                'display_name' => 'API Key',
                'child' => [
                    ['name' => 'api_key.create', 'display_name' => 'Buat API Key', 'child' => []],
                    ['name' => 'api_key.edit', 'display_name' => 'Ubah API Key', 'child' => []],
                    ['name' => 'api_key.delete', 'display_name' => 'Hapus API Key', 'child' => []],
                    ['name' => 'api_key.rotate', 'display_name' => 'Rotasi API Key', 'child' => []],
                    ['name' => 'api_key.revoke', 'display_name' => 'Cabut API Key', 'child' => []],
                ],
            ],
            [
                'name' => 'webhook',
                'display_name' => 'Webhook',
                'child' => [
                    ['name' => 'webhook.create', 'display_name' => 'Buat Webhook', 'child' => []],
                    ['name' => 'webhook.edit', 'display_name' => 'Ubah Webhook', 'child' => []],
                    ['name' => 'webhook.delete', 'display_name' => 'Hapus Webhook', 'child' => []],
                    ['name' => 'webhook.rotate', 'display_name' => 'Rotasi Secret Webhook', 'child' => []],
                    ['name' => 'webhook.replay', 'display_name' => 'Kirim Ulang Pengiriman Webhook', 'child' => []],
                    ['name' => 'webhook.test', 'display_name' => 'Uji Webhook', 'child' => []],
                ],
            ],
            [
                'name' => 'ess',
                'display_name' => 'Employee Self Service',
                'child' => [],
            ],
        ];

        // Drop-in permissions: database/seeders/permissions/*.php (same structure as above).
        $permissions = [...$permissions, ...$this->modularDefinitions($this->modularPermissionsPath())];
        $this->assertUniqueNames($permissions, 'permission');
        $this->createPermissions($permissions);
    }

    protected function modularPermissionsPath(): string
    {
        return __DIR__ . '/permissions';
    }

    private function createPermissions(array $items, ?Permission $parent = null): array
    {
        $permissions = [];

        foreach ($items as $item) {
            $newParent = Permission::updateOrCreate([
                'name' => $item['name'],
            ], [
                'display_name' => $item['display_name'],
                'parent_id' => $parent?->id,
            ]);

            array_push($permissions, $newParent->id);
            $permissions = array_merge($permissions, $this->createPermissions($item['child'], $newParent));
        }

        return $permissions;
    }
}
