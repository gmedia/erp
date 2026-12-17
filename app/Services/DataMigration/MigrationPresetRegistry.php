<?php

namespace App\Services\DataMigration;

/**
 * Katalog preset mapping kolom cutover migrasi data (T7A-PR2, #1588).
 *
 * Menyediakan 4 sumber spreadsheet (Accurate Online/Accurate 5, Mekari Jurnal, Odoo 16-18,
 * dan template Excel/CSV standar) serta 8 entity cutover Track 7A. Setiap entity memiliki
 * skema field target kanonik (tipe string/date/decimal/currency/boolean/code) dan kamus
 * alias header Indonesia/Inggris. `autoMapHeaders()` deterministik: urutan field mengikuti
 * skema, header pertama yang cocok menang, header lain dilaporkan sebagai unmapped.
 */
final class MigrationPresetRegistry
{
    public const SOURCE_ACCURATE = 'accurate';

    public const SOURCE_JURNAL = 'jurnal';

    public const SOURCE_ODOO = 'odoo';

    public const SOURCE_EXCEL_STANDARD = 'excel_standard';

    /**
     * @var list<string>
     */
    public const SOURCE_SYSTEMS = [
        self::SOURCE_ACCURATE,
        self::SOURCE_JURNAL,
        self::SOURCE_ODOO,
        self::SOURCE_EXCEL_STANDARD,
    ];

    public const ENTITY_CUSTOMERS = 'customers';

    public const ENTITY_SUPPLIERS = 'suppliers';

    public const ENTITY_PRODUCTS = 'products';

    public const ENTITY_GL_OPENING_BALANCES = 'gl_opening_balances';

    public const ENTITY_OPEN_AR_INVOICES = 'open_ar_invoices';

    public const ENTITY_OPEN_AP_BILLS = 'open_ap_bills';

    public const ENTITY_OPENING_INVENTORY = 'opening_inventory';

    public const ENTITY_FIXED_ASSETS = 'fixed_assets';

    /**
     * @var list<string>
     */
    public const ENTITY_TYPES = [
        self::ENTITY_CUSTOMERS,
        self::ENTITY_SUPPLIERS,
        self::ENTITY_PRODUCTS,
        self::ENTITY_GL_OPENING_BALANCES,
        self::ENTITY_OPEN_AR_INVOICES,
        self::ENTITY_OPEN_AP_BILLS,
        self::ENTITY_OPENING_INVENTORY,
        self::ENTITY_FIXED_ASSETS,
    ];

    /**
     * @var array<string, array{label: string, description: string}>
     */
    private const SOURCE_SYSTEM_DEFINITIONS = [
        self::SOURCE_ACCURATE => [
            'label' => 'Accurate Online / Accurate 5',
            'description' => 'Export master, saldo awal, dan dokumen terbuka Accurate.',
        ],
        self::SOURCE_JURNAL => [
            'label' => 'Mekari Jurnal',
            'description' => 'Export kontak, akun, dan saldo awal Mekari Jurnal.',
        ],
        self::SOURCE_ODOO => [
            'label' => 'Odoo 16-18',
            'description' => 'Export standar Odoo untuk partner, produk, akun, dan persediaan.',
        ],
        self::SOURCE_EXCEL_STANDARD => [
            'label' => 'Standard Excel / CSV',
            'description' => 'Template kolom kanonik untuk spreadsheet buatan sendiri.',
        ],
    ];

    /**
     * @var array<string, string>
     */
    private const ENTITY_LABELS = [
        self::ENTITY_CUSTOMERS => 'Master Customers',
        self::ENTITY_SUPPLIERS => 'Master Suppliers',
        self::ENTITY_PRODUCTS => 'Master Products',
        self::ENTITY_GL_OPENING_BALANCES => 'GL Opening Balances',
        self::ENTITY_OPEN_AR_INVOICES => 'Open AR Invoices',
        self::ENTITY_OPEN_AP_BILLS => 'Open AP Bills',
        self::ENTITY_OPENING_INVENTORY => 'Opening Inventory',
        self::ENTITY_FIXED_ASSETS => 'Fixed Assets',
    ];

    /**
     * @var array<string, list<array{field: string, type: string, required: bool, label: string}>>
     */
    private const SCHEMAS = [
        self::ENTITY_CUSTOMERS => [
            ['field' => 'customer_code', 'type' => 'code', 'required' => true, 'label' => 'Customer Code'],
            ['field' => 'name', 'type' => 'string', 'required' => true, 'label' => 'Customer Name'],
            ['field' => 'email', 'type' => 'string', 'required' => false, 'label' => 'Email'],
            ['field' => 'phone', 'type' => 'string', 'required' => false, 'label' => 'Phone'],
            ['field' => 'address', 'type' => 'string', 'required' => false, 'label' => 'Address'],
            ['field' => 'city', 'type' => 'string', 'required' => false, 'label' => 'City'],
            ['field' => 'tax_id', 'type' => 'string', 'required' => false, 'label' => 'Tax ID'],
            ['field' => 'branch_code', 'type' => 'code', 'required' => false, 'label' => 'Branch Code'],
            ['field' => 'credit_limit', 'type' => 'decimal', 'required' => false, 'label' => 'Credit Limit'],
            ['field' => 'is_active', 'type' => 'boolean', 'required' => false, 'label' => 'Active'],
        ],
        self::ENTITY_SUPPLIERS => [
            ['field' => 'supplier_code', 'type' => 'code', 'required' => true, 'label' => 'Supplier Code'],
            ['field' => 'name', 'type' => 'string', 'required' => true, 'label' => 'Supplier Name'],
            ['field' => 'email', 'type' => 'string', 'required' => false, 'label' => 'Email'],
            ['field' => 'phone', 'type' => 'string', 'required' => false, 'label' => 'Phone'],
            ['field' => 'address', 'type' => 'string', 'required' => false, 'label' => 'Address'],
            ['field' => 'city', 'type' => 'string', 'required' => false, 'label' => 'City'],
            ['field' => 'tax_id', 'type' => 'string', 'required' => false, 'label' => 'Tax ID'],
            ['field' => 'branch_code', 'type' => 'code', 'required' => false, 'label' => 'Branch Code'],
            ['field' => 'is_active', 'type' => 'boolean', 'required' => false, 'label' => 'Active'],
        ],
        self::ENTITY_PRODUCTS => [
            ['field' => 'product_code', 'type' => 'code', 'required' => true, 'label' => 'Product Code'],
            ['field' => 'name', 'type' => 'string', 'required' => true, 'label' => 'Product Name'],
            ['field' => 'category_name', 'type' => 'string', 'required' => false, 'label' => 'Category'],
            ['field' => 'unit_name', 'type' => 'string', 'required' => false, 'label' => 'Unit'],
            ['field' => 'barcode', 'type' => 'string', 'required' => false, 'label' => 'Barcode'],
            ['field' => 'cost_price', 'type' => 'decimal', 'required' => false, 'label' => 'Cost Price'],
            ['field' => 'selling_price', 'type' => 'decimal', 'required' => false, 'label' => 'Selling Price'],
            ['field' => 'tax_rate', 'type' => 'decimal', 'required' => false, 'label' => 'Tax Rate'],
            ['field' => 'is_active', 'type' => 'boolean', 'required' => false, 'label' => 'Active'],
            ['field' => 'branch_code', 'type' => 'code', 'required' => false, 'label' => 'Branch Code'],
        ],
        self::ENTITY_GL_OPENING_BALANCES => [
            ['field' => 'account_code', 'type' => 'code', 'required' => true, 'label' => 'Account Code'],
            ['field' => 'account_name', 'type' => 'string', 'required' => false, 'label' => 'Account Name'],
            ['field' => 'debit', 'type' => 'decimal', 'required' => true, 'label' => 'Debit'],
            ['field' => 'credit', 'type' => 'decimal', 'required' => true, 'label' => 'Credit'],
            ['field' => 'balance', 'type' => 'decimal', 'required' => false, 'label' => 'Balance'],
            ['field' => 'branch_code', 'type' => 'code', 'required' => false, 'label' => 'Branch Code'],
            ['field' => 'currency_code', 'type' => 'currency', 'required' => false, 'label' => 'Currency'],
            ['field' => 'opening_date', 'type' => 'date', 'required' => false, 'label' => 'Opening Date'],
        ],
        self::ENTITY_OPEN_AR_INVOICES => [
            ['field' => 'invoice_number', 'type' => 'code', 'required' => true, 'label' => 'Invoice Number'],
            ['field' => 'customer_code', 'type' => 'code', 'required' => true, 'label' => 'Customer Code'],
            ['field' => 'customer_name', 'type' => 'string', 'required' => false, 'label' => 'Customer Name'],
            ['field' => 'invoice_date', 'type' => 'date', 'required' => true, 'label' => 'Invoice Date'],
            ['field' => 'due_date', 'type' => 'date', 'required' => true, 'label' => 'Due Date'],
            ['field' => 'total_amount', 'type' => 'decimal', 'required' => true, 'label' => 'Total Amount'],
            ['field' => 'outstanding_amount', 'type' => 'decimal', 'required' => false, 'label' => 'Outstanding Amount'],
            ['field' => 'paid_amount', 'type' => 'decimal', 'required' => false, 'label' => 'Paid Amount'],
            ['field' => 'currency_code', 'type' => 'currency', 'required' => false, 'label' => 'Currency'],
            ['field' => 'branch_code', 'type' => 'code', 'required' => false, 'label' => 'Branch Code'],
            ['field' => 'description', 'type' => 'string', 'required' => false, 'label' => 'Description'],
            ['field' => 'tax_invoice_number', 'type' => 'string', 'required' => false, 'label' => 'Tax Invoice Number'],
            ['field' => 'exchange_rate', 'type' => 'decimal', 'required' => false, 'label' => 'Exchange Rate'],
        ],
        self::ENTITY_OPEN_AP_BILLS => [
            ['field' => 'bill_number', 'type' => 'code', 'required' => true, 'label' => 'Bill Number'],
            ['field' => 'supplier_code', 'type' => 'code', 'required' => true, 'label' => 'Supplier Code'],
            ['field' => 'supplier_name', 'type' => 'string', 'required' => false, 'label' => 'Supplier Name'],
            ['field' => 'bill_date', 'type' => 'date', 'required' => true, 'label' => 'Bill Date'],
            ['field' => 'due_date', 'type' => 'date', 'required' => true, 'label' => 'Due Date'],
            ['field' => 'total_amount', 'type' => 'decimal', 'required' => true, 'label' => 'Total Amount'],
            ['field' => 'outstanding_amount', 'type' => 'decimal', 'required' => false, 'label' => 'Outstanding Amount'],
            ['field' => 'paid_amount', 'type' => 'decimal', 'required' => false, 'label' => 'Paid Amount'],
            ['field' => 'currency_code', 'type' => 'currency', 'required' => false, 'label' => 'Currency'],
            ['field' => 'branch_code', 'type' => 'code', 'required' => false, 'label' => 'Branch Code'],
            ['field' => 'description', 'type' => 'string', 'required' => false, 'label' => 'Description'],
            ['field' => 'tax_invoice_number', 'type' => 'string', 'required' => false, 'label' => 'Tax Invoice Number'],
        ],
        self::ENTITY_OPENING_INVENTORY => [
            ['field' => 'product_code', 'type' => 'code', 'required' => true, 'label' => 'Product Code'],
            ['field' => 'warehouse_code', 'type' => 'code', 'required' => true, 'label' => 'Warehouse Code'],
            ['field' => 'bin_code', 'type' => 'code', 'required' => false, 'label' => 'Bin Code'],
            ['field' => 'lot_number', 'type' => 'string', 'required' => false, 'label' => 'Lot Number'],
            ['field' => 'serial_number', 'type' => 'string', 'required' => false, 'label' => 'Serial Number'],
            ['field' => 'quantity', 'type' => 'decimal', 'required' => true, 'label' => 'Quantity'],
            ['field' => 'unit_cost', 'type' => 'decimal', 'required' => true, 'label' => 'Unit Cost'],
            ['field' => 'total_cost', 'type' => 'decimal', 'required' => false, 'label' => 'Total Cost'],
            ['field' => 'unit_name', 'type' => 'string', 'required' => false, 'label' => 'Unit'],
            ['field' => 'branch_code', 'type' => 'code', 'required' => false, 'label' => 'Branch Code'],
            ['field' => 'expiry_date', 'type' => 'date', 'required' => false, 'label' => 'Expiry Date'],
            ['field' => 'currency_code', 'type' => 'currency', 'required' => false, 'label' => 'Currency'],
        ],
        self::ENTITY_FIXED_ASSETS => [
            ['field' => 'asset_code', 'type' => 'code', 'required' => true, 'label' => 'Asset Code'],
            ['field' => 'name', 'type' => 'string', 'required' => true, 'label' => 'Asset Name'],
            ['field' => 'category_name', 'type' => 'string', 'required' => false, 'label' => 'Asset Category'],
            ['field' => 'acquisition_date', 'type' => 'date', 'required' => true, 'label' => 'Acquisition Date'],
            ['field' => 'acquisition_cost', 'type' => 'decimal', 'required' => true, 'label' => 'Acquisition Cost'],
            ['field' => 'accumulated_depreciation', 'type' => 'decimal', 'required' => false, 'label' => 'Accumulated Depreciation'],
            ['field' => 'useful_life_months', 'type' => 'decimal', 'required' => false, 'label' => 'Useful Life (Months)'],
            ['field' => 'salvage_value', 'type' => 'decimal', 'required' => false, 'label' => 'Salvage Value'],
            ['field' => 'branch_code', 'type' => 'code', 'required' => false, 'label' => 'Branch Code'],
            ['field' => 'location', 'type' => 'string', 'required' => false, 'label' => 'Location'],
            ['field' => 'status', 'type' => 'string', 'required' => false, 'label' => 'Status'],
        ],
    ];

    /**
     * Alias umum Indonesia/Inggris per entity. Preferensi spesifik sumber ditambahkan lebih dulu.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const COMMON_ALIASES = [
        self::ENTITY_CUSTOMERS => [
            'customer_code' => ['Kode Pelanggan', 'Kode Customer', 'ID Pelanggan', 'Customer Code', 'Customer ID', 'No Pelanggan', 'Kode Kontak', 'Kode Partner', 'Ref', 'External ID'],
            'name' => ['Nama Pelanggan', 'Nama Customer', 'Nama Kontak', 'Customer Name', 'Name', 'Nama', 'Display Name'],
            'email' => ['Email', 'E-mail', 'Alamat Email', 'Email Pelanggan'],
            'phone' => ['Telepon', 'Telp', 'No Telepon', 'Nomor Telepon', 'Phone', 'Mobile', 'HP', 'No HP', 'Handphone'],
            'address' => ['Alamat', 'Alamat Pelanggan', 'Street', 'Street and Number', 'Alamat Lengkap', 'Address'],
            'city' => ['Kota', 'City', 'Kabupaten'],
            'tax_id' => ['NPWP', 'NPWP Pelanggan', 'Tax ID', 'VAT', 'No NPWP', 'Tax Identification'],
            'branch_code' => ['Kode Cabang', 'Cabang', 'Branch Code', 'Branch', 'Kode Unit', 'Unit'],
            'credit_limit' => ['Batas Kredit', 'Limit Kredit', 'Credit Limit', 'Limit Piutang'],
            'is_active' => ['Status', 'Status Aktif', 'Aktif', 'Active', 'Is Active'],
        ],
        self::ENTITY_SUPPLIERS => [
            'supplier_code' => ['Kode Pemasok', 'Kode Supplier', 'Kode Vendor', 'Supplier Code', 'Vendor Code', 'ID Pemasok', 'Kode Kontak', 'Kode Partner', 'Ref', 'External ID'],
            'name' => ['Nama Pemasok', 'Nama Supplier', 'Nama Vendor', 'Supplier Name', 'Vendor Name', 'Name', 'Nama'],
            'email' => ['Email', 'E-mail', 'Alamat Email', 'Email Pemasok'],
            'phone' => ['Telepon', 'Telp', 'No Telepon', 'Nomor Telepon', 'Phone', 'Mobile', 'HP', 'No HP', 'Handphone'],
            'address' => ['Alamat', 'Alamat Pemasok', 'Street', 'Street and Number', 'Alamat Lengkap', 'Address'],
            'city' => ['Kota', 'City', 'Kabupaten'],
            'tax_id' => ['NPWP', 'NPWP Pemasok', 'Tax ID', 'VAT', 'No NPWP', 'Tax Identification'],
            'branch_code' => ['Kode Cabang', 'Cabang', 'Branch Code', 'Branch', 'Kode Unit', 'Unit'],
            'is_active' => ['Status', 'Status Aktif', 'Aktif', 'Active', 'Is Active'],
        ],
        self::ENTITY_PRODUCTS => [
            'product_code' => ['Kode Barang', 'Kode Produk', 'Kode Item', 'SKU', 'Product Code', 'Item Code', 'Default Code', 'Internal Reference', 'Kode Persediaan'],
            'name' => ['Nama Barang', 'Nama Produk', 'Nama Item', 'Product Name', 'Item Name', 'Name', 'Nama'],
            'category_name' => ['Kategori', 'Kategori Barang', 'Kategori Produk', 'Category', 'Product Category', 'Product Category Name'],
            'unit_name' => ['Satuan', 'Unit', 'UOM', 'Unit of Measure', 'Satuan Barang'],
            'barcode' => ['Barcode', 'Kode Barcode', 'EAN', 'UPC'],
            'cost_price' => ['Harga Pokok', 'Harga Modal', 'Harga Beli', 'Cost', 'Cost Price', 'Standard Price', 'Purchase Price'],
            'selling_price' => ['Harga Jual', 'Harga', 'Selling Price', 'Sale Price', 'Sales Price', 'Unit Price'],
            'tax_rate' => ['Tarif Pajak', 'Pajak', 'Tax Rate', 'Tax (%)', 'PPN'],
            'is_active' => ['Status', 'Status Aktif', 'Aktif', 'Active', 'Is Active'],
            'branch_code' => ['Kode Cabang', 'Cabang', 'Branch Code', 'Branch'],
        ],
        self::ENTITY_GL_OPENING_BALANCES => [
            'account_code' => ['Kode Akun', 'Kode Perkiraan', 'Nomor Akun', 'No Akun', 'Account Code', 'Account Number', 'Kode COA', 'Code'],
            'account_name' => ['Nama Akun', 'Nama Perkiraan', 'Account Name', 'Name', 'Nama'],
            'debit' => ['Debit', 'Saldo Debit', 'Debit Amount', 'Debit Balance', 'Mutasi Debit', 'Saldo Debit Awal'],
            'credit' => ['Kredit', 'Credit', 'Saldo Kredit', 'Credit Amount', 'Credit Balance', 'Mutasi Kredit', 'Saldo Kredit Awal'],
            'balance' => ['Saldo', 'Balance', 'Net Balance', 'Saldo Akhir', 'Saldo Awal'],
            'branch_code' => ['Kode Cabang', 'Cabang', 'Branch Code', 'Branch'],
            'currency_code' => ['Mata Uang', 'Kode Mata Uang', 'Currency', 'Currency Code'],
            'opening_date' => ['Tanggal Saldo Awal', 'Tanggal Cutover', 'Tanggal', 'Opening Date', 'As of Date', 'Cutover Date', 'Date'],
        ],
        self::ENTITY_OPEN_AR_INVOICES => [
            'invoice_number' => ['No Faktur', 'Nomor Faktur', 'No. Faktur', 'No Invoice', 'Nomor Invoice', 'Invoice Number', 'Invoice No', 'Nomor Dokumen', 'No. Dokumen', 'Document Number', 'Kode Faktur', 'Ref'],
            'customer_code' => ['Kode Pelanggan', 'Kode Customer', 'ID Pelanggan', 'Customer Code', 'Customer ID', 'Kode Partner', 'Pelanggan', 'Customer', 'Partner', 'External ID'],
            'customer_name' => ['Nama Pelanggan', 'Nama Customer', 'Customer Name'],
            'invoice_date' => ['Tanggal Faktur', 'Tanggal Invoice', 'Tanggal', 'Invoice Date', 'Date', 'Transaction Date', 'Tanggal Transaksi'],
            'due_date' => ['Tanggal Jatuh Tempo', 'Jatuh Tempo', 'Tgl Jatuh Tempo', 'Due Date', 'Due', 'Tanggal Tempo', 'Maturity Date'],
            'total_amount' => ['Total', 'Total Faktur', 'Nilai Faktur', 'Jumlah', 'Amount', 'Total Amount', 'Invoice Total', 'Grand Total', 'Nilai'],
            'outstanding_amount' => ['Sisa Piutang', 'Outstanding', 'Outstanding Amount', 'Saldo Piutang', 'Sisa', 'Residual', 'Amount Due', 'Open Balance', 'Sisa Tagihan', 'Belum Dibayar'],
            'paid_amount' => ['Sudah Dibayar', 'Dibayar', 'Paid Amount', 'Amount Paid', 'Terbayar'],
            'currency_code' => ['Mata Uang', 'Kode Mata Uang', 'Currency', 'Currency Code'],
            'branch_code' => ['Kode Cabang', 'Cabang', 'Branch Code', 'Branch', 'Lokasi'],
            'description' => ['Keterangan', 'Deskripsi', 'Memo', 'Description', 'Notes', 'Catatan', 'Narasi'],
            'tax_invoice_number' => ['No Faktur Pajak', 'Nomor Faktur Pajak', 'Faktur Pajak', 'Tax Invoice Number', 'Tax Invoice', 'No Pajak'],
            'exchange_rate' => ['Kurs', 'Nilai Tukar', 'Exchange Rate', 'Rate'],
        ],
        self::ENTITY_OPEN_AP_BILLS => [
            'bill_number' => ['No Tagihan', 'Nomor Tagihan', 'No Bill', 'Bill Number', 'Bill No', 'No. Tagihan', 'Nomor Dokumen', 'No. Dokumen', 'Document Number', 'No Faktur Pemasok', 'Vendor Bill Number', 'Ref'],
            'supplier_code' => ['Kode Pemasok', 'Kode Supplier', 'Kode Vendor', 'Supplier Code', 'Vendor Code', 'ID Pemasok', 'Kode Partner', 'Pemasok', 'Supplier', 'Vendor', 'Partner', 'External ID'],
            'supplier_name' => ['Nama Pemasok', 'Nama Supplier', 'Nama Vendor', 'Supplier Name', 'Vendor Name'],
            'bill_date' => ['Tanggal Tagihan', 'Tanggal Bill', 'Tanggal', 'Bill Date', 'Date', 'Transaction Date', 'Tanggal Transaksi'],
            'due_date' => ['Tanggal Jatuh Tempo', 'Jatuh Tempo', 'Tgl Jatuh Tempo', 'Due Date', 'Due', 'Tanggal Tempo', 'Maturity Date'],
            'total_amount' => ['Total', 'Total Tagihan', 'Nilai Tagihan', 'Jumlah', 'Amount', 'Total Amount', 'Bill Total', 'Grand Total', 'Nilai'],
            'outstanding_amount' => ['Sisa Utang', 'Outstanding', 'Outstanding Amount', 'Saldo Utang', 'Sisa', 'Residual', 'Amount Due', 'Open Balance', 'Sisa Tagihan', 'Belum Dibayar'],
            'paid_amount' => ['Sudah Dibayar', 'Dibayar', 'Paid Amount', 'Amount Paid', 'Terbayar'],
            'currency_code' => ['Mata Uang', 'Kode Mata Uang', 'Currency', 'Currency Code'],
            'branch_code' => ['Kode Cabang', 'Cabang', 'Branch Code', 'Branch', 'Lokasi'],
            'description' => ['Keterangan', 'Deskripsi', 'Memo', 'Description', 'Notes', 'Catatan', 'Narasi'],
            'tax_invoice_number' => ['No Faktur Pajak', 'Nomor Faktur Pajak', 'Faktur Pajak', 'Tax Invoice Number', 'Tax Invoice', 'No Pajak'],
        ],
        self::ENTITY_OPENING_INVENTORY => [
            'product_code' => ['Kode Barang', 'Kode Produk', 'Kode Item', 'SKU', 'Product Code', 'Item Code', 'Default Code', 'Internal Reference'],
            'warehouse_code' => ['Kode Gudang', 'Gudang', 'Warehouse Code', 'Warehouse', 'Location', 'Lokasi', 'Kode Lokasi'],
            'bin_code' => ['Kode Bin', 'Bin', 'Bin Code', 'Rak', 'Kode Rak', 'Lokasi Bin', 'Bin Location'],
            'lot_number' => ['No Lot', 'Nomor Lot', 'Lot', 'Lot Number', 'Batch', 'No Batch', 'Nomor Batch'],
            'serial_number' => ['No Seri', 'Nomor Seri', 'Serial', 'Serial Number', 'Serial No', 'SN', 'IMEI'],
            'quantity' => ['Kuantitas', 'Jumlah', 'Qty', 'Quantity', 'Stok', 'Saldo Stok', 'Jumlah Stok', 'On Hand', 'Qty On Hand'],
            'unit_cost' => ['Harga Pokok', 'Harga Satuan', 'Biaya Satuan', 'Unit Cost', 'Cost', 'Harga', 'Unit Price', 'Cost Price'],
            'total_cost' => ['Total Nilai', 'Nilai Persediaan', 'Total Cost', 'Total Value', 'Nilai', 'Amount'],
            'unit_name' => ['Satuan', 'Unit', 'UOM', 'Unit of Measure'],
            'branch_code' => ['Kode Cabang', 'Cabang', 'Branch Code', 'Branch'],
            'expiry_date' => ['Tanggal Kedaluwarsa', 'Kedaluwarsa', 'Expiry Date', 'Expiration Date', 'Expired Date', 'Best Before'],
            'currency_code' => ['Mata Uang', 'Kode Mata Uang', 'Currency', 'Currency Code'],
        ],
        self::ENTITY_FIXED_ASSETS => [
            'asset_code' => ['Kode Aset', 'Kode Aktiva', 'No Aset', 'Nomor Aset', 'Asset Code', 'Asset Number', 'Asset ID', 'Kode Barang', 'External ID'],
            'name' => ['Nama Aset', 'Nama Aktiva', 'Nama Barang', 'Asset Name', 'Name', 'Description', 'Nama'],
            'category_name' => ['Kategori Aset', 'Kategori Aktiva', 'Kategori', 'Asset Category', 'Category'],
            'acquisition_date' => ['Tanggal Perolehan', 'Tgl Perolehan', 'Tanggal Pembelian', 'Acquisition Date', 'Purchase Date', 'Tanggal', 'Date'],
            'acquisition_cost' => ['Harga Perolehan', 'Nilai Perolehan', 'Harga Beli', 'Biaya Perolehan', 'Acquisition Cost', 'Original Value', 'Purchase Cost', 'Cost', 'Nilai Aset'],
            'accumulated_depreciation' => ['Akumulasi Penyusutan', 'Akumulasi Depresiasi', 'Penyusutan Akumulasi', 'Accumulated Depreciation', 'Depreciation', 'Accumulated Depreciation at Cutover'],
            'useful_life_months' => ['Umur Ekonomis (Bulan)', 'Masa Manfaat', 'Umur Ekonomis', 'Useful Life', 'Useful Life (Months)', 'Life'],
            'salvage_value' => ['Nilai Residu', 'Nilai Sisa', 'Salvage Value', 'Residual Value', 'Residual'],
            'branch_code' => ['Kode Cabang', 'Cabang', 'Branch Code', 'Branch'],
            'location' => ['Lokasi', 'Lokasi Aset', 'Location', 'Asset Location'],
            'status' => ['Status', 'Kondisi', 'Condition', 'Status Aset'],
        ],
    ];

    /**
     * Preferensi header per sumber; elemen pertama menjadi contoh template header.
     *
     * @var array<string, array<string, array<string, list<string>>>>
     */
    private const SOURCE_PREFERRED_ALIASES = [
        self::SOURCE_ACCURATE => [
            self::ENTITY_CUSTOMERS => [
                'customer_code' => ['Kode Pelanggan', 'Kode Customer'],
                'name' => ['Nama Pelanggan'],
                'email' => ['Email'],
                'phone' => ['Telepon'],
                'address' => ['Alamat'],
                'city' => ['Kota'],
                'tax_id' => ['NPWP'],
                'branch_code' => ['Kode Cabang'],
                'credit_limit' => ['Batas Kredit'],
                'is_active' => ['Status Aktif'],
            ],
            self::ENTITY_SUPPLIERS => [
                'supplier_code' => ['Kode Pemasok'],
                'name' => ['Nama Pemasok'],
                'email' => ['Email'],
                'phone' => ['Telepon'],
                'address' => ['Alamat'],
                'city' => ['Kota'],
                'tax_id' => ['NPWP'],
                'branch_code' => ['Kode Cabang'],
                'is_active' => ['Status Aktif'],
            ],
            self::ENTITY_PRODUCTS => [
                'product_code' => ['Kode Barang'],
                'name' => ['Nama Barang'],
                'category_name' => ['Kategori Barang'],
                'unit_name' => ['Satuan'],
                'barcode' => ['Barcode'],
                'cost_price' => ['Harga Pokok'],
                'selling_price' => ['Harga Jual'],
                'tax_rate' => ['Tarif Pajak'],
                'is_active' => ['Status Aktif'],
                'branch_code' => ['Kode Cabang'],
            ],
            self::ENTITY_GL_OPENING_BALANCES => [
                'account_code' => ['Kode Akun'],
                'account_name' => ['Nama Akun'],
                'debit' => ['Saldo Debit'],
                'credit' => ['Saldo Kredit'],
                'balance' => ['Saldo'],
                'branch_code' => ['Kode Cabang'],
                'currency_code' => ['Mata Uang'],
                'opening_date' => ['Tanggal Saldo Awal'],
            ],
            self::ENTITY_OPEN_AR_INVOICES => [
                'invoice_number' => ['No Faktur'],
                'customer_code' => ['Kode Pelanggan'],
                'customer_name' => ['Nama Pelanggan'],
                'invoice_date' => ['Tanggal Faktur'],
                'due_date' => ['Jatuh Tempo'],
                'total_amount' => ['Total'],
                'outstanding_amount' => ['Sisa Piutang'],
                'paid_amount' => ['Sudah Dibayar'],
                'currency_code' => ['Mata Uang'],
                'branch_code' => ['Kode Cabang'],
                'description' => ['Keterangan'],
                'tax_invoice_number' => ['No Faktur Pajak'],
                'exchange_rate' => ['Kurs'],
            ],
            self::ENTITY_OPEN_AP_BILLS => [
                'bill_number' => ['No Tagihan'],
                'supplier_code' => ['Kode Pemasok'],
                'supplier_name' => ['Nama Pemasok'],
                'bill_date' => ['Tanggal Tagihan'],
                'due_date' => ['Jatuh Tempo'],
                'total_amount' => ['Total'],
                'outstanding_amount' => ['Sisa Utang'],
                'paid_amount' => ['Sudah Dibayar'],
                'currency_code' => ['Mata Uang'],
                'branch_code' => ['Kode Cabang'],
                'description' => ['Keterangan'],
                'tax_invoice_number' => ['No Faktur Pajak'],
            ],
            self::ENTITY_OPENING_INVENTORY => [
                'product_code' => ['Kode Barang'],
                'warehouse_code' => ['Kode Gudang'],
                'bin_code' => ['Kode Rak'],
                'lot_number' => ['No Lot'],
                'serial_number' => ['No Seri'],
                'quantity' => ['Kuantitas'],
                'unit_cost' => ['Harga Pokok'],
                'total_cost' => ['Nilai Persediaan'],
                'unit_name' => ['Satuan'],
                'branch_code' => ['Kode Cabang'],
                'expiry_date' => ['Tanggal Kedaluwarsa'],
                'currency_code' => ['Mata Uang'],
            ],
            self::ENTITY_FIXED_ASSETS => [
                'asset_code' => ['Kode Aset'],
                'name' => ['Nama Aset'],
                'category_name' => ['Kategori Aset'],
                'acquisition_date' => ['Tanggal Perolehan'],
                'acquisition_cost' => ['Harga Perolehan'],
                'accumulated_depreciation' => ['Akumulasi Penyusutan'],
                'useful_life_months' => ['Umur Ekonomis (Bulan)'],
                'salvage_value' => ['Nilai Residu'],
                'branch_code' => ['Kode Cabang'],
                'location' => ['Lokasi Aset'],
                'status' => ['Status'],
            ],
        ],
        self::SOURCE_JURNAL => [
            self::ENTITY_CUSTOMERS => [
                'customer_code' => ['Kode Pelanggan', 'Kode Kontak'],
                'name' => ['Nama Pelanggan'],
                'email' => ['Email'],
                'phone' => ['No Telepon'],
                'address' => ['Alamat'],
                'city' => ['Kota'],
                'tax_id' => ['NPWP'],
                'branch_code' => ['Kode Cabang'],
                'credit_limit' => ['Limit Kredit'],
                'is_active' => ['Status Aktif'],
            ],
            self::ENTITY_SUPPLIERS => [
                'supplier_code' => ['Kode Pemasok', 'Kode Kontak'],
                'name' => ['Nama Pemasok'],
                'email' => ['Email'],
                'phone' => ['No Telepon'],
                'address' => ['Alamat'],
                'city' => ['Kota'],
                'tax_id' => ['NPWP'],
                'branch_code' => ['Kode Cabang'],
                'is_active' => ['Status Aktif'],
            ],
            self::ENTITY_PRODUCTS => [
                'product_code' => ['Kode Produk'],
                'name' => ['Nama Produk'],
                'category_name' => ['Kategori Produk'],
                'unit_name' => ['Satuan'],
                'barcode' => ['Barcode'],
                'cost_price' => ['Harga Beli'],
                'selling_price' => ['Harga Jual'],
                'tax_rate' => ['Tarif Pajak'],
                'is_active' => ['Status Aktif'],
                'branch_code' => ['Kode Cabang'],
            ],
            self::ENTITY_GL_OPENING_BALANCES => [
                'account_code' => ['Kode Akun'],
                'account_name' => ['Nama Akun'],
                'debit' => ['Debit'],
                'credit' => ['Kredit'],
                'balance' => ['Saldo'],
                'branch_code' => ['Kode Cabang'],
                'currency_code' => ['Mata Uang'],
                'opening_date' => ['Tanggal'],
            ],
            self::ENTITY_OPEN_AR_INVOICES => [
                'invoice_number' => ['Nomor Faktur'],
                'customer_code' => ['Kode Pelanggan'],
                'customer_name' => ['Nama Pelanggan'],
                'invoice_date' => ['Tanggal'],
                'due_date' => ['Tanggal Jatuh Tempo'],
                'total_amount' => ['Nilai'],
                'outstanding_amount' => ['Sisa Tagihan'],
                'paid_amount' => ['Sudah Dibayar'],
                'currency_code' => ['Mata Uang'],
                'branch_code' => ['Kode Cabang'],
                'description' => ['Keterangan'],
                'tax_invoice_number' => ['No Faktur Pajak'],
                'exchange_rate' => ['Kurs'],
            ],
            self::ENTITY_OPEN_AP_BILLS => [
                'bill_number' => ['Nomor Tagihan'],
                'supplier_code' => ['Kode Pemasok'],
                'supplier_name' => ['Nama Pemasok'],
                'bill_date' => ['Tanggal'],
                'due_date' => ['Tanggal Jatuh Tempo'],
                'total_amount' => ['Nilai'],
                'outstanding_amount' => ['Sisa Tagihan'],
                'paid_amount' => ['Sudah Dibayar'],
                'currency_code' => ['Mata Uang'],
                'branch_code' => ['Kode Cabang'],
                'description' => ['Keterangan'],
                'tax_invoice_number' => ['No Faktur Pajak'],
            ],
            self::ENTITY_OPENING_INVENTORY => [
                'product_code' => ['Kode Produk'],
                'warehouse_code' => ['Kode Gudang'],
                'bin_code' => ['Kode Bin'],
                'lot_number' => ['No Batch'],
                'serial_number' => ['No Seri'],
                'quantity' => ['Stok'],
                'unit_cost' => ['Harga Satuan'],
                'total_cost' => ['Nilai Persediaan'],
                'unit_name' => ['Satuan'],
                'branch_code' => ['Kode Cabang'],
                'expiry_date' => ['Tanggal Kedaluwarsa'],
                'currency_code' => ['Mata Uang'],
            ],
            self::ENTITY_FIXED_ASSETS => [
                'asset_code' => ['Kode Aset'],
                'name' => ['Nama Aset'],
                'category_name' => ['Kategori'],
                'acquisition_date' => ['Tanggal Perolehan'],
                'acquisition_cost' => ['Harga Perolehan'],
                'accumulated_depreciation' => ['Akumulasi Penyusutan'],
                'useful_life_months' => ['Masa Manfaat'],
                'salvage_value' => ['Nilai Sisa'],
                'branch_code' => ['Kode Cabang'],
                'location' => ['Lokasi'],
                'status' => ['Status'],
            ],
        ],
        self::SOURCE_ODOO => [
            self::ENTITY_CUSTOMERS => [
                'customer_code' => ['Customer Code', 'External ID'],
                'name' => ['Name'],
                'email' => ['Email'],
                'phone' => ['Phone'],
                'address' => ['Street'],
                'city' => ['City'],
                'tax_id' => ['Tax ID'],
                'branch_code' => ['Branch'],
                'credit_limit' => ['Credit Limit'],
                'is_active' => ['Active'],
            ],
            self::ENTITY_SUPPLIERS => [
                'supplier_code' => ['Supplier Code', 'External ID'],
                'name' => ['Name'],
                'email' => ['Email'],
                'phone' => ['Phone'],
                'address' => ['Street'],
                'city' => ['City'],
                'tax_id' => ['Tax ID'],
                'branch_code' => ['Branch'],
                'is_active' => ['Active'],
            ],
            self::ENTITY_PRODUCTS => [
                'product_code' => ['Default Code', 'Internal Reference'],
                'name' => ['Name'],
                'category_name' => ['Product Category'],
                'unit_name' => ['Unit of Measure'],
                'barcode' => ['Barcode'],
                'cost_price' => ['Standard Price', 'Cost'],
                'selling_price' => ['Sales Price', 'Unit Price'],
                'tax_rate' => ['Tax (%)'],
                'is_active' => ['Active'],
                'branch_code' => ['Branch'],
            ],
            self::ENTITY_GL_OPENING_BALANCES => [
                'account_code' => ['Account Code'],
                'account_name' => ['Account Name'],
                'debit' => ['Debit'],
                'credit' => ['Credit'],
                'balance' => ['Balance'],
                'branch_code' => ['Branch'],
                'currency_code' => ['Currency'],
                'opening_date' => ['As of Date'],
            ],
            self::ENTITY_OPEN_AR_INVOICES => [
                'invoice_number' => ['Invoice Number', 'Reference'],
                'customer_code' => ['Customer', 'External ID'],
                'customer_name' => ['Customer Name'],
                'invoice_date' => ['Invoice Date'],
                'due_date' => ['Due Date'],
                'total_amount' => ['Total Amount', 'Invoice Total'],
                'outstanding_amount' => ['Residual', 'Amount Due'],
                'paid_amount' => ['Amount Paid'],
                'currency_code' => ['Currency'],
                'branch_code' => ['Branch'],
                'description' => ['Description'],
                'tax_invoice_number' => ['Tax Invoice'],
                'exchange_rate' => ['Exchange Rate'],
            ],
            self::ENTITY_OPEN_AP_BILLS => [
                'bill_number' => ['Bill Number', 'Reference'],
                'supplier_code' => ['Vendor', 'External ID'],
                'supplier_name' => ['Vendor Name'],
                'bill_date' => ['Bill Date'],
                'due_date' => ['Due Date'],
                'total_amount' => ['Total Amount', 'Bill Total'],
                'outstanding_amount' => ['Residual', 'Amount Due'],
                'paid_amount' => ['Amount Paid'],
                'currency_code' => ['Currency'],
                'branch_code' => ['Branch'],
                'description' => ['Description'],
                'tax_invoice_number' => ['Tax Invoice'],
            ],
            self::ENTITY_OPENING_INVENTORY => [
                'product_code' => ['Product Code', 'Default Code'],
                'warehouse_code' => ['Warehouse', 'Location'],
                'bin_code' => ['Bin Location'],
                'lot_number' => ['Lot/Serial Number', 'Lot Number'],
                'serial_number' => ['Serial Number'],
                'quantity' => ['Quantity', 'On Hand'],
                'unit_cost' => ['Unit Cost', 'Cost'],
                'total_cost' => ['Total Cost', 'Total Value'],
                'unit_name' => ['UOM'],
                'branch_code' => ['Branch'],
                'expiry_date' => ['Expiration Date'],
                'currency_code' => ['Currency'],
            ],
            self::ENTITY_FIXED_ASSETS => [
                'asset_code' => ['Asset Code', 'Asset ID'],
                'name' => ['Asset Name', 'Name'],
                'category_name' => ['Asset Category'],
                'acquisition_date' => ['Acquisition Date'],
                'acquisition_cost' => ['Original Value', 'Acquisition Cost'],
                'accumulated_depreciation' => ['Accumulated Depreciation'],
                'useful_life_months' => ['Useful Life (Months)', 'Useful Life'],
                'salvage_value' => ['Salvage Value', 'Residual Value'],
                'branch_code' => ['Branch'],
                'location' => ['Location'],
                'status' => ['Status'],
            ],
        ],
        self::SOURCE_EXCEL_STANDARD => [
            self::ENTITY_CUSTOMERS => [
                'customer_code' => ['customer_code'],
                'name' => ['name'],
                'email' => ['email'],
                'phone' => ['phone'],
                'address' => ['address'],
                'city' => ['city'],
                'tax_id' => ['tax_id'],
                'branch_code' => ['branch_code'],
                'credit_limit' => ['credit_limit'],
                'is_active' => ['is_active'],
            ],
            self::ENTITY_SUPPLIERS => [
                'supplier_code' => ['supplier_code'],
                'name' => ['name'],
                'email' => ['email'],
                'phone' => ['phone'],
                'address' => ['address'],
                'city' => ['city'],
                'tax_id' => ['tax_id'],
                'branch_code' => ['branch_code'],
                'is_active' => ['is_active'],
            ],
            self::ENTITY_PRODUCTS => [
                'product_code' => ['product_code'],
                'name' => ['name'],
                'category_name' => ['category_name'],
                'unit_name' => ['unit_name'],
                'barcode' => ['barcode'],
                'cost_price' => ['cost_price'],
                'selling_price' => ['selling_price'],
                'tax_rate' => ['tax_rate'],
                'is_active' => ['is_active'],
                'branch_code' => ['branch_code'],
            ],
            self::ENTITY_GL_OPENING_BALANCES => [
                'account_code' => ['account_code'],
                'account_name' => ['account_name'],
                'debit' => ['debit'],
                'credit' => ['credit'],
                'balance' => ['balance'],
                'branch_code' => ['branch_code'],
                'currency_code' => ['currency_code'],
                'opening_date' => ['opening_date'],
            ],
            self::ENTITY_OPEN_AR_INVOICES => [
                'invoice_number' => ['invoice_number'],
                'customer_code' => ['customer_code'],
                'customer_name' => ['customer_name'],
                'invoice_date' => ['invoice_date'],
                'due_date' => ['due_date'],
                'total_amount' => ['total_amount'],
                'outstanding_amount' => ['outstanding_amount'],
                'paid_amount' => ['paid_amount'],
                'currency_code' => ['currency_code'],
                'branch_code' => ['branch_code'],
                'description' => ['description'],
                'tax_invoice_number' => ['tax_invoice_number'],
                'exchange_rate' => ['exchange_rate'],
            ],
            self::ENTITY_OPEN_AP_BILLS => [
                'bill_number' => ['bill_number'],
                'supplier_code' => ['supplier_code'],
                'supplier_name' => ['supplier_name'],
                'bill_date' => ['bill_date'],
                'due_date' => ['due_date'],
                'total_amount' => ['total_amount'],
                'outstanding_amount' => ['outstanding_amount'],
                'paid_amount' => ['paid_amount'],
                'currency_code' => ['currency_code'],
                'branch_code' => ['branch_code'],
                'description' => ['description'],
                'tax_invoice_number' => ['tax_invoice_number'],
            ],
            self::ENTITY_OPENING_INVENTORY => [
                'product_code' => ['product_code'],
                'warehouse_code' => ['warehouse_code'],
                'bin_code' => ['bin_code'],
                'lot_number' => ['lot_number'],
                'serial_number' => ['serial_number'],
                'quantity' => ['quantity'],
                'unit_cost' => ['unit_cost'],
                'total_cost' => ['total_cost'],
                'unit_name' => ['unit_name'],
                'branch_code' => ['branch_code'],
                'expiry_date' => ['expiry_date'],
                'currency_code' => ['currency_code'],
            ],
            self::ENTITY_FIXED_ASSETS => [
                'asset_code' => ['asset_code'],
                'name' => ['name'],
                'category_name' => ['category_name'],
                'acquisition_date' => ['acquisition_date'],
                'acquisition_cost' => ['acquisition_cost'],
                'accumulated_depreciation' => ['accumulated_depreciation'],
                'useful_life_months' => ['useful_life_months'],
                'salvage_value' => ['salvage_value'],
                'branch_code' => ['branch_code'],
                'location' => ['location'],
                'status' => ['status'],
            ],
        ],
    ];

    /**
     * @return list<array{key: string, source_system: string, label: string, description: string, entity_types: list<string>}>
     */
    public function sourceSystems(): array
    {
        $result = [];

        foreach (self::SOURCE_SYSTEMS as $source) {
            $definition = self::SOURCE_SYSTEM_DEFINITIONS[$source];

            $result[] = [
                'key' => $source,
                'source_system' => $source,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'entity_types' => self::ENTITY_TYPES,
            ];
        }

        return $result;
    }

    /**
     * @return list<array{key: string, entity_type: string, label: string, fields: list<array{field: string, type: string, required: bool, label: string}>, required_fields: list<string>, template_headers: array<string, list<string>>}>
     */
    public function entityTypes(): array
    {
        $result = [];

        foreach (self::ENTITY_TYPES as $entityType) {
            $templateHeaders = [];

            foreach (self::SOURCE_SYSTEMS as $source) {
                $templateHeaders[$source] = $this->templateHeaders($source, $entityType);
            }

            $result[] = [
                'key' => $entityType,
                'entity_type' => $entityType,
                'label' => self::ENTITY_LABELS[$entityType],
                'fields' => $this->schemaFor($entityType),
                'required_fields' => $this->requiredFields($entityType),
                'template_headers' => $templateHeaders,
            ];
        }

        return $result;
    }

    /**
     * Katalog lengkap untuk endpoint GET /api/data-migration/presets.
     *
     * @return array{source_systems: list<array<string, mixed>>, entity_types: list<array<string, mixed>>, presets: array<string, array<string, array{template_headers: list<string>, required_fields: list<string>}>>}
     */
    public function catalog(): array
    {
        $entityTypes = $this->entityTypes();
        $presets = [];

        foreach ($entityTypes as $entity) {
            foreach (self::SOURCE_SYSTEMS as $source) {
                $presets[$source][$entity['key']] = [
                    'template_headers' => $entity['template_headers'][$source],
                    'required_fields' => $entity['required_fields'],
                ];
            }
        }

        return [
            'source_systems' => $this->sourceSystems(),
            'entity_types' => $entityTypes,
            'presets' => $presets,
        ];
    }

    /**
     * Alias katalog preset.
     *
     * @return array{source_systems: list<array<string, mixed>>, entity_types: list<array<string, mixed>>, presets: array<string, array<string, array{template_headers: list<string>, required_fields: list<string>}>>}
     */
    public function presets(): array
    {
        return $this->catalog();
    }

    /**
     * @return list<array{field: string, type: string, required: bool, label: string}>
     */
    public function schemaFor(string $entityType): array
    {
        return self::SCHEMAS[$entityType] ?? [];
    }

    /**
     * @return list<array{field: string, type: string, required: bool, label: string}>
     */
    public function fieldsFor(string $entityType): array
    {
        return $this->schemaFor($entityType);
    }

    /**
     * @return list<string>
     */
    public function requiredFields(string $entityType): array
    {
        $required = [];

        foreach ($this->schemaFor($entityType) as $field) {
            if ($field['required']) {
                $required[] = $field['field'];
            }
        }

        return $required;
    }

    /**
     * @return list<string>
     */
    public function canonicalFields(string $entityType): array
    {
        return array_map(
            static fn (array $field): string => $field['field'],
            $this->schemaFor($entityType),
        );
    }

    /**
     * @return array<string, list<string>>
     */
    public function aliasesFor(string $sourceSystem, string $entityType): array
    {
        $aliases = [];

        foreach ($this->canonicalFields($entityType) as $field) {
            $preferred = self::SOURCE_PREFERRED_ALIASES[$sourceSystem][$entityType][$field] ?? [];
            $common = self::COMMON_ALIASES[$entityType][$field] ?? [];
            $candidates = [
                ...$preferred,
                ...$common,
                $field,
                str_replace('_', ' ', $field),
            ];

            $unique = [];

            foreach ($candidates as $candidate) {
                $trimmed = trim($candidate);

                if ($trimmed !== '' && ! in_array($trimmed, $unique, true)) {
                    $unique[] = $trimmed;
                }
            }

            $aliases[$field] = $unique;
        }

        return $aliases;
    }

    /**
     * @return array<string, list<string>>
     */
    public function headerAliases(string $sourceSystem, string $entityType): array
    {
        return $this->aliasesFor($sourceSystem, $entityType);
    }

    /**
     * @return list<string>
     */
    public function templateHeaders(string $sourceSystem, string $entityType): array
    {
        $headers = [];

        foreach ($this->aliasesFor($sourceSystem, $entityType) as $aliases) {
            if ($aliases !== []) {
                $headers[] = $aliases[0];
            }
        }

        return $headers;
    }

    /**
     * Peta header terdeteksi ke field target secara deterministik.
     *
     * @param  array<int, mixed>  $detectedHeaders
     * @return array{
     *     source_system: string,
     *     entity_type: string,
     *     detected_headers: list<string>,
     *     mapping: array<string, string>,
     *     mapped: array<string, string>,
     *     mapped_fields: list<string>,
     *     unmapped_headers: list<string>,
     *     unmapped: list<string>,
     *     missing_required_fields: list<string>,
     *     missing_required: list<string>
     * }
     */
    public function autoMapHeaders(array $detectedHeaders, string $sourceSystem, string $entityType): array
    {
        $cleanDetected = [];

        foreach ($detectedHeaders as $header) {
            if ($header === null || ! is_scalar($header)) {
                continue;
            }

            $clean = trim($this->stripBom((string) $header));

            if ($clean !== '') {
                $cleanDetected[] = $clean;
            }
        }

        $lookup = [];

        foreach ($this->aliasesFor($sourceSystem, $entityType) as $field => $aliases) {
            foreach ($aliases as $alias) {
                $normalized = $this->normalizeHeader($alias);

                if ($normalized !== '' && ! isset($lookup[$normalized])) {
                    $lookup[$normalized] = $field;
                }
            }
        }

        $mapping = [];
        $unmapped = [];

        foreach ($cleanDetected as $header) {
            $normalized = $this->normalizeHeader($header);
            $field = $lookup[$normalized] ?? null;

            if ($field !== null && ! array_key_exists($field, $mapping)) {
                $mapping[$field] = $header;
            } else {
                $unmapped[] = $header;
            }
        }

        $ordered = [];

        foreach ($this->canonicalFields($entityType) as $field) {
            if (array_key_exists($field, $mapping)) {
                $ordered[$field] = $mapping[$field];
            }
        }

        $missing = array_values(array_diff($this->requiredFields($entityType), array_keys($ordered)));

        return [
            'source_system' => $sourceSystem,
            'entity_type' => $entityType,
            'detected_headers' => $cleanDetected,
            'mapping' => $ordered,
            'mapped' => $ordered,
            'mapped_fields' => array_keys($ordered),
            'unmapped_headers' => $unmapped,
            'unmapped' => $unmapped,
            'missing_required_fields' => $missing,
            'missing_required' => $missing,
        ];
    }

    /**
     * Normalisasi nama header untuk pencocokan: BOM dibuang, lowercase, separator jadi spasi.
     */
    public function normalizeHeader(string $header): string
    {
        $header = $this->stripBom($header);
        $header = mb_strtolower(trim($header), 'UTF-8');
        $header = str_replace(['_', '-', '.', '/', '\\', '(', ')', '[', ']', ':'], ' ', $header);
        $header = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $header) ?? $header;
        $header = preg_replace('/\s+/u', ' ', $header) ?? $header;

        return trim($header);
    }

    /**
     * Normalisasi input column_mapping menjadi target_field => source_header.
     * Menerima dua arah: {target: header} maupun {header: target}.
     *
     * @param  array<int|string, mixed>  $mapping
     * @return array<string, string>
     */
    public function normalizeMapping(array $mapping, string $entityType): array
    {
        $fields = $this->canonicalFields($entityType);
        $normalized = [];

        foreach ($mapping as $key => $value) {
            if (! is_string($value)) {
                continue;
            }

            $keyString = trim((string) $key);
            $valueString = trim($value);

            if ($keyString === '' || $valueString === '') {
                continue;
            }

            if (in_array($keyString, $fields, true)) {
                $normalized[$keyString] = $valueString;
            } elseif (in_array($valueString, $fields, true)) {
                $normalized[$valueString] = $keyString;
            }
        }

        $ordered = [];

        foreach ($fields as $field) {
            if (isset($normalized[$field])) {
                $ordered[$field] = $normalized[$field];
            }
        }

        return $ordered;
    }

    private function stripBom(string $value): string
    {
        return preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
    }
}
