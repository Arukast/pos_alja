import type { ReceiptSettings } from '../lib/receiptSettings';

export type { ReceiptSettings };

export interface BranchReceiptSettings extends ReceiptSettings {
    has_custom_terms: boolean;
    has_custom_footer: boolean;
}

export interface Paginated<T> {
    data: T[];
    links: {
        first: string | null;
        last: string | null;
        prev: string | null;
        next: string | null;
    };
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}

export const CUSTOMER_INSTITUTIONS: readonly string[] = [
    'Masyarakat/Retail',
    'Sekolah',
    'Universitas',
    'Pemerintahan',
    'Bisnis/Perusahaan',
    'Organisasi/Yayasan',
];

export interface MaterialPage<T> extends Paginated<T> {
    available_total?: number;
}

export interface CollectionResponse<T> {
    data: T[];
}

export interface Branch {
    id: string;
    name: string;
    code: string | null;
    address: string | null;
    phone: string | null;
    is_active: boolean;
    reseller_discount_percent: string;
    min_dp_percent: string;
    priority_high_fee_type: 'percent' | 'flat';
    priority_high_fee_value: string;
    priority_urgent_fee_type: 'percent' | 'flat';
    priority_urgent_fee_value: string;
    settings?: Record<string, unknown> | null;
    receipt_settings?: BranchReceiptSettings;
}

export interface UserRecord {
    id: string;
    name: string;
    username: string;
    email: string | null;
    email_verified_at: string | null;
    role: string;
    is_active: boolean;
    phone: string | null;
    address: string | null;
    branch: { id: string; name: string; code: string | null } | null;
    must_change_password: boolean;
    last_login_at: string | null;
}

export interface Customer {
    id: string;
    name: string;
    phone: string | null;
    email: string | null;
    address: string | null;
    institution: string;
    institutions: string[];
    type: string | null;
    deleted_at?: string | null;
    is_archived?: boolean;
}

export interface Category {
    id: string;
    name: string;
    description: string | null;
    is_active: boolean;
    products_count?: number;
}

export interface AttributeType {
    id: string;
    name: string;
    slug: string;
    sort_order: number;
    is_active: boolean;
    allow_multiple?: boolean;
}

export interface Attribute {
    id: string;
    name: string;
    type: string;
    type_name: string;
    price: string;
    cost?: string;
    is_active: boolean;
    branch_id: string | null;
    branch: { id: string; name: string } | null;
    material_id: string | null;
    pricing_unit: string;
    material_usage_per_unit?: string | null;
}

export interface AttributeCollectionResponse {
    data: Attribute[];
    links?: Paginated<Attribute>['links'];
    meta?: Paginated<Attribute>['meta'];
}

export type ProductSellingUnit =
    | 'm2'
    | 'meter_lari'
    | 'pcs'
    | 'lembar'
    | 'roll'
    | 'kg'
    | 'liter'
    | 'batang';

export type BomUsageBasis = 'per_unit' | 'per_page' | 'per_sheet' | 'flat';

export type ProductBomItem = {
    id?: string;
    material_id: string;
    usage_per_unit: string;
    usage_basis: BomUsageBasis;
    include_price: boolean;
};

export type ProductVariant = {
    id?: string;
    name: string;
    sku?: string | null;
    price_delta?: string;
    cost_delta?: string;
    material_id?: string | null;
    sort_order?: number;
    is_active?: boolean;
};

export type TierBasis = 'quantity' | 'charge_units';
export type TierPricingMode = 'percent_discount' | 'fixed_unit_price';

export type ProductTier = {
    id: string;
    min_qty: number;
    discount_percent: string;
    tier_basis?: TierBasis;
    pricing_mode?: TierPricingMode;
    unit_price?: string | null;
};

export interface Product {
    id: string;
    name: string;
    sku?: string | null;
    selling_unit: string;
    price: string;
    cost?: string;
    branch_id: string;
    branch_name: string | null;
    is_active: boolean;
    deleted_at?: string | null;
    category: { id: string; name: string; is_active: boolean } | null;
    materials: Array<{ id: string; name: string; yield_quantity: string }>;
    material_ids: string[];
    material_yields?: Array<{ material_id: string; yield_quantity: string }>;
    requires_material: boolean;
    requires_design: boolean;
    uses_attributes: boolean;
    estimated_lead_hours?: number | null;
    fixed_roll_width?: string | null;
    min_charge_unit?: string | null;
    min_charge_mode?: 'total' | 'per_piece';
    min_charge_amount?: string;
    setup_fee?: string;
    setup_cost?: string;
    supports_double_sided?: boolean;
    double_sided_price_multiplier?: string;
    supports_pages?: boolean;
    default_pages?: number;
    pages_per_sheet?: number;
    attribute_types: Array<{
        id: string;
        name: string;
        slug?: string;
        allow_multiple?: boolean;
        is_required?: boolean;
    }>;
    attribute_type_ids: string[];
    required_attribute_type_ids?: string[];
    compatible_attributes: Array<{
        id: string;
        name: string;
        type: string;
        type_name: string;
        pricing_unit: string;
        pricing_unit_override?: string | null;
        material_usage_per_unit_override?: string | null;
    }>;
    attribute_ids: string[];
    attribute_overrides?: Array<{
        attribute_id: string;
        pricing_unit: string | null;
        material_usage_per_unit: string | null;
    }>;
    bom_items?: ProductBomItem[];
    variants?: ProductVariant[];
    tiers?: ProductTier[];
}

export interface MaterialStock {
    branch_id: string;
    branch_name: string | null;
    current_stock: string;
    min_stock: string;
    price: string | null;
    cost: string | null;
    is_active: boolean;
    is_low_stock: boolean;
}

export interface Material {
    id: string;
    name: string;
    type: string | null;
    dimensions: string | null;
    unit: string;
    cost: string;
    price: string;
    is_active: boolean;
    category: { id: string; name: string; is_active: boolean } | null;
    purchase_unit?: string | null;
    conversion_factor?: string;
    current_stock: string | null;
    min_stock: string | null;
    is_low_stock: boolean | null;
    stocks: MaterialStock[];
}

export interface ProductionMaterial {
    id: string;
    name: string;
    type: string | null;
    dimensions: string | null;
    unit: string;
    category: { id: string; name: string } | null;
    current_stock: string | null;
    min_stock: string | null;
    is_low_stock: boolean | null;
}

export interface ProductQuantityDiscount extends ProductTier {
    product_id: string;
    product: { id: string; name: string } | null;
}

export interface ProductSimulationCell {
    subtotal: string;
    cost: string;
    profit: string;
    margin_percent: string;
    unit_price: string;
    negative_margin: boolean;
}

export interface ProductSimulationRow {
    quantity: number;
    reguler: ProductSimulationCell;
    reseller: ProductSimulationCell;
}

export interface ProductSimulationResponse {
    rows: ProductSimulationRow[];
    has_negative_margin: boolean;
}

export type BulkPriceTargetType = 'products' | 'attributes' | 'materials';
export type BulkPriceField = 'price' | 'cost' | 'both';
export type BulkPriceMode = 'percent' | 'flat';
export type BulkPriceRounding = 1 | 100 | 500 | 1000;

export interface BulkPriceUpdatePayload {
    target_type: BulkPriceTargetType;
    branch_id?: string | null;
    ids: string[];
    field: BulkPriceField;
    mode: BulkPriceMode;
    value: number;
    round_to?: BulkPriceRounding | null;
    dry_run?: boolean;
}

export interface BulkPriceUpdateItem {
    id: string;
    name: string;
    price_before: string;
    price_after: string;
    cost_before: string;
    cost_after: string;
    cost_exceeds_price: boolean;
}

export interface BulkPriceUpdateResponse {
    items: BulkPriceUpdateItem[];
    affected_count: number;
}

export interface CopyProductMultiPayload {
    branch_ids: string[];
    auto_copy_attributes?: boolean;
    on_duplicate?: 'fail' | 'skip';
}

export interface CopyProductMultiResponse {
    products: Product[];
    skipped: Array<{ branch_id: string; branch_name: string }>;
}

export interface CopyAttributeMultiPayload {
    branch_ids: string[];
}

export interface CopyAttributeMultiResponse {
    attributes: Attribute[];
}

export interface StockLedger {
    id: string;
    branch_id: string | null;
    branch: { id: string; name: string } | null;
    material: { id: string; name: string; unit: string } | null;
    type: string | null;
    reason: string | null;
    user: { id: string; name: string } | null;
    reference_type: string | null;
    reference_id: string | null;
    logged_at: string;
    initial_stock: string;
    added_stock: string;
    used_stock: string;
    wasted_stock: string;
    remaining_stock: string;
    notes: string | null;
}

export interface PurchaseItem {
    id: string;
    material: { id: string; name: string; unit: string } | null;
    quantity: string;
    unit_cost: string;
    subtotal: string;
    purchase_unit: string | null;
    purchase_quantity: string | null;
    purchase_unit_cost: string | null;
    conversion_factor: string;
    returned_quantity: string;
}

export interface Purchase {
    id: string;
    branch: { id: string; name: string } | null;
    user: { id: string; name: string } | null;
    purchased_at: string;
    supplier_id: string | null;
    supplier: string | null;
    invoice_number: string | null;
    payment_method: 'Cash' | 'Transfer' | 'QRIS' | 'Tempo';
    payment_status: 'paid' | 'partial' | 'unpaid';
    paid_amount: string;
    returned_amount: string;
    due_date: string | null;
    voided_at: string | null;
    voided_by: { id: string; name: string } | null;
    void_reason: string | null;
    total_amount: string;
    notes: string | null;
    items: PurchaseItem[];
    created_at: string;
}

export interface PurchaseSummary {
    total_spend: string;
    total_paid: string;
    total_payable: string;
    overdue_count: number;
}

export interface PurchasePage extends Paginated<Purchase> {
    summary?: PurchaseSummary;
}

export interface Supplier {
    id: string;
    name: string;
    code: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
    payment_terms_days: number;
    notes: string | null;
    is_active: boolean;
    outstanding_payable: string;
    purchase_count: number;
    created_at: string;
    updated_at: string;
}

export interface PurchasePayment {
    id: string;
    purchase_id: string;
    amount: string;
    payment_method: 'Cash' | 'Transfer' | 'QRIS';
    paid_at: string;
    reference_number: string | null;
    notes: string | null;
    user: { id: string; name: string } | null;
    created_at: string;
}

export interface PurchaseReturnItem {
    id: string;
    purchase_item_id: string;
    material_id: string;
    quantity: string;
    unit_cost: string;
    subtotal: string;
}

export interface PurchaseReturn {
    id: string;
    purchase_id: string;
    branch_id: string;
    returned_at: string;
    total_amount: string;
    reason: string;
    notes: string | null;
    user: { id: string; name: string } | null;
    items: PurchaseReturnItem[];
}

export interface StockTransferItem {
    id: string;
    material: { id: string; name: string; unit: string } | null;
    quantity: string;
    unit_cost: string;
}

export interface StockTransfer {
    id: string;
    transfer_number: string;
    source_branch: { id: string; name: string } | null;
    destination_branch: { id: string; name: string } | null;
    status: 'in_transit' | 'received' | 'cancelled';
    created_by: { id: string; name: string } | null;
    received_by: { id: string; name: string } | null;
    cancelled_by: { id: string; name: string } | null;
    sent_at: string;
    received_at: string | null;
    cancelled_at: string | null;
    notes: string | null;
    cancel_reason: string | null;
    items: StockTransferItem[];
}

export interface TransferBranchOption {
    id: string;
    name: string;
    code: string | null;
}

export interface StockOpnameItem {
    id: string;
    material: { id: string; name: string; unit: string } | null;
    system_quantity: string;
    physical_quantity: string | null;
    variance_quantity: string;
    unit_cost: string;
    variance_value: string;
    notes: string | null;
}

export interface StockOpname {
    id: string;
    opname_number: string;
    branch: { id: string; name: string } | null;
    status: 'draft' | 'finalized' | 'cancelled';
    created_by: { id: string; name: string } | null;
    finalized_by: { id: string; name: string } | null;
    finalized_at: string | null;
    notes: string | null;
    total_variance_value: string;
    items_count: number;
    items?: StockOpnameItem[];
}

export interface InventoryValuationItem {
    material_id: string;
    material_name: string;
    unit: string;
    category_name: string;
    branch_id: string;
    branch_name: string;
    current_stock: string;
    min_stock: string;
    is_active: boolean;
    effective_cost: string;
    total_value: string;
}

export interface InventoryValuationSummary {
    total_value: string;
    total_stock_rows: number;
    low_stock_count: number;
    negative_stock_count: number;
}

export interface InventoryValuationCategoryRow {
    category_id: string | null;
    category_name: string;
    stock_row_count: number;
    total_value: string;
}

export interface InventoryValuationBranchRow {
    branch_id: string;
    branch_name: string;
    stock_row_count: number;
    total_value: string;
}

export interface InventoryValuationResponse {
    summary: InventoryValuationSummary;
    by_category: InventoryValuationCategoryRow[];
    by_branch?: InventoryValuationBranchRow[];
    items: Paginated<InventoryValuationItem>;
}

export interface OrderPricingBreakdown {
    base_amount: string;
    /** Present on new breakdowns; older stored breakdowns omit it. */
    design_fee?: string;
    attributes: Array<{
        id: string;
        name: string;
        quantity: number;
        amount: string;
        /** Present on new breakdowns; older stored breakdowns omit both. */
        pricing_unit?: string;
        multiplier?: number;
        unit_price?: string;
        billed_units?: number;
    }>;
    line_total: string;
    product_base_amount?: string;
    base_unit_price?: string;
    charge_multiplier?: number;
    raw_units?: number;
    charge_unit?: string;
    is_manual_price?: boolean;
    historical_drift?: boolean;
    min_charge_adjustment?: string;
    bom_items?: Array<{
        id: string;
        name: string;
        quantity: number;
        unit: string;
        unit_price: string;
        amount: string;
    }>;
    discounts?: Array<{
        type: 'reseller' | 'quantity_tier';
        label: string;
        percent: string;
        amount: string;
    }>;
    variant_id?: string | null;
    variant_name?: string | null;
    sides?: number;
    page_count?: number;
    setup_fee?: string;
    bom_sell?: string;
    bom_cost?: string;
    tier_pricing_mode?: TierPricingMode;
    min_charge_applied?: boolean;
    applied_unit_price?: string;
}

export interface Order {
    id: string;
    product_id: string | null;
    product?: string | null;
    material_id: string | null;
    material: string | null;
    selling_unit?: string | null;
    variant_id?: string | null;
    variant_name?: string | null;
    sides?: number;
    page_count?: number;
    setup_fee?: string;
    customer_type: string;
    quantity_discount_percent?: string;
    discount_amount?: string;
    file_name: string | null;
    notes: string | null;
    area: string | number;
    width: string | number | null;
    length: string | number | null;
    quantity: string;
    selected_attributes: string[];
    attribute_names?: string[];
    attribute_quantities?: Record<string, number>;
    pricing_breakdown?: OrderPricingBreakdown | null;
    unit_price?: string;
    subtotal?: string;
    cost?: string;
    profit?: string;
    ordered_at: string;
    designer_id: string | null;
    designer?: { id: string; name: string } | null;
    operator?: { id: string; name: string } | null;
    status: number;
    pickup_status: number;
    requires_design: boolean;
    design_mode: 'file_ready' | 'design_service';
    design_fee?: string;
    design_status: number;
    design_approved_at: string | null;
    priority: number;
    is_manual_price: boolean;
    deadline?: string | null;
    effective_deadline?: string | null;
    is_outsourced?: boolean;
    outsource_status?: 'at_vendor' | 'received' | 'cancelled' | null;
    outsource_vendor_name?: string | null;
    outsource_sent_at?: string | null;
    outsource_received_at?: string | null;
    outsource_notes?: string | null;
    outsource_cost?: string;
    outsource_supplier_id?: string | null;
}

export interface InvoiceRefund {
    id: string;
    amount: string;
    refund_method: string;
    refunded_at: string;
    reason: string;
    notes: string | null;
}

export interface OutsourceQueueItem {
    id: string;
    order_id: string;
    invoice_id: string;
    invoice_number: string | null;
    branch: { id: string; name: string } | null;
    customer: { id: string; name: string; phone: string | null } | null;
    product: string | null;
    file_name: string | null;
    notes: string | null;
    quantity: string;
    order_status: number;
    outsource_status: 'at_vendor' | 'received' | 'cancelled' | null;
    outsource_vendor_name: string | null;
    outsource_supplier_id: string | null;
    outsource_cost: string | null;
    outsource_sent_at: string | null;
    outsource_received_at: string | null;
    outsource_notes: string | null;
    ordered_at: string;
    effective_deadline: string | null;
}

export interface Payment {
    id: string;
    amount: string;
    cash_received: string | null;
    change_amount: string | null;
    payment_method: string;
    type: string;
    cashier_name: string;
    cashier_id?: string | null;
    created_at: string;
}

export interface Invoice {
    id: string;
    invoice_number: string;
    branch: {
        id: string;
        name: string;
        address?: string | null;
        phone?: string | null;
        receipt_settings?: ReceiptSettings;
    } | null;
    customer: {
        id: string;
        name: string;
        phone: string | null;
        address?: string | null;
        email?: string | null;
        type?: string | null;
        institution?: string | null;
    } | null;
    designer: { id: string; name: string } | null;
    created_date: string;
    deadline: string | null;
    status: number;
    pickup_status: number;
    pickup_date: string | null;
    follow_up: boolean;
    follow_up_note: string | null;
    cancelled_at: string | null;
    cancel_reason: string | null;
    cancel_fault?: 'customer_fault' | 'shop_fault' | null;
    forfeited_amount?: string;
    refunded_amount?: string;
    refunds?: InvoiceRefund[];
    source: number;
    priority: number;
    priority_fee_type: 'percent' | 'flat' | null;
    priority_fee_value: string;
    priority_fee: string;
    delivery_method?: 'pickup' | 'delivery';
    delivery_fee?: string;
    delivery_address?: string | null;
    delivery_courier?: string | null;
    delivery_tracking_number?: string | null;
    discount: string;
    dp_amount: string;
    accounts_receivable: string;
    grand_total: string;
    total_cost?: string;
    total_profit?: string;
    orders?: Order[];
    payments?: Payment[];
    effective_min_dp_percent?: string;
    min_dp_override_percent?: string | null;
    min_dp_override_reason?: string | null;
}

export interface Expense {
    id: string;
    branch_id: string | null;
    branch: { id: string; name: string } | null;
    incurred_at: string;
    amount: string;
    description: string | null;
    cashier_name: string | null;
    category: string;
    payment_method: string;
    voided_at: string | null;
    voided_by: { id: string; name: string } | null;
    void_reason: string | null;
}

export interface CashierShiftSummary {
    cash_payments_total: string;
    transfer_payments_total: string;
    qris_payments_total: string;
    cash_expenses_total: string;
    cash_refunds_total: string;
    expected_cash: string;
}

export interface CashierShift extends CashierShiftSummary {
    id: string;
    branch: { id: string; name: string } | null;
    cashier: { id: string; name: string } | null;
    closed_by: { id: string; name: string } | null;
    status: 'open' | 'closed';
    opened_at: string;
    closed_at: string | null;
    opening_cash: string;
    counted_cash: string | null;
    variance: string | null;
    notes: string | null;
}

export interface ProductionQueueItem {
    id: string;
    file_name: string | null;
    notes: string | null;
    area: string;
    quantity: string;
    material_id: string | null;
    material?: string | null;
    ordered_at: string;
    deadline?: string | null;
    effective_deadline?: string | null;
    is_outsourced?: boolean;
    status: number;
    pickup_status: number;
    priority: number;
    is_actionable: boolean;
    blocked_reasons: Array<'payment' | 'design'>;
    requires_design: boolean;
    design_status: number;
    has_waste: boolean;
    invoice: {
        id: string;
        invoice_number: string;
        deadline: string | null;
        pickup_status: number;
        customer: { id: string; name: string } | null;
        designer: { id: string; name: string } | null;
    } | null;
    operator: { id: string; name: string } | null;
}

export interface DesignQueueItem {
    id: string;
    invoice_number: string | null;
    customer_name: string | null;
    customer_phone?: string | null;
    product_name: string | null;
    file_name: string | null;
    notes: string | null;
    area: string;
    quantity: string;
    ordered_at: string;
    deadline: string | null;
    effective_deadline?: string | null;
    is_outsourced?: boolean;
    priority: number;
    status: number;
    invoice_status: number | null;
    design_status: number;
    designer?: { id: string; name: string } | null;
    designer_id: string | null;
    invoice_designer?: { id: string; name: string } | null;
}

export interface Waste {
    id: string;
    branch: { id: string; name: string } | null;
    material: { id: string; name: string; unit: string } | null;
    order_id: string | null;
    designer: { id: string; name: string } | null;
    operator: { id: string; name: string } | null;
    quantity: string;
    dimensions: string | null;
    notes: string | null;
    logged_at: string;
}

export interface ActivityLog {
    id: string;
    branch: { id: string; name: string } | null;
    user: { id: string; name: string } | null;
    username: string;
    role: string;
    action: string;
    description: string;
    model_type: string | null;
    model_id: string | null;
    payload?: Record<string, unknown> | null;
    ip_address: string | null;
    user_agent?: string | null;
    has_payload?: boolean;
    created_at: string;
}

export type BackupStatus = 'queued' | 'running' | 'success' | 'partial' | 'failed';
export type BackupDestination = 'local' | 'remote' | 'both';
export type BackupTrigger = 'manual' | 'scheduled';

export interface BackupMeta {
    remote_skipped?: boolean;
    retention_error?: string;
    pruned?: Record<string, number>;
    duration_ms?: number;
    [key: string]: unknown;
}

export interface Backup {
    id: string;
    trigger: BackupTrigger;
    destination: BackupDestination;
    status: BackupStatus;
    filename: string | null;
    size_bytes: number | null;
    sha256: string | null;
    verified_at: string | null;
    local_available: boolean;
    remote_available: boolean;
    is_pinned: boolean;
    error: string | null;
    user: { id: string; name: string } | null;
    started_at: string | null;
    finished_at: string | null;
    created_at: string;
    meta: BackupMeta | null;
}

export interface BackupSettings {
    local_enabled: boolean;
    local_time: string;
    remote_enabled: boolean;
    remote_time: string;
    local_daily_days: number;
    local_weekly_weeks: number;
    local_monthly_months: number;
    local_yearly_years: number;
    remote_daily_days: number;
    remote_weekly_weeks: number;
    remote_monthly_months: number;
    remote_yearly_years: number;
    local_usage_bytes: number;
    remote_usage_bytes: number;
    remote_quota_bytes: number;
    remote_usage_percent: number;
    remote_configured: boolean;
    pinned_count: number;
}

export interface BackupAlert {
    backup_id: string;
    status: string;
    trigger: string;
    created_at: string;
    stale: boolean;
    error: string | null;
}

export interface Sparkline {
    points: number[];
    labels: string[];
}

export interface Leader {
    id: string;
    name: string;
    branch_name?: string | null;
    order_count: number;
    revenue: string;
    average_order_value: string;
    waste_count: number;
    waste_cost?: string;
}

export type DashboardPeriod = 'daily' | 'weekly' | 'monthly';

export interface ProductionStatusCounts {
    queued: number;
    processing: number;
    completed: number;
    failed: number;
    outsourced_active?: number;
}

export interface LowStockItem {
    material_id: string;
    material_name: string;
    unit: string;
    branch_id: string;
    branch_name: string;
    current_stock: string;
    min_stock: string;
}

export interface OwnerDashboard {
    role: 'owner';
    period: DashboardPeriod;
    finance: {
        revenue: string;
        cash_collected: string;
        refunds_total?: string;
        total_cost: string;
        net_profit: string;
        expenses: string;
        receivables: string;
    };
    order_count: number;
    production: ProductionStatusCounts;
    sparkline: Sparkline;
    low_stock_count: number;
    low_stock_items: LowStockItem[];
    backup_alert: BackupAlert | null;
}

export interface ManagerDashboard {
    role: 'manager';
    period: DashboardPeriod;
    finance: {
        revenue: string;
        cash_collected: string;
        refunds_total?: string;
        expenses: string;
        receivables: string;
    };
    order_count: number;
    production: ProductionStatusCounts;
    counts: {
        materials: number;
        staff: number;
        product_quantity_discounts: number;
    };
    stock_ledgers: StockLedger[];
    expenses: Expense[];
    leaderboard: Leader[];
    low_stock_count: number;
    low_stock_items: LowStockItem[];
}

export interface CashierDashboard {
    role: 'cashier';
    stats: {
        awaiting_checkout: number;
        dp_collected_today: string;
        settlements_today: string;
        expenses_today: string;
    };
    billing_queue: Invoice[];
    pickup_queue: Invoice[];
    expenses: Expense[];
}

export interface DesignerDashboard {
    role: 'designer';
    stats: {
        invoices_today: number;
        grand_total_today: string;
    };
    recent_invoices: Invoice[];
}

export interface WasteByUnit {
    unit: string;
    quantity: number;
}

export interface ProductionDashboard {
    role: 'production';
    queued: number;
    processing: number;
    completed_today: number;
    waste_today_by_unit: WasteByUnit[];
    queue: ProductionQueueItem[];
}

export type DashboardPayload =
    | OwnerDashboard
    | ManagerDashboard
    | CashierDashboard
    | DesignerDashboard
    | ProductionDashboard;

export interface GrossRevenuePaymentRow {
    id: string;
    invoice_number: string | null;
    customer_name: string | null;
    branch_name: string | null;
    payment_method: string;
    amount: string;
    created_at: string;
}

export interface GrossRevenueRefundRow {
    id: string;
    invoice_number: string | null;
    customer_name: string | null;
    branch_name: string | null;
    refund_method: string;
    amount: string;
    reason: string;
    refunded_at: string;
}

export interface WastedMaterialRow {
    id: string;
    branch_name?: string | null;
    material: { id: string; name: string; unit: string; cost: string } | null;
    quantity: string;
    wasted_cost: string;
    logged_at: string;
    operator: string | null;
}

export interface GrossRevenueReport {
    grand_total: string;
    cash_total: string;
    transfer_total: string;
    qris_total: string;
    refunds_total?: string;
    payments: Paginated<GrossRevenuePaymentRow>;
    refunds: Paginated<GrossRevenueRefundRow>;
}

export interface BaseCostReport {
    total_hpp: string;
    invoice_cost_total: string;
    wasted_cost_total: string;
    outsource_cost_total: string;
    inhouse_cost_total: string;
    invoices: Paginated<Invoice>;
    wasted_materials: Paginated<WastedMaterialRow>;
}

export interface NetProfitReport {
    net_profit: string;
    revenue: string;
    cash_collected: string;
    refunds_total?: string;
    total_hpp: string;
    invoice_cost_total: string;
    wasted_cost_total: string;
    outsource_cost_total: string;
    inhouse_cost_total: string;
    expenses_total: string;
    margin_rate: number;
    invoices: Paginated<Invoice>;
    wasted_materials: Paginated<WastedMaterialRow>;
    expenses: Paginated<Expense>;
}

export interface ExpenseReport {
    expenses_total: string;
    by_category: Record<string, string>;
    by_payment_method: Record<string, string>;
    expenses: Paginated<Expense>;
}

export interface LeaderboardReport {
    leaders: Paginated<Leader>;
}

export interface CashflowByMethod {
    in: string;
    out: string;
    net: string;
    refunds: string;
    expenses: string;
    purchases: string;
}

export interface CashflowEntry {
    date: string;
    branch_name: string;
    direction: 'in' | 'out';
    category: string;
    reference: string;
    description: string;
    payment_method: string;
    amount: string;
}

export interface CashflowReport {
    total_in: string;
    total_out: string;
    net_cashflow: string;
    payments_total: string;
    refunds_total: string;
    expenses_total: string;
    direct_purchases_total: string;
    supplier_payments_total: string;
    by_method: Record<string, CashflowByMethod>;
    entries: Paginated<CashflowEntry>;
}

export type ReceivablesAgingBucketKey = '0_7' | '8_30' | '31_60' | 'over_60';

export interface ReceivablesAgingSummary {
    total_receivable: string;
    invoice_count: number;
    overdue_count: number;
    overdue_total: string;
    buckets: Record<ReceivablesAgingBucketKey, { count: number; total: string }>;
}

export interface ReceivablesAgingCustomer {
    customer_id: string | null;
    customer_name: string;
    customer_phone: string | null;
    customer_type: string | null;
    invoice_count: number;
    overdue_count: number;
    total_receivable: string;
    oldest_invoice_date: string;
}

export interface ReceivablesAgingInvoice {
    id: string;
    invoice_number: string;
    branch_id: string;
    branch_name: string;
    customer_id: string;
    customer_name: string;
    customer_phone: string | null;
    created_date: string;
    deadline: string | null;
    age_days: number;
    bucket: ReceivablesAgingBucketKey;
    is_overdue: boolean;
    status: number;
    grand_total: string;
    dp_amount: string;
    accounts_receivable: string;
    follow_up: boolean;
    branch_payment_info: string | null;
}

export interface ReceivablesAgingReport {
    as_of: string;
    summary: ReceivablesAgingSummary;
    by_customer: ReceivablesAgingCustomer[];
    invoices: Paginated<ReceivablesAgingInvoice>;
}

export interface WasteReportSummary {
    total_waste_cost: string;
    total_records: number;
    total_quantity_by_unit: Array<{ unit: string; quantity: number }>;
}

export interface WasteReportMaterial {
    material_id: string;
    material_name: string;
    unit: string;
    total_quantity: number;
    total_cost: string;
}

export interface WasteReportItem {
    id: string;
    logged_at: string;
    branch_name: string | null;
    material: { id: string; name: string; unit: string } | null;
    order_id: string | null;
    invoice_number: string | null;
    quantity: string;
    unit_cost: string;
    wasted_cost: string;
    operator_name: string | null;
    designer_name: string | null;
    dimensions: string | null;
    notes: string | null;
}

export interface WasteReport {
    summary: WasteReportSummary;
    by_material: WasteReportMaterial[];
    items: Paginated<WasteReportItem>;
}

export interface CustomerSummaryResponse {
    customer: Customer;
    summary: {
        invoice_count: number;
        cancelled_count: number;
        total_spent: string;
        total_paid: string;
        outstanding_receivable: string;
        last_order_date: string | null;
    };
    recent_invoices: Paginated<Invoice>;
}
