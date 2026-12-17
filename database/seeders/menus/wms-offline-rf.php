<?php

return [
    [
        'name' => 'wms_rf_scanner',
        'display_name' => 'RF Scanner',
        'permissions' => [
            'warehouse_pick_wave',
            'warehouse_pick_wave.confirm_pick',
            'warehouse_location',
            'warehouse_putaway_rule',
            'goods_receipt',
            'product_lot',
            'stock_monitor',
        ],
        'icon' => 'ScanBarcode',
        'url' => 'wms/rf-scanner',
        'child' => [],
    ],
];
