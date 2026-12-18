import { apiDownload, apiFetch } from '../lib/api';
import type {
    ActivityLog,
    Attribute,
    AttributeCollectionResponse,
    AttributeType,
    Backup,
    BackupSettings,
    BaseCostReport,
    Branch,
    BulkPriceUpdateResponse,
    CashflowReport,
    CashierShift,
    Category,
    CopyAttributeMultiResponse,
    CopyProductMultiResponse,
    Customer,
    CustomerSummaryResponse,
    DashboardPayload,
    DesignQueueItem,
    Expense,
    ExpenseReport,
    GrossRevenueReport,
    InventoryValuationResponse,
    Invoice,
    LeaderboardReport,
    Material,
    MaterialPage,
    NetProfitReport,
    Order,
    OutsourceQueueItem,
    Paginated,
    Payment,
    Product,
    ProductQuantityDiscount,
    ProductSimulationResponse,
    ProductionQueueItem,
    Purchase,
    PurchasePage,
    PurchasePayment,
    PurchaseReturn,
    ReceivablesAgingBucketKey,
    ReceivablesAgingReport,
    StockLedger,
    StockOpname,
    StockTransfer,
    Supplier,
    TransferBranchOption,
    UserRecord,
    Waste,
    WasteReport,
} from './types';

type QueryValue = string | number | boolean | null | undefined;
type QueryParams = Record<string, QueryValue>;

function queryString(params: object = {}): string {
    const search = new URLSearchParams();

    for (const [key, value] of Object.entries(params)) {
        if (value !== undefined && value !== null && value !== '') {
            search.set(key, String(value));
        }
    }

    const query = search.toString();

    return query ? `?${query}` : '';
}

export type ReportType =
    | 'gross-revenue'
    | 'base-cost'
    | 'net-profit'
    | 'expenses'
    | 'cashflow'
    | 'receivables-aging'
    | 'waste';
export type ReportExportFormat = 'xlsx' | 'pdf';

export interface ReportParams {
    period?: string;
    branch_id?: string;
    start_date: string;
    end_date: string;
    category?: string;
    payment_method?: string;
}

export interface GrossRevenueReportParams extends ReportParams {
    payments_page?: number;
    payments_per_page?: number;
    refunds_page?: number;
    refunds_per_page?: number;
}

export interface BaseCostReportParams extends ReportParams {
    invoices_page?: number;
    invoices_per_page?: number;
    wasted_materials_page?: number;
    wasted_materials_per_page?: number;
}

export interface NetProfitReportParams extends ReportParams {
    invoices_page?: number;
    invoices_per_page?: number;
    wasted_materials_page?: number;
    wasted_materials_per_page?: number;
    expenses_page?: number;
    expenses_per_page?: number;
}

export interface ExpenseReportParams extends ReportParams {
    expenses_page?: number;
    expenses_per_page?: number;
}

export interface CashflowReportParams extends ReportParams {
    entries_page?: number;
    entries_per_page?: number;
}

export interface LeaderboardReportParams extends Partial<ReportParams> {
    page?: number;
    per_page?: number;
}

export interface ReceivablesAgingParams {
    branch_id?: string;
    bucket?: ReceivablesAgingBucketKey;
    overdue_only?: 0 | 1;
    customer_id?: string;
    search?: string;
    per_page?: number;
    page?: number;
    sort?: 'created_date' | 'deadline' | 'accounts_receivable' | 'grand_total';
    direction?: 'asc' | 'desc';
}

export interface WasteReportParams extends ReportParams {
    material_id?: string;
    designer_id?: string;
    search?: string;
    per_page?: number;
    page?: number;
    sort?: 'logged_at' | 'quantity';
    direction?: 'asc' | 'desc';
}

export type ReportExportParams = ReportParams | ReceivablesAgingParams | WasteReportParams;

export interface PageParams {
    page?: number;
    search?: string;
}

export interface PickupInvoicePayload {
    pickup_date?: string;
    order_ids?: string[];
}

export interface CancelInvoicePayload {
    reason: string;
    fault?: 'customer_fault' | 'shop_fault';
    refund_method?: 'Cash' | 'Transfer' | 'QRIS';
    refund_amount?: number | string;
    refund_notes?: string;
}

export interface UpdateInvoiceDeliveryPayload {
    delivery_method?: 'pickup' | 'delivery';
    delivery_address?: string | null;
    delivery_courier?: string | null;
    delivery_tracking_number?: string | null;
}

export interface AssignOutsourcePayload {
    supplier_id?: string | null;
    vendor_name?: string;
    outsource_cost: number | string;
    notes?: string;
}

export interface ReceiveOutsourcePayload {
    actual_cost?: number | string;
    notes?: string;
}

export interface OpenCashierShiftPayload {
    opening_cash: number | string;
}

export interface CloseCashierShiftPayload {
    counted_cash: number | string;
    notes?: string;
}

export interface QuoteOptions {
    categories: Category[];
    products: Product[];
    materials: Array<{ id: string; name: string; type: string | null; dimensions: string | null }>;
    attributes: Attribute[];
    attribute_types: AttributeType[];
    priority_surcharges: {
        high: { type: 'percent' | 'flat'; value: string };
        urgent: { type: 'percent' | 'flat'; value: string };
    };
}

export type BranchSettingsPayload = Partial<
    Pick<
        Branch,
        | 'address'
        | 'phone'
        | 'reseller_discount_percent'
        | 'min_dp_percent'
        | 'priority_high_fee_type'
        | 'priority_high_fee_value'
        | 'priority_urgent_fee_type'
        | 'priority_urgent_fee_value'
    >
> & {
    receipt_paper_width?: '80mm' | '58mm';
    receipt_header_note?: string | null;
    receipt_payment_info?: string | null;
    receipt_terms?: string[] | null;
    receipt_footer?: string | null;
};

export interface Quote {
    unit_price: string;
    unit_cost?: string;
    charge_multiplier: number;
    area: number;
    quantity: number;
    quantity_discount_percent: string;
    discount_amount: string;
    subtotal: string;
    applied_unit_price?: string;
    setup_fee?: string;
    bom_sell?: string;
    tier_pricing_mode?: 'percent_discount' | 'fixed_unit_price';
    min_charge_applied?: boolean;
    sides?: number;
    page_count?: number;
    variant_id?: string | null;
}

type MutationBody = object | undefined;

function mutate<T>(path: string, method: string, body?: MutationBody, init?: RequestInit): Promise<T> {
    return apiFetch<T>(path, {
        ...init,
        method,
        body: body === undefined ? undefined : JSON.stringify(body),
    });
}

export const api = {
    dashboard: (params: QueryParams = {}) =>
        apiFetch<DashboardPayload>(`/dashboard${queryString(params)}`),

    branches: (params: QueryParams = {}) =>
        apiFetch<Paginated<Branch>>(`/branches${queryString(params)}`),
    branchSettings: () => apiFetch<{ branch: Branch }>('/branch-settings'),
    updateBranchSettings: (data: BranchSettingsPayload) =>
        mutate<{ branch: Branch }>('/branch-settings', 'PUT', data),

    users: (params: QueryParams = {}) =>
        apiFetch<Paginated<UserRecord>>(`/users${queryString(params)}`),

    categories: (params: QueryParams = {}) =>
        apiFetch<Paginated<Category>>(`/categories${queryString(params)}`),

    attributes: (params: QueryParams = {}) =>
        apiFetch<AttributeCollectionResponse>(`/attributes${queryString(params)}`),

    attributeTypes: (params: QueryParams = {}) =>
        apiFetch<Paginated<AttributeType>>(`/attribute-types${queryString(params)}`),

    products: (params: QueryParams = {}) =>
        apiFetch<Paginated<Product>>(`/products${queryString(params)}`),

    materials: <T = Material>(params: QueryParams = {}) =>
        apiFetch<MaterialPage<T>>(`/materials${queryString(params)}`),

    productQuantityDiscounts: (params: QueryParams = {}) =>
        apiFetch<Paginated<ProductQuantityDiscount>>(
            `/product-quantity-discounts${queryString(params)}`
        ),

    stockLedgers: (params: QueryParams = {}) =>
        apiFetch<Paginated<StockLedger>>(`/stock-ledgers${queryString(params)}`),

    exportStockLedgers: (params: QueryParams & { format: 'xlsx' | 'csv' }) =>
        apiDownload(
            `/stock-ledgers/export${queryString(params)}`,
            `buku-stok.${params.format}`
        ),

    purchases: (params: QueryParams = {}) =>
        apiFetch<PurchasePage>(`/purchases${queryString(params)}`),

    exportPurchases: (params: QueryParams & { format: 'xlsx' | 'csv' }) =>
        apiDownload(`/purchases/export${queryString(params)}`, `pembelian.${params.format}`),

    suppliers: (params: QueryParams = {}) =>
        apiFetch<Paginated<Supplier>>(`/suppliers${queryString(params)}`),

    supplier: (id: string) => apiFetch<{ supplier: Supplier }>(`/suppliers/${id}`),

    inventoryValuation: (params: QueryParams = {}) =>
        apiFetch<InventoryValuationResponse>(`/inventory/valuation${queryString(params)}`),

    exportInventoryValuation: (params: QueryParams & { format: 'xlsx' | 'csv' }) =>
        apiDownload(
            `/inventory/valuation/export${queryString(params)}`,
            `valuasi-stok.${params.format}`
        ),

    stockTransfers: (params: QueryParams = {}) =>
        apiFetch<Paginated<StockTransfer>>(`/stock-transfers${queryString(params)}`),

    stockTransfer: (id: string) =>
        apiFetch<{ transfer: StockTransfer }>(`/stock-transfers/${id}`),

    stockTransferBranchOptions: () =>
        apiFetch<TransferBranchOption[]>('/stock-transfers/branch-options'),

    stockOpnames: (params: QueryParams = {}) =>
        apiFetch<Paginated<StockOpname>>(`/stock-opnames${queryString(params)}`),

    stockOpname: (id: string) => apiFetch<{ opname: StockOpname }>(`/stock-opnames/${id}`),

    invoices: (params: QueryParams = {}) =>
        apiFetch<Paginated<Invoice>>(`/invoices${queryString(params)}`),

    invoice: (id: string) => apiFetch<{ invoice: Invoice }>(`/invoices/${id}`),

    ticket: (id: string) => apiFetch<{ invoice: Invoice }>(`/invoices/${id}/ticket`),

    receipt: (id: string) => apiFetch<{ invoice: Invoice }>(`/invoices/${id}/receipt`),

    expenses: (params: QueryParams = {}) =>
        apiFetch<Paginated<Expense>>(`/expenses${queryString(params)}`),

    productionQueue: (params: QueryParams = {}) =>
        apiFetch<Paginated<ProductionQueueItem>>(`/production/queue${queryString(params)}`),

    designQueue: (params: QueryParams = {}) =>
        apiFetch<Paginated<DesignQueueItem>>(`/design/queue${queryString(params)}`),

    waste: (params: QueryParams = {}) =>
        apiFetch<Paginated<Waste>>(`/waste${queryString(params)}`),

    auditLogs: (params: QueryParams = {}) =>
        apiFetch<Paginated<ActivityLog>>(`/audit-logs${queryString(params)}`),

    auditLog: (id: string) => apiFetch<{ activity_log: ActivityLog }>(`/audit-logs/${id}`),

    exportAuditLogs: (params: QueryParams & { format: 'xlsx' | 'csv' }) => {
        const scope =
            typeof params.branch_id === 'string'
            && params.branch_id !== ''
            && params.branch_id !== 'all'
                ? 'cabang'
                : 'all';

        return apiDownload(
            `/audit-logs/export${queryString(params)}`,
            `jejak-audit-${scope}.${params.format}`
        );
    },

    backups: (params: QueryParams = {}) =>
        apiFetch<Paginated<Backup>>(`/backups${queryString(params)}`),

    createBackup: () =>
        mutate<{ message: string; backup: Backup }>('/backups', 'POST'),

    pinBackup: (id: string, pinned: boolean) =>
        mutate<{ backup: Backup }>(`/backups/${id}/pin`, 'PATCH', { pinned }),

    pruneBackups: () =>
        mutate<{
            message: string;
            pruned: { local: number; remote: number };
            errors: Record<string, string>;
            settings: BackupSettings;
        }>('/backups/prune', 'POST'),

    deleteBackup: (id: string) => mutate<void>(`/backups/${id}`, 'DELETE'),

    backupSettings: () =>
        apiFetch<{ settings: BackupSettings }>('/backup-settings'),

    updateBackupSettings: (data: MutationBody) =>
        mutate<{ settings: BackupSettings }>('/backup-settings', 'PUT', data),

    testR2: () =>
        mutate<{ ok: boolean; message: string }>('/backup-settings/test-r2', 'POST'),

    report: {
        grossRevenue: (params: GrossRevenueReportParams) =>
            apiFetch<GrossRevenueReport>(`/reports/gross-revenue${queryString(params)}`),

        baseCost: (params: BaseCostReportParams) =>
            apiFetch<BaseCostReport>(`/reports/base-cost${queryString(params)}`),

        netProfit: (params: NetProfitReportParams) =>
            apiFetch<NetProfitReport>(`/reports/net-profit${queryString(params)}`),

        expenses: (params: ExpenseReportParams) =>
            apiFetch<ExpenseReport>(`/reports/expenses${queryString(params)}`),

        cashflow: (params: CashflowReportParams) =>
            apiFetch<CashflowReport>(`/reports/cashflow${queryString(params)}`),

        receivablesAging: (params: ReceivablesAgingParams = {}) =>
            apiFetch<ReceivablesAgingReport>(
                `/reports/receivables-aging${queryString(params)}`
            ),

        waste: (params: WasteReportParams) =>
            apiFetch<WasteReport>(`/reports/waste${queryString(params)}`),

        sparkline: (params: QueryParams = {}) =>
            apiFetch<{ points: number[]; labels: string[] }>(
                `/reports/sparkline${queryString(params)}`
            ),

        leaderboard: (params: LeaderboardReportParams = {}) =>
            apiFetch<LeaderboardReport>(
                `/reports/designer-leaderboard${queryString(params)}`
            ),

        exportReport: (
            type: ReportType,
            params: ReportExportParams & { format: ReportExportFormat }
        ) => {
            const startDate = 'start_date' in params ? params.start_date : '';
            const endDate = 'end_date' in params ? params.end_date : '';
            const filename =
                typeof startDate === 'string'
                && startDate !== ''
                && typeof endDate === 'string'
                && endDate !== ''
                    ? `laporan-${type}-${startDate}_${endDate}.${params.format}`
                    : `laporan-${type}.${params.format}`;

            return apiDownload(
                `/reports/${type}/export${queryString(params)}`,
                filename
            );
        },
    },

    quoteOptions: (params: QueryParams = {}) =>
        apiFetch<QuoteOptions>(`/quotes/options${queryString(params)}`),

    quote: (data: MutationBody, init?: RequestInit) => mutate<{ quote: Quote }>('/quotes', 'POST', data, init),

    customers: (params: QueryParams = {}) =>
        apiFetch<Paginated<Customer>>(`/customers${queryString(params)}`),

    customerSummary: (id: string, params: QueryParams = {}) =>
        apiFetch<CustomerSummaryResponse>(`/customers/${id}/summary${queryString(params)}`),

    createCustomer: (data: MutationBody) =>
        mutate<{ customer: Customer }>('/customers', 'POST', data),

    updateCustomer: (id: string, data: MutationBody) =>
        mutate<{ customer: Customer }>(`/customers/${id}`, 'PUT', data),

    archiveCustomer: (id: string) => mutate<void>(`/customers/${id}`, 'DELETE'),

    restoreCustomer: (id: string) =>
        mutate<{ customer: Customer }>(`/customers/${id}/restore`, 'POST'),

    createInvoice: (data: MutationBody) =>
        mutate<{ invoice: Invoice }>('/invoices', 'POST', data),

    updateInvoiceItems: (invoiceId: string, data: MutationBody) =>
        mutate<{ invoice: Invoice }>(`/invoices/${invoiceId}/items`, 'PUT', data),

    downPayment: (invoiceId: string, data: MutationBody) =>
        mutate<{ payment: Payment; invoice: Invoice }>(
            `/invoices/${invoiceId}/down-payments`,
            'POST',
            data
        ),

    settle: (invoiceId: string, data: MutationBody) =>
        mutate<{ payment: Payment | null; invoice: Invoice }>(
            `/invoices/${invoiceId}/settlements`,
            'POST',
            data
        ),

    pickup: (invoiceId: string, data?: PickupInvoicePayload) =>
        mutate<{ invoice: Invoice }>(`/invoices/${invoiceId}/pickup`, 'POST', data),

    cancelInvoice: (invoiceId: string, data: CancelInvoicePayload) =>
        mutate<{ invoice: Invoice }>(`/invoices/${invoiceId}/cancel`, 'POST', data),

    updateInvoiceDelivery: (invoiceId: string, data: UpdateInvoiceDeliveryPayload) =>
        mutate<{ invoice: Invoice }>(`/invoices/${invoiceId}/delivery`, 'PATCH', data),

    followUpInvoice: (
        invoiceId: string,
        data: { follow_up: boolean; follow_up_note?: string }
    ) =>
        mutate<{ invoice: Invoice }>(`/invoices/${invoiceId}/follow-up`, 'PATCH', data),

    overrideInvoiceDp: (
        invoiceId: string,
        data: { min_dp_percent: number | null; reason?: string }
    ) =>
        mutate<{ invoice: Invoice }>(`/invoices/${invoiceId}/dp-override`, 'PATCH', data),

    applyInvoiceDiscount: (invoiceId: string, data: { discount: number; reason: string }) =>
        mutate<{ invoice: Invoice }>(`/invoices/${invoiceId}/discount`, 'PATCH', data),

    createExpense: (data: MutationBody) =>
        mutate<{ expense: Expense }>('/expenses', 'POST', data),

    voidExpense: (expenseId: string, data: { reason: string }) =>
        mutate<{ expense: Expense }>(`/expenses/${expenseId}/void`, 'POST', data),

    createPurchase: (data: MutationBody) =>
        mutate<{ purchase: Purchase }>('/purchases', 'POST', data),

    payPurchase: (id: string, data: MutationBody) =>
        mutate<{ payment: PurchasePayment; purchase: Purchase }>(
            `/purchases/${id}/payments`,
            'POST',
            data
        ),

    voidPurchase: (id: string, data: MutationBody) =>
        mutate<{ purchase: Purchase }>(`/purchases/${id}/void`, 'POST', data),

    returnPurchase: (id: string, data: MutationBody) =>
        mutate<{ purchase: Purchase; purchase_return: PurchaseReturn }>(
            `/purchases/${id}/returns`,
            'POST',
            data
        ),

    createSupplier: (data: MutationBody) =>
        mutate<{ supplier: Supplier }>('/suppliers', 'POST', data),

    updateSupplier: (id: string, data: MutationBody) =>
        mutate<{ supplier: Supplier }>(`/suppliers/${id}`, 'PUT', data),

    toggleSupplierStatus: (id: string) =>
        mutate<{ supplier: Supplier }>(`/suppliers/${id}/status`, 'PATCH'),

    deleteSupplier: (id: string) => mutate<void>(`/suppliers/${id}`, 'DELETE'),

    restoreSupplier: (id: string) =>
        mutate<{ supplier: Supplier }>(`/suppliers/${id}/restore`, 'POST'),

    createStockTransfer: (data: MutationBody) =>
        mutate<{ transfer: StockTransfer }>('/stock-transfers', 'POST', data),

    receiveStockTransfer: (id: string) =>
        mutate<{ transfer: StockTransfer }>(`/stock-transfers/${id}/receive`, 'POST'),

    cancelStockTransfer: (id: string, data: MutationBody) =>
        mutate<{ transfer: StockTransfer }>(`/stock-transfers/${id}/cancel`, 'POST', data),

    createStockOpname: (data: MutationBody) =>
        mutate<{ opname: StockOpname }>('/stock-opnames', 'POST', data),

    updateStockOpname: (id: string, data: MutationBody) =>
        mutate<{ opname: StockOpname }>(`/stock-opnames/${id}`, 'PUT', data),

    finalizeStockOpname: (id: string) =>
        mutate<{ opname: StockOpname }>(`/stock-opnames/${id}/finalize`, 'POST'),

    cancelStockOpname: (id: string) =>
        mutate<{ opname: StockOpname }>(`/stock-opnames/${id}/cancel`, 'POST'),

    adjustMaterialStock: (id: string, data: MutationBody) =>
        mutate<{ material: Material }>(`/materials/${id}/adjustments`, 'POST', data),

    copyProduct: (id: string, data: MutationBody) =>
        mutate<{ product: Product }>(`/products/${id}/copy`, 'POST', data),

    copyProductMulti: (id: string, data: MutationBody) =>
        mutate<CopyProductMultiResponse>(`/products/${id}/copy-multi`, 'POST', data),

    simulateProduct: (id: string, data: MutationBody, init?: RequestInit) =>
        mutate<ProductSimulationResponse>(`/products/${id}/simulate`, 'POST', data, init),

    bulkUpdatePrice: (data: MutationBody) =>
        mutate<BulkPriceUpdateResponse>('/catalog/bulk-price', 'POST', data),

    copyAttribute: (id: string, data: MutationBody) =>
        mutate<{ attribute: Attribute }>(`/attributes/${id}/copy`, 'POST', data),

    copyAttributeMulti: (id: string, data: MutationBody) =>
        mutate<CopyAttributeMultiResponse>(`/attributes/${id}/copy-multi`, 'POST', data),

    copyMaterial: (id: string, data: MutationBody) =>
        mutate<{ material: Material }>(`/materials/${id}/copy`, 'POST', data),

    setMaterialBranchPrice: (id: string, data: MutationBody) =>
        mutate<{ material: Material }>(`/materials/${id}/branch-price`, 'PATCH', data),

    startOrder: (orderId: string) =>
        mutate<{ order: ProductionQueueItem }>(`/orders/${orderId}/start`, 'POST'),

    completeOrder: (orderId: string) =>
        mutate<{ order: ProductionQueueItem }>(`/orders/${orderId}/complete`, 'POST'),

    failOrder: (
        orderId: string,
        data: {
            note: string;
            waste_mode?: 'none' | 'full' | 'partial';
            waste_items?: Array<{ material_id: string; quantity: number }>;
            designer_id?: string | null;
        }
    ) => mutate<{ order: ProductionQueueItem }>(`/orders/${orderId}/fail`, 'POST', data),

    reopenOrder: (orderId: string) =>
        mutate<{ order: ProductionQueueItem }>(`/orders/${orderId}/reopen`, 'POST'),

    updateDesignStatus: (orderId: string, data: { status: number; note?: string }) =>
        mutate<{ order: Order }>(`/orders/${orderId}/design-status`, 'PATCH', data),

    claimDesign: (orderId: string) =>
        mutate<{ order: Order }>(`/orders/${orderId}/design-claim`, 'POST'),

    releaseDesign: (orderId: string) =>
        mutate<{ order: Order }>(`/orders/${orderId}/design-claim`, 'DELETE'),

    updateOrderPriority: (orderId: string, data: { priority: number }) =>
        mutate<{ order: Order }>(`/orders/${orderId}/priority`, 'PATCH', data),

    outsourceQueue: (params: QueryParams = {}) =>
        apiFetch<Paginated<OutsourceQueueItem>>(`/outsource/queue${queryString(params)}`),

    assignOutsource: (orderId: string, data: AssignOutsourcePayload) =>
        mutate<{ order: Order }>(`/orders/${orderId}/outsource`, 'POST', data),

    receiveOutsource: (orderId: string, data: ReceiveOutsourcePayload) =>
        mutate<{ order: Order }>(`/orders/${orderId}/outsource-receive`, 'POST', data),

    cancelOutsource: (orderId: string) =>
        mutate<{ order: Order }>(`/orders/${orderId}/outsource`, 'DELETE'),

    cashierShifts: (params: QueryParams = {}) =>
        apiFetch<Paginated<CashierShift>>(`/cashier-shifts${queryString(params)}`),

    currentCashierShift: (params: QueryParams = {}) =>
        apiFetch<{ shift: CashierShift | null }>(`/cashier-shifts/current${queryString(params)}`),

    openCashierShift: (data: OpenCashierShiftPayload) =>
        mutate<{ shift: CashierShift }>('/cashier-shifts/open', 'POST', data),

    closeCashierShift: (shiftId: string, data: CloseCashierShiftPayload) =>
        mutate<{ shift: CashierShift }>(`/cashier-shifts/${shiftId}/close`, 'POST', data),

    wasteOptions: () =>
        apiFetch<{
            materials: Array<{ id: string; name: string; type: string | null; dimensions: string | null; unit: string }>;
            designers: Array<{ id: string; name: string }>;
        }>('/waste/options'),

    createWaste: (data: MutationBody) =>
        mutate<{ waste: Waste }>('/waste', 'POST', data),

    admin: {
        createBranch: (data: MutationBody) =>
            mutate<{ branch: Branch }>('/branches', 'POST', data),
        updateBranch: (id: string, data: MutationBody) =>
            mutate<{ branch: Branch }>(`/branches/${id}`, 'PUT', data),
        toggleBranch: (id: string) =>
            mutate<{ branch: Branch }>(`/branches/${id}/status`, 'PATCH'),
        deleteBranch: (id: string) => mutate<void>(`/branches/${id}`, 'DELETE'),

        createUser: (data: MutationBody) =>
            mutate<{ user: UserRecord }>('/users', 'POST', data),
        updateUser: (id: string, data: MutationBody) =>
            mutate<{ user: UserRecord }>(`/users/${id}`, 'PUT', data),
        toggleUser: (id: string) =>
            mutate<{ user: UserRecord }>(`/users/${id}/status`, 'PATCH'),
        resetUserPassword: (
            id: string,
            data: { password: string; password_confirmation: string }
        ) =>
            mutate<{ message: string; user: UserRecord }>(
                `/users/${id}/reset-password`,
                'POST',
                data
            ),
        revokeUserSessions: (id: string) =>
            mutate<{ message: string }>(`/users/${id}/revoke-sessions`, 'POST'),
        deleteUser: (id: string) => mutate<void>(`/users/${id}`, 'DELETE'),
        restoreUser: (id: string) =>
            mutate<{ user: UserRecord }>(`/users/${id}/restore`, 'POST'),

        similarMaterials: (name: string) =>
            apiFetch<{ data: Material[] }>(
                `/materials/similar${queryString({ name })}`
            ),
        createMaterial: (data: MutationBody) =>
            mutate<{ material: Material }>('/materials', 'POST', data),
        updateMaterial: (id: string, data: MutationBody) =>
            mutate<{ material: Material }>(`/materials/${id}`, 'PUT', data),
        deleteMaterial: (id: string) => mutate<void>(`/materials/${id}`, 'DELETE'),
        restoreMaterial: (id: string) =>
            mutate<{ material: Material }>(`/materials/${id}/restore`, 'POST'),
        restockMaterial: (id: string, data: MutationBody) =>
            mutate<{ material: Material }>(`/materials/${id}/stock`, 'POST', data),
        activateMaterial: (id: string, data: MutationBody) =>
            mutate<{ material: Material }>(`/materials/${id}/activate`, 'POST', data),
        setMaterialMinimumStock: (id: string, data: MutationBody) =>
            mutate<{ material: Material }>(`/materials/${id}/min-stock`, 'PATCH', data),
        setMaterialActive: (id: string, data: { is_active: boolean }) =>
            mutate<{ material: Material }>(`/materials/${id}/active`, 'PATCH', data),
        setMaterialBranchAvailability: (
            id: string,
            data: { branch_id?: string; is_active: boolean }
        ) =>
            mutate<{ material: Material }>(
                `/materials/${id}/branch-availability`,
                'PATCH',
                data
            ),

        createCategory: (data: MutationBody) =>
            mutate<{ category: Category }>('/categories', 'POST', data),
        updateCategory: (id: string, data: MutationBody) =>
            mutate<{ category: Category }>(`/categories/${id}`, 'PUT', data),

        createProduct: (data: MutationBody) =>
            mutate<{ product: Product }>('/products', 'POST', data),
        updateProduct: (id: string, data: MutationBody) =>
            mutate<{ product: Product }>(`/products/${id}`, 'PUT', data),
        deleteProduct: (id: string) => mutate<void>(`/products/${id}`, 'DELETE'),
        restoreProduct: (id: string) =>
            mutate<{ product: Product }>(`/products/${id}/restore`, 'POST'),

        createAttribute: (data: MutationBody) =>
            mutate<{ attribute: Attribute }>('/attributes', 'POST', data),
        updateAttribute: (id: string, data: MutationBody) =>
            mutate<{ attribute: Attribute }>(`/attributes/${id}`, 'PUT', data),

        createAttributeType: (data: MutationBody) =>
            mutate<{ attribute_type: AttributeType }>('/attribute-types', 'POST', data),
        updateAttributeType: (slug: string, data: MutationBody) =>
            mutate<{ attribute_type: AttributeType }>(`/attribute-types/${slug}`, 'PUT', data),

        createProductQuantityDiscount: (data: MutationBody) =>
            mutate<{ tier: ProductQuantityDiscount }>(
                '/product-quantity-discounts',
                'POST',
                data
            ),
        updateProductQuantityDiscount: (id: string, data: MutationBody) =>
            mutate<{ tier: ProductQuantityDiscount }>(
                `/product-quantity-discounts/${id}`,
                'PUT',
                data
            ),
        deleteProductQuantityDiscount: (id: string) =>
            mutate<void>(`/product-quantity-discounts/${id}`, 'DELETE'),
    },
};

async function fetchAllPages<T>(
    fetchPage: (page: number) => Promise<Paginated<T>>
): Promise<T[]> {
    const rows: T[] = [];
    let page = 1;

    for (;;) {
        const response = await fetchPage(page);

        if (response.data.length === 0) {
            break;
        }

        rows.push(...response.data);

        const lastPage = response.meta?.last_page ?? page;

        if (page >= lastPage) {
            break;
        }

        page += 1;
    }

    return rows;
}

export function fetchAllCategories(params: QueryParams = {}): Promise<Category[]> {
    return fetchAllPages((page) => api.categories({ ...params, page, per_page: 100 }));
}

export function fetchAllAttributeTypes(params: QueryParams = {}): Promise<AttributeType[]> {
    return fetchAllPages((page) => api.attributeTypes({ ...params, page, per_page: 100 }));
}
