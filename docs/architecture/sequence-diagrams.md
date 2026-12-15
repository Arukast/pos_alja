# Sequence Diagrams (Target)

These are target flows for the API-first React SPA after Sprint Review 1. Every request except login uses Sanctum cookies and CSRF; branch and record checks happen server-side. Implementation status is tracked in `docs/requirements/implementation-gaps.md`, not in this file.

## 1. Authentication And Access

### 1.1 Login And Session Bootstrap

```mermaid
sequenceDiagram
    autonumber
    participant SPA
    participant API
    participant DB

    SPA->>API: GET /sanctum/csrf-cookie
    API-->>SPA: CSRF cookie
    SPA->>API: POST /api/v1/auth/login
    API->>DB: Find user by username
    API->>API: Bcrypt check and rate limit
    alt Invalid credentials, inactive user, or non-owner with inactive/trashed/missing branch
        API-->>SPA: 422 generic auth.failed
    else Valid
        Note over API: Owners skip the branch check. A non-owner with no branch keeps the previous behavior.
        API-->>SPA: 200 user + session cookie
        SPA->>API: GET /api/v1/auth/me
        API-->>SPA: User, role, branch
    end
```

### 1.2 User Administration And Branch-Scoped RBAC

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner or Manager
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    A->>SPA: Open user management
    SPA->>API: GET /api/v1/users
    API->>Policy: Authorize viewAny
    Policy-->>API: Owner all, manager own branch staff
    API->>DB: Query users scoped by role and branch
    API-->>SPA: Paginated users

    A->>SPA: Create user
    SPA->>API: POST /api/v1/users
    alt Manager requests an owner/manager role for a staff target or assigns another branch
        API-->>SPA: 422 validation
    else Allowed
        API->>DB: BEGIN, write user + audit log, COMMIT
        API-->>SPA: User resource
        API->>R: OrderUpdated on branch/owners
    end

    A->>SPA: Update user or toggle active status
    alt Update
        SPA->>API: PUT /api/v1/users/{user}
    else Toggle status
        SPA->>API: PATCH /api/v1/users/{user}/status
    end
    API->>Policy: Authorize manage target user
    alt Manager targets a current owner/manager or a cross-branch target
        Policy-->>API: Deny
        API-->>SPA: 403
    else Actor targets self on toggle status
        API-->>SPA: 422 self-toggle message
    else Role demotion would remove the last active owner
        API->>DB: BEGIN; lock active owners
        API-->>SPA: 422 Pemilik aktif terakhir...
    else Allowed
        Note over API,DB: A guarded change that succeeds also locks active owners inside the service transaction before commit.
        API->>DB: BEGIN, write user + audit log, COMMIT
        API-->>SPA: User resource
        API->>R: OrderUpdated on branch/owners
    end

    Note over A,API: The status route cannot emit the last-owner guard: a sole owner targeting themselves gets the self-toggle 422, and any other target implies a second active owner. The same guard returns 422 on profile deactivation and `DELETE /users/{user}`; role demotion is the guarded branch above. DELETE /users/{user} and restore are owner-only administrative APIs with no SPA action.
```

### 1.3 Immediate Access Revocation

```mermaid
sequenceDiagram
    autonumber
    participant SPA
    participant API
    participant MW as EnsureAccountIsActive
    participant DB

    SPA->>API: Any authenticated /api/v1 request
    API->>MW: auth:sanctum passed
    MW->>DB: Read user.is_active and assigned branch
    alt Inactive user, or non-owner with inactive/trashed/missing branch
        MW->>MW: Web guard logout, invalidate session, regenerate CSRF token
        MW-->>SPA: 401 Akun atau cabang Anda tidak aktif. Silakan hubungi pemilik.
    else Active
        MW-->>API: Continue
        API-->>SPA: Normal response
    end

    Note over SPA,MW: Owners skip the branch check. Channel authorization also runs EnsureAccountIsActive and returns 401 for inactive users or non-owners with an inactive, trashed, or missing branch. Open sockets are not revoked, and broadcasts carry no money data.
```

### 1.4 Manager Branch Settings

```mermaid
sequenceDiagram
    autonumber
    actor M as Manager
    participant SPA
    participant API
    participant DB

    M->>SPA: Open Pengaturan Cabang
    SPA->>API: GET /api/v1/branch-settings
    API->>DB: Read the branch from user()->branch_id
    alt Not a manager or no branch
        API-->>SPA: 403
    else Manager with a branch
        API-->>SPA: {branch: BranchResource}
        M->>SPA: Edit phone, address, reseller %, min DP %, and the Tinggi/Urgent priority surcharges
        SPA->>API: PUT /api/v1/branch-settings (whitelisted keys only)
        API->>DB: BEGIN, lock branch, validate percent <= 100 against the effective pair
        API->>DB: Update settings, mirror reseller into branches.settings, write UPDATE audit, COMMIT
        API-->>SPA: {branch: BranchResource}
        SPA->>SPA: Invalidate the branch-settings, quote-options, and branches query keys
    end
```

The Manager can never change the branch name, code, or active status here; those stay Owner-only through Branch CRUD. The four `priority_*` values feed `App\Support\PriorityPricing` on the next invoice create or priority change, and omitted keys keep their stored values.

## 2. Catalog

### 2.1 Product Search, Filter, And Pagination

```mermaid
sequenceDiagram
    autonumber
    actor U as Designer or Cashier
    participant SPA
    participant API
    participant Policy
    participant DB

    U->>SPA: Search product by name/category
    SPA->>API: GET /api/v1/products?search&category_id&page
    API->>Policy: Authorize viewProducts
    Policy-->>API: Allow owner, manager, cashier, designer
    API->>DB: Query products, 20 rows per page
    API-->>SPA: Product metadata and category
```

### 2.2 Product, Category, Attribute, And Material Administration

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner
    actor M as Manager
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    alt Owner
        A->>SPA: Create or edit product (with inline tiers), category, material, attribute type, or a global/branch attribute option
        SPA->>API: POST/PUT /api/v1/products with tiers[], /categories, /attribute-types, /attributes, /materials
        SPA->>API: PATCH /api/v1/materials/{id}/min-stock
        API->>Policy: Authorize CatalogPolicy::manageCategories, manageProducts, createAttribute/updateAttribute, AttributeTypePolicy::create/update, manageProductQuantityDiscounts, or MaterialPolicy::update/setMinimumStock
    else Manager
        M->>SPA: Create/edit an own-branch product, own-branch attribute, branch price, or branch minimum stock
        SPA->>API: POST/PUT /api/v1/products, POST/PUT /api/v1/attributes, PATCH /api/v1/materials/{id}/branch-price or /min-stock
        API->>Policy: Authorize CatalogPolicy::manageProducts (own branch), createAttribute/updateAttribute, MaterialPolicy::updateBranchPrice or setMinimumStock for own branch
    end
    alt Denied
        Policy-->>API: Deny
        API-->>SPA: 403
    else Allowed
        API->>DB: BEGIN, validate (nested tiers, dotted 422 keys), write catalog row or is_active flag, sync tiers on PUT (omitted key preserves rows, empty array clears; delete omitted ids, update retained, insert new), audit product writes including tiers, COMMIT
        API-->>SPA: Resource
        API->>R: OrderUpdated
    end
```

Categories, products, and attributes are retired with `is_active`; category and attribute delete routes return 404. Managers can manage only own-branch attributes and edit only their own branch's minimum stock; attributes are branch-scoped and there are no global rows. Product quantity tiers have no branch column and are unique per `(product_id, min_qty)`: a Manager reads and writes own-branch tiers (inline product tiers and standalone `/api/v1/product-quantity-discounts`), Owner writes any branch, and product delete, restore, and all copy actions remain Owner-only; the pricing matrix and category tiers are gone, and all prices compute from material and attribute rows plus the tier and reseller discounts. Tiers are edited inside the product modal and through the standalone tier REST endpoints; on `PUT /products/{id}` an omitted `tiers` key preserves existing rows and only an explicit `tiers: []` clears all rows (retained ids update, omitted ids delete, id-less rows insert). The standalone tier pages are gone in favour of redirects to the products pages.

### 2.3 Product Compatibility Write And Read

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner
    actor M as Manager
    actor D as Designer
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    A->>SPA: Edit product flags, allowed types, compatible attributes, materials, and inline quantity tiers
    SPA->>API: POST/PUT /api/v1/products with tiers[]
    API->>Policy: Authorize manageProducts
    alt Not allowed (cashier, designer, production, branchless manager, or cross-branch manager)
        Policy-->>API: Deny
        API-->>SPA: 403
    else Owner or own-branch Manager
        API->>API: Validate new type IDs active and new attributes active, in an active allowed type
        Note over API: IDs already mapped to the product remain valid when inactive; uses_attributes=false keeps the pivots
        API->>DB: BEGIN, update product, sync material_product, attribute_type_product, attribute_product and quantityDiscounts (delete before update/insert), PUT records audit before/after including tiers (POST create records a flat snapshot with tiers), COMMIT
        API-->>SPA: ProductResource with flags, ID arrays, display-only name arrays, and tiers for Owner/Manager/Designer only
        API->>R: OrderUpdated
        Note over SPA: Product create/update also invalidates ['quote-options']
    end

    M->>SPA: Open /manager/products and create or edit an own-branch product with inline tiers in the normal modal
    SPA->>API: GET /api/v1/products, then POST/PUT /api/v1/products with tiers[] (or POST/PUT/DELETE /api/v1/product-quantity-discounts)
    API->>Policy: Authorize CatalogPolicy::manageProducts or manageProductQuantityDiscounts for the own branch
    API->>DB: Eager-load category, materials, attributeTypes, compatibleAttributes.typeInfo, quantityDiscounts; save the product, pivots, and tiers in a transaction
    API-->>SPA: ProductResource with editable fields, ID arrays, name arrays, and tiers (Owner/Manager/Designer only); modal fields enabled for the own branch

    D->>SPA: Open designer quote options
    SPA->>API: GET /api/v1/quotes/options
    API->>DB: Eager-load the same product relations (tiers gated by role)
    API-->>SPA: Product flags, ID arrays, name arrays for filtering; API still enforces compatibility
```

On both read paths, an empty type or attribute mapping means all active types/attributes. Every `ProductResource` producer must eager-load both pivots; a missing load produces empty arrays and silently means all, and a missing `quantityDiscounts` load would make an edit form silently delete all tiers. The display-only name arrays are not authoritative for writes or quote filtering. Cashier and Production receive no `tiers` key.

### 2.4 Manager Product Write (Own Branch)

```mermaid
sequenceDiagram
    autonumber
    actor M as Manager
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    M->>SPA: Create or edit an own-branch product (with inline tiers)
    SPA->>API: POST /api/v1/products or PUT /api/v1/products/{product}
    API->>Policy: Authorize CatalogPolicy::manageProducts (own-branch product, or null on create)
    alt Branchless manager, other-branch product, or other branch_id
        Policy-->>API: Deny
        API-->>SPA: 403
    else Own branch
        API->>API: BranchScope::writeBranchId forces the actor's branch; validate composition and tiers
        API->>DB: BEGIN, create/update product with branch_id, sync pivots and tiers, audit CREATE/UPDATE, COMMIT
        API-->>SPA: ProductResource with branch_id and branch_name
        API->>R: OrderUpdated
    end

    Note over M,API: Product delete/restore and all copy actions remain Owner-only. An owner must supply branch_id on create and may target any branch.
```

### 2.5 Owner Copy Flows

```mermaid
sequenceDiagram
    autonumber
    actor O as Owner
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    O->>SPA: Copy a product, attribute, or material to another branch
    SPA->>API: POST /api/v1/products/{id}/copy {branch_id}, /attributes/{id}/copy {branch_id}, or /materials/{id}/copy {branch_id, source_branch_id}
    API->>Policy: Authorize CatalogPolicy::copy or MaterialPolicy::copy (owner only)
    alt Not owner, missing/unknown branch, or material source equals target
        API-->>SPA: 403 or 422
    else Owner
        API->>DB: BEGIN, create the new product/attribute row in the target branch (pivots, tiers, money copied) or resolve the source branch's effective material money
        API->>DB: For a material, create the target stock row with zero stock or update an existing row while preserving current_stock and min_stock; set is_active true
        API->>DB: Audit one CREATE (with source_id and before/after) and COMMIT
        API-->>SPA: 201 ProductResource / AttributeResource / MaterialResource
        API->>R: OrderUpdated on the target branch
    end

    Note over SPA: Copy modals hide the source branch; a same-branch copy is rejected by the partial unique index. With one branch the modal has no options and submit is disabled.
```

### 2.6 Quote Money Resolution (Branch Override)

```mermaid
sequenceDiagram
    autonumber
    actor D as Designer
    participant SPA
    participant API
    participant PriceCalc as QuotePricingService
    participant Pricing as MaterialPricing
    participant DB

    D->>SPA: Build a quote line with a product, material, quantity, attributes
    SPA->>API: POST /api/v1/quotes {product_id, material_id, branch_id derived from actor, ...}
    API->>PriceCalc: calculate()
    PriceCalc->>DB: Find the active product row for the quote branch (products.branch_id)
    loop Each material (line material and attribute-linked material)
        PriceCalc->>Pricing: effective(material_id, branch_id)
        Pricing->>DB: Read material_branch_stock.price/cost for that branch
        alt Override field present (row may be inactive)
            Pricing-->>PriceCalc: Branch price/cost
        else No row or null field
            Pricing->>DB: Read global materials.price/cost
            Pricing-->>PriceCalc: Global price/cost
        end
    end
    PriceCalc->>PriceCalc: Apply material yield, attribute pricing unit/usage, reseller, charge multiplier, and tier (design fee is added later per line)
    PriceCalc-->>API: Two-decimal money strings; no client price trusted
    API-->>SPA: Quote
```

## 3. Sales And Orders

### 3.1 Create Invoice

```mermaid
sequenceDiagram
    autonumber
    actor D as Designer
    participant SPA
    participant API
    participant PriceCalc
    participant DB
    participant R as Reverb

    D->>SPA: Search customer, then choose product, material, one attribute per active type, specs
    SPA->>API: GET /api/v1/customers?search&page
    API-->>SPA: Paginated matching customers with institutions[]
    opt Add or edit a customer
        D->>SPA: Open shared /customers management page
        SPA->>API: POST /api/v1/customers or PUT /api/v1/customers/{id}
        API-->>SPA: Saved customer; return to the order flow
    end
    SPA->>SPA: Choose institution in the “Institusi pesanan” select from the customer's labels
    SPA->>API: GET /api/v1/quotes/options
    API-->>SPA: Branch catalog, no cost/profit for designer
    SPA->>API: POST /api/v1/quotes (after a 350 ms debounce; stale responses ignored)
    API->>PriceCalc: Enforce active types and one attribute per type; product + material / yield + attribute pricing unit/usage, customer type, branch reseller discount
    PriceCalc-->>API: Unit price, area, subtotal
    API-->>SPA: Quote
    SPA->>API: POST /api/v1/invoices (institution = chosen customer label; top-level priority; per-line design_mode/design_fee)
    API->>DB: BEGIN, lock branch for numbering, recompute every line
    API->>API: Validate institution against customer.institutions; default to first label when omitted
    API->>API: Derive requires_design/design_status from design_mode; add design_fee once per line; force 0 for file_ready
    API->>API: Resolve the priority surcharge: no fee for priority 1 or a zero rate; percent on the full line subtotal; flat once
    API->>API: Reject a discount above itemsSubtotal + priority_fee
    API->>DB: Create invoice (institution and priority fee snapshot), orders at the invoice priority, status logs, audit
    API->>DB: COMMIT
    API-->>SPA: 201 invoice
    API->>R: OrderUpdated on branch/owners
    SPA->>API: GET /api/v1/invoices/{id}/ticket
    API-->>SPA: Money-free production ticket data
```

The institution shown on the invoice comes from the `invoices.institution` snapshot, never from the customer's live labels, so a later `PUT /api/v1/customers/{customer}` does not change past invoices. A label outside the customer's `institutions` list is rejected with 422 on `institution` before the invoice transaction commits. Each line also snapshots `design_mode` and `design_fee` (FR8): `design_service` starts at `design_status = 0` and charges the fee once per line after discounts, while `file_ready` stores `0.00`, starts at `design_status = 2`, and never enters the design queue. The live preview request/cancel flow is 3.8. Priority is invoice-level: every order stores the invoice priority, and the invoice snapshots `priority_fee_type`/`priority_fee_value`/`priority_fee`, so the grand total, the first-DP floor, and reporting include the fee without a separate revenue column.

### 3.2 Update Order Before Production

```mermaid
sequenceDiagram
    autonumber
    actor D as Designer
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    D->>SPA: Open invoice
    SPA->>API: GET /api/v1/invoices/{id}
    API-->>SPA: Invoice, orders, payments
    D->>SPA: Add, remove, or change items
    SPA->>API: PUT /api/v1/invoices/{id}/items
    API->>Policy: Authorize update (designer, same branch)
    API->>DB: BEGIN, lock invoice and orders
    API->>DB: Derive invoice-wide inactive attribute allowance from the locked orders
    API->>DB: Require invoice not cancelled, not fully paid, and no manual-price order; derive locked lines
    alt Invoice cancelled
        API-->>SPA: 422 Invoice sudah dibatalkan.
    else Invoice fully paid
        API-->>SPA: 409 Invoice lunas tidak dapat diubah.
    else Any order uses a manual price
        API-->>SPA: 409 Invoice dengan harga manual tidak dapat diubah.
    else A locked line is dropped or changed (content or quantity/width/length)
        API-->>SPA: 409 Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah/dihapus.
    else The invoice priority changes while any line is locked
        API-->>SPA: 409 Prioritas invoice tidak dapat diubah karena terdapat item yang sudah dikerjakan.
    else New total below total paid
        API-->>SPA: 422 would create a negative receivable
    else Editable
        API->>DB: Preserve locked lines verbatim; price unlocked/new lines, recalculate discount and receivable
        API->>DB: Sync order priorities and resolve the invoice fee (branch rate, or the pinned stored rate when unchanged)
        API->>DB: Insert audit log with before/after (including priority and priority_fee)
        API->>DB: COMMIT
        API-->>SPA: Updated invoice
        API->>R: OrderUpdated
    end
```

A line is locked when `status != 0`, `design_approved_at` is set, or `requires_design = true` with `design_status = 2`; a `file_ready` line at `design_status = 2` with `design_approved_at = null` stays editable. Locked lines keep their status, operator, pickup, price, cost, profit, discount, design snapshot, and priority, and are never reset to `status = 0`. The designer list keeps only the invoice-wide reasons `dibatalkan`, `lunas`, `tarif tidak tersedia`, and `harga manual`; the edit page marks each locked card `Terkunci: Sudah diproduksi` or `Terkunci: Desain disetujui`. A changed invoice priority reprices the fee from the branch rate and syncs every order line; an unchanged priority on a partially locked invoice reuses the stored `priority_fee_type`/`priority_fee_value`, and a legacy invoice with a null type keeps charging nothing.

### 3.3 Update Design Status

```mermaid
sequenceDiagram
    autonumber
    actor D as Designer
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    D->>SPA: Set design status or request a design revision
    SPA->>API: PATCH /api/v1/orders/{id}/design-status (status 0/1/2, optional note)
    API->>Policy: updateDesignStatus: owner all, manager/designer own branch
    API->>DB: BEGIN, lock order
    alt requires_design = false
        API-->>SPA: 422 Pesanan ini tidak memerlukan desain.
    else Designer actor, order claimed by another designer
        API-->>SPA: 409 Desain sudah diambil oleh {name}.
    else Designer actor, unclaimed, not 0 -> 1
        API-->>SPA: 409 Desain belum diambil. Ambil desain terlebih dahulu.
    else Designer actor, unclaimed 0 -> 1
        API->>DB: Set designer_id to actor (implicit claim)
        API->>DB: Set design_status to 1
        API->>DB: Insert DESIGN_STATUS audit row (before, after, note), COMMIT
        API-->>SPA: Order
        API->>R: OrderUpdated
    else Designer moves more than one step forward or backward outside 2 -> 1
        API-->>SPA: 422
    else Backward move without a note of 3-255 characters
        API-->>SPA: 422 on note
    else Valid (claimant, or owner/manager override)
        API->>DB: Set design_status; set design_approved_at on 2, clear it when leaving 2
        API->>DB: Insert DESIGN_STATUS audit row (before, after, note), COMMIT
        API-->>SPA: Order
        API->>R: OrderUpdated
    end
```

A designer must be the claimant for every move; owner/manager overrides keep the existing `designer_id`. Production start later requires `design_status = 2` when the order requires design. No `design_approved_by` column and no `order_status_logs` row are written; the acting user is only in the audit row. `GET /api/v1/design/queue` lists design-required orders at status `0` and `1` by default, ordered by `priority DESC`, `deadline ASC` (nulls last), then `ordered_at`, and exposes `designer_id`, `designer`, and `invoice_designer` for the two identities.

### 3.4 No-Material Quote And Invoice Create

```mermaid
sequenceDiagram
    autonumber
    actor D as Designer
    participant SPA
    participant API
    participant PriceCalc
    participant DB
    participant R as Reverb

    D->>SPA: Choose a product with requires_material=false
    SPA->>SPA: Hide the Bahan select; attribute selects follow uses_attributes and the product mappings
    SPA->>API: POST /api/v1/quotes {product_id, material_id: null, quantity, selected_attributes?}
    API->>DB: QuoteRequest: material_id nullable; reject a material for a no-material product
    alt Material required but absent, or supplied for a no-material product
        API-->>SPA: 422 material_id
    else Attributes supplied for uses_attributes=false product
        API-->>SPA: 422 selected_attributes
    else Valid
        API->>API: Skip MaterialAvailability because material_id is null
        API->>PriceCalc: CalculateQuote enforces product/material/type/attribute capability and one attribute per type
        PriceCalc->>DB: Load product, material price/cost, active attributes, branch reseller percent, product tiers
        PriceCalc-->>API: base = material + attribute prices; Reseller base discount; charge multiplier (`max(area * quantity, 1)` for `m2`, minimum 1 m²; `quantity` otherwise); highest eligible tier
        API-->>SPA: Quote with unit_price, area, quantity, subtotal; no cost/profit, no pricing identity
    end

    SPA->>API: POST /api/v1/invoices {items:[{product_id, material_id, quantity, selected_attributes?}]}
    API->>DB: BEGIN, lock branch numbering, check each product/material/attribute capability
    alt Null material on a material-required product, or incompatible mapped material
        API-->>SPA: 422 items.{index}.material_id
    else Capability attribute violation
        API-->>SPA: 422 items.{index}.selected_attributes
    else Valid
        API->>API: Skip availability for null material; active product, quantity, branch and customer type still apply
        API->>PriceCalc: QuotePricingService::calculate() once per line
        API->>DB: Write invoice and orders with product_id, material_id, customer_type, reseller/tier percents, discount_amount, money snapshots, and selected_attributes; status logs, audit, COMMIT
        API-->>SPA: 201 invoice
        API->>R: OrderUpdated
    end
```

A null material skips only stock availability. Active product, positive quantity, branch reseller percent, tier eligibility, one-attribute-per-type, and catalog checks still apply, and all money is recomputed by `QuotePricingService` on the server and snapshotted per order line.

### 3.5 Invoice Edit Grandfather Decision

```mermaid
sequenceDiagram
    autonumber
    actor D as Designer
    participant SPA
    participant API
    participant DB
    participant R as Reverb

    D->>SPA: Open an unpaid, pre-production invoice and change items
    SPA->>API: PUT /api/v1/invoices/{id}/items with each item's id, product_id, material_id, and selected_attributes
    API->>DB: BEGIN, lock invoice and existing orders
    API->>DB: Derive inactive material/attribute allowances from the locked orders
    loop Each submitted line
        API->>API: Compare locked product_id, material_id, and normalized selected_attributes set
        alt Whole line unchanged
            Note over API: Grandfathered; skip product capability checks and keep the allowances
        else New line or any signature part changed
            API->>API: Enforce product requirement, material compatibility, allowed types, compatible attributes, uses_attributes
            alt Incompatible
                API-->>SPA: 422 items.{index}.product_id, items.{index}.material_id, or items.{index}.selected_attributes
            end
        end
    end
    API->>PriceCalc: Recompute each changed line and snapshot its discount/money values
    API->>DB: Recalculate totals and receivable; preserve payments; audit before/after; COMMIT
    API-->>SPA: Updated invoice
    API->>R: OrderUpdated
```

The signature is the order's own `product_id` + `material_id` + the lowercased, de-duplicated, sorted `selected_attributes` set, all derived from locked orders. No client flag, reordered list, or changed identity widens it; a new line that reuses an old product/material pair is still enforced. Production no longer depends on a pricing row: it reads `order.material` from this snapshot.

### 3.6 Set Order Priority

```mermaid
sequenceDiagram
    autonumber
    actor U as Owner, Manager, or Designer
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    U->>SPA: Change the priority of one order
    SPA->>API: PATCH /api/v1/orders/{id}/priority (integer 1-3)
    API->>Policy: updatePriority: owner any branch; manager own branch; designer own branch and unclaimed or own claim
    alt Priority outside 1-3, or role/branch not allowed
        API-->>SPA: 422 or 403
    else Valid
        API->>DB: BEGIN, lock order, set orders.priority, COMMIT
        API-->>SPA: Order
        API->>R: OrderUpdated
    end
```

Priority is an invoice-level field set with the top-level `priority` on invoice create and item edit; every order line inherits it, and `PATCH /orders/{order}/priority` adjusts one order without changing the invoice or its fee. Both queues sort by `priority DESC`, `deadline ASC` (nulls last), then the creation/order timestamp, so a higher priority moves the order to the front. The invoice fee is resolved only on create or when the invoice priority changes; this operational write never charges or refunds money.

### 3.7 Claim And Release Design

```mermaid
sequenceDiagram
    autonumber
    actor D as Designer
    actor M as Owner or Manager
    participant SPA
    participant API
    participant Policy
    participant DB as Order row
    participant A as AuditLogger
    participant R as Reverb

    Note over D,SPA: Claim (designer, own branch, unclaimed status 0 or 1)
    D->>SPA: Klik Ambil Desain
    SPA->>API: POST /api/v1/orders/{id}/design-claim
    API->>Policy: claimDesign: designer and same branch
    alt Guest / wrong role / other branch
        API-->>SPA: 401 or 403
    else requires_design=false, cancelled invoice, or order status 2/4
        API-->>SPA: 422
    else design_status = 2
        API-->>SPA: 409 Desain sudah disetujui dan tidak dapat diambil.
    else Claimed by the same designer
        API-->>SPA: 200 unchanged order, no audit row or action-level broadcast (middleware still emits OrderUpdated)
    else Claimed by another designer
        API-->>SPA: 409 Desain sudah diambil oleh {name}.
    else Unclaimed
        API->>DB: BEGIN, lock order
        API->>DB: Set designer_id = actor; status 0 -> 1 (status 1 stays 1); clear design_approved_at
        API->>A: DESIGN_CLAIM before/after, actor and branch, COMMIT
        API-->>SPA: Order
        API->>R: OrderUpdated after commit
    end

    Note over M,SPA: Release (owner any branch; manager own branch, any design status; claimant designer only at order status 0 and design status 1)
    M->>SPA: Klik Lepas dan konfirmasi
    SPA->>API: DELETE /api/v1/orders/{id}/design-claim
    API->>Policy: releaseDesign: owner all, manager own branch, claiming designer own order
    alt Guest / wrong role / other branch / another designer's claim
        API-->>SPA: 401, 403, or 409 Desain ini bukan milik Anda.
    else designer_id is null
        API-->>SPA: 422 Pesanan ini belum diambil desainer.
    else Designer releasing a started order
        API-->>SPA: 422 Pesanan yang sudah masuk produksi tidak dapat dilepas oleh desainer.
    else Designer releasing an approved design
        API-->>SPA: 422 Desain yang sudah disetujui hanya dapat dilepas oleh pemilik atau manajer.
    else Owner/manager at any status, or designer at status 0/design status 1
        API->>DB: BEGIN, lock order
        API->>DB: Clear designer_id and design_approved_at; set design_status = 0
        API->>A: DESIGN_RELEASE before (claimant id/name and status), after, COMMIT
        API-->>SPA: Order
        API->>R: OrderUpdated after commit
    end
```

`orders.designer_id` is nullable with `nullOnDelete` and no backfill, so legacy approved orders stay unclaimed. An owner or manager moves such an order `2 -> 1` with a revision note before a designer can claim it at status `1`. A designer's invoice edit clears the claim on a changed line and returns 409 when changing or dropping another designer's claimed line. The SPA invalidates `['design']`, `['invoice']`, `['production']`, and `['dashboard']` after each successful claim, release, or status move.

### 3.8 Live Quote Preview (Debounced, Cancellable)

```mermaid
sequenceDiagram
    autonumber
    actor D as Designer
    participant SPA
    participant API
    participant PriceCalc as QuotePricingService
    participant DB

    D->>SPA: Change product, material, attributes/counts, quantity, width/length, or customer type
    SPA->>SPA: Validate the draft (product/material, quantity > 0, 0 < metres <= 999); clear the displayed SUBTOTAL and show Menghitung...
    SPA->>SPA: AREA = width * length locally; wait 350 ms for the latest input
    SPA->>API: POST /api/v1/quotes (latest request only; earlier fetch aborted)
    API->>PriceCalc: priceLine() with product, material/yield, attribute pricing unit/usage, counts
    PriceCalc->>DB: Resolve product by branch, material branch override with global fallback, tier and reseller
    PriceCalc-->>API: unit_price, area, subtotal, discount_amount
    API-->>SPA: quote
    alt Response belongs to the current request key
        SPA->>SPA: Replace SUBTOTAL/AREA with the server values; enable Tambah ke keranjang
    else Stale or aborted response
        SPA->>SPA: Ignore it; keep the current draft and Menghitung...
    end
    D->>SPA: Klik Hitung penawaran
    SPA->>API: POST /api/v1/quotes with the current request immediately
    API-->>SPA: quote or a 422 shown inline
```

Only the server `subtotal` is authoritative; `AREA` may update client-side while a request is in flight. `Tambah ke keranjang` stays disabled until the current quote resolves, and the cart line total adds `design_fee` once per line. A `cm` selection is converted to metres before the request; an invalid or over-limit dimension makes no request.

## 4. Payments And Pickup

### 4.1 Down Payment And Multiple DP

```mermaid
sequenceDiagram
    autonumber
    actor C as Cashier
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    loop Until paid
        C->>SPA: Enter DP amount and method (cash received only for Cash)
        SPA->>API: POST /api/v1/invoices/{id}/down-payments (amount, method, optional cash_received)
        API->>Policy: Authorize cashier, same branch
        API->>DB: BEGIN, lock invoice
        alt Amount <= 0
            API-->>SPA: 422
        else First DP below round(grand_total * effective rate / 100, 2)
            API-->>SPA: 422 DP pertama minimal {rate}% dari total pesanan.
        else Amount above receivable
            API-->>SPA: 422
        else Cash received below amount for Cash
            API-->>SPA: 422
        else Valid
            API->>DB: Create payment with normalized cash_received, recalculate receivable and status
            API->>DB: Insert audit log, COMMIT
            API-->>SPA: Payment and invoice
            API->>R: OrderUpdated
        end
        Note over API,DB: Later DPs skip the floor and only need amount > 0 within the receivable.
    end
```

The effective rate is `invoices.min_dp_override_percent ?? branches.min_dp_percent ?? 70`. The check runs inside the locked transaction after the greater-than-zero check and before the receivable cap; it is keyed on the absence of any prior `payments` row, not on invoice status. A valid override requires an unpaid invoice with no payment, a reason when set, and cannot raise a positive floor after production starts.

### 4.2 Settlement And Receipt

```mermaid
sequenceDiagram
    autonumber
    actor C as Cashier
    participant SPA
    participant API
    participant DB
    participant R as Reverb

    C->>SPA: Enter cash received and method (existing discount read-only)
    SPA->>API: POST /api/v1/invoices/{id}/settlements
    API->>API: FormRequest requires cash_received (required|numeric|min:0) for every method
    alt Cash received missing
        API-->>SPA: 422 Kolom uang diterima wajib diisi.
    else Cash received present
        API->>DB: BEGIN, lock invoice
        API->>DB: amount = accounts_receivable, validate cash_received >= amount
        alt Cash received below amount
            API-->>SPA: 422 Uang diterima kurang dari jumlah pelunasan.
        else Valid
            API->>DB: Create settlement with persisted cash_received, recalc
            API->>DB: Insert audit log, COMMIT
            API-->>SPA: Payment (cash_received, change_amount) and invoice
            API->>R: OrderUpdated
            SPA->>API: GET /api/v1/invoices/{id}/receipt
            API->>DB: Load order product/material withTrashed, resolve attribute_names in one query
            API-->>SPA: Product-first nota payload: totals, latest payment block, conditional DP/Kembali labels, attribute names, status incl. DIBATALKAN
        end
    end
```

A non-zero `discount` on the settlement request returns 422 `Diskon manual hanya dapat diberikan oleh pemilik atau manajer.` and is never applied. A manual discount is set only through `PATCH /api/v1/invoices/{id}/discount` by an owner or manager with a reason, before the invoice is paid, and never below the amount already received; it recomputes `grand_total`, `total_profit`, and the receivable, and a 100% discount settles the invoice with zero payments. An owner/manager DP override (`PATCH /api/v1/invoices/{id}/dp-override`) sets the effective first-DP rate before the first payment.

`cash_received` is required and persisted for every method: Cash keeps the tendered value, while
`Transfer`/`QRIS` store the nominal with `change_amount` `0.00`; a legacy null row still returns null/null.
The nota prints only the latest payment (greatest `created_at`, `id` tie-break) in its payment block;
there is no tender row, and `Kembali` appears only when that payment's derived `change_amount` is
positive. The DP line uses a shared down-payment method (`DP (QRIS)`, `DP (Tunai)`, `DP (Transfer)`) or
plain `DP` for mixed methods; `Diskon` is printed only when positive, and item file names are omitted.
Older DPs are no longer listed in the payment block. Cashier receives per-line `unit_price`/`subtotal` on
this endpoint only, and the footer maps status `3` to `DIBATALKAN`. The design-before-DP production gate
is unchanged by these print and payment changes.

### 4.3 Pickup With Order Propagation

```mermaid
sequenceDiagram
    autonumber
    actor C as Cashier
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    C->>SPA: Mark invoice as picked up, optionally choose the pickup moment
    SPA->>API: POST /api/v1/invoices/{id}/pickup (optional pickup_date datetime)
    API->>Policy: Authorize cashier, same branch
    API->>DB: BEGIN, lock invoice
    alt pickup_date is in the future
        API-->>SPA: 422
    else Invoice cancelled, not paid, or already picked up
        API-->>SPA: 422
    else Any order is not completed (status 2) or there are no orders
        API-->>SPA: 422 Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.
    else Valid
        API->>DB: Lock every order; set invoice pickup_status = 1 and pickup_date (custom value or now)
        API->>DB: Set the same pickup_status/pickup_date on every related order
        API->>DB: Insert PICKUP audit row with before/after and order ids, COMMIT
        API-->>SPA: Invoice
        API->>R: OrderUpdated
    end
```

The stored value is a full timestamp, not a date only. Pickup is invoice-level: the invoice must be `status = 2` and every order must be `status = 2`, so a 0% DP order can be produced but not picked up before settlement. The cashier page disables the button and shows `Menunggu produksi selesai` until every order completes.

### 4.4 Cancel Invoice (Phase 1)

```mermaid
sequenceDiagram
    autonumber
    actor O as Owner, Manager, or Designer
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    O->>SPA: Cancel an invoice and enter a reason
    SPA->>API: POST /api/v1/invoices/{id}/cancel (reason 3-255)
    API->>Policy: cancel: owner any branch, manager own branch, designer own-branch own draft
    API->>DB: BEGIN, lock invoice and its orders
    alt Already cancelled, invoice status not 0, a payment exists, or any order status not 0
        API-->>SPA: 422
    else Designer and any line is approved, at design status 2, or claimed by another designer
        API-->>SPA: 422 Desainer tidak dapat membatalkan invoice yang desainnya sudah disetujui atau sedang dikerjakan desainer lain.
    else Valid
        API->>DB: Invoice status = 3, cancelled_at, cancelled_by, cancel_reason
        API->>DB: Every order status = 4
        API->>DB: Insert CANCEL_INVOICE audit row with before/after, COMMIT
        API-->>SPA: Invoice
        API->>R: OrderUpdated
    end
```

A cancelled invoice rejects down payments, settlements, pickup, and item edits with 422, disappears from the production and design queues, and is excluded from revenue, receivable, dashboard, and report aggregations. A designer can cancel only their own unpaid, unstarted submission with no approved or foreign-claimed line; owner and manager keep the broader right. Refunds for a down-paid or paid invoice are Phase 2 and are not implemented; a customer who cannot be reached is flagged instead (4.5), not cancelled.

### 4.5 Follow-Up Flag

```mermaid
sequenceDiagram
    autonumber
    actor O as Owner or Manager
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    O->>SPA: Flag or unflag an invoice for customer follow-up
    SPA->>API: PATCH /api/v1/invoices/{id}/follow-up (follow_up, optional follow_up_note)
    API->>Policy: followUp: owner any branch, manager own branch
    API->>DB: BEGIN, lock invoice
    API->>DB: Set follow_up and follow_up_note (cleared when the flag is off)
    API->>DB: Insert FOLLOW_UP audit row with before/after, COMMIT
    API-->>SPA: Invoice
    API->>R: OrderUpdated
```

The flag changes no money, order status, or production state. `GET /api/v1/invoices?follow_up=1` filters flagged invoices and `InvoiceResource` returns both fields.

## 5. Inventory

### 5.1 Record Raw-Material Purchase With Conversion And WAC

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant Inv as InventoryService
    participant DB
    participant R as Reverb

    A->>SPA: Submit purchase header (supplier, method, dates) and base or purchase-unit lines
    SPA->>API: POST /api/v1/purchases {idempotency_key, branch_id?, supplier_id/supplier, payment_method, due_date?, items[]}
    API->>Policy: Authorize owner/manager, branch scope
    API->>DB: Validate payload; look up purchase by resolved branch + idempotency_key
    alt Key already exists
        API-->>SPA: 200 stored purchase, no stock, ledger, cost, or audit write
    else New key
        API->>API: Resolve supplier name snapshot and Tempo due date from supplier terms
        API->>API: Convert each line: quantity = purchase_quantity * conversion_factor (2dp), subtotal = purchase_quantity * purchase_unit_cost, base unit_cost = subtotal / quantity (2dp)
        API->>DB: BEGIN; create purchase (paid/unpaid state) and purchase_items with conversion + previous cost snapshots
        API->>Inv: lockStockRows(branch, unique material ids) in ascending material_id order
        loop Each line in order
            API->>API: WeightedAverageCost::blend(running stock, running cost, base qty, base unit cost)
            API->>Inv: applyMovement(type purchase, base qty, reference purchase)
            Inv->>DB: Lock stock, increment current_stock, insert stock_ledgers type purchase
            opt Blended cost is non-null
                API->>DB: Update material_branch_stock.cost to blended cost; update running cost
            end
        end
        API->>DB: Insert CREATE audit with items, supplier/payment fields, and cost_changes; COMMIT
        API-->>SPA: 201 PurchaseResource (200 on replay)
    end
    API->>R: OrderUpdated after commit
```

Conversion factor resolution: an explicit request factor wins; otherwise the material's stored `conversion_factor` is used when the line's `purchase_unit` equals the material's `purchase_unit`; otherwise `1.0000`. Base-mode payloads (`quantity` + `unit_cost`) remain supported and store `conversion_factor = 1.0000`. Zero incoming cost or quantity leaves the branch cost unchanged; global `materials.cost` is never written.

### 5.2 Stock View And Low-Stock Warning

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner, Manager, or Production
    participant SPA
    participant API
    participant Policy
    participant DB

    A->>SPA: Open stock page and toggle low stock
    SPA->>API: GET /api/v1/materials?branch_id&low_stock=1
    API->>Policy: Authorize viewAny
    Policy-->>API: Owner all or selected, manager/production own branch
    API->>DB: Query current_stock and min_stock; filter current_stock <= min_stock
    opt Owner with branch_id=all
        API->>DB: Keep a material low in at least one branch (OR)
    end
    API-->>SPA: Materials, top-level is_low_stock (null for owner/all) and per-stock flags
```

### 5.3 Stock Adjustment With Reason

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    A->>SPA: Submit new quantity or signed delta and a reason
    SPA->>API: POST /api/v1/materials/{id}/adjustments
    API->>Policy: Authorize owner/manager, branch scope
    API->>DB: Validate exactly one mode and reason 3-255 characters
    API->>DB: BEGIN, applyMovement locks stock and computes the target
    alt Invalid mode, reason, zero delta, negative target, or cap
        API-->>SPA: 422
    else Valid
        API->>DB: Update stock, insert ledger type adjustment with reason and actor
        API->>DB: Insert audit log, COMMIT
        API-->>SPA: Material with updated stock
        API->>R: OrderUpdated
    end
```

### 5.4 Waste Logging During Production Failure And Standalone

```mermaid
sequenceDiagram
    autonumber
    actor P as Production
    participant SPA
    participant API
    participant Inventory
    participant DB
    participant R as Reverb

    P->>SPA: Open the production queue and fail a job
    SPA->>API: GET /api/v1/waste/options
    API-->>SPA: Branch materials with units and branch designers
    P->>SPA: Enter note and choose Bahan masih bisa dipakai, Semua bahan rusak, or Sebagian bahan rusak
    SPA->>API: POST /api/v1/orders/{id}/fail {note, waste_mode, optional waste_items/designer_id}
    API->>DB: BEGIN, lock order and stock ledgers, require status 1
    API->>DB: Reverse net usage per material and branch
    alt waste_mode = full
        API->>Inventory: Log one waste row per net-used material at its net quantity
    else waste_mode = partial
        API->>DB: Validate each material is net-used and quantity <= net usage
        API->>Inventory: Log the submitted waste quantities
    else waste_mode = none
        Note over API,Inventory: No waste row; stock returns +net
    end
    API->>DB: Set status 3 and status log, COMMIT
    API-->>SPA: Money-free Order
    API->>R: OrderUpdated

    P->>SPA: Optionally log ad-hoc waste from a queue row
    SPA->>API: POST /api/v1/waste
    API->>DB: Require order in status 0, 1, or 3 and the same branch; designer optional
    API->>DB: Require material branch stock
    API->>DB: BEGIN, applyMovement locks stock, create waste, ledger type waste with order reference and actor, COMMIT
    API-->>SPA: Waste record with material unit
    API->>R: OrderUpdated
```

A fail with `waste_mode = none` returns the full net usage; `full` returns zero net stock and writes one waste row per net-used material; `partial` returns `net - ruined`. An unknown material or a quantity above the net usage returns 422 with no stock, ledger, or status change. The standalone `Bahan Terbuang` action remains on status `0`, `1`, and `3`; the post-fail waste modal handoff and the `Belum ada bahan terbuang` badge are removed.

### 5.5 Pay Tempo Purchase Payable

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant DB
    participant R as Reverb

    A->>SPA: Bayar Hutang with amount, method, paid date, reference/notes
    SPA->>API: POST /api/v1/purchases/{purchase}/payments
    API->>Policy: pay: owner any branch, manager own branch
    API->>DB: BEGIN, lock purchase
    alt Purchase voided, non-Tempo, already paid, or amount above remaining
        API-->>SPA: 422 keyed purchase/payment_method/payment_status/amount
    else Valid
        API->>API: remaining = max(0, total_amount - returned_amount - paid_amount)
        API->>DB: Insert purchase_payments (branch, actor, two-decimal amount, method, paid_at, reference, notes)
        API->>DB: Update paid_amount and payment_status (paid when remaining after is 0, else partial)
        API->>DB: Insert PURCHASE_PAYMENT audit (before/after paid/status), COMMIT
        API-->>SPA: 201 {payment, purchase}
    end
    API->>R: OrderUpdated after commit
```

### 5.6 Void Purchase

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant Inv as InventoryService
    participant DB
    participant R as Reverb

    A->>SPA: Batalkan Pembelian with a 3-255 reason
    SPA->>API: POST /api/v1/purchases/{purchase}/void {reason}
    API->>Policy: void: owner any branch, manager own branch
    API->>DB: BEGIN, lock purchase
    alt Already voided, has returns, or has payments
        API-->>SPA: 422 keyed purchase
    else Valid
        API->>Inv: lockStockRows(purchase branch, item material ids) ascending
        loop Each purchase item
            API->>Inv: applyMovement(type purchase_void, base quantity, reason, reference purchase)
            Inv->>DB: Lock stock; require oldStock >= quantity (422 otherwise); decrement; ledger used_stock
        end
        API->>DB: Set voided_at, voided_by, void_reason; insert VOID_PURCHASE audit with before/after and movements; COMMIT
        API-->>SPA: 200 {purchase}
    end
    API->>R: OrderUpdated after commit
```

Voiding does not recalculate WAC retroactively; subsequent cost corrections use the branch-price endpoint.

### 5.7 Purchase Return

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant Inv as InventoryService
    participant DB
    participant R as Reverb

    A->>SPA: Retur Pembelian with reason, date, optional notes, and item quantities
    SPA->>API: POST /api/v1/purchases/{purchase}/returns {returned_at?, reason, notes?, items[]}
    API->>Policy: returnItems: owner any branch, manager own branch
    API->>DB: BEGIN, lock purchase and its items
    alt Purchase voided
        API-->>SPA: 422 keyed purchase
    else Item not on purchase or quantity above remaining
        API-->>SPA: 422 keyed items.{index}.purchase_item_id or quantity
    else Valid
        API->>Inv: lockStockRows(purchase branch, returned material ids) ascending
        loop Each returned item
            API->>API: Compute remaining line value; full remaining return uses exact remaining value, partial uses min(quantity * unit_cost, remaining)
            API->>Inv: applyMovement(type purchase_return, quantity, reason, reference purchase)
            Inv->>DB: Lock stock; require sufficient stock (422 otherwise); decrement; ledger used_stock
            API->>DB: Increment purchase_items.returned_quantity
        end
        API->>DB: Create purchase_returns + purchase_return_items; increment purchases.returned_amount
        alt Tempo and paid_amount >= netTotal
            API->>DB: Set payment_status = paid; record overpaid_credit in audit when overpaid
        end
        API->>DB: Insert PURCHASE_RETURN audit, COMMIT
        API-->>SPA: 201 {purchase, purchase_return}
    end
    API->>R: OrderUpdated after commit
```

### 5.8 Inter-Branch Stock Transfer Create, Receive, And Cancel

```mermaid
sequenceDiagram
    autonumber
    actor M as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant Inv as InventoryService
    participant DB
    participant R as Reverb

    M->>SPA: Buat Mutasi with source, destination, notes, and 1-50 material lines
    SPA->>API: POST /api/v1/stock-transfers
    API->>Policy: create: owner any active pair, manager source own branch (foreign source 403)
    API->>DB: BEGIN; validate active branches and distinct active materials (422)
    API->>DB: Generate TRF-YYYYMMDD-NNNN; create stock_transfer status=in_transit, sent_at; snapshot source effective unit_cost per item
    API->>Inv: lockStockRows(source branch, material ids) ascending
    loop Each line
        API->>Inv: applyMovement(type transfer_out, quantity, reference stock_transfer)
        Inv->>DB: Require sufficient source stock (422 else); decrement; ledger used_stock
        API->>DB: Insert stock_transfer_items with snapshotted unit_cost
    end
    API->>DB: Insert STOCK_TRANSFER_CREATE audit, COMMIT
    API-->>SPA: 201 {transfer} (status in_transit)
    API->>R: OrderUpdated on source and destination branch channels

    M->>SPA: Terima on an in-transit destination row
    SPA->>API: POST /api/v1/stock-transfers/{transfer}/receive
    API->>Policy: receive: owner any branch, manager destination branch only (source manager 403)
    API->>DB: BEGIN, lock transfer
    alt status != in_transit
        API-->>SPA: 422 keyed status
    else Valid
        API->>Inv: lockStockRows(destination branch, material ids) ascending
        loop Each item
            API->>API: WeightedAverageCost::blend(dest old stock, dest old cost, quantity, item.unit_cost)
            API->>Inv: applyMovement(type transfer_in, quantity, reference stock_transfer)
            API->>DB: Update destination material_branch_stock.cost when blended non-null
        end
        API->>DB: Set status=received, received_by, received_at; insert STOCK_TRANSFER_RECEIVE audit; COMMIT
        API-->>SPA: 200 {transfer}
    end
    API->>R: OrderUpdated on both branch channels

    M->>SPA: Batalkan on an in-transit source row with a 3-255 reason
    SPA->>API: POST /api/v1/stock-transfers/{transfer}/cancel {reason}
    API->>Policy: cancel: owner any branch, manager source branch only (destination manager 403)
    API->>DB: BEGIN, lock transfer
    alt status != in_transit
        API-->>SPA: 422 keyed status
    else Valid
        API->>Inv: lockStockRows(source branch, material ids) ascending
        loop Each item
            API->>Inv: applyMovement(type transfer_reversal, quantity, reason, reference stock_transfer)
            Inv->>DB: Add back source stock; ledger added_stock
        end
        API->>DB: Set status=cancelled, cancelled_by, cancelled_at, cancel_reason; insert STOCK_TRANSFER_CANCEL audit; COMMIT
        API-->>SPA: 200 {transfer}
    end
    API->>R: OrderUpdated on both branch channels
```

### 5.9 Stock Opname Create, Count, Finalize, And Cancel

```mermaid
sequenceDiagram
    autonumber
    actor M as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant Inv as InventoryService
    participant DB
    participant R as Reverb

    M->>SPA: Mulai Stok Opname for a branch (optional category/notes)
    SPA->>API: POST /api/v1/stock-opnames
    API->>Policy: create: owner any branch, manager own branch
    API->>DB: BEGIN, lock branch row; reject an existing draft with 409
    API->>DB: Snapshot matching branch-stock rows (active or non-zero stock, or explicit material_ids) with system_quantity + unit_cost
    alt No matching rows
        API-->>SPA: 422 keyed material_ids or branch_id
    else Valid
        API->>DB: Create OPN-YYYYMMDD-NNNN draft + items (physical null, zero variance), STOCK_OPNAME_CREATE audit, COMMIT
        API-->>SPA: 201 {opname}
    end

    M->>SPA: Save counts and item notes
    SPA->>API: PUT /api/v1/stock-opnames/{opname} {notes, items[]}
    API->>DB: BEGIN, lock opname; require draft (422 else); update item physical/notes and preview variance/value
    API->>DB: COMMIT; return 200 {opname} (no audit row)

    M->>SPA: Finalisasi and confirm
    SPA->>API: POST /api/v1/stock-opnames/{opname}/finalize
    API->>Policy: finalize: owner any branch, manager own branch
    API->>DB: BEGIN, lock opname and items ordered by material_id
    alt status != draft or any physical_quantity is null
        API-->>SPA: 422 keyed status or items
    else Valid
        API->>Inv: lockStockRows(opname branch, item material ids) ascending
        loop Each item
            API->>API: Re-read live current_stock and effective cost; recompute variance_quantity/value
            opt variance_quantity != 0
                API->>Inv: applyMovement(type opname, physical quantity, absolute=true, reason "Stok Opname {number}", reference stock_opname)
                Inv->>DB: Set stock to physical quantity; ledger added_stock or used_stock
            end
        end
        API->>DB: Set status=finalized, finalized_by/at, total_variance_value; insert STOCK_OPNAME_FINALIZE audit; COMMIT
        API-->>SPA: 200 {opname}
    end
    API->>R: OrderUpdated after commit

    M->>SPA: Batalkan a draft opname and confirm
    SPA->>API: POST /api/v1/stock-opnames/{opname}/cancel
    API->>DB: BEGIN, lock opname; require draft (422 else); set status=cancelled; insert STOCK_OPNAME_CANCEL audit; COMMIT
    API-->>SPA: 200 {opname} (stock and ledger unchanged)
```

### 5.10 Inventory Export Audit Flow

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant DB
    participant Exp as SpreadsheetExporter

    A->>SPA: Choose Excel or CSV export with active filters
    SPA->>API: GET /api/v1/{stock-ledgers|purchases|inventory/valuation}/export?format=xlsx|csv&filters
    API->>Policy: Authorize role policy and BranchFilter (non-owner all/foreign 403; malformed/unknown 422)
    API->>DB: Resolve branch scope slug and query matching rows limited to 50,000
    API->>DB: AuditLogger::record(EXPORT, report_type, format, branch_id, filters) before streaming (branch_id null for owner all)
    API->>Exp: Build temp XLSX/CSV via OpenSpout; neutralize formula-leading strings except numeric strings
    API-->>SPA: Streamed binary download with Content-Disposition filename (pembelian-/buku-stok-/valuasi-stok-{scope}.{format})
```

All three export endpoints follow the same audit ordering: validation and authorization fail with 403/422 without an audit row; the `EXPORT` row is written before the stream starts and records the attempt even if the client later aborts. The row limit is 50,000 and formula neutralization inspects the first character of non-numeric strings.

## 6. Production

### 6.1 Production Queue Read

```mermaid
sequenceDiagram
    autonumber
    actor A as Any Role
    participant SPA
    participant API
    participant Policy
    participant DB

    A->>SPA: Open the production queue tab (Siap Produksi or Menunggu)
    SPA->>API: GET /api/v1/production/queue?branch_id&status&search&blocked
    API->>Policy: Authorize viewQueue
    Policy-->>API: All roles, owner all branches, others own branch
    API->>DB: Query status 0, 1, 3 rows; exclude cancelled invoices and orders
    alt blocked omitted or 0
        API->>DB: Actionable rows only: invoice payment-cleared for production and design approved when required
    else blocked = 1
        API->>DB: Gated rows only: invoice not payment-cleared or design not approved
    end
    opt status or search filter
        API->>DB: Apply status 0/1/3 (422 otherwise) and search invoice number, file, or order UUID
    end
    API->>DB: Order by priority DESC, deadline ASC (nulls last), created_at ASC, id
    API-->>SPA: Rows with material_id/material, is_actionable, blocked_reasons, has_waste, priority, design_status; no money
```

`GET /api/v1/production/summary` applies the same split and returns `queued` (actionable), `waiting_payment`, `waiting_design`, `processing`, `completed_today`, `failed`, and `waste_today_by_unit`. Payment-cleared means invoice `status` `1`/`2`, or `status` `0` with an effective minimum DP of `0`. Showing a waiting row never allows a write: the server gates every production transition on the same payment-cleared rule and, for start, on design approval.

### 6.2 Start, Usage, And Complete Production

```mermaid
sequenceDiagram
    autonumber
    actor P as Production
    participant SPA
    participant API
    participant Policy
    participant Inventory
    participant DB
    participant R as Reverb

    P->>SPA: Start job
    SPA->>API: POST /api/v1/orders/{id}/start
    API->>Policy: Authorize production, same branch
    API->>DB: BEGIN, lock order, require status 0
    API->>Inventory: Record order-linked usage
    Inventory->>DB: Lock stock; deduct area * quantity / yield for an area m2 order (422 when area <= 0), quantity / yield otherwise, plus each selected attribute's usage-based line; ledger type usage with order reference
    API->>DB: Set status 1, operator, status log, audit, COMMIT
    API-->>SPA: Order
    API->>R: OrderUpdated

    P->>SPA: Complete job
    SPA->>API: POST /api/v1/orders/{id}/complete
    API->>DB: BEGIN, lock order, require status 1
    API->>DB: Set status 2, status log, audit, COMMIT
    API-->>SPA: Order
    API->>R: OrderUpdated
```

### 6.3 Fail And Reopen Production

```mermaid
sequenceDiagram
    autonumber
    actor P as Production
    participant SPA
    participant API
    participant Policy
    participant Inventory
    participant DB
    participant R as Reverb

    P->>SPA: Mark a processing job as failed, enter a note, and choose a waste mode
    SPA->>API: POST /api/v1/orders/{id}/fail {note, waste_mode, optional waste_items/designer_id}
    API->>Policy: Authorize production, same branch
    API->>DB: BEGIN, lock order, require status 1 and note 3-255
    alt Wrong status or invalid note
        API-->>SPA: 422
    else Valid
        API->>DB: Sum usage minus usage_reversal per material and branch
        loop Each material with positive net usage
            API->>Inventory: Apply usage_reversal for the net quantity
            Inventory->>DB: Lock stock, add net usage, ledger type usage_reversal with order reference and actor
        end
        alt waste_mode = full
            API->>Inventory: Log one waste row per net-used material at its net quantity
        else waste_mode = partial
            API->>DB: Reject an unknown material or quantity above the net usage with 422
            API->>Inventory: Log each submitted waste quantity
        else waste_mode = none
            Note over API,Inventory: No waste row
        end
        API->>DB: Set status 3, keep operator, status log with the note, COMMIT
        API-->>SPA: Money-free Order
        API->>R: OrderUpdated
    end

    P->>SPA: Reopen a failed job
    SPA->>API: POST /api/v1/orders/{id}/reopen
    API->>Policy: Authorize production, same branch
    API->>DB: BEGIN, lock order, require status 3
    alt Not status 3
        API-->>SPA: 422
    else Valid
        API->>DB: Set status 0, clear operator, status log "Production reopened", COMMIT
        API-->>SPA: Order
        API->>R: OrderUpdated
    end
```

Fail and waste are atomic: a 422 for an unknown material or a quantity above the order's net usage leaves status, stock, and ledgers untouched. The net stock effect is `+net` for `none`, `0` for `full`, and `+(net - ruined)` for `partial`; `full` writes one `WastedMaterial` per net-used material. The fail response and the queue stay money-free.

### 6.4 Realtime Invalidation

```mermaid
sequenceDiagram
    autonumber
    participant Writer as Any API client
    participant API
    participant DB
    participant R as Reverb
    participant SPA

    Writer->>API: Successful non-GET mutation
    API->>DB: Commit transaction
    API->>R: OrderUpdated
    R-->>SPA: Private branch/owner channel event
    SPA->>API: Refetch affected queries
```

### 6.5 No-Material Production Start

```mermaid
sequenceDiagram
    autonumber
    actor P as Production
    participant SPA
    participant API
    participant Inventory
    participant DB
    participant R as Reverb

    P->>SPA: Start a queued order whose stored material is null
    SPA->>API: POST /api/v1/orders/{id}/start
    API->>DB: BEGIN, lock order, eager-load order.material and order.product, require status 0
    alt orders.material_id is null but the product requires material, or the material is soft-deleted
        API-->>SPA: 422 material "Bahan untuk pesanan ini tidak ditemukan."
    else Product allows no material
        API->>DB: Set status 1 and operator, write status log "Production started"
        Note over API,Inventory: No m2 area guard (no material unit), no stock deduction, no usage ledger
        API->>DB: Audit ORDER_START with material_usage=[]
        API->>DB: COMMIT
        API-->>SPA: Order with status 1
        API->>R: OrderUpdated
    end
```

No new permission or route is introduced: this is the existing start action with the C1 guard. The material and its unit come from the order snapshot (`orders.material_id`, eager-loaded as `order.material`), never from a pricing row. Fail, complete, and reopen use the existing paths; waste remains material-only, so a no-material order produces no waste row unless a material is supplied later.

### 6.6 Attribute Material Consumption And Reversal

```mermaid
sequenceDiagram
    autonumber
    actor P as Production
    participant SPA
    participant API
    participant Usage as ProductionMaterialUsage
    participant Inventory
    participant DB
    participant R as Reverb

    P->>SPA: Start a queued order saved with selected_attributes and attribute_quantities
    SPA->>API: POST /api/v1/orders/{id}/start
    API->>DB: BEGIN, lock order, require status 0
    API->>Usage: usageLines(order, branch)
    Usage->>DB: Load the order material with its yield; load selected attributes withTrashed() and their linked materials
    Usage->>Usage: Main material /= yield; each attribute line = usage * countFactor * stockMultiplier (legacy null usage: 1.0 fallback; explicit zero usage/override skipped); aggregate per (branch, material); sort by material id
    alt A linked material is soft-deleted, inactive, branch-inactive, or has no branch-stock row
        Usage-->>API: 422 attributes "Bahan atribut pada pesanan ini tidak tersedia."
        API-->>SPA: 422; status, stock, and ledgers unchanged
    else Every linked material is available
        Usage-->>API: Aggregated usage lines
        API->>DB: Set status 1, operator, status log
        loop Each aggregated line
            API->>Inventory: deductStockOnPrint(material, quantity, branch, order, actor)
            Inventory->>DB: Lock stock; usage ledger with the order reference
        end
        API->>DB: Audit ORDER_START with the aggregated material_usage entries, COMMIT
        API-->>SPA: Order status 1
        API->>R: OrderUpdated
    end

    P->>SPA: Mark the processing job failed with a note and a waste mode
    SPA->>API: POST /api/v1/orders/{id}/fail {note, waste_mode, optional waste_items}
    API->>DB: BEGIN, lock order, require status 1 and note 3-255
    API->>DB: Sum usage minus usage_reversal per material and branch, now including attribute lines
    loop Each material with positive net usage
        API->>Inventory: Apply usage_reversal for the net quantity
        Inventory->>DB: Lock stock, add net usage, usage_reversal ledger with the order reference
    end
    API->>DB: Apply waste_mode (full: net per net-used material; partial: validated submitted quantities; none: nothing)
    API->>DB: Set status 3, keep the operator, status log with the note, COMMIT
    API-->>SPA: Money-free Order status 3
    API->>R: OrderUpdated
    Note over P,API: Reopen (3 -> 0) clears the operator; the next start recomputes and deducts the same aggregated lines again.
```

The count map is set by the Designer (`Jumlah <name>` inputs for linked attributes) and persisted on the order, but no new production write permission is introduced. With a usage, `per_pcs`/`per_sheet` consume `usage * count * quantity`, `per_m2` consumes `usage * count * raw area * quantity`, and `flat` consumes `usage` once; a legacy null usage falls back to `1.0` with the same unit multiplier, and an explicit zero usage or override skips the line (no availability check and no ledger row). The 1 m² charge floor never applies to stock, and two attributes that share a material produce one ledger and one audit entry because the lines are aggregated before deduction.

## 7. Reporting And System

### 7.1 Dashboard And Periodic Reports

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant DB

    A->>SPA: Open dashboard/report with period and branch
    SPA->>API: GET /api/v1/dashboard or /api/v1/reports/{report}
    API->>Policy: Authorize dashboard/report
    Policy-->>API: Owner all branches, manager own branch
    API->>DB: Aggregate payments, invoice costs, waste, expenses
    API-->>SPA: Role-shaped totals, ledgers, margin
```

### 7.2 Export Report (PB-09, implemented)

```mermaid
sequenceDiagram
    autonumber
    actor A as Owner or Branch Manager
    participant SPA
    participant API
    participant Policy
    participant DB
    participant Exp as Excel/PDF Exporter

    A->>SPA: Choose report, period, branch (owner), format (xlsx|pdf)
    SPA->>API: GET /api/v1/reports/{type}/export?format=xlsx|pdf&filters
    API->>Policy: Authorize viewFinancialReports and branch scope
    API->>DB: Query summary and detail rows
    API->>DB: AuditLogger::record(EXPORT) before streaming
    API->>Exp: Build streaming XLSX (OpenSpout) or A4 PDF (Dompdf)
    API-->>SPA: Binary download with Content-Disposition filename
```

### 7.3 Audit Log Write And Read

```mermaid
sequenceDiagram
    autonumber
    participant Writer as Any API action
    participant API
    participant DB
    actor O as Owner
    participant SPA

    Writer->>API: Payment, order update, stock adjustment, or admin write
    API->>DB: BEGIN, business write + activity_log, COMMIT
    O->>SPA: Open audit trail
    SPA->>API: GET /api/v1/audit-logs?search&sort
    API->>DB: Query activity logs
    API-->>SPA: Paginated logs and detail
```

### 7.4 Manual Backup (PB-10, implemented)

```mermaid
sequenceDiagram
    autonumber
    actor O as Owner
    participant SPA
    participant API
    participant Policy
    participant DB
    participant Q as Queue
    participant W as Worker
    participant L as Local Disk
    participant R2 as R2/S3
    participant PG as pg_dump

    O->>SPA: Jalankan Backup
    SPA->>API: POST /api/v1/backups (no body)
    API->>Policy: Authorize create (owner)
    API->>DB: Any manual queued/running younger than 30 minutes?
    alt Recent manual run
        API-->>SPA: 409 Backup manual sedang berjalan.
    else No recent manual run
        API->>DB: Load backup_settings
        alt remote_enabled and not configured
            API-->>SPA: 422 Backup remote belum dikonfigurasi. (no row)
        else remote disabled
            API->>DB: Create backups row trigger=manual, destination=local, status=queued
        else remote enabled and configured
            API->>DB: Create backups row trigger=manual, destination=both, status=queued
        end
        API->>Q: Dispatch RunBackup(backup id)
        alt Dispatch throws
            API->>DB: Mark failed, meta cleanup targets, BACKUP audit
            API-->>SPA: 500 Backup gagal dimulai.
        else Dispatched
            API-->>SPA: 202 Backup dimulai. + BackupResource
        end
    end
    SPA->>API: GET /backups every 5 s while any active row is <= 2 min old
    W->>DB: Mark running, started_at, filename
    W->>PG: pg_dump --format=custom --compress=9 (PGPASSWORD in env)
    alt local or both
        PG-->>L: Write YYYY/MM/DD/pos_alja_*.dump
    end
    alt remote or both
        PG-->>W: Write temp dump (remote only) or reuse the local file
        W->>R2: Upload to <prefix>/YYYY/MM/DD/<file>.dump
        W->>W: Delete the temp dump
    end
    W->>L: Prune local GFS (newest overall, pinned exempt)
    W->>R2: Prune remote GFS (newest overall, pinned exempt)
    W->>DB: Final status success/partial/failed, size, paths, meta, finished_at
    W->>DB: One BACKUP audit row (manual actor)
```

### 7.5 Scheduled Local Backup (PB-10, implemented)

```mermaid
sequenceDiagram
    autonumber
    participant SCH as Scheduler
    participant CMD as backup:tick
    participant DB
    participant Q as Queue
    participant W as Worker
    participant L as Local Disk
    participant PG as pg_dump

    SCH->>CMD: Every minute, withoutOverlapping(5)
    CMD->>DB: Load backup_settings
    alt local disabled, before local_time, or last_local_date is today
        CMD-->>SCH: Skip
    else Due
        CMD->>DB: Create backups row trigger=scheduled, destination=local, status=queued
        CMD->>Q: Dispatch RunBackup
        opt Dispatch throws
            CMD->>DB: Mark failed + BACKUP audit (system actor)
        end
        CMD->>DB: Set last_local_date = today (also on dispatch failure)
    end
    W->>PG: pg_dump
    PG-->>L: Write local dump
    W->>L: Prune local GFS
    W->>DB: Final status + BACKUP audit (system actor)
```

### 7.6 Scheduled Remote Backup (PB-10, implemented)

```mermaid
sequenceDiagram
    autonumber
    participant SCH as Scheduler
    participant CMD as backup:tick
    participant DB
    participant Q as Queue
    participant W as Worker
    participant R2 as R2/S3
    participant PG as pg_dump

    SCH->>CMD: Every minute, withoutOverlapping(5)
    CMD->>DB: Load backup_settings
    alt remote disabled, before remote_time, or last_remote_date is today
        CMD-->>SCH: Skip
    else Due
        CMD->>DB: Create backups row trigger=scheduled, destination=remote, status=queued
        CMD->>Q: Dispatch RunBackup
        CMD->>DB: Set last_remote_date = today
    end
    W->>PG: pg_dump to storage/app/backup-tmp
    W->>R2: Upload YYYY/MM/DD/<file>.dump
    W->>W: Delete the temp dump
    alt Upload or dump fails
        W->>DB: status=failed, error
    else Upload succeeds
        W->>R2: Prune remote GFS
        W->>DB: status=success
    end
    W->>DB: BACKUP audit (system actor)
```

### 7.7 Backup Download (PB-10, implemented)

```mermaid
sequenceDiagram
    autonumber
    actor O as Owner
    participant SPA
    participant API
    participant Policy
    participant DB
    participant L as Local Disk
    participant R2 as R2/S3

    O->>SPA: Unduh
    SPA->>API: GET /api/v1/backups/{id}/download
    API->>Policy: Authorize download (owner)
    API->>DB: Load backup row
    alt local_path set and file exists
        API->>L: Resolve local file
    else remote_path set and file exists
        API->>R2: Resolve remote file
    else Neither file exists
        API-->>SPA: 410 Berkas backup tidak ditemukan.
    end
    API->>DB: DOWNLOAD audit (backup id, filename, source) before streaming
    API-->>SPA: Streamed file named filename
```

### 7.8 Backup Pin And Unpin (PB-10, implemented)

```mermaid
sequenceDiagram
    autonumber
    actor O as Owner
    participant SPA
    participant API
    participant DB

    O->>SPA: Sematkan or Lepas
    SPA->>API: PATCH /api/v1/backups/{id}/pin {pinned}
    API->>DB: Authorize update (owner), validate pinned boolean
    API->>DB: BEGIN, lock backup row
    API->>DB: Snapshot is_pinned before, save new value
    API->>DB: PIN or UNPIN audit with before/after, COMMIT
    API-->>SPA: 200 backup
    Note over DB: Pinned filenames are exempt from the next retention run; the file still counts toward usage.
```

### 7.9 Backup Settings (PB-10, implemented)

```mermaid
sequenceDiagram
    autonumber
    actor O as Owner
    participant SPA
    participant API
    participant Policy
    participant DB

    O->>SPA: Open /owner/backups
    SPA->>API: GET /api/v1/backup-settings
    API->>Policy: Authorize view (owner)
    API->>DB: BackupSetting::current() (create defaults on first access)
    API-->>SPA: settings + usage/quota/remote_configured/pinned_count

    O->>SPA: Change enable flags, times, retention and save
    SPA->>API: PUT /api/v1/backup-settings (all 12 fields)
    API->>Policy: Authorize update (owner)
    API->>API: Validate H:i times and 7-90 / 4-52 / 6-24 / 1-10 windows
    alt Invalid
        API-->>SPA: 422
    else Valid
        API->>DB: BEGIN, lock the singleton row
        API->>DB: Snapshot before, update, UPDATE audit with before/after, COMMIT
        API-->>SPA: 200 settings
    end
    Note over DB: backup:tick reads the row on its next minute, so no scheduler restart is needed.
```

## 8. Authorization Rules

Every request shown above:

1. Requires an authenticated session except login.
2. Is scoped to the actor's branch unless the actor is the owner.
3. Returns 403 for another branch and 422 for invalid business input.
4. Omits price, cost, profit, discount, receivable, and payment fields from production responses.
5. Denies the 80 mm receipt to production because it contains money; the money-free production ticket is available to every authenticated role.
6. Uses private Reverb channels for branch events; the owner channel is separate.
7. Runs multi-table mutations inside one database transaction with `lockForUpdate()` on invoices, orders, and stock rows.
8. Follows `docs/requirements/access-matrix.md` for design status, design claim/release, design queue, priority, cancellation, follow-up, expenses, and own-branch settings: only a designer claims (own branch, status `0` or `1`), only owner/manager release (any status), every designer status move requires the claimant, owner/manager overrides never transfer the claim, and `GET/PUT /branch-settings` is manager-only on the actor's own branch (owner uses Branch CRUD). Designer and production are denied expense writes, a cashier creates in their own branch with `payment_method = Cash`, a manager creates and voids in their own branch, and the owner creates and voids in any branch.
9. Follows the Batch 3 access rules: suppliers, purchases/payments/void/returns, stock transfers, stock opnames, stock ledgers, and inventory valuation are Owner any/all-branch and Manager own-branch only; Cashier, Designer, Production, and branchless Managers get 403. Stock transfer receipt requires the destination branch and cancellation requires the source branch for a Manager; stock opnames allow a Manager to finalize/cancel own-branch drafts. Export requests apply `BranchFilter` so non-owner `all` or foreign branches are 403 and malformed/unknown branches are 422.
10. Batch 3 locks `material_branch_stock` rows in ascending `material_id` order through `InventoryService::lockStockRows()` for purchases, voids, returns, transfer creation/receipt/cancellation, and opname finalization; purchase payments lock the purchase row. `DocumentNumber::next()` remains a read-then-insert sequence and can race on the unique transfer/opname number under concurrency.
