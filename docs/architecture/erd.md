# Entity Relationship Diagram

- **Database:** PostgreSQL in production, SQLite in the automated test suite.
- **Keys:** All primary keys are UUID strings. Foreign keys are UUID strings.
- **Table naming:** Eloquent default pluralization, except `material_branch_stock`, which uses a singular table name.
- **Soft deletes:** Present on `branches`, `users`, `customers`, `products`, `materials`, `attributes`, and `suppliers`.
- **Target schema:** This diagram shows the as-built schema after Batch 5. PB-05/PB-07 inventory purchasing, stock-ledger traceability, material units, production failure, the Unit A catalog cleanup, the B1a material retirement flags, the B1b attribute types, the B2 product flags/pivots, B3 selling units, the B4 pricing redesign, the 2026-12-15 pricing v2 catalog schema, the Batch 3 inventory/purchases upgrade (suppliers, purchase conversion/WAC, Tempo payments/returns/void, stock transfers, stock opnames), and the Batch 5 operational workflow (partial pickup/deadline, refunds/delivery, Makloon, cashier shifts) are implemented; remaining target changes are tracked in `docs/requirements/implementation-gaps.md`.
- **Inventory and purchases (2026-12-15):** Six portable migrations implement Batch 3: `2026_12_15_000001_create_suppliers_table.php`; `2026_12_15_000002_add_purchase_conversion_to_materials_table.php` (`materials.purchase_unit` nullable and `materials.conversion_factor` `decimal(12,4)` default `1.0000`); `2026_12_15_000003_upgrade_purchases_and_purchase_items_tables.php` (additive purchase/line columns plus a portable backfill setting existing purchases to `paid_amount = total_amount`, `payment_method = Cash`, `payment_status = paid`); `2026_12_15_000004_create_purchase_payments_and_returns_tables.php`; `2026_12_15_000005_create_stock_transfers_tables.php`; and `2026_12_15_000006_create_stock_opnames_tables.php` (notes 54-59).
- **Operations completion (2026-11-30):** `products.requires_design`, `orders.requires_design`/`design_status`/`design_approved_at`/`priority`, and `invoices.cancelled_at`/`cancelled_by`/`cancel_reason`/`follow_up`/`follow_up_note` are implemented by `2026_11_30_000001_add_requires_design_to_products_table.php`, `2026_11_30_000002_add_design_and_priority_to_orders_table.php`, and `2026_11_30_000003_add_cancellation_and_follow_up_to_invoices_table.php`. Invoice status `3` and order status `4` are live values (notes 16, 17, and 36). **Priority scale (2026-12-01):** `2026_12_01_000001_normalize_order_priority_scale.php` supersedes the original default and range: legacy zero rows are remapped to `1`, the schema default becomes `1`, and the composite index `(invoice_id, priority)` is added; `down()` restores only that default. `2026_12_01_000002_compress_order_priority_scale.php` then compresses the data to a non-null `1`-`3` value (`1 Normal`, `2 Tinggi`, `3 Urgent`, default `1`) with no schema change; its `down()` is a lossy `3`/`4`/`5` spread (note 16). **Cash received (2026-12-01):** `2026_12_01_000003_add_cash_received_to_payments.php` adds nullable `payments.cash_received` (`decimal(15,2)`); `change_amount` is derived on read, not a column (note 8). **Invoice priority pricing (2026-12-14):** `2026_12_14_000002_add_priority_pricing_and_branch_priority_surcharges.php` adds the branch priority surcharge columns and the invoice `priority`/`priority_fee_type`/`priority_fee_value`/`priority_fee` snapshot, backfilling `invoices.priority` from the maximum order priority (note 45).
- **Expense accounting fixes (2026-12-01):** `expenses.type` is dropped and replaced by `payment_method`; `voided_at`/`voided_by`/`void_reason` are added and legacy `category` values are normalized by three new migrations. There is no `expenses.user_id` column (note 9).
- **Printing catalog and pricing (2026-12-04):** six migrations add `attributes.pricing_unit`/`material_usage_per_unit`, `attribute_product.pricing_unit`/`material_usage_per_unit`, `material_product.yield_quantity`, and `orders.design_mode`/`design_fee`; repair legacy global and duplicate attributes; make `attributes.branch_id` NOT NULL with partial `(branch_id, name)` unique indexes; and normalize the `Nota` category (notes 4, 11, 28, 32, 33, 35, 38-41).
- **Batch 4 pricing v2 (2026-12-15):** five portable migrations add `attribute_types.allow_multiple`, `attribute_type_product.is_required`, the products pricing v2 columns and partial SKU index, `product_bom_items` and `product_variants`, the tier fields `tier_basis`/`pricing_mode`/`unit_price`, and `orders.variant_id`/`variant_name`/`sides`/`page_count`/`setup_fee` (notes 46-50).
- **Batch 5 operational workflow v2 (2026-12-15):** four portable migrations add `orders.deadline` plus the `is_outsourced`/`outsource_*` columns (note 65), the `invoices.cancel_fault`/`forfeited_amount`/`refunded_amount` and `delivery_*` columns (note 66), the `invoice_refunds` table (note 67), and the `cashier_shifts` table (note 68). `invoices.pickup_status` also gains the value `2` (`Diambil Sebagian`) at the application layer; no new status column is added.
- **Pricing matrix removed:** `pricing`, `attribute_pricing`, and `orders.pricing_id` were dropped by `2026_11_27_000013` and `2026_11_27_000014`; their rows are unrecoverable and require a verified backup before deploy. Prices now compute from material and attribute rows plus global product quantity tiers, with six snapshots on each order (note 4). **B4 reversal:** branch pricing was deliberately not restored to those dropped tables. It is reintroduced through `products.branch_id` and per-branch `material_branch_stock.price`/`cost` overrides with global fallback (notes 4, 31, and 35).
- **Machine tables:** `machines` and `machine_pricing` are dropped by `2026_11_25_000002_drop_machines_tables.php`; their rows are unrecoverable.
- **API-first status:** The React refactor did not add domain tables. Sanctum adds `personal_access_tokens`; the purchase and stock-ledger tables and columns are implemented as described here, while the remaining business tables follow this target.
- **PB-10 tables:** `backups` (run history) and `backup_settings` (owner-editable singleton) are implemented by `2026_11_26_130000_create_backups_table.php`, `2026_11_26_130001_create_backup_settings_table.php`, and `2026_11_26_130002_make_backups_filename_nullable.php`. `activity_logs` gains a `created_at` index and a `nullOnDelete` branch FK.
- **Batch 2 admin ops (2026-12-15):** three portable additive migrations: `2026_12_15_000001_add_security_columns_to_users_table.php` adds `must_change_password` (boolean, default `false`, not null), `last_login_at` (nullable timestamp), and `session_version` (unsigned integer, default `1`, not null) to `users`; `2026_12_15_000002_add_request_meta_and_indexes_to_activity_logs_table.php` adds `ip_address` (`string(45)`, nullable) and `user_agent` (`string(512)`, nullable) plus indexes `activity_logs_branch_id_index`, `activity_logs_action_index`, and `activity_logs_model_type_index`; `2026_12_15_000003_add_verification_columns_to_backups_table.php` adds `sha256` (`string(64)`, nullable) and `verified_at` (nullable timestamp) to `backups`. `branches.settings` stores the five whitelisted receipt keys (note 52).

```mermaid
erDiagram
    BRANCHES |o--o{ USERS : "assigns staff"
    BRANCHES ||--o{ MATERIAL_BRANCH_STOCK : "holds stock"
    BRANCHES ||--o{ PRODUCTS : "owns"
    BRANCHES ||--o{ ATTRIBUTES : "owns"
    BRANCHES |o--o{ INVOICES : "issues"
    BRANCHES ||--o{ PAYMENTS : "receives"
    BRANCHES ||--o{ EXPENSES : "incurs"
    BRANCHES |o--o{ WASTED_MATERIALS : "logs"
    BRANCHES |o--o{ STOCK_LEDGERS : "records"
    BRANCHES |o--o{ ACTIVITY_LOGS : "audits"
    BRANCHES ||--o{ PURCHASES : "records"
    BRANCHES ||--o{ PURCHASE_PAYMENTS : "receives"
    BRANCHES ||--o{ PURCHASE_RETURNS : "records"
    BRANCHES ||--o{ STOCK_TRANSFERS : "sources"
    BRANCHES ||--o{ STOCK_TRANSFERS : "destinations"
    BRANCHES ||--o{ STOCK_OPNAMES : "counts"
    BRANCHES ||--o{ INVOICE_REFUNDS : "records"
    BRANCHES ||--o{ CASHIER_SHIFTS : "hosts"

    CUSTOMERS ||--o{ INVOICES : "places"

    PRODUCT_CATEGORIES |o--o{ PRODUCTS : "groups"
    PRODUCT_CATEGORIES ||--o{ MATERIALS : "groups"

    PRODUCTS ||--o{ ORDERS : "ordered as"
    PRODUCTS ||--o{ PRODUCT_QUANTITY_DISCOUNTS : "tiered by"
    PRODUCTS ||--o{ MATERIAL_PRODUCT : "maps"
    PRODUCTS ||--o{ ATTRIBUTE_TYPE_PRODUCT : "allows types"
    PRODUCTS ||--o{ ATTRIBUTE_PRODUCT : "allows attributes"
    PRODUCTS ||--o{ PRODUCT_BOM_ITEMS : "billed from"
    PRODUCTS ||--o{ PRODUCT_VARIANTS : "varies as"
    MATERIALS ||--o{ ORDERS : "uses"
    MATERIALS ||--o{ MATERIAL_PRODUCT : "compatible with"
    MATERIALS ||--o{ MATERIAL_BRANCH_STOCK : "stocked at"
    MATERIALS ||--o{ STOCK_LEDGERS : "moves"
    MATERIALS ||--o{ WASTED_MATERIALS : "wasted"
    MATERIALS ||--o{ PURCHASE_ITEMS : "purchased as"
    MATERIALS ||--o{ PURCHASE_RETURN_ITEMS : "returned"
    MATERIALS ||--o{ STOCK_TRANSFER_ITEMS : "moved"
    MATERIALS ||--o{ STOCK_OPNAME_ITEMS : "counted"
    MATERIALS ||--o{ ATTRIBUTES : "consumed by"
    MATERIALS ||--o{ PRODUCT_BOM_ITEMS : "feeds"
    MATERIALS |o--o{ PRODUCT_VARIANTS : "blank for"

    ATTRIBUTE_TYPES ||--o{ ATTRIBUTES : "classifies"
    ATTRIBUTE_TYPES ||--o{ ATTRIBUTE_TYPE_PRODUCT : "allowed on"
    ATTRIBUTES ||--o{ ATTRIBUTE_PRODUCT : "compatible with"
    ATTRIBUTES ||--o{ ORDER_ATTRIBUTES : "selected as"


    INVOICES ||--o{ ORDERS : "contains"
    INVOICES ||--o{ PAYMENTS : "settled by"
    INVOICES ||--o{ INVOICE_REFUNDS : "refunds"
    ORDERS ||--o{ ORDER_ATTRIBUTES : "has"
    ORDERS ||--o{ ORDER_STATUS_LOGS : "status history"
    ORDERS |o--o{ WASTED_MATERIALS : "optional link"
    PRODUCT_VARIANTS |o--o{ ORDERS : "selected as"
    PURCHASES ||--o{ PURCHASE_ITEMS : "contains"
    PURCHASES ||--o{ PURCHASE_PAYMENTS : "paid by"
    PURCHASES ||--o{ PURCHASE_RETURNS : "returned by"
    PURCHASE_RETURNS ||--o{ PURCHASE_RETURN_ITEMS : "contains"
    PURCHASE_ITEMS ||--o{ PURCHASE_RETURN_ITEMS : "returned as"
    SUPPLIERS |o--o{ PURCHASES : "supplier reference"
    SUPPLIERS |o--o{ ORDERS : "outsource vendor"
    STOCK_TRANSFERS ||--o{ STOCK_TRANSFER_ITEMS : "contains"
    STOCK_OPNAMES ||--o{ STOCK_OPNAME_ITEMS : "contains"

    USERS |o--o{ INVOICES : "designer"
    USERS |o--o{ INVOICES : "cancels"
    USERS |o--o{ INVOICES : "authorizes DP override"
    USERS |o--o{ ORDERS : "operator"
    USERS |o--o{ ORDERS : "design claimant"
    USERS |o--o{ INVOICE_REFUNDS : "records"
    USERS ||--o{ CASHIER_SHIFTS : "opens"
    USERS |o--o{ CASHIER_SHIFTS : "closes"
    USERS |o--o{ PAYMENTS : "cashier"
    USERS |o--o{ ORDER_STATUS_LOGS : "actor"
    USERS |o--o{ STOCK_LEDGERS : "records"
    USERS ||--o{ PURCHASES : "actor"
    USERS |o--o{ PURCHASES : "voids"
    USERS |o--o{ PURCHASE_PAYMENTS : "records"
    USERS |o--o{ PURCHASE_RETURNS : "records"
    USERS |o--o{ STOCK_TRANSFERS : "handles"
    USERS |o--o{ STOCK_OPNAMES : "handles"
    USERS |o--o{ WASTED_MATERIALS : "designer"
    USERS |o--o{ WASTED_MATERIALS : "operator"
    USERS |o--o{ EXPENSES : "voids"
    USERS |o--o{ ACTIVITY_LOGS : "actor"
    USERS |o--o{ BACKUPS : "starts"

    BRANCHES {
        uuid id PK
        string name
        string code UK
        string address
        string phone
        boolean is_active
        decimal reseller_discount_percent
        decimal min_dp_percent "0-100, default 70.00"
        string priority_high_fee_type "percent | flat, default percent"
        decimal priority_high_fee_value "default 0.00"
        string priority_urgent_fee_type "percent | flat, default percent"
        decimal priority_urgent_fee_value "default 0.00"
        json settings
        timestamp deleted_at
    }

    USERS {
        uuid id PK
        string name
        string username UK
        string email
        timestamp email_verified_at
        string password
        string role
        uuid branch_id FK
        boolean is_active
        boolean must_change_password "default false"
        integer session_version "default 1"
        timestamp last_login_at
        string phone
        text address
        timestamp deleted_at
    }

    CUSTOMERS {
        uuid id PK
        string name
        string phone
        text address
        string email
        string institution
        json institutions
        string type
        timestamp deleted_at
    }

    PRODUCT_CATEGORIES {
        uuid id PK
        string name
        string description
        boolean is_active
        string calculation_archetype
        json allowed_attribute_types
    }

    PRODUCTS {
        uuid id PK
        uuid branch_id FK
        uuid product_category_id FK
        string name
        string sku "nullable; unique per branch among non-deleted"
        string selling_unit
        decimal price
        decimal cost
        integer estimated_lead_hours "nullable"
        decimal fixed_roll_width "nullable, 8,4"
        decimal min_charge_unit "nullable, 10,4"
        string min_charge_mode "total | per_piece, default total"
        decimal min_charge_amount "default 0.00"
        decimal setup_fee "default 0.00"
        decimal setup_cost "default 0.00"
        boolean supports_double_sided "default false"
        decimal double_sided_price_multiplier "default 1.0000"
        boolean supports_pages "default false"
        integer default_pages "default 1"
        integer pages_per_sheet "default 1"
        boolean requires_material
        boolean uses_attributes
        boolean requires_design
        boolean is_active
        timestamp deleted_at
    }

    MATERIAL_PRODUCT {
        uuid product_id FK
        uuid material_id FK
        decimal yield_quantity
        timestamp created_at
        timestamp updated_at
    }

    ATTRIBUTE_TYPE_PRODUCT {
        uuid product_id FK
        uuid attribute_type_id FK
        boolean is_required "default false"
        timestamp created_at
        timestamp updated_at
    }

    ATTRIBUTE_PRODUCT {
        uuid product_id FK
        uuid attribute_id FK
        string pricing_unit nullable
        decimal material_usage_per_unit nullable
        timestamp created_at
        timestamp updated_at
    }

    PRODUCT_QUANTITY_DISCOUNTS {
        uuid id PK
        uuid product_id FK
        integer min_qty
        decimal discount_percent
        string tier_basis "quantity | charge_units, default quantity"
        string pricing_mode "percent_discount | fixed_unit_price"
        decimal unit_price "nullable; required for fixed_unit_price"
        timestamp created_at
        timestamp updated_at
    }

    PRODUCT_BOM_ITEMS {
        uuid id PK
        uuid product_id FK
        uuid material_id FK
        decimal usage_per_unit "12,4"
        string usage_basis "per_unit | per_page | per_sheet | flat"
        boolean include_price "default false"
        timestamp created_at
        timestamp updated_at
    }

    PRODUCT_VARIANTS {
        uuid id PK
        uuid product_id FK
        string name "unique per product, max 120"
        string sku "nullable, max 64"
        decimal price_delta "default 0.00"
        decimal cost_delta "default 0.00"
        uuid material_id FK "nullable, nullOnDelete"
        integer sort_order "default 0"
        boolean is_active "default true"
        timestamp created_at
        timestamp updated_at
    }

    MATERIALS {
        uuid id PK
        uuid product_category_id FK
        string name
        string type
        string unit
        string purchase_unit "nullable"
        decimal conversion_factor "default 1.0000"
        string dimensions
        decimal cost
        decimal price
        boolean is_active
        timestamp deleted_at
    }

    MATERIAL_BRANCH_STOCK {
        uuid id PK
        uuid material_id FK
        uuid branch_id FK
        decimal current_stock
        decimal min_stock
        decimal price nullable
        decimal cost nullable
        boolean is_active
    }

    ATTRIBUTE_TYPES {
        uuid id PK
        string name UK
        string slug UK
        integer sort_order
        boolean is_active
        boolean allow_multiple "default false"
        timestamp created_at
        timestamp updated_at
    }

    ATTRIBUTES {
        uuid id PK
        uuid branch_id FK
        uuid material_id FK
        string name
        string type
        decimal price
        decimal cost
        string pricing_unit
        decimal material_usage_per_unit nullable
        boolean is_active
        timestamp deleted_at
    }

    INVOICES {
        uuid id PK
        string invoice_number UK
        uuid branch_id FK
        timestamp created_date
        timestamp payment_date
        timestamp dp_date
        uuid customer_id FK
        uuid designer_id FK
        integer status
        decimal discount
        decimal dp_amount
        decimal accounts_receivable
        decimal grand_total
        decimal total_cost
        decimal total_profit
        timestamp deadline
        integer pickup_status
        timestamp pickup_date
        integer source
        string institution nullable
        timestamp cancelled_at
        uuid cancelled_by FK
        text cancel_reason
        boolean follow_up
        text follow_up_note
        decimal min_dp_override_percent "nullable"
        string min_dp_override_reason "nullable"
        uuid min_dp_override_by FK "nullable"
        integer priority "1..3, default 1"
        string priority_fee_type "percent | flat, nullable"
        decimal priority_fee_value "default 0.00"
        decimal priority_fee "default 0.00"
        string cancel_fault "customer_fault | shop_fault, nullable"
        decimal forfeited_amount "default 0.00"
        decimal refunded_amount "default 0.00"
        string delivery_method "pickup | delivery, default pickup"
        decimal delivery_fee "default 0.00"
        string delivery_address "nullable, 500"
        string delivery_courier "nullable, 100"
        string delivery_tracking_number "nullable, 100"
    }

    ORDERS {
        uuid id PK
        uuid invoice_id FK
        uuid product_id FK
        uuid material_id FK
        uuid operator_id FK
        uuid designer_id FK
        string file_name
        string file_path
        string preview_path
        text notes
        decimal area
        decimal quantity
        decimal unit_price
        string customer_type
        decimal reseller_discount_percent
        decimal quantity_discount_percent
        decimal discount_amount
        decimal subtotal
        decimal cost
        decimal profit
        json attribute_quantities
        string design_mode "design_service | file_ready"
        decimal design_fee
        uuid variant_id FK "nullable, nullOnDelete"
        string variant_name "nullable, max 120"
        integer sides "1 | 2, default 1"
        integer page_count "default 1"
        decimal setup_fee "default 0.00"
        timestamp ordered_at
        integer status
        boolean requires_design
        integer design_status
        timestamp design_approved_at
        integer priority "1..3, default 1"
        integer pickup_status
        timestamp pickup_date
        boolean is_manual_price
        date deadline "nullable; per-item override"
        boolean is_outsourced "default false, indexed"
        string outsource_status "at_vendor | received | cancelled, nullable"
        uuid outsource_supplier_id FK "nullable, nullOnDelete"
        string outsource_vendor_name "nullable, 255"
        decimal outsource_cost "nullable, 12,2"
        decimal outsource_original_cost "nullable, 12,2"
        timestamp outsource_sent_at "nullable"
        timestamp outsource_received_at "nullable"
        string outsource_notes "nullable, 500"
    }

    ORDER_ATTRIBUTES {
        uuid id PK
        uuid order_id FK
        uuid attribute_id FK
        string type
        decimal price
        decimal cost
    }

    PAYMENTS {
        uuid id PK
        uuid branch_id FK
        uuid invoice_id FK
        uuid user_id FK
        decimal amount
        decimal cash_received "nullable; every settlement, Cash DP only"
        string payment_method
        string type
        string cashier_name
    }

    INVOICE_REFUNDS {
        uuid id PK
        uuid invoice_id FK
        uuid branch_id FK
        uuid user_id FK "nullable, nullOnDelete"
        decimal amount "15,2"
        string refund_method "Cash | Transfer | QRIS"
        timestamp refunded_at
        string reason "255"
        string notes "nullable, 500"
        timestamp created_at
        timestamp updated_at
    }

    CASHIER_SHIFTS {
        uuid id PK
        uuid branch_id FK
        uuid cashier_id FK
        uuid closed_by FK "nullable, nullOnDelete"
        string status "open | closed, default open"
        timestamp opened_at
        timestamp closed_at "nullable"
        decimal opening_cash "15,2"
        decimal cash_payments_total "default 0.00"
        decimal transfer_payments_total "default 0.00"
        decimal qris_payments_total "default 0.00"
        decimal cash_expenses_total "default 0.00"
        decimal cash_refunds_total "default 0.00"
        decimal expected_cash "default 0.00"
        decimal counted_cash "nullable"
        decimal variance "nullable"
        text notes "nullable"
        timestamp created_at
        timestamp updated_at
    }

    EXPENSES {
        uuid id PK
        uuid branch_id FK
        timestamp incurred_at
        decimal amount
        text description
        string cashier_name
        string payment_method
        string category
        timestamp voided_at
        uuid voided_by FK
        text void_reason
    }

    WASTED_MATERIALS {
        uuid id PK
        uuid branch_id FK
        timestamp logged_at
        uuid material_id FK
        uuid order_id FK
        uuid designer_id FK
        uuid operator_id FK
        decimal quantity
        decimal unit_cost
        string dimensions
        text notes
    }

    STOCK_LEDGERS {
        uuid id PK
        uuid branch_id FK
        uuid material_id FK
        uuid user_id FK
        string type
        string reason
        string reference_type
        uuid reference_id
        timestamp logged_at
        decimal initial_stock
        decimal added_stock
        decimal used_stock
        decimal wasted_stock
        decimal remaining_stock
        text notes
    }

    PURCHASES {
        uuid id PK
        uuid branch_id FK
        uuid user_id FK
        uuid supplier_id FK "nullable, nullOnDelete"
        timestamp purchased_at
        string supplier
        string invoice_number "nullable"
        string payment_method "Cash|Transfer|QRIS|Tempo"
        string payment_status "paid|partial|unpaid"
        decimal paid_amount
        decimal returned_amount
        date due_date "nullable"
        timestamp voided_at "nullable"
        uuid voided_by FK "nullable, nullOnDelete"
        string void_reason "nullable"
        decimal total_amount
        text notes
        string idempotency_key
    }

    PURCHASE_ITEMS {
        uuid id PK
        uuid purchase_id FK
        uuid material_id FK
        decimal quantity
        decimal unit_cost
        decimal subtotal
        string purchase_unit "nullable"
        decimal purchase_quantity "nullable"
        decimal purchase_unit_cost "nullable"
        decimal conversion_factor "default 1.0000"
        decimal previous_branch_cost "nullable"
        decimal returned_quantity "default 0.00"
    }

    SUPPLIERS {
        uuid id PK
        string name
        string code UK "nullable, unique where not null and deleted_at is null"
        string phone "nullable"
        string email "nullable"
        text address "nullable"
        int payment_terms_days "default 0"
        text notes "nullable"
        boolean is_active "default true"
        timestamp deleted_at "nullable"
    }

    PURCHASE_PAYMENTS {
        uuid id PK
        uuid purchase_id FK
        uuid branch_id FK
        uuid user_id FK "nullable, nullOnDelete"
        decimal amount
        string payment_method "Cash|Transfer|QRIS"
        date paid_at
        string reference_number "nullable"
        text notes "nullable"
    }

    PURCHASE_RETURNS {
        uuid id PK
        uuid purchase_id FK
        uuid branch_id FK
        uuid user_id FK "nullable, nullOnDelete"
        date returned_at
        decimal total_amount
        string reason
        text notes "nullable"
    }

    PURCHASE_RETURN_ITEMS {
        uuid id PK
        uuid purchase_return_id FK
        uuid purchase_item_id FK
        uuid material_id FK
        decimal quantity
        decimal unit_cost
        decimal subtotal
    }

    STOCK_TRANSFERS {
        uuid id PK
        string transfer_number UK
        uuid source_branch_id FK
        uuid destination_branch_id FK
        string status "in_transit|received|cancelled"
        uuid created_by FK "nullable, nullOnDelete"
        uuid received_by FK "nullable, nullOnDelete"
        uuid cancelled_by FK "nullable, nullOnDelete"
        timestamp sent_at
        timestamp received_at "nullable"
        timestamp cancelled_at "nullable"
        text notes "nullable"
        string cancel_reason "nullable"
    }

    STOCK_TRANSFER_ITEMS {
        uuid id PK
        uuid stock_transfer_id FK
        uuid material_id FK
        decimal quantity
        decimal unit_cost
    }

    STOCK_OPNAMES {
        uuid id PK
        string opname_number UK
        uuid branch_id FK
        string status "draft|finalized|cancelled"
        uuid created_by FK "nullable, nullOnDelete"
        uuid finalized_by FK "nullable, nullOnDelete"
        timestamp finalized_at "nullable"
        text notes "nullable"
        decimal total_variance_value "default 0.00"
    }

    STOCK_OPNAME_ITEMS {
        uuid id PK
        uuid stock_opname_id FK
        uuid material_id FK
        decimal system_quantity
        decimal physical_quantity "nullable"
        decimal variance_quantity "default 0.00"
        decimal unit_cost "default 0.00"
        decimal variance_value "default 0.00"
        string notes "nullable"
    }

    ORDER_STATUS_LOGS {
        uuid id PK
        uuid order_id FK
        integer status
        uuid user_id FK
        string user_name
        string notes
    }

    ACTIVITY_LOGS {
        uuid id PK
        uuid branch_id FK
        uuid user_id FK
        string username
        string role
        string action
        string description
        string model_type
        uuid model_id
        json payload
        string ip_address "45, nullable"
        string user_agent "512, nullable"
        timestamp created_at
    }

    BACKUPS {
        uuid id PK
        string trigger
        string destination
        string status
        string filename
        string local_path
        string remote_path
        bigint size_bytes
        string sha256 "64, nullable"
        timestamp verified_at
        text error
        boolean is_pinned
        json meta
        uuid user_id FK
        timestamp started_at
        timestamp finished_at
        timestamp created_at
        timestamp updated_at
    }

    BACKUP_SETTINGS {
        uuid id PK
        boolean local_enabled
        string local_time
        boolean remote_enabled
        string remote_time
        integer local_daily_days
        integer local_weekly_weeks
        integer local_monthly_months
        integer local_yearly_years
        integer remote_daily_days
        integer remote_weekly_weeks
        integer remote_monthly_months
        integer remote_yearly_years
        date last_local_date
        date last_remote_date
        timestamp created_at
        timestamp updated_at
    }
```

---

## Relationship Notes

1. **`attributes.type` stores an `attribute_types.slug`, not a foreign key.** The slug is immutable and unique, and the column is widened to 100 characters so it matches. Referential integrity is by request validation (`exists:attribute_types,slug`, max 100), not by a key. Legacy non-empty values were backfilled as types; an empty value is not a type.
2. **`material_branch_stock` is the only stock junction with a unique `(material_id, branch_id)` constraint.** `material_product` has a composite primary key `(product_id, material_id)`.
3. **`orders` is a line item of `invoices`.** The invoice carries the financial roll-up (`grand_total`, `total_cost`, `total_profit`), while each order carries its own `unit_price`, `subtotal`, `cost`, and `profit` plus six identity/discount snapshots: `product_id`, `material_id`, `customer_type`, `reseller_discount_percent`, `quantity_discount_percent`, and `discount_amount`. Pre-B4 orders keep their money snapshots with null product/material identity.
4. **Price is computed, not looked up.** Batch 4 replaces the fixed m² floor with `PrintingUnits::charge()` (`min_charge_unit`/`min_charge_mode`, `meter_lari` length/roll width), adds BOM/variant/setup-fee pricing, and allows `tier_basis = charge_units` and `pricing_mode = fixed_unit_price`; notes 46-50 cover the new columns and tables. The legacy default formula remains: per line, `productMaterialSell = (products.price + materials.price / yield) * charge_multiplier` and `productMaterialCost = (products.cost + materials.cost / yield) * charge_multiplier`, where `yield = material_product.yield_quantity` (`decimal(12,4)`, default `1.0000`, must be `> 0`; `AttributeQuantities::safeYield()` falls back to `1` and yield applies only to the order's main material). Reseller lines apply `branches.reseller_discount_percent` (`0–100`, default `0`, mirrored in `branches.settings.reseller_discount_percent` and editable on `/owner/branches`) to the gross sell; `charge_multiplier = max(area * quantity, 1)` when `products.selling_unit = m2` (minimum 1 m², with reported `area = width * length`) and `charge_multiplier = quantity` for every other unit; then the highest `product_quantity_discounts` row eligible by `tier_basis` (`min_qty <= quantity` for `quantity`, or `min_qty <= charge_multiplier` for `charge_units`) applies its `discount_percent` (or replaces the base unit sell with `unit_price` in `fixed_unit_price` mode). Each selected attribute contributes `attribute.price * countFactor * attrMultiplier` to sell and `attribute.cost * countFactor * attrMultiplier` to cost; when `attributes.material_id` is non-null, it also adds `linked material.cost * effectiveUsage * countFactor * attrMultiplier` to cost only (the linked material's price is never added to sell), where `effectiveUsage` is `material_usage_per_unit` or `1.0` for a legacy row with null usage, while an explicit zero usage or override contributes zero cost and skips production stock consumption. `countFactor` is `1` for `flat` and `count` otherwise; `attrMultiplier` is `1` for `flat`, `max(area * quantity, 1)` for `per_m2` on legacy defaults, `quantity` for `per_pcs`, and `quantity * sheetsPerUnit` for `per_sheet` (Batch 4 configurable floor and `meter_lari` are in note 46). Cost mirrors the chain from `products.cost` plus the selected attribute costs and their usage-based linked-material costs without commercial discounts, multiplied by the same charge multiplier, so `profit = subtotal - cost` and `discount_amount` (the undiscounted gross minus the final subtotal) inherit it as well; `design_fee` is added once per line after both discounts (note 38). The 1 m² floor is charge-only: reported `area` stays raw `width * length` and production stock consumes raw `area * quantity / yield` for the main material. `count` comes from `orders.attribute_quantities` (integer 1..1000, default `1`) keyed by the selected attribute id, lowercased by the FormRequests and re-canonicalized by `AttributeQuantities::normalize()` so only selected attributes count. An attribute's linked `material_id` adds only its material's cost, through `effectiveUsage`, and production stock consumes the same `effectiveUsage * countFactor * stockMultiplier` formula (`per_pcs`: `usage * count * quantity`; `per_sheet`: `usage * count * quantity * sheetsPerUnit`; `per_m2`: `usage * count * raw area * quantity`; `flat`: `usage` once per line), treating a legacy null usage as `1.0`; the old `count * quantity` fallback branch is gone. Whenever `attributes.material_id` is non-null, `material_usage_per_unit` is required and must be `> 0`, and an explicit `material_id: null` clears the link and usage. `products.price`/`products.cost` default to `0.00` and are additive, leaving the discount order unchanged; cost is never discounted. Tiers have no branch column and are unique per `(product_id, min_qty)`; Owner writes any branch and Manager writes own-branch tiers (inline product tiers and standalone `/api/v1/product-quantity-discounts`), while product delete, restore, and copy remain Owner-only. `pricing`, `attribute_pricing`, the `/pricing` routes, the `/manager/pricing` page (the URL now redirects to `/manager/products`), and `orders.pricing_id` were removed by B4. Material `price`/`cost` in this formula are first resolved for the quote/invoice branch: `App\Support\MaterialPricing::effective()` uses the matching `material_branch_stock.price`/`cost` when present and falls back to the global master column when the field is null or the stock row is missing; the product row is likewise resolved by `products.branch_id`. A deactivated branch-stock row still supplies its override money (note 35).
5. **`order_attributes` is target-only.** No table exists; attribute selections are persisted on `orders.selected_attributes` as attribute IDs whose `price`/`cost` are read from the attribute rows at quote time, without a per-attribute snapshot. The selection is dynamic across all active `attribute_types`; a type with `allow_multiple = false` accepts at most one attribute, a type with `allow_multiple = true` accepts several distinct attributes, and there is no fixed cap. The target keeps at most one row per `(order_id, type)` with a price/cost snapshot.
6. **`orders.operator_id`** is the production operator who started or completed the job; it is null until production starts. **`orders.designer_id`** is the design claimant: a nullable UUID FK to `users` with `nullOnDelete`, added by `2026_12_01_000004_add_designer_id_to_orders_table.php` with no backfill. It is set by `POST /orders/{order}/design-claim` (designer, own branch, design status `0` or `1`) or implicitly by the designer's unclaimed `0 -> 1` status move, and cleared by `DELETE /orders/{order}/design-claim` (owner any branch, manager own branch) at any status. `UpdateInvoiceItems` also clears it on a changed line. No index exists; add one only if a "my designs" filter is introduced.
7. **`invoices.designer_id`** is the user who submitted the order (labelled `Diinput oleh`), not the order's design claimant (labelled `Desainer`, stored in `orders.designer_id`). The two columns are independent: a claim does not rewrite the invoice submitter, and a later claimant may differ from the submitter. Existing rows were not backfilled, so historical orders can be approved with `orders.designer_id = null`.
8. **`payments.user_id`** is the cashier; `payments.cashier_name` is a denormalized audit copy. `payments.cash_received` is a nullable `decimal(15,2)` added by `2026_12_01_000003_add_cash_received_to_payments.php`: every settlement stores it (the sent value for `Cash`, the server-computed nominal for `Transfer`/`QRIS`), while a down payment stores it only for `Cash` (non-cash DP requests normalize it to null and legacy rows stay null). Its `down()` drops the column and permanently loses tendered cash; the derived change cannot be reconstructed from `amount` or `payment_method`. There is no `change_amount` column: `PaymentResource` derives it as `max(0, cash_received - amount)` in two-decimal-string form for receipt display, and the payment audit payload is unchanged. The nota reads all payments chronologically; for the latest Cash payment it prints `Tunai` when `cash_received` is positive and `Kembali` only when its derived `change_amount` is positive, so a null cash row or a zero change prints no `Kembali` row. The 80 mm receipt also resolves `attribute_names` server-side from `orders.selected_attributes` with `withTrashed()` in selection order, with no attribute snapshot table and no `design_by` field.
9. **`expenses.cashier_name` is the actor-name snapshot; there is no `expenses.user_id` column.** Earlier docs claimed that column existed, but no migration has ever created it. `expenses.category` is the fixed nine-value list `Salary`, `Supplies`, `Maintenance`, `Utilities`, `Office`, `Rent`, `Transport`, `Marketing`, `Other`, not free text; `Petty Cash` is not a category. `payment_method` is `Cash`, `Transfer`, or `QRIS`, default `Cash`, and is informational: recognition stays cash-basis at the date-only `incurred_at`. An omitted category is stored as `Office` for Owner/Manager, a cashier must send a category and `Cash`, and an extra `type` key is ignored because the column is gone. Every non-voided row is an operating expense; there is no capital/operating split.
10. **`activity_logs.model_id` is a UUID without a foreign key**, allowing the log to reference any model type.
11. **`branch_id` is nullable on** `users`, `invoices`, `wasted_materials`, `stock_ledgers`, and `activity_logs`. A null value means "global" or "unassigned", depending on the table; owner accounts are the main case for a null user branch. `attributes.branch_id` is **NOT NULL** as of 2026-12-04 (note 39): global attributes no longer exist. `products.branch_id` is also NOT NULL. `product_quantity_discounts` has no branch column.
12. **Soft-deleted rows are not shown separately.** The `deleted_at` column is included only on tables that use `SoftDeletes`; deleted rows remain in the table.
13. **`product_categories` rows are never deleted.** `is_active` is the retire mechanism: deactivating a category leaves its products and materials untouched. `calculation_archetype` and `allowed_attribute_types` remain dead columns but are still present in the table.
14. **Target and implemented additions.** The following columns and tables are part of the target schema:
    - `branches.reseller_discount_percent` for Reseller pricing; implemented by `2026_11_25_000002_add_reseller_discount_percent_to_branches_table.php`.
    - `products.is_active` for catalog filtering; implemented by `2026_11_23_000000_add_is_active_and_indexes_to_products_table.php`.
    - `product_categories.calculation_archetype` made nullable (default `per_piece`) and `allowed_attribute_types` deprecated from Category API/UI, with `products.pricing_type` backfilled to `area` for legacy `surface_area` categories by `2026_11_27_000000_drop_category_archetype_and_allowed_types.php`.
    - `products.selling_unit` replaces `products.pricing_type` with the seven SATUAN values (`m2`, `pcs`, `lembar`, `roll`, `kg`, `liter`, `batang`), default `pcs`; implemented by `2026_11_27_000008_z_replace_product_pricing_type_with_selling_unit.php`. Batch 4 adds `meter_lari` to the product selling units (note 46) while the seven material stock units stay unchanged. The backfill first sets every row, including soft-deleted ones, to `pcs` (legacy `unit`), then maps legacy `pricing_type = 'area'` rows to `m2`, and drops `pricing_type` in a separate closure for SQLite. `down()` restores `pricing_type` only as `unit`/`area` with default `unit`, so `lembar`, `roll`, `kg`, `liter`, and `batang` values are lossy on rollback; back up the database and obtain owner approval before rolling back.
    - `material_product` pivot for compatible materials per product (historically backfilled from the now-dropped matrix) by `2026_11_27_000001_create_material_product_table.php`.
    - `product_categories.description` and `is_active`, with `product_category_discounts` dropped, by `2026_11_27_000002_add_description_and_is_active_to_product_categories_table.php` and `2026_11_27_000003_drop_product_category_discounts_table.php`.
    - `attribute_types` was dropped by `2026_11_27_000004_drop_attribute_types_table.php` during the Unit A cleanup and reintroduced by `2026_11_27_000006_create_attribute_types_and_widen_attributes_type.php` for B1b. The B1b migration widens `attributes.type` from 20 to 100, seeds Finishing, Potong (`cut`), and Display, and backfills other non-empty legacy values; the previously dropped rows remain unrecoverable.
    - `materials.unit` for `m2`, `pcs`, `lembar`, `roll`, `kg`, `liter`, and `batang`; implemented by `2026_11_25_000001_add_unit_to_materials_table.php` with default `pcs` and a name/category/archetype backfill.
    - `materials.is_active` for global retirement and `material_branch_stock.is_active` for branch availability, both boolean default `true`; implemented by `2026_11_27_000005_add_is_active_to_materials_and_material_branch_stock.php` with no backfill beyond the default and no index.
    - `attributes.price`, `attributes.cost`, and `attributes.is_active`; implemented by `2026_11_25_000001_add_price_cost_is_active_to_attributes_table.php`.
    - `products.price` and `products.cost`, both `decimal(12,2)` NOT NULL DEFAULT `0.00`; implemented by `2026_11_28_000000_add_price_and_cost_to_products_table.php`. Portable additive migration with no backfill: existing service-product rows stay at `0.00` and the Owner fills the values in the product form. At that change the columns had no branch dimension; branch pricing is now delivered by branch-scoped product rows and material branch overrides (note 35).
    - `attributes.material_id` (nullable `uuid`, indexed, no foreign key) and `orders.attribute_quantities` (nullable JSON); implemented by `2026_11_28_000001_add_material_id_to_attributes_table.php` and `2026_11_28_000002_add_attribute_quantities_to_orders_table.php`. Both are portable additive migrations with no backfill: existing attributes stay unlinked and existing orders default every count to `1`. Details in notes 32 and 33.
    - `orders.product_id`, `material_id`, `customer_type`, `reseller_discount_percent`, `quantity_discount_percent`, and `discount_amount`, added with no backfill by `2026_11_27_000012_add_pricing_snapshots_to_orders_table.php`; `orders.pricing_id` was dropped by `2026_11_27_000013`. `product_quantity_discounts` was created by `2026_11_27_000011`, and the `pricing`/`attribute_pricing` tables were dropped by `2026_11_27_000014`. All four migrations use portable Schema operations, no platform-specific raw SQL, and are exercised on SQLite; PostgreSQL DDL and rollback are unverified here.
    - `orders.requires_design` (boolean, default `true`), `orders.design_status` (unsigned tinyint, default `0`), `orders.design_approved_at` (timestampTz, nullable), and `orders.priority` (unsigned tinyint, originally defaulted to zero), by `2026_11_30_000002_add_design_and_priority_to_orders_table.php`; the priority default was later raised to `1` by `2026_12_01_000001_normalize_order_priority_scale.php`, which also adds the `(invoice_id, priority)` index; `2026_12_01_000002_compress_order_priority_scale.php` then remaps the data to the `1`-`3` scale with portable `DB::table` updates and no schema change (note 16). The migration backfills `design_status = 2` and `design_approved_at = updated_at` for orders already in status `1`, `2`, or `3`. `products.requires_design` (boolean, default `true`, no backfill beyond the default) is added by `2026_11_30_000001_add_requires_design_to_products_table.php`. `invoices.cancelled_at` (timestampTz, nullable), `cancelled_by` (nullable UUID, `nullOnDelete`), `cancel_reason` (text, nullable), `follow_up` (boolean, default `false`), and `follow_up_note` (text, nullable) are added by `2026_11_30_000003_add_cancellation_and_follow_up_to_invoices_table.php`; on SQLite that migration snapshots and restores the invoice child rows around the table rebuild. Details in notes 16, 17, and 36.
    - `orders.designer_id` (nullable UUID FK to `users`, `nullOnDelete`, no index, no backfill) is added by `2026_12_01_000004_add_designer_id_to_orders_table.php`; its `down()` drops the constrained foreign id. Existing approved orders stay unclaimed (`null`), so no legacy submitter is copied into the claimant column. Details in notes 6, 7, and 17.
    - `attributes.pricing_unit` (`string(20)`, default `per_pcs`), `attributes.material_usage_per_unit` (`decimal(12,4)`, nullable), `attribute_product.pricing_unit`/`material_usage_per_unit` (both nullable), and `material_product.yield_quantity` (`decimal(12,4)`, default `1.0000`) are added by `2026_12_04_000001` and `2026_12_04_000002`; `orders.design_mode` (`string(20)`, default `design_service`) and `orders.design_fee` (`decimal(15,2)`, default `0.00`) by `2026_12_04_000003`. The branch repair `2026_12_04_000004`, NOT NULL `attributes.branch_id` plus the partial unique indexes `2026_12_04_000005`, and category normalization `2026_12_04_000006` complete the change; `000004` and `000006` are irreversible (notes 38-41).
    - `customers.institution` for customer classification; implemented by `2026_11_25_000000_add_institution_to_customers_table.php`. `customers.institutions` (JSON, default `["Masyarakat/Retail"]`) holds the full ordered label list; added by `2026_11_27_000009_add_institutions_to_customers_table.php`, which backfills each legacy primary label. `invoices.institution` (nullable string) holds the per-order snapshot; added by `2026_11_27_000010_add_institution_to_invoices_table.php`, which backfills historical invoices from their customer's current label. Both are portable additive migrations; no merged migration was edited.
    - The transitional order quote-input columns `width`, `length`, and `selected_attributes` are added by `2026_11_26_100000_add_order_edit_specifications.php` and persisted by invoice create/update so pre-production edits can reprice from the saved specifications. `selected_attributes` is a dynamic list: one per type by default, several when the type has `allow_multiple = true` (note 46).
    - `order_attributes` for attribute snapshots.
    - `expenses.payment_method` (`string(20)`, NOT NULL, default `Cash`), `voided_at` (nullable timestampTz), `voided_by` (nullable UUID FK to `users` with `nullOnDelete`), and `void_reason` (nullable text) are added by `2026_12_01_000001_add_payment_method_and_drop_type_from_expenses_table.php` and `2026_12_01_000002_add_void_columns_to_expenses_table.php`. `2026_12_01_000003_normalize_expense_categories.php` maps legacy Indonesian values to the nine canonical ones in portable `DB::table` updates; see note 37. `expenses.type` is dropped and its `down()` restores the column with default `laba` only, not the original values. There is no `recorded_by_name` column and no `expenses.user_id` column; `expenses.cashier_name` holds the actor-name snapshot.
    - `stock_ledgers.user_id`, `type`, `reason`, `reference_type`, and `reference_id`; implemented by `2026_11_24_000001_add_traceability_to_stock_ledgers_table.php`.
    - `purchases` and `purchase_items` for raw-material purchases; implemented by `2026_11_24_000002_create_purchases_table.php` and `2026_11_24_000003_create_purchase_items_table.php`. `purchases.user_id` is the actor (Owner or Branch Manager), and `purchases.idempotency_key` is unique per branch. Batch 3 (2026-12-15) adds supplier reference, invoice/payment fields, conversion snapshots, WAC previous cost, returned amounts/quantities, and the void fields; fresh purchases update the purchasing branch's `material_branch_stock.cost` with moving weighted-average cost (note 34) and global `materials.cost` stays unchanged (notes 46-48).
    - `users.is_active` (boolean, default `true`, non-null) by `2026_11_26_140000_add_is_active_to_users_and_convert_trashed_branches.php`. The same migration converts soft-deleted branches to visible inactive rows (`deleted_at = null`, `is_active = false`); `down()` drops only `users.is_active`, so the branch conversion is one-way.
    - `backups` and `backup_settings` for PB-10; implemented by the 2026-11-26 migrations, with `backups.filename` made nullable by a follow-up migration. `activity_logs` gains a `nullOnDelete` branch FK and a `created_at` index.
    - `branches.min_dp_percent` and `invoices.min_dp_override_percent`/`min_dp_override_reason`/`min_dp_override_by`, added by the portable `2026_12_14_000001_add_min_dp_percent_and_invoice_dp_override.php`; no backfill beyond the branch default (note 43).
    - `branches.priority_high_fee_type`/`priority_high_fee_value`/`priority_urgent_fee_type`/`priority_urgent_fee_value` and `invoices.priority`/`priority_fee_type`/`priority_fee_value`/`priority_fee`, added by the portable `2026_12_14_000002_add_priority_pricing_and_branch_priority_surcharges.php`; the migration backfills `invoices.priority` from each invoice's maximum order priority and leaves the fees at null/`0.00` (note 45).
15. **The machine master is gone.** `wasted_materials.machine_id` was dropped by `2026_11_24_000004_drop_machine_id_from_wasted_materials_table.php`; the `machines` and `machine_pricing` tables and their endpoints were dropped by `2026_11_25_000002_drop_machines_tables.php`. The rows are unrecoverable, and `down()` recreates empty tables only. The pricing matrix tables were removed separately by B4 (note 4). `wasted_materials.order_id` stays nullable for legacy rows, but the API requires it for all new waste.
16. **Order priority is implemented.** `orders.priority` is a non-null unsigned tinyint with exactly three levels, `1 Normal`, `2 Tinggi`, `3 Urgent`, default `1` (higher is more urgent). The earlier six-value scale and default are superseded by `2026_12_01_000001_normalize_order_priority_scale.php`, which remaps legacy zero rows to `1`, raises the schema default to `1`, and adds the composite `(invoice_id, priority)` index for the invoice-list sort; `down()` restores only the schema default and does not rewrite data. `2026_12_01_000002_compress_order_priority_scale.php` then maps stored `0..5` to `1,1,1,2,3,3` in portable `DB::table` updates: no `->change()`, no raw `CASE`, and no schema or index change, so `order_status_logs` and `wasted_materials.order_id` are untouched on SQLite. **Its `down()` is a best-effort spread (`1 -> 3`, `2 -> 4`, `3 -> 5`), not a restoration:** the original `2` and `4` are unrecoverable. Write paths validate `integer|min:1|max:3` on the invoice-level `priority` (create and item edit) and on `PATCH /orders/{order}/priority`, which is Owner any branch, Manager own branch, and Designer own branch only while the order is unclaimed or claimed by that designer; `items.{index}.priority` is no longer accepted, and `PATCH /orders/{order}/priority` changes the order only. The invoice fee mechanics are in note 45. The production queue and the design queue keep their `priority DESC`, `deadline ASC` (nulls last), then `created_at ASC` or `ordered_at ASC` order with an `id` tiebreaker. The deadline order is portable (a subquery plus a `CASE`), never PostgreSQL-only `NULLS LAST`; `/invoices?sort=priority` uses a portable correlated `MAX` over the invoice's orders with `invoices.priority` as the fallback for an order-less invoice (note 45) and `created_date`, `created_at`, `id` tiebreakers.
17. **Design status semantics.** `orders.requires_design` snapshots `products.requires_design` at create/edit; a no-design order is stored at `design_status = 2` and never enters the queue, and a design-status write on it returns 422. `design_status`: `0` pending, `1` in design, `2` approved by the customer. Approval sets `design_approved_at`, and leaving `2` clears it; the actor is recorded in the `DESIGN_STATUS` audit row only. There is no `design_approved_by` column and no `order_status_logs` row for design changes. Designer moves one step forward (`0 -> 1`, `1 -> 2`) or returns `2 -> 1` with a note; Owner and Manager may move any direction, and any backward move needs the note. A designer must now be the claimant for every move: another claimant or an unclaimed order outside `0 -> 1` returns 409, while `0 -> 1` on an unclaimed order claims implicitly. Owner/manager overrides never transfer the claim, and a legacy approved unclaimed order must be moved `2 -> 1` by them before a designer can claim it. Release clears the claim and approval and resets the status to `0`; owner and manager may release from any status, while the claimant designer may release only at order status `0` and design status `1`. An invoice item edit clears the claim on a changed line. Production start requires `2` when `requires_design = true`.
18. **Stock ledger type semantics.** Types: `initial`, `purchase`, `usage`, `usage_reversal`, `waste`, `adjustment`, `restock`, `purchase_void`, `purchase_return`, `transfer_out`, `transfer_in`, `transfer_reversal`, `opname`. `reason` is mandatory for `adjustment` and the new reason-bearing flows; `reference_type` and `reference_id` point to the purchase (`purchase`, `purchase_void`, `purchase_return`), order (`usage`, `usage_reversal`, `waste`), stock transfer (`stock_transfer`), or stock opname (`stock_opname`) that caused the movement; `user_id` is the actor. `usage_reversal` is written when a processing order fails and adds back the net usage per `(material_id, branch_id)`. `purchase_void`, `purchase_return`, and `transfer_out` are outbound movements that require sufficient stock and write `used_stock`; `transfer_in` and `transfer_reversal` write `added_stock`; `opname` uses absolute mode and splits a positive delta into `added_stock` and a negative delta into `used_stock` with `wasted_stock = 0`. Legacy rows may have a null type, actor, and reference after the best-effort backfill.
19. **There is no ticket table and no invoice-print table.** The money-free production ticket reads `invoices` and `orders`; there is no `order_attributes` table, and per-line attribute selections live on `orders.selected_attributes`. No A4 customer invoice layout is produced; A4 output is the FR24 report export.
20. **`materials.unit` is implemented** with exactly seven values (`m2`, `pcs`, `lembar`, `roll`, `kg`, `liter`, `batang`), default `pcs`, and `m2` displayed as `m²`. The unit drives production deduction: `m2` uses `area * quantity`; every other unit uses `quantity`. `materials.type` remains an optional descriptive label.
21. **`backups` is run history, never the backup payload.** `trigger` is `manual` or `scheduled`; `destination` is `local`, `remote`, or `both`; `status` is `queued`, `running`, `success`, `partial`, or `failed`. `filename` is nullable while a row is still `queued`; the job fills it when it starts. `local_path` and `remote_path` are relative to the `backups-local` and `backups-s3` disks. `user_id` is the manual owner and `nullOnDelete`; scheduled rows have no user. `meta` holds pruned counts, `duration_ms`, `remote_skipped`, `retention_error`, and transient `pending_local`/`pending_temp` cleanup targets that `BackupResource` strips. `sha256` (64-char hash) and `verified_at` (set after `DatabaseDumper::verify()` plus `hash_file('sha256', ...)`; `verify()` runs `pg_restore --list` when `config('backup.verify_dump', true)`) were added by `2026_12_15_000003_add_verification_columns_to_backups_table.php`; a failed or reaped run clears both. Indexes: `created_at`, `status`, `is_pinned`. No branch column: backups are owner-only and global.
22. **`backup_settings` is a singleton with a fixed UUID** (`00000000-0000-4000-8000-000000000001`) so concurrent first access cannot insert two rows. The row seeds from `config('backup.*')` on first access; afterwards the database is the source of truth and env values are initial defaults only. `last_local_date` and `last_remote_date` prevent duplicate daily scheduled runs. A retention window below 1 fails closed at prune time.
23. **`activity_logs` is append-only from the application.** Eloquent `updating` and `deleting` throw `LogicException`; query-builder mass updates, `truncate()`, and raw SQL bypass the guard by convention. `branch_id` is nullable and `nullOnDelete`, so a force-deleted branch leaves the row with `branch_id = null`. `created_at` is indexed for the audit list and any future archive query. `ip_address` (`string(45)`, nullable) and `user_agent` (`string(512)`, nullable) were added by `2026_12_15_000002_add_request_meta_and_indexes_to_activity_logs_table.php`, which also adds indexes on `branch_id`, `action`, and `model_type`; the request metadata is captured from the current request for HTTP writes and left null in console/queue contexts (unless running unit tests). System writes use `user_id = null`, `username = system`, `role = system`.
24. **Retention deletes files, not history.** When a dump file is pruned, the matching `local_path` or `remote_path` is set to `null` and the row remains. Pinned filenames are exempt from selection; the newest file on each destination is always kept. `ACTIVATE` audit payloads record branch-stock creation and initial stock; the global material active toggle writes one `UPDATE` row with the flag before/after and inherits the actor's `branch_id`.
25. **Material retirement is two-level.** `materials.is_active` (default true) is the global retire flag; `material_branch_stock.is_active` (default true) is branch availability. Neither changes `current_stock` nor writes `stock_ledgers`. A material is available for new quote/invoice lines only when both flags are true and a branch-stock row exists; a missing row means unavailable, not inactive. An invoice edit may reuse an inactive material already on the locked invoice, while a soft-deleted material is never available, even when an order used it. `POST /materials/{material}/activate` sets an existing inactive stock row active; it creates a missing row as before.
26. **`attribute_types` is master data, not a lookup foreign key.** `name` and `slug` are each unique and capped at 100 characters; `slug` is generated from the name on create, is immutable on update, and is the route key. There is no delete endpoint (a 404 tombstone); `is_active = false` is retirement. The migration seeds Finishing, Potong (`cut`), and Display at sort order 1/2/3, then backfills every other non-empty legacy `attributes.type` with its exact slug and a headline name. Attribute creation requires an active type; updates keep the current type even when inactive and require an active type when the type changes.
27. **`users.is_active` is the account lifecycle flag; `deleted_at` stays administrative.** Default `true`. Deactivation keeps the row, blocks login, and rejects the account on its next authenticated `/api/v1` request; an owner can reactivate it. Soft-deleted users stay hidden by default, and restore sets `is_active = true`. `users.is_active` is not accepted by user store/update requests.
28. **Product composition is stored on `products` plus two pivots.** `products.requires_material` and `products.uses_attributes` are boolean, default `true`, and cast to boolean. `attribute_type_product` and `attribute_product` use composite primary keys `(product_id, attribute_type_id)` and `(product_id, attribute_id)`, UUID foreign keys with `cascadeOnDelete()`, and `created_at`/`updated_at` timestamps from `withTimestamps()`. The `Product` relations are explicitly named `attributeTypes()` (pivot `attribute_type_product`) and `compatibleAttributes()` (pivot `attribute_product`); there is no `attributes()` relation. An empty type pivot means all active `attribute_types`; an empty attribute pivot means all active attributes of the allowed types. `uses_attributes = false` rejects new client attribute selections while preserving both pivots so re-enabling restores them. Every `ProductResource` producer eager-loads `category`, `materials`, `attributeTypes`, and `compatibleAttributes.typeInfo` (catalog list, quote options, and product create/update/restore): an unloaded pivot yields empty arrays, which silently means all. The resource exposes `attribute_type_ids`/`attribute_ids` for writes and filtering plus display-only `attribute_types`/`compatible_attributes` name arrays. Owner writes the flags and pivots; Manager reads them. The 2026-11-28 inline-tier change adds `Product::quantityDiscounts()` (`hasMany`, ordered by `min_qty`) and eager-loads it on every product query used by an edit form; without that load the update's omitted-id-deletes rule would silently clear tiers. The 2026-12-04 change adds nullable `attribute_product.pricing_unit`/`material_usage_per_unit` overrides and `material_product.yield_quantity`; product writes accept `attribute_overrides[]` (attribute must be in `attribute_ids`) and `material_yields[]` (material must be in `material_ids`, `yield_quantity` numeric `> 0` and `<= 100000`) and sync them with the pivots in the product transaction. The `Product` accessors `attributeOverrides` and `materialYields` feed `ProductResource` for Owner/Manager only, and product copy preserves both while remapping attribute IDs by target-branch name. The four pivot tables still use composite primary keys and no soft deletes. Batch 4 adds `Product::bomItems()` and `Product::variants()` to the eager-load set used by product lists, quote options, and copy responses, and makes `attributeTypes()` carry `is_required`.
29. **No-material lines are order-owned.** `2026_11_27_000008_make_pricing_material_id_nullable.php` was a B2 step on the retired matrix; B4 dropped that table. A null `orders.material_id` is valid only when the order's product has `requires_material = false`, skips availability and stock deduction, and is accepted by production start with an empty `material_usage`. Its PostgreSQL DDL and null-row rollback remain unverified.
30. **Customer institutions are a label list; invoice institution is a snapshot.** `customers.institutions` is a JSON array of at most six allowed labels in constant order (`Masyarakat/Retail`, `Sekolah`, `Universitas`, `Pemerintahan`, `Bisnis/Perusahaan`, `Organisasi/Yayasan`). The legacy singular `customers.institution` is kept as the mirrored first label so existing readers and payloads keep working; unknown legacy labels are preserved during backfill rather than dropped. `invoices.institution` stores the label chosen for that order and is immutable after creation, so a later customer edit changes neither past invoices nor their API responses. `InvoiceResource` falls back to the live `customer.institution` only for invoices with no snapshot. Customers are global and carry no branch id.
31. **Product base price and cost are additive global money columns.** `products.price` and `products.cost` are `decimal(12,2)` NOT NULL DEFAULT `0.00`, validated `sometimes|numeric|min:0` on product POST/PUT, and included in the product audit payload through `toArray()`. They add to, never replace, the material/attribute price and cost, are independent of each other, and are added to the `QuotePricingService` base/cost before the unchanged reseller, quantity, area, and tier chain; cost stays undiscounted. Each branch now has its own product row (`products.branch_id`), so the two values are per-branch by row; there are no separate override columns on one product row (the old idea of global service pricing is superseded). `ProductResource` also emits `branch_id` and `branch_name`. Money visibility is unchanged: `price` goes to Owner, Manager, Cashier, and Designer and `cost` only to Owner and Manager; Production gets neither, and `/quotes/options` carries `price` without `cost`. No Eloquent money cast is added; `Decimal::money()` formats the two-decimal strings. The product form shows both fields always with a non-blocking hint when base cost exceeds base price and cost is greater than zero.
32. **`attributes.material_id` is a nullable indexed link that also charges its material.** Added by `2026_11_28_000001_add_material_id_to_attributes_table.php` as a plain `uuid` column with an index and no foreign key (portable on SQLite and PostgreSQL). Owner and Branch Manager set or clear it through attribute create/update; other roles sending the key get 403. It is read by `AttributeResource` for every attribute reader, including designers. Whenever `material_id` is non-null, `material_usage_per_unit` is required and must be `> 0`; an update that omits `material_id` preserves the stored link, while an explicit `material_id: null` clears both the link and its usage. In pricing the link contributes only the linked material's cost as `material.cost * effectiveUsage * countFactor * attrMultiplier`, where `effectiveUsage` is `material_usage_per_unit` or `1.0` for a legacy row with a non-null link and null usage; its price is never added to sell. The link drives stock consumption at production start: `ProductionMaterialUsage::usageLines()` loads linked materials with `withTrashed()` and adds one line per selected attribute at its `attribute_quantities` count (default `1`), scaled by the effective pricing unit and the same `effectiveUsage` (`per_pcs`/`per_sheet`: `effectiveUsage * count * quantity`; `per_m2`: `effectiveUsage * count * raw area * quantity`; `flat`: `effectiveUsage` once), aggregates those lines with the order's own material per `(branch_id, material_id)`, and sorts by material id. An explicit zero usage or override skips that linked-material line before the availability check and deduction; otherwise a linked material that is soft-deleted, inactive, branch-inactive, or has no branch-stock row fails the start with 422 on `attributes` before any status change or deduction. Attribute-sourced consumption is written as ordinary `usage` ledgers with the order reference, so the existing `usage_reversal` on fail covers it. A branch-scoped attribute may link to a global material; the material's availability is checked in the operator's branch.
33. **`orders.attribute_quantities` is a JSON count map.** Added by the portable `2026_11_28_000002_add_attribute_quantities_to_orders_table.php` as a nullable JSON column cast to `array`, with no backfill (existing orders read as an empty map, so counts default to `1`). Keys are selected attribute UUIDs lowercased by `prepareForValidation()` in the quote and invoice FormRequests and re-canonicalized by `AttributeQuantities::normalize()`; values are strict integers `1..1000`, with 422 on a non-UUID key, a key outside `selected_attributes`, a numeric string, or an out-of-range value. A count scales the attribute's `price`/`cost` by `countFactor` (1 for `flat`) and, when the attribute links a material, the linked material's cost through `effectiveUsage`; production stock consumption follows the usage-based rules in note 32, with a legacy null usage treated as `1.0`. The map is persisted on invoice create and item update, participates in the whole-unchanged-line grandfather signature, and is exposed by `OrderResource`.
34. **`material_branch_stock.cost` is fed by purchase creation and transfer receipt with moving weighted-average cost (WAC).** On a fresh `POST /purchases`, each line's base quantity and base unit cost are blended through `WeightedAverageCost::blend(oldStock, oldCost, addedQty, incomingUnitCost)` before the stock increment, writing the result to the purchasing branch's `material_branch_stock.cost` override inside the same `DB::transaction()`. Positive old stock and cost blend by quantity; zero/non-positive old stock or cost falls back to the incoming unit cost; a non-positive incoming cost or quantity returns null and leaves the branch cost unchanged. Lines are processed in order with a running stock/cost per material, stock rows are locked in ascending `material_id` order, and each `purchase_items.previous_branch_cost` snapshots the branch override before the purchase (null when absent). An idempotent replay performs no cost write, and a failed purchase rolls the write back. `ReceiveStockTransfer` blends the destination branch cost the same way using the transfer item's snapshotted source `unit_cost`. The global `materials.cost` master is untouched by purchases: pricing, reporting, and exports resolve the branch override first and fall back per field to the global master when the override is null or no stock row exists (note 4). Purchase void does not recalculate WAC retroactively; subsequent corrections use `PATCH /materials/{material}/branch-price`, and that endpoint clears overrides to the global fallback when both price and cost are sent as null.
35. **Branch-scoped catalog and branch money overrides.** `products.branch_id` is a non-null foreign key added by the portable `2026_11_28_000001_add_branch_id_to_products.php` migration: active branch ids are collected, each existing product is copied once per active branch with its pivots, tiers, and `deleted_at` preserved, originals are deleted, and orders are repointed to the copy in their invoice's branch (falling back to `$branchIds[0]` when absent). The original global products cannot be reconstructed by `down()`; soft-deleted branches are not excluded and orders are not chunked. `material_branch_stock.price` and `cost` are nullable `decimal(12,2)` columns added by the portable `2026_11_28_000002_add_branch_price_to_material_branch_stock.php` migration with no backfill: null means "use the global `materials.price`/`cost`", and the override is honored even when `is_active = false`. A purchase writes this branch `cost` override rather than the global master (note 34). `PATCH /materials/{material}/branch-price` uses `updateOrCreate`, so a branch with no stock row gains one with zero stock and `is_active = true`. Owner and Manager writes force or validate `branch_id` through `BranchScope`; copies are Owner-only (`POST /products/{product}/copy`, `/attributes/{attribute}/copy`, and `/materials/{material}/copy` with `{branch_id, source_branch_id}`). `products.branch_id` may be changed by an Owner only while the product has no orders (`422 Produk yang sudah memiliki pesanan tidak dapat dipindah cabang.` otherwise; a Manager branch change is 403). Since 2026-12-04 the partial unique indexes `products_branch_id_name_unique` and `attributes_branch_id_name_unique` (`WHERE deleted_at IS NULL`) reject a same-branch duplicate name, and create/update/copy map the violation to 422 (note 39). All new writes are audited. Both 2026-11-28 migrations reuse timestamp prefixes `000001`/`000002` already used by the attribute-material migrations; SQLite exercises them and PostgreSQL DDL/rollback remains unverified.
36. **Cancellation and follow-up are invoice-level flags, not new tables.** Batch 5 cancellation is allowed for Owner/Manager on any invoice with no picked-up item, including paid/DP invoices. A Designer may cancel only their own unpaid submission (`invoices.designer_id`), and only when no payment exists, no line is started/outsourced/approved, and no other designer claims a line. Paid/DP invoices require `fault`: `customer_fault` forfeits the total paid (`forfeited_amount`, zero refund); `shop_fault` creates one `invoice_refunds` row and sets `refunded_amount`/`forfeited_amount` for a full or partial refund. In one transaction it writes invoice `status = 3`, `accounts_receivable = 0.00`, `cancelled_at`, `cancelled_by` (the actor, `nullOnDelete`), `cancel_reason`, `cancel_fault`, `forfeited_amount`, and `refunded_amount`, and sets every order to `status = 4`; an outsourced order at `at_vendor` becomes `outsource_status = cancelled` while preserving vendor/cost history. It is audited as `CANCEL_INVOICE` (with refund fields) and broadcasts. A cancelled invoice rejects payments, settlement, pickup, and item edits with 422 and is excluded from reporting aggregations; consumed stock and ledgers stay intact. `invoices.follow_up`/`follow_up_note` are a manual owner/manager flag audited as `FOLLOW_UP`; they do not change money, order status, or production.
37. **Expense void and category normalization.** The only expense state change is create -> void: `expenses.voided_at` marks the row void, `voided_by` records the actor (null on user deletion), and `void_reason` is required by the request but not by a database constraint. The void action locks the row with `lockForUpdate()`, rejects a second void with 422 `Pengeluaran sudah dibatalkan.`, writes `VOID_EXPENSE` before/after, and broadcasts `OrderUpdated` after commit. `POST /expenses/{expense}/void` is Owner any branch or Manager own branch. `Expense::notVoided()` filters every aggregate but not the history list. The category migration normalizes `Bahan Baku -> Supplies`, `Gaji -> Salary`, `Sewa -> Rent`, `Listrik & Air -> Utilities`, `Maintenance`, `Transport`, and `Marketing` to themselves, `Operasional -> Office`, and `Lain-lain`, `Petty Cash`, unknown, empty, or null -> `Other`; it is idempotent, its `down()` is a no-op, and only the `Petty Cash`/`Lain-lain`/unknown mappings are lossy. Dropping `type` is irreversible: `down()` restores the column with default `laba` but not the original values. Expenses use cash-basis recognition at `incurred_at` with no accrual, payable, prepaid, or period close.
38. **Design mode and fee are order-line snapshots.** `2026_12_04_000003_add_design_mode_and_fee_to_orders.php` adds `orders.design_mode` (`string(20)`, NOT NULL, default `design_service`) and `orders.design_fee` (`decimal(15,2)`, NOT NULL, default `0.00`), then sets `file_ready` for rows with `requires_design = false` and zeroes every fee. `design_fee` is a sell add-on: `CreateInvoice` adds it once per line to `orders.subtotal` after reseller and tier discounts, forces it to `0.00` for `file_ready`, and leaves `orders.cost` unchanged, so `orders.profit` rises by the fee. `design_mode = design_service` sets `requires_design = true` and `design_status = 0`; `file_ready` sets `requires_design = false` and `design_status = 2`, so only service lines enter `GET /design/queue`. `unit_price` and `discount_amount` exclude the fee; `OrderResource` and `DesignOrderResource` expose `design_mode` and, where the role may see sell money, `design_fee`. `down()` drops both columns and loses the stored modes and fees.
39. **Attributes are branch-required, and catalog names are unique per branch.** `2026_12_04_000004_backfill_and_dedupe_attributes.php` copies every legacy global attribute into each branch that used it (from linked products and from invoices/orders in that branch), rewires `attribute_product` and the order JSON in chunks, merges same-`(branch_id, name)` duplicates into the oldest active row (logging price/cost/type/is_active/material_id/pricing_unit disagreements), deletes the globals, and is idempotent and irreversible (its `down()` is empty). `2026_12_04_000005_require_attribute_branch_and_add_catalog_unique_indexes.php` snapshots/restores `attribute_product` around the SQLite NOT NULL rebuild, sets `attributes.branch_id` NOT NULL, and creates `CREATE UNIQUE INDEX products_branch_id_name_unique ON products (branch_id, name) WHERE deleted_at IS NULL` plus the attributes equivalent. The migration first calls `CatalogBranchRepair::assertNoProductDuplicates()` and aborts with the `(branch_id, name)` pairs when active duplicate product names exist; product duplicates are not auto-merged. A soft-deleted row is outside the index, so its name can be reused.
40. **Pricing unit, usage, and yield columns.** `2026_12_04_000001_add_pricing_unit_and_material_usage_to_attributes.php` adds `attributes.pricing_unit` (`string(20)`, default `per_pcs`), `attributes.material_usage_per_unit` (`decimal(12,4)`, nullable), and the same two nullable override columns to `attribute_product`; it backfills seeded attributes and infers `per_m2` only when every linked product is `m2`, logging each inference. `2026_12_04_000002_add_yield_quantity_to_material_product.php` adds `material_product.yield_quantity` (`decimal(12,4)`, NOT NULL, default `1.0000`) and sets `2.0000` for `Brosur A5 Full Colour`/`Flyer A5` on `Art Paper 150g A4`. `pricing_unit` is one of `per_pcs`, `per_m2`, `per_sheet`, `flat`; `flat` is charged once per line and ignores the count. Yield divides the main material's price and cost and production consumption; it does not scale attribute charges or usage. All three migrations are additive except the data backfill, and their `down()` drops the columns and loses the backfilled values.
41. **`Nota` is the canonical category name.** `2026_12_04_000006_normalize_product_categories.php` renames a legacy `NOTA` category to `Nota`, or merges it into an existing `Nota` row by repointing `products.product_category_id` and `materials.product_category_id` and then deleting the legacy row; an existing description wins. It then fills a description for each of the eleven seeded categories only when `description` is null or empty, so owner-written text is preserved. The rename/merge is irreversible and `down()` is a no-op.
42. **`wasted_materials.unit_cost` freezes historical waste cost.** `2026_12_04_000007_add_unit_cost_to_wasted_materials.php` adds a nullable `decimal(15,2)` column with no default and **no backfill**; new waste rows snapshot the branch-effective material cost (branch-stock override with global fallback, soft-deleted material allowed) inside the logging transaction. Reports multiply `quantity * unit_cost`; a legacy row with a null `unit_cost` falls back to the current effective cost, so only post-change rows are historically exact. The column is not exposed by `WasteResource`.
43. **Minimum DP is branch-configured with an audited invoice override.** `2026_12_14_000001_add_min_dp_percent_and_invoice_dp_override.php` adds `branches.min_dp_percent` (`decimal(5,2)`, default `70.00`) and, on `invoices`, nullable `min_dp_override_percent` (`decimal(5,2)`), `min_dp_override_reason` (`string(255)`), and `min_dp_override_by` (UUID FK to `users`, `nullOnDelete`). The effective first-DP rate is `min_dp_override_percent ?? branch.min_dp_percent ?? 70`. An override applies only before the first payment; it may not raise a positive floor after production starts, and clearing it nulls all three columns. Production writes use the payment-cleared rule (`status IN (1,2)` or `status = 0` with an effective rate of `0`); pickup is still strictly `status = 2`. The override is audited as `DP_OVERRIDE`; the manual discount is a separate invoice-level amount replaced through `PATCH /invoices/{invoice}/discount` and audited as `INVOICE_DISCOUNT`.
44. **Fail and waste share one transaction.** `POST /orders/{order}/fail` locks the order and its stock ledgers, reverses positive net usage per `(branch_id, material_id)`, and then applies the requested `waste_mode`: `none` writes no waste, `full` writes one waste row per net-used material at its net quantity, and `partial` writes the submitted quantities after checking each against the net usage. Each waste row deducts stock, writes a `waste` ledger row, and stores a `WastedMaterial` with the order reference and the frozen unit cost. The net stock return is `+net` for `none`, `0` for `full`, and `+(net - ruined)` for `partial`. A rejected material or over-quantity leaves status, stock, and ledgers unchanged. The standalone `POST /waste` remains for status `0`, `1`, or `3`.
45. **Invoice priority carries a branch-configured fee.** `2026_12_14_000002_add_priority_pricing_and_branch_priority_surcharges.php` adds `branches.priority_high_fee_type`/`priority_high_fee_value` (`string(16)` default `percent`; `decimal(12,2)` default `0.00`) and `priority_urgent_fee_type`/`priority_urgent_fee_value`, plus `invoices.priority` (unsigned tinyint, default `1`, indexed as `invoices_priority_index`), `priority_fee_type` (nullable `string(16)`), `priority_fee_value` and `priority_fee` (both `decimal(12,2)` default `0.00`). It backfills `invoices.priority = COALESCE(MAX(orders.priority), 1)` and leaves fees at null/`0.00`, so no historical invoice gains a charge. Values are `1 Normal`, `2 Tinggi`, `3 Urgent`; `App\Support\PriorityPricing::forInvoice()` charges nothing for priority `1` or a zero rate, a `percent` fee on the full line subtotal (design fee and manual-price lines included), and a `flat` fee once per invoice, with no cost so the fee is 100% profit. `CreateInvoice` and `UpdateInvoiceItems` snapshot the type/value/fee on the invoice, cap the manual discount at `itemsSubtotal + priority_fee`, and keep the fee inside `grand_total`/`total_profit`; changing priority while a line is locked returns 409, an unchanged priority reuses the stored pair through `PriorityPricing::pinned()`, and a null-type legacy invoice never starts charging. `orders.priority` stays per line and is inherited from the invoice; `PATCH /orders/{order}/priority` changes only the order. On SQLite the migration snapshots and restores `orders`, `order_status_logs`, `payments`, and `wasted_materials.order_id` around the invoice table rebuild; `down()` drops the eight columns and cannot restore per-invoice fees.
54. **Suppliers are a global soft-deleted master.** `2026_12_15_000001_create_suppliers_table.php` creates `suppliers` with a UUID primary key, nullable unique `code` enforced by the partial index `suppliers_code_unique` (`WHERE code IS NOT NULL AND deleted_at IS NULL`), `payment_terms_days` default `0`, `is_active` default `true`, timestamps, and `deleted_at`. Supplier CRUD is Owner any branch or Manager with a branch; delete/restore are Owner-only. Supplier rows have no branch column; the Owner's `branch_id` filter and a Manager's own branch only scope the computed `outstanding_payable` and `purchase_count` on `SupplierResource`. `purchases.supplier_id` is nullable with `nullOnDelete` and an index, while `purchases.supplier` remains the free-text name snapshot.
55. **Purchases and purchase items carry conversion and payment snapshots.** `2026_12_15_000003_upgrade_purchases_and_purchase_items_tables.php` adds to `purchases`: nullable `supplier_id` (indexed, `nullOnDelete`), `invoice_number` (100), `payment_method` (20, default `Cash`), `payment_status` (20, default `paid`), `paid_amount` and `returned_amount` (`decimal(15,2)`, default `0.00`), nullable `due_date`, nullable `voided_at`, nullable `voided_by` (`nullOnDelete`), and nullable `void_reason` (255). It backfills every existing purchase with `paid_amount = total_amount`, `payment_method = Cash`, and `payment_status = paid`. On `purchase_items` it adds nullable `purchase_unit`, `purchase_quantity`, `purchase_unit_cost`, `conversion_factor` (`decimal(12,4)`, default `1.0000`), `previous_branch_cost` (`decimal(12,2)`, nullable), and `returned_quantity` (`decimal(12,2)`, default `0.00`). `materials.purchase_unit`/`conversion_factor` come from `2026_12_15_000002`; existing materials stay nullable/`1.0000` with no backfill. `PurchaseUnit::VALUES` adds `rim`, `box`, and `pack` to the seven material units; conversion is computed server-side and base-mode payloads remain supported.
56. **Purchase payments, returns, and void are child tables plus row state.** `2026_12_15_000004_create_purchase_payments_and_returns_tables.php` creates `purchase_payments` (purchase cascade, branch restrict, nullable user `nullOnDelete`, `amount decimal(15,2)`, `payment_method`, `paid_at`, `reference_number`, notes, index `(purchase_id, paid_at)`), `purchase_returns` (purchase cascade, branch restrict, nullable user `nullOnDelete`, `returned_at`, `total_amount`, `reason`, notes), and `purchase_return_items` (`purchase_return_id` cascade, `purchase_item_id` restrict, `material_id` restrict, base-unit `quantity`, `unit_cost`, `subtotal`). `POST /purchases/{purchase}/payments` inserts a payment and updates `purchases.paid_amount`/`payment_status` inside a locked transaction; payments are allowed only for non-voided Tempo purchases with a remaining balance. Void stamps `voided_at`/`voided_by`/`void_reason` and reverses stock via `purchase_void` ledger rows; returns increment `purchase_items.returned_quantity` and `purchases.returned_amount` and deduct stock via `purchase_return` ledger rows. `total_amount` remains the immutable gross purchase total. A return of the full remaining quantity reconciles to the exact remaining line subtotal.
57. **Stock transfers are a two-step branch movement.** `2026_12_15_000005_create_stock_transfers_tables.php` creates `stock_transfers` with unique `transfer_number` (`TRF-YYYYMMDD-NNNN`), `source_branch_id` and `destination_branch_id` (`branches` restrict), `status` (`in_transit` default, `received`, `cancelled`), nullable actor FKs `created_by`/`received_by`/`cancelled_by` (`nullOnDelete`), `sent_at`, nullable `received_at`/`cancelled_at`, `notes`, `cancel_reason`, and indexes on source, destination, and status; `stock_transfer_items` stores `stock_transfer_id` cascade, `material_id` restrict, `quantity`, and the source effective `unit_cost` snapshot (`decimal(12,2)`). Creation deducts source stock with `transfer_out`; destination receipt adds stock with `transfer_in` and WAC-blends destination cost from the snapshotted `unit_cost`; cancellation restores source stock with `transfer_reversal`. `DocumentNumber::next()` generates the number inside the caller's transaction with `lockForUpdate()` when a transaction is active, and `DocumentNumber::transactionWithRetry()` re-runs the whole transaction on a document-number unique collision (bounded attempts, default 3), so concurrent creation no longer surfaces the unique-index race; true PostgreSQL row-lock concurrency proof remains a staging/CI check.
58. **Stock opnames are batch count sessions.** `2026_12_15_000006_create_stock_opnames_tables.php` creates `stock_opnames` with unique `opname_number` (`OPN-YYYYMMDD-NNNN`), `branch_id` restrict, `status` (`draft` default, `finalized`, `cancelled`), nullable actor FKs `created_by`/`finalized_by` (`nullOnDelete`), nullable `finalized_at`, `notes`, `total_variance_value` (`decimal(15,2)` default `0.00`), and branch/status indexes; `stock_opname_items` has `stock_opname_id` cascade, `material_id` restrict, `system_quantity`, nullable `physical_quantity`, `variance_quantity`, `unit_cost`, `variance_value`, nullable `notes`, and unique `(stock_opname_id, material_id)`. Creation snapshots effectively active or non-zero-stock branch rows (or explicit `material_ids`) and guards one draft per branch with a 409 under a locked branch row; updates recalculate preview variances only while draft; finalization re-reads live locked stock/cost, writes one absolute `opname` ledger row per non-zero variance, and records the total variance value. `StockOpnameResource` has no `created_at`; list `Tanggal` displays `finalized_at` or `-`.
59. **Exports and valuation.** Stock ledgers, purchases, and inventory valuation stream XLSX/CSV through `App\Support\SpreadsheetExporter` (OpenSpout) with a 50,000-row cap, a temporary file before streaming, and per-cell formula neutralization: raw numeric strings are left unchanged and non-numeric strings whose raw or left-trimmed first character is `=`, `+`, `-`, `@`, tab, or CR are prefixed with `'` (whitespace-then-numeric values are neutralized). Each export writes one `EXPORT` audit row before streaming with `report_type` (`stock-ledgers`, `purchases`, or `inventory-valuation`), `format`, `branch_id`, and `filters`, attributed to `null` for owner `all` or the selected branch. Inventory valuation reads `(material, branch)` stock rows, excludes soft-deleted materials/branches, resolves `effective_cost` from the branch override with global fallback, clamps negative stock to `0` for `total_value`, returns `summary`, `by_category`, `by_branch` (Owner only), and paginated `items`, and sorts the full in-memory row set in PHP.
46. **Batch 4 adds product pricing v2 columns and a partial SKU index.** `2026_12_15_000001_add_allow_multiple_to_attribute_types_and_required_to_pivot.php` adds `attribute_types.allow_multiple` and `attribute_type_product.is_required` (both boolean, default false, not null). `2026_12_15_000002_add_printing_pricing_v2_columns_to_products_table.php` adds the `products` columns listed in the diagram; `2026_12_15_000003_create_product_bom_items_and_product_variants_tables.php` creates the two child tables; `2026_12_15_000004_upgrade_product_quantity_discounts_for_area_and_fixed_price.php` adds the three tier columns; `2026_12_15_000005_add_pricing_v2_columns_to_orders_table.php` adds the five order columns and the nullable `variant_id` FK with `nullOnDelete`. `down()` drops the FK before the columns and drops `product_variants` before `product_bom_items`. `discount_percent` stays non-null default `0.00`; a fixed tier stores `0.00` instead of running a risky `change()`.
47. **The SKU partial unique index is portable.** `products_branch_id_sku_unique` is `(branch_id, sku) WHERE sku IS NOT NULL AND deleted_at IS NULL`, created with `DB::statement` only when `Schema::hasIndex('products', 'products_branch_id_sku_unique')` is false. `down()` runs `DROP INDEX IF EXISTS products_branch_id_sku_unique` before dropping the columns. A duplicate SKU returns 422 `SKU sudah digunakan di cabang ini.`; a soft-deleted SKU does not reserve the name; a copy whose source SKU already exists in the target branch stores null.
48. **BOM and variants are owned catalog children.** `product_bom_items` has a UUID PK, `product_id` cascade FK, `material_id` FK, unique `(product_id, material_id)`, and `usage_basis` one of `per_unit` (default), `per_page`, `per_sheet`, `flat`; `include_price` defaults false and controls only the BOM sell add-on, never cost. `product_variants` has a UUID PK, `product_id` cascade FK, unique `(product_id, name)`, nullable `sku`, `price_delta`/`cost_delta` `decimal(12,2)` default `0.00` (negative allowed), nullable `material_id` with `nullOnDelete`, `sort_order` default `0`, and `is_active` default true. `Product::bomItems()` orders by `material_id`; `Product::variants()` orders by `sort_order`, then `name`; `Order::variant()` belongs to `ProductVariant`. The BOM unique key means product writes upsert by `material_id`; variants upsert by `id` and block deleting any id referenced by `orders` with the exact 422 message while deactivation is allowed.
49. **Order pricing v2 snapshots.** `orders.variant_id`/`variant_name`, `sides` (default `1`), `page_count` (default `1`), and `setup_fee` (default `0.00`) are server-written snapshots. `sides` is forced to `1` when the product does not support double-sided; `page_count` is forced to `1` for a non-pages product and defaults to `default_pages` otherwise. `setup_fee` is the applied setup fee for breakdowns and remains sell-side money hidden from production. The edit-lock signature includes `variant_id` (case-insensitive nullable UUID), `sides`, and `page_count`, so a locked line cannot mutate them. No pricing history table is added.
50. **Pricing v2 rollback and backfill.** The five migrations are additive and backfill nothing except schema defaults: existing products get neutral values (`min_charge_mode = total`, `0.00` money, `1` pages/sides, `false` capability flags), existing tiers become `quantity`/`percent_discount` with null `unit_price`, and existing orders become `sides = 1`, `page_count = 1`, `setup_fee = 0.00`, null variant. Existing quotes, invoices, receipts, and locks therefore keep their legacy results when the new fields are omitted. Rolling back loses every stored v2 value (SKU, BOM, variants, tier modes, order snapshots); take a verified backup before deploy. PostgreSQL DDL for the partial index and the FK/column drops remains unverified locally; the suite runs on SQLite.
51. **User security columns.** `2026_12_15_000001_add_security_columns_to_users_table.php` adds `must_change_password` (boolean, default `false`, not null), `last_login_at` (nullable timestamp), and `session_version` (unsigned integer, default `1`, not null), with a reversible `down()` that drops them. Login stores `auth_session_version` in the session; reset-password, revoke-sessions, password change, and a `PUT /users/{user}` password update increment `session_version`, rotate `remember_token`, and delete database `sessions` rows (password change keeps the current session). `must_change_password` gates every authenticated API route except the four allow-listed auth endpoints with `403 PASSWORD_CHANGE_REQUIRED`; `last_login_at` is exposed by `UserResource`.
52. **`branches.settings` receipt keys.** The existing JSON column stores the five whitelisted flat keys `receipt_paper_width` (`80mm` default or `58mm`, not nullable), `receipt_header_note` (nullable trimmed string max 255), `receipt_payment_info` (nullable trimmed string max 500), `receipt_terms` (nullable list max 10, each non-empty trimmed string max 200; unset/empty resolves to the six defaults), and `receipt_footer` (nullable trimmed string max 255; unset resolves to `Terima kasih atas pesanan Anda.`). No migration changes `branches.settings`; `App\Support\BranchReceiptSettings` owns validation, merge, and presentation. Partial updates preserve unsubmitted receipt keys and explicit `null`/`''`/`[]` removes an override. `BranchResource` exposes normalized `receipt_settings` and raw `settings` to every role except production; `InvoiceResource.branch` exposes the resolved receipt settings; `ProductionInvoiceResource` is unchanged.
53. **Backup verification columns.** `2026_12_15_000003_add_verification_columns_to_backups_table.php` adds `sha256` (`string(64)`, nullable) and `verified_at` (nullable timestamp), both cleared on failure and reaped runs, with a reversible `down()`. `BackupService` verifies the dump through `DatabaseDumper::verify()` (`pg_restore --list` when `BACKUP_VERIFY_DUMP` is enabled, binary from `BACKUP_PG_RESTORE`, timeout `BACKUP_TIMEOUT`) and hashes the file before finalizing. `verified_at` is stamped at the verification/checksum step; `BACKUP_VERIFY_DUMP` is read through Laravel's `env()` casting, so operators should set `true`/`false` explicitly.

65. **Order deadlines and Makloon columns.** `2026_12_15_000007_add_deadline_and_outsource_columns_to_orders_table.php` adds nullable `orders.deadline` (date; a null value falls back to `invoices.deadline`), `orders.is_outsourced` (`boolean`, default `false`, not null, indexed as `orders_is_outsourced_index`), nullable `orders.outsource_status` (`at_vendor | received | cancelled`), nullable `orders.outsource_supplier_id` (UUID FK to `suppliers`, `nullOnDelete`), nullable `outsource_vendor_name` (`255`), nullable `outsource_cost`/`outsource_original_cost` (`decimal(12,2)`), nullable `outsource_sent_at`/`outsource_received_at` timestamps, and nullable `outsource_notes` (`500`). Assignment snapshots the pre-outsource `orders.cost` into `outsource_original_cost`, sets `status = 1`/`at_vendor`, writes `cost/profit` and invoice `total_cost`/`total_profit`, and deducts no stock. Receive optionally rewrites `outsource_cost`/`cost`/`profit`, sets `status = 2`/`received`, and unlocks pickup. Cancel restores `outsource_original_cost ?? current cost`, returns to `status = 0`, and clears every outsource field. `down()` drops the index, the FK, and every column.
66. **Invoice cancellation and delivery columns.** `2026_12_15_000008_add_cancel_refund_and_delivery_columns_to_invoices_table.php` adds nullable `invoices.cancel_fault` (`customer_fault | shop_fault`), non-null `forfeited_amount`/`refunded_amount` (`decimal(15,2)`, default `0.00`), non-null `delivery_method` (`pickup | delivery`, default `pickup`), non-null `delivery_fee` (`decimal(12,2)`, default `0.00`), and nullable `delivery_address` (`500`), `delivery_courier` (`100`), and `delivery_tracking_number` (`100`). `grand_total = itemsSubtotal + priority_fee + delivery_fee - discount`; a pickup invoice forces `delivery_fee = 0.00` and clears logistics. `PATCH /invoices/{invoice}/delivery` changes only the four non-money logistics fields; the fee is changed through invoice create/item edit before payment. `down()` drops all eight columns.
67. **`invoice_refunds` is an audited refund child.** `2026_12_15_000009_create_invoice_refunds_table.php` creates a UUID PK, `invoice_id`/`branch_id` foreign keys, nullable `user_id` (`nullOnDelete`), `amount` (`decimal(15,2)`), `refund_method` (`Cash | Transfer | QRIS`), `refunded_at`, `reason` (`255`), nullable `notes` (`500`), and timestamps, with indexes `invoice_refunds_branch_id_refunded_at_index` and `invoice_refunds_invoice_id_index`. A `shop_fault` cancellation creates exactly one row; `customer_fault` and unpaid cancellations create none. The table is the source for gross-revenue refund rows, net-profit `refunds_total`, dashboard `finance.refunds_total`, and Cashier shift `cash_refunds_total` (Cash refunds only). `down()` drops the table.
68. **`cashier_shifts` is one drawer session per branch at a time.** `2026_12_15_000010_create_cashier_shifts_table.php` creates a UUID PK, `branch_id`/`cashier_id` foreign keys, nullable `closed_by` (`nullOnDelete`), `status` (`open | closed`, default `open`), `opened_at`, nullable `closed_at`, `opening_cash` (`decimal(15,2)`), defaulted `cash_payments_total`/`transfer_payments_total`/`qris_payments_total`/`cash_expenses_total`/`cash_refunds_total`/`expected_cash` (`decimal(15,2)`, `0.00`), nullable `counted_cash`/`variance` (`decimal(15,2)`), nullable `notes` (text), and timestamps, with index `cashier_shifts_branch_id_status_opened_at_index`. The one-open-shift rule is enforced by `OpenCashierShift` locking the branch row and any existing open shift and returning 409, not by a database unique index. Live totals are computed by `CashierShiftSummary`; closing snapshots them. `down()` drops the table.
69. **Batch 5 status values and no stock reversal.** `invoices.pickup_status`: `0` Belum Diambil, `1` Sudah Diambil, `2` Diambil Sebagian. `orders.outsource_status`: `at_vendor` (sent to vendor, `orders.status = 1`), `received` (back from vendor, `orders.status = 2`), `cancelled` (invoice cancelled while at vendor; vendor/cost history preserved, `orders.status = 4`). `invoices.cancel_fault`: `customer_fault` (DP forfeited, zero refund) or `shop_fault` (audited refund). `invoices.delivery_method`: `pickup` or `delivery`; a pickup invoice has `delivery_fee = 0.00`. `cashier_shifts.status`: `open` or `closed`. Cancellation never reverses stock already consumed by production; the stock ledgers and waste rows remain the historical record. An invoice with any picked item cannot be cancelled.

---

## Status Code Reference

| Column | Value | Meaning |
| :--- | :--- | :--- |
| `invoices.status` | 0 | Unpaid / pending down payment |
| `invoices.status` | 1 | Down payment paid |
| `invoices.status` | 2 | Fully paid |
| `invoices.status` | 3 | Cancelled (post-DP forfeit/refund supported); excluded from revenue, receivable, and counts |
| `invoices.pickup_status` | 0 | Not picked up |
| `invoices.pickup_status` | 1 | Picked up (all items) |
| `invoices.pickup_status` | 2 | Partially picked up (at least one item remains) |
| `orders.status` | 0 | Queued / not processed (Antre Produksi) |
| `orders.status` | 1 | Processing / printing (Diproses) |
| `orders.status` | 2 | Completed (Selesai) |
| `orders.status` | 3 | Failed (Gagal); net usage reversed, reopen returns to 0 |
| `orders.status` | 4 | Cancelled (Dibatalkan); terminal, set only by invoice cancellation |
| `orders.design_status` | 0 | Pending |
| `orders.design_status` | 1 | In design (Proses Desain) |
| `orders.design_status` | 2 | Design approved (Disetujui) |
| `orders.outsource_status` | `at_vendor` | Sent to Makloon; `orders.status = 1`, cost set from `outsource_cost` |
| `orders.outsource_status` | `received` | Received from vendor; `orders.status = 2`, pickup unlocked |
| `orders.outsource_status` | `cancelled` | Invoice cancelled while at vendor; history preserved, `orders.status = 4` |
| `invoices.cancel_fault` | `customer_fault` | Customer fault; DP forfeited, zero refund |
| `invoices.cancel_fault` | `shop_fault` | Print-shop fault; one audited `invoice_refunds` row |
| `invoices.delivery_method` | `pickup` | Walk-in pickup; `delivery_fee = 0.00`, logistics cleared |
| `invoices.delivery_method` | `delivery` | Courier delivery; `delivery_fee` included in `grand_total` |
| `cashier_shifts.status` | `open` | One open drawer session per branch |
| `cashier_shifts.status` | `closed` | Snapshotted totals, counted cash, and variance |
| `customers.type` | `Reguler` | Regular customer; no reseller discount |
| `customers.type` | `Reseller` | Reseller customer; branch reseller discount applies |
| `orders.customer_type` | `Reguler` / `Reseller` | Snapshot of the customer type used for the quote |
| `branches.reseller_discount_percent` | `0–100` | Reseller discount percentage (default `0.00`; mirrored in `branches.settings.reseller_discount_percent`) |
| `orders.design_mode` | `design_service` | Design work is ordered; `requires_design = true`, `design_status = 0`, fee charges |
| `orders.design_mode` | `file_ready` | Customer supplies print-ready files; `requires_design = false`, `design_status = 2`, fee is `0.00` |
| `attributes.pricing_unit` | `per_pcs` / `per_m2` / `per_sheet` / `flat` | Charge basis of the attribute; default `per_pcs`, `flat` once per line |
| `products.min_charge_mode` | `total` / `per_piece` | Minimum-floor basis; default `total`, `per_piece` applies the floor per piece |
| `product_quantity_discounts.tier_basis` | `quantity` / `charge_units` | Tier eligibility basis; default `quantity` |
| `product_quantity_discounts.pricing_mode` | `percent_discount` / `fixed_unit_price` | Tier pricing mode; default `percent_discount`, fixed requires `unit_price` |
| `product_bom_items.usage_basis` | `per_unit` / `per_page` / `per_sheet` / `flat` | BOM consumption basis; default `per_unit` |
| `payments.type` | `down_payment` | Down payment |
| `payments.type` | `settlement` | Balance settlement |
| `payments.type` | `partial` | Reserved by schema; not written by `PaymentService` |
| `expenses.category` | `Salary` | Payroll |
| `expenses.category` | `Supplies` | Supplies |
| `expenses.category` | `Maintenance` | Equipment and building maintenance |
| `expenses.category` | `Utilities` | Utilities |
| `expenses.category` | `Office` | General office cost (default for an omitted category) |
| `expenses.category` | `Rent` | Rent |
| `expenses.category` | `Transport` | Transport |
| `expenses.category` | `Marketing` | Marketing |
| `expenses.category` | `Other` | Other |
| `expenses.payment_method` | `Cash` | Cash (default; the only value a cashier may send) |
| `expenses.payment_method` | `Transfer` | Bank transfer |
| `expenses.payment_method` | `QRIS` | QRIS |
| `stock_ledgers.type` | `initial` | Initial stock registration |
| `stock_ledgers.type` | `purchase` | Raw-material purchase |
| `stock_ledgers.type` | `usage` | Material used by an order |
| `stock_ledgers.type` | `usage_reversal` | Net usage returned when a processing order fails |
| `stock_ledgers.type` | `waste` | Failed print / waste |
| `stock_ledgers.type` | `adjustment` | Owner/Manager stock correction with reason |
| `stock_ledgers.type` | `restock` | Manual stock addition |
| `stock_ledgers.type` | `purchase_void` | Purchase void reversal (`used_stock`) |
| `stock_ledgers.type` | `purchase_return` | Purchase return deduction (`used_stock`) |
| `stock_ledgers.type` | `transfer_out` | Stock transfer sent from source (`used_stock`) |
| `stock_ledgers.type` | `transfer_in` | Stock transfer received at destination (`added_stock`) |
| `stock_ledgers.type` | `transfer_reversal` | Cancelled in-transit transfer restoring source (`added_stock`) |
| `stock_ledgers.type` | `opname` | Absolute stock-opname count adjustment |
| `purchases.payment_method` | `Cash` / `Transfer` / `QRIS` / `Tempo` | Payment method on purchase creation (default `Cash`) |
| `purchases.payment_status` | `paid` / `partial` / `unpaid` | Payment state; non-Tempo purchases start `paid`, Tempo starts `unpaid` |
| `stock_transfers.status` | `in_transit` / `received` / `cancelled` | Two-step transfer state (`Dikirim` / `Diterima` / `Dibatalkan`) |
| `stock_opnames.status` | `draft` / `finalized` / `cancelled` | Batch opname lifecycle (`Draf` / `Finalisasi` / `Dibatalkan`) |
| `backups.trigger` | `manual` | Owner-triggered run |
| `backups.trigger` | `scheduled` | `backup:tick` run |
| `backups.destination` | `local` | Local `backupdata` volume only |
| `backups.destination` | `remote` | R2/S3 only |
| `backups.destination` | `both` | Local volume plus R2/S3 |
| `backups.status` | `queued` | Row created, job not started |
| `backups.status` | `running` | Job started; a killed worker can leave this state |
| `backups.status` | `success` | Every requested destination written |
| `backups.status` | `partial` | Local written, remote failed for `both` |
| `backups.status` | `failed` | No usable destination produced |

Every non-voided expense row is summed into `expenses_total` and subtracted from `net_profit`; `payment_method` is informational and does not change recognition. A voided row has `voided_at` set and is excluded from every aggregate.

---

## Key Constraints

- **Inline tier write (2026-11-28):** `product_quantity_discounts` keeps the same columns and the unique `(product_id, min_qty)` index; no migration was added. Product POST/PUT write tier rows inside the product transaction: deletes of omitted ids run before updates of retained ids and inserts of id-less rows. Swapping `min_qty` between two retained ids still hits the unique index and is a known limit recorded in `docs/requirements/implementation-gaps.md`.
- **Branch-scoped catalog (2026-11-28, tightened 2026-12-04):** `products.branch_id` is NOT NULL with a foreign key to `branches` (constraint canonically named `products_branch_id_foreign` after the 2026-12-19 repair migration `2026_12_19_000001_rename_products_branch_id_foreign_key.php`; the original `->index()` in the FK chain was swallowed when it overwrote the FK command name, so no standalone `products_branch_id` index exists or was added) and is leftmost in the partial unique indexes `(branch_id, name)` and `(branch_id, sku)`. `attributes.branch_id` is NOT NULL and leftmost in the partial unique index `(branch_id, name)` `WHERE deleted_at IS NULL` (note 39), so the copy endpoints cannot create a same-branch duplicate; a same-branch copy returns 422. An Owner may move a product to another branch only while it has no orders. `material_branch_stock` keeps its unique `(material_id, branch_id)` constraint and its `price`/`cost` overrides are nullable.

| Table | Constraint |
| :--- | :--- |
| `branches` | `code` unique |
| `users` | `username` unique; `must_change_password`, `session_version`, and `last_login_at` added 2026-12-15 (note 46) |
| `activity_logs` | Indexes `activity_logs_branch_id_index`, `activity_logs_action_index`, `activity_logs_model_type_index`; `ip_address`/`user_agent` nullable (note 23) |
| `material_branch_stock` | `(material_id, branch_id)` unique |
| `products` | `branch_id` NOT NULL, FK to `branches` canonically named `products_branch_id_foreign` after the 2026-12-19 repair migration (no standalone `products_branch_id` index); partial unique `products_branch_id_name_unique` on `(branch_id, name)` where `deleted_at IS NULL`; partial unique `products_branch_id_sku_unique` on `(branch_id, sku)` where `sku IS NOT NULL AND deleted_at IS NULL` |
| `attributes` | Partial unique `attributes_branch_id_name_unique` on `(branch_id, name)` where `deleted_at IS NULL`; `branch_id` NOT NULL |
| `product_bom_items` | Unique `(product_id, material_id)`; `product_id` cascades, `material_id` restricts |
| `product_variants` | Unique `(product_id, name)`; `product_id` cascades, `material_id` is `nullOnDelete` |
| `material_product`, `attribute_type_product`, `attribute_product` | Composite primary keys on the two ID columns; both new B2 pivots cascade on product/type/attribute delete |
| `invoices` | `invoice_number` unique |
| `attribute_types` | `name` unique; `slug` unique; no delete; activation is retirement |
| `order_attributes` (target-only, no table) | `(order_id, type)` unique target; actual `selected_attributes` uses one or many per type according to `attribute_types.allow_multiple` |
| `purchases` / `purchase_items` | `purchases` has a unique `(branch_id, idempotency_key)`; `purchase_items.purchase_id` cascades and `material_id` restricts; `purchases.supplier_id` is indexed and `nullOnDelete`; `purchases.voided_by` is `nullOnDelete` |
| `suppliers` | Partial unique `suppliers_code_unique` on `code` where `code IS NOT NULL AND deleted_at IS NULL`; soft deletes |
| `purchase_payments` / `purchase_returns` / `purchase_return_items` | Payments/returns cascade from `purchases`; `branch_id` restricts; actor `user_id` is nullable `nullOnDelete`; return items `purchase_item_id`/`material_id` restrict; index `(purchase_id, paid_at)` |
| `stock_transfers` / `stock_transfer_items` | `transfer_number` unique; source/destination branches restrict; item `stock_transfer_id` cascades and `material_id` restricts; indexes on source, destination, status |
| `stock_opnames` / `stock_opname_items` | `opname_number` unique; branch restricts; `stock_opname_id` cascades; item unique `(stock_opname_id, material_id)`; `material_id` restricts; indexes on branch and status |
| `invoice_refunds` | `invoice_id` and `branch_id` restrict; nullable `user_id` is `nullOnDelete`; index `(branch_id, refunded_at)` and `invoice_id` |
| `cashier_shifts` | `branch_id`/`cashier_id` restrict; nullable `closed_by` is `nullOnDelete`; index `(branch_id, status, opened_at)`; at most one `open` row per branch enforced in the action |
| `orders.outsource_supplier_id` | Nullable FK to `suppliers`, `nullOnDelete`; `orders.is_outsourced` indexed |
| `backups` | `user_id` is `nullOnDelete`; indexes on `created_at`, `status`, and `is_pinned`; `sha256` (64) and `verified_at` nullable (note 53) |
| `backup_settings` | One row with the fixed singleton UUID `00000000-0000-4000-8000-000000000001` |
| Foreign keys | `cascadeOnDelete` on most owned children, including `product_bom_items.product_id` and `product_variants.product_id`; `nullOnDelete` on actor references, `orders.operator_id`, `orders.designer_id`, `orders.variant_id`, `orders.outsource_supplier_id`, `product_variants.material_id`, `invoices.cancelled_by`, `invoice_refunds.user_id`, `cashier_shifts.closed_by`, `wasted_materials.order_id`, `backups.user_id`, and `activity_logs.branch_id`; NO ACTION/RESTRICT on `invoices.customer_id`, `invoice_refunds.invoice_id`/`branch_id`, `cashier_shifts.branch_id`/`cashier_id`, `product_bom_items.material_id`, `wasted_materials.material_id`, `stock_ledgers.material_id`, `orders.product_id`/`material_id`, `purchases.branch_id`/`user_id`, and `purchase_items.material_id` |

---

## Diagram Maintenance

Update this diagram whenever a migration adds, removes, or renames a table or a foreign key. Do not edit merged migrations; add a new migration and reflect the result here.
