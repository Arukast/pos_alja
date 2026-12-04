# Functional Requirements (Target Specification)

- **System:** Print Shop POS (Alja Digital Printing)
- **Source of truth:** Capstone proposal FR1–FR26, revised by Sprint Review 1 on 2026-11-24. The proposal mapping is retained; changes are recorded in `docs/requirements/sprint-review-1.md`.
- **Document type:** Target requirements. Implementation progress is tracked in `docs/requirements/implementation-gaps.md`.
- **Role mapping:** Pemilik = `owner`, Branch Manager = `manager`, Kasir = `cashier`, Designer = `designer`, Produksi = `production`.

## Summary

Sprint Review 1 Sales acceptance, superseded in part by the customer-management change (2026-11-27): Pesanan Baru is search-first and customers are managed on one shared `/customers` page (owner/manager/designer write, cashier read-only). A customer carries one or more institution labels and the chosen label is snapshotted on the invoice; institution is required while phone, email, and address remain optional. Designer item configuration follows Product -> Material -> Finishing -> Display. Cashiers record operational expenses in any category with `payment_method = Cash`; the money-free production ticket and the 80 mm payment receipt are the print outputs, and the A4 PDF format belongs to report export (FR24).

| ID | Module | Roles |
| :--- | :--- | :--- |
| FR1 | Autentikasi | All |
| FR2 | Autentikasi | Owner, Branch Manager |
| FR3 | Autentikasi | All |
| FR4 | Pengguna | Owner, Branch Manager |
| FR5 | Hak Akses | All |
| FR6 | Produk | Owner (all branches), Branch Manager (own branch: create/edit products, material branch money, attributes) |
| FR7 | Produk | Designer, Kasir |
| FR8 | Pesanan | Designer; Owner, Manager, Cashier (customer management) |
| FR9 | Pesanan | Designer |
| FR10 | Pesanan | Designer |
| FR11 | Pembayaran | Kasir |
| FR12 | Pembayaran | Kasir |
| FR13 | Pembayaran | Kasir, Owner, Branch Manager, Designer |
| FR14 | Pengeluaran | Owner, Branch Manager, Kasir |
| FR15 | Inventaris | Owner, Branch Manager |
| FR16 | Inventaris | Produksi |
| FR17 | Inventaris | Owner, Branch Manager, Produksi |
| FR18 | Inventaris | Owner, Branch Manager |
| FR19 | Produksi | All |
| FR20 | Produksi | Produksi |
| FR21 | Produksi | Kasir |
| FR22 | Laporan | Owner, Branch Manager |
| FR23 | Laporan | Owner, Branch Manager |
| FR24 | Laporan | Owner, Branch Manager |
| FR25 | Sistem | All (view: Owner) |
| FR26 | Sistem | Owner, system scheduler |
| FR27 | Pesanan | Owner, Branch Manager |
| FR28 | Pesanan | Owner, Branch Manager |

---

## 1. Authentication and User Management

### FR1 Login
- **Requirement:** A user SHALL log in with `username` and `password`, with an optional remember-me flag.
- **Acceptance criteria:**
  - Valid credentials create an authenticated session; invalid credentials return a generic error.
  - Login rejects an inactive user and a non-owner user whose assigned branch is inactive, trashed, or missing, all through the generic `auth.failed` response.
  - Owners skip the branch check. A non-owner with no branch keeps the current behavior: login is allowed and branch-scoped actions keep their documented denial or empty results.
  - Login is rate limited to 5 attempts per username and IP.
  - After login, `/dashboard` renders the dashboard for the user's role.
- **Traceability:** NFR5, PB-08.

### FR2 Add user
- **Requirement:** Owner and Branch Manager SHALL create user accounts. A manager SHALL only create cashier, designer, or production users in their own branch.
- **Acceptance criteria:**
  - Fields: name, username, email, phone, address, role, branch, password.
  - Username is unique; password is hashed.
  - A manager cannot create an owner or another manager, and cannot assign another branch.
  - Activity is written to the audit log and `OrderUpdated` is dispatched.
- **Traceability:** NFR5, PB-08.

### FR3 Logout and change own password
- **Requirement:** Every authenticated user SHALL log out and change their own password.
- **Acceptance criteria:**
  - Logout invalidates the session and regenerates the CSRF token.
  - Password change requires the current password and a confirmed new password.
- **Traceability:** NFR5, PB-08.

### FR4 Update user, role, and deactivate account
- **Requirement:** Owner and Branch Manager SHALL update user data, assign roles, and activate or deactivate accounts. A manager SHALL only manage branch staff.
- **Acceptance criteria:**
  - Only an owner can manage owner accounts; Owner may manage all users.
  - Manager may manage cashier, designer, and production users in their own branch only.
  - Deactivation sets `users.is_active = false` and keeps the row; an owner can reactivate the account. Deactivation blocks new logins and takes effect on the user's next authenticated `/api/v1` request.
  - A manager may toggle own-branch staff status but cannot delete or restore users. Soft delete and restore remain owner-only administrative APIs with no normal UI.
  - The last active owner (`role = owner`, `is_active = true`, not trashed) cannot be deactivated, deleted, or demoted: profile deactivation, `DELETE /users/{user}`, and demotion through `PUT /users/{user}` return 422 with `Pemilik aktif terakhir tidak dapat dinonaktifkan, dihapus, atau diturunkan perannya.` The status route cannot emit that guard message: a sole owner toggling themselves hits the self-toggle rule, and any other target implies a second active owner.
  - A user cannot deactivate their own account through the user management status route. Profile deactivation remains available with the current password.
  - Status changes are audited with before/after `is_active`. Password is optional on update; audit payloads exclude it.
- **Traceability:** NFR5, PB-08.

### FR5 Role-based access control
- **Requirement:** The system SHALL restrict menus, data, and actions by role and branch.
- **Acceptance criteria:**
  - Five roles are enforced: owner, manager, cashier, designer, production.
  - Branch-bound users cannot read or mutate another branch's data.
  - Unauthorized actions return HTTP 403.
  - Production users do not see price, cost, or profit amounts.
  - The role and branch scope are derived server-side, never from a client-writable field.
- **Traceability:** NFR5, NFR9, PB-08.

---

## 2. Products

### FR6 Manage products, categories, materials, and prices
- **Requirement:** Owner SHALL manage products, product categories, materials, attribute types, attributes, and global product quantity tiers (now configured inline on the product form) in any branch and SHALL copy products, attributes, and materials to another branch. Branch Manager SHALL create and edit products in their own branch (including inline quantity tiers), read products of that branch through the `Lihat` modal, read categories, attribute types, and quantity tiers, manage own-branch attributes, write own-branch material price/cost overrides, create materials, and manage branch stock. Product delete/restore, all copy actions, category writes, and global material writes stay Owner-only.
- **Acceptance criteria:**
  - Product CRUD includes name, category, `selling_unit` (one of the seven SATUAN values `m2`, `pcs`, `lembar`, `roll`, `kg`, `liter`, `batang`; default `pcs`), compatible material mapping (`material_ids[]`), and active status. Only `m2` selects area (`width * length`) pricing; every other value uses per-unit pricing. It also includes `requires_material` and `uses_attributes` (both boolean, default true) and the `attribute_type_ids[]`/`attribute_ids[]` mappings synced to `attribute_type_product`/`attribute_product`. An empty mapping means all active types/attributes; `uses_attributes = false` disables attributes while preserving the mappings. These writes are Owner-only for any branch or Manager for their own branch; product delete and restore remain Owner-only. `branch_id` is required on owner create and is forced to the manager's branch on both create and update; a manager targeting another product branch or sending another `branch_id` gets 403. The Manager product page edits own-branch products and shows `Semua bahan`, `Semua tipe`, `Semua atribut` or comma-separated names from the resource's display-only name arrays. The product table shows `Tanpa bahan` when `requires_material = false` and `Tanpa tipe` / `Tanpa atribut` when `uses_attributes = false`; otherwise it shows the current names or `Semua bahan` / `Semua tipe` / `Semua atribut` for an empty mapping. Product create and update also accept an optional `tiers[]` array of `{min_qty, discount_percent}` rows (with `id` allowed on update) written atomically with the product; zero tiers is valid. On `PUT /products/{id}` an absent `tiers` key or `tiers: []` clears every tier row, so a client that wants to preserve tiers must send the full array. In the product modal, switching `Perlu bahan` or `Gunakan atribut` off hides the `Bahan yang Kompatibel`, `Tipe Atribut yang Kompatibel`, and `Atribut yang Kompatibel` boxes without erasing their stored IDs from form values or the submitted payload. The standalone `Tier Jumlah` pages are removed; `/owner/quantity-tiers`, `/manager/quantity-tiers`, and `/manager/pricing` redirect to the respective products pages, while the tier REST endpoints remain available to Owner (write) and Manager (read).
  - Product create and update also accept optional `price` and `cost`, each validated `sometimes|numeric|min:0` and stored as a `decimal(12,2)` money column defaulting to `0.00`. Both are additive to the derived material/attribute price and cost, never a replacement, and neither requires the other; a material product with a filled base cost still reprices from the full chain. Products are branch-scoped (`products.branch_id`), so each branch carries its own product row with its own base price/cost and Owner may copy a product to another branch; separate per-branch override columns on one product row are not introduced. Material money is similarly resolved per branch: `material_branch_stock.price`/`cost` override the global `materials.price`/`cost` when present, with a null field falling back to the global value. `ProductResource` exposes `price` to Owner, Manager, Cashier, and Designer, and `cost` only to Owner and Manager; Production receives neither. The product form always shows both fields with a default of `0.00` plus a non-blocking hint `Biaya dasar lebih besar dari harga dasar — cek kembali` when base cost exceeds base price and cost is greater than zero; the hint never blocks saving and never implies a final profit check. Product create/restore and update audit snapshots include both fields.
  - Category CRUD includes name, description, active status, and the derived product count; categories are never deleted, so `is_active` is the retire mechanism. Legacy `calculation_archetype` and `allowed_attribute_types` remain dead columns but are removed from the category form and API. Quantity discount tiers are removed. `2026_12_04_000006_normalize_product_categories.php` renames a legacy `NOTA` category to `Nota`, merges it into an existing `Nota` row (repointing products and materials, keeping any existing description), and fills a description for each of the eleven seeded categories only when the field is empty; the rename/merge is irreversible and its `down()` is a no-op, so owner-written descriptions are never overwritten.
  - Products use the same retire mechanism (`is_active`). An active product may still be created or edited under an inactive category (no 422 guard); it stays hidden from the designer option list until the category is active again.
  - The designer `/quotes/options` list follows catalog visibility: active categories only, active products in an active or null category, globally active materials in an active category with an active branch-stock row, and active attributes unless `include_inactive_attributes=1`. The response omits `products_count`; product categories report `is_active`, while material categories remain `{id,name}`. Attribute objects omit `cost` for every non-owner/manager actor (cashier and production too), though only designers can reach quote options; Owner and Manager attribute lists keep it.
  - Material master includes name, category, unit, type, dimensions, base cost, and base price. The allowed units are exactly `m2`, `pcs`, `lembar`, `roll`, `kg`, `liter`, and `batang`; `m2` displays as `m²`. Create requires `unit`; update accepts it optionally. The column defaults to `pcs`. A fresh raw-material purchase also writes each line's positive `unit_cost` into the purchasing branch's `material_branch_stock.cost` override; global `materials.cost` is unchanged and remains the fallback (see FR15).
  - Materials have a global `is_active` flag (default true), and `material_branch_stock.is_active` (default true) marks availability in a branch. The Owner toggles the global flag; Owner any branch and Manager own branch toggle branch availability. Neither toggle writes a `stock_ledgers` row or changes `current_stock`. The materials screen has no Hapus; the Owner-only delete/restore API remains recovery-only. `available_total` and the manager `Bahan Aktif` count include only globally active materials; a resolved named branch additionally requires an active branch-stock row there, while an owner request with `branch_id=all` or omitted counts globally active materials only. Switching a material globally inactive or branch-unavailable requires an in-app confirm explaining that new orders cannot use it until it is reactivated; activation is immediate, and stock and ledger effects are unchanged.
  - Saving `is_active: false` for categories, attributes (including attribute types), and products requires an in-app confirm before the write; validation and payloads are unchanged, and activation plus non-deactivating saves stay immediate.
  - Existing materials are backfilled by `MaterialUnit::backfill()`. The first match wins: material name keywords (`banner`, `vinyl`, `flexi`, `backdrop`, `spandex`, `spanduk` -> `m2`; `kertas`, `paper`, `hvs`, `art paper`, `sticker`, `stiker` -> `lembar`; `tinta`, `ink`, `solvent`, `pelarut` -> `liter`), then the same keyword sets against the category name, then a `surface_area` category archetype -> `m2`, otherwise `pcs`. A null or legacy value reads as `pcs`.
  - Attribute types and attributes are master data. `attribute_types` stores `name` (unique, max 100), an immutable `slug` (unique, max 100, generated from the name), `sort_order`, `is_active`, and timestamps; Owner has type CRUD and Manager reads the list, and there is no delete (deactivate instead). The migration seeds `finishing`, `cut` (`Potong`), and `display` and backfills every other non-empty legacy `attributes.type` with its exact slug and a headline name. Attributes store `type` as the immutable `attribute_types.slug` with no foreign key; requests validate `exists:attribute_types,slug` and max 100. Creating an attribute requires an active type; updating keeps the current type even when it is inactive, and a changed type must be active. `AttributeResource` adds `type_name`. Cut is first-class, so legacy cut rows are editable. Types are not limited to finishing and display.
  - An attribute may be linked to one material through nullable `attributes.material_id`. Owner and Branch Manager write the link; a `material_id` key on any other role's attribute request returns 403, an unknown UUID returns 422 on `material_id`, and `material_id: null` clears the link. `AttributeResource` exposes `material_id` to every role that reads attributes (Designer included, still without `cost`). The link drives production stock consumption and adds only the linked material's `cost` (never its `price`) to the attribute cost through `material_usage_per_unit`: `linked material.cost * usage * countFactor * attributeMultiplier`. A missing or soft-deleted linked material adds nothing to pricing, while production still returns 422 for it. The column is indexed; the link has no separate delete endpoint. The Owner `/owner/attributes` and Manager `/manager/finishing` attribute forms expose a `Bahan` select sourced from `api.materials()` with a `Tanpa bahan` empty option, and the list shows the linked material name or `Tanpa bahan`; both create and update send `material_id`, with an empty selection sent as `null`. On `PUT /attributes/{id}`, an omitted `material_id` preserves the existing link while an explicit `null` clears it.
  - The price source is computed, never selected from a matrix. Per line, `productMaterialSell = (products.price + materials.price / yield) * charge_multiplier` and `productMaterialCost = (products.cost + materials.cost / yield) * charge_multiplier`, where `yield = material_product.yield_quantity` (default `1`, must be `> 0`, applies only to the order's main material); `charge_multiplier = max(area * quantity, 1)` for `selling_unit = m2` where reported `area = width * length`, and `charge_multiplier = quantity` for every other unit. Each selected attribute charges `attribute.price * count_factor * attribute_multiplier` and costs `attribute.cost * count_factor * attribute_multiplier`, plus `linked material.cost * effective_usage * count_factor * attribute_multiplier` when the attribute has a usage; a linked material's `price` is never added to sell. `count_factor` is `1` for `flat` and the attribute count otherwise; `attribute_multiplier` is `1` for `flat`, `max(area * quantity, 1)` for `per_m2`, and `quantity` for `per_pcs`/`per_sheet`. A Reseller line applies the branch reseller percent to the gross sell (product material plus attributes), then the highest eligible global product quantity tier (`min_qty <= quantity`) applies as `subtotal * (1 - tier_percent/100)`. Cost mirrors the chain without commercial discounts, so `profit = subtotal - cost`; `discount_amount` is the undiscounted gross minus the final subtotal; `design_fee` is added once per line after both discounts (FR8). `products.price`/`cost` default to `0.00`; both they and `attributes.price`/`cost` are additive, and cost is never discounted. Reported `area` stays geometric and production stock stays raw `area * quantity / yield`, so the 1 m² floor is charge-only. For a quote or invoice line the material `price`/`cost` is first resolved in that line's branch (`material_branch_stock.price`/`cost`, falling back to the global master when the field is null or no stock row exists); a deactivated branch-stock row still supplies its override money. Products are resolved by `branch_id` in the same branch. All money is recomputed server-side and transported as two-decimal strings through `App\Support\Decimal`.
  - `selected_attributes` is the only attribute selection; legacy `finishing_id`/`cut_id`/`display_id` keys are gone. A selected inactive attribute is accepted only for an unchanged invoice line already using it.
  - Attributes are branch-scoped, with no global rows. `attributes.branch_id` is NOT NULL after `2026_12_04_000005_require_attribute_branch_and_add_catalog_unique_indexes.php`; an Owner create requires `branch_id` (422 when missing), a Manager create is forced to the manager's branch and an explicit other branch returns 403, and `branch_id` is not accepted on update. `2026_12_04_000004_backfill_and_dedupe_attributes.php` copies each legacy global attribute into every branch that used it (linked products, or invoices/orders in that branch), rewires `attribute_product` pivots and the `orders.selected_attributes`/`attribute_quantities` JSON, merges same-`(branch_id, name)` duplicates into the oldest active row while logging disagreeing protected fields, and deletes the globals; it is irreversible, idempotent, and uses portable query-builder statements only.
  - Duplicate catalog names are rejected per branch by the partial unique indexes `attributes_branch_id_name_unique` and `products_branch_id_name_unique` (`WHERE deleted_at IS NULL`) plus the create/update/copy pre-checks and `CatalogNameConflict`. A duplicate returns 422 `name` (`Atribut dengan nama ini sudah ada di cabang.` / `Produk dengan nama ini sudah ada di cabang.`) or `branch_id` for a copy; a soft-deleted row does not reserve the name, so a name can be reused after a soft delete. `2026_12_04_000005` fails fast with the `(branch_id, name)` pairs when active duplicate product names exist, so products must be merged manually before migrating.
  - `attributes.pricing_unit` is one of `per_pcs`, `per_m2`, `per_sheet`, or `flat` (default `per_pcs`), and nullable `attributes.material_usage_per_unit` (`decimal(12,4)`) is the linked-material usage per pricing unit. `attribute_product.pricing_unit` and `attribute_product.material_usage_per_unit` are nullable per-product overrides that win over the attribute values; `ProductResource.compatible_attributes` exposes the effective `pricing_unit` to every reader and the raw overrides only to Owner/Manager. The migration backfills the seeded attributes (lamination `per_m2`; eyelets, stands, `Lipat`, and `Selongsong` `per_pcs`; cutting `per_sheet`) and otherwise infers `per_m2` only when every linked product's `selling_unit` is `m2`, logging the inference. No seeded attribute uses `flat`.
  - `material_product.yield_quantity` (`decimal(12,4)`, default `1.0000`) is how many product units one material unit yields: it divides the line material's price and cost (`material.price / yield`, `material.cost / yield`) and scales production consumption of the order's main material. Positive yields are validated on product writes, and `1` is the defensive fallback (`AttributeQuantities::safeYield()`). The seeder sets `2.0000` for `Brosur A5 Full Colour` and `Flyer A5` on `Art Paper 150g A4`, so 100 A5 pieces consume 50 A4 sheets. `ProductResource` returns each compatible material's `yield_quantity` (`4` decimals) and, for Owner/Manager only, the `material_yields` and `attribute_overrides` arrays used by the product form.
  - Product writes accept `material_yields[]` (`material_id` in `material_ids`, `yield_quantity` numeric `> 0` and `<= 100000`) and `attribute_overrides[]` (`attribute_id` in `attribute_ids`, nullable `pricing_unit`, nullable `material_usage_per_unit`), synced with the pivots in the product transaction; a yield omitted for a mapped material is written as `1.0000`. Seeded yields and overrides are preserved by product copy, which remaps compatible attribute IDs to the target branch by name and returns 422 listing the missing names when any are absent. `CopyProduct` rejects a duplicate target name.
  - Invoice creation reads the customer type from the customer record; quotes default to `Reguler` and accept a `customer_type` request value. `branches.reseller_discount_percent` (falling back to `branches.settings.reseller_discount_percent`) applies to Reseller lines and is snapshotted on each order together with the tier percent that was used.
  - `branches.reseller_discount_percent` (`0–100`, default `0`) is the reseller-discount source, mirrored into `branches.settings.reseller_discount_percent` by `BranchService` and editable on `/owner/branches`. `Branch::getResellerDiscountPercent()` falls back to `settings` for legacy rows. The invoice branch's value applies.
  - Machine masters and machine selection are removed; the `machines`, `machine_pricing`, `pricing`, and `attribute_pricing` tables are dropped, along with the `/pricing` endpoints and the `orders.pricing_id` column. Dropped rows are unrecoverable; deployment requires a verified backup. **B4 reversal:** branch-level pricing was deliberately not restored to the dropped tables. Branch pricing is reintroduced through `products.branch_id` and per-branch `material_branch_stock.price`/`cost` overrides with global fallback (see `docs/requirements/implementation-gaps.md`).
  - Global product quantity tiers carry `min_qty` (`1..100000`, distinct within a payload) and `discount_percent` (`0..100`, a two-decimal string), are unique per `(product_id, min_qty)`, and are Owner-write / Manager-read. They have no branch dimension. `tiers[]` is validated in the product FormRequests, written inside the product transaction, and read back through `ProductResource` for Owner, Manager, and Designer only; Cashier and Production receive no `tiers` key. Product create and update audit snapshots include the ordered tier rows.
  - Category changes, product delete/restore, and every product/attribute/material copy action are Owner-only; product create/update is Owner in any branch or Manager in their own branch. Product create/update/delete/restore and copy, category create/update, material create/update/delete/restore/stock, the material global active toggle, the material branch-price write, and stock adjustment writes are recorded in the audit log, while attribute, attribute-type, minimum-stock, and material branch-availability writes remain unaudited. Tier changes made through the product form are captured in the product audit snapshot (`before`/`after` include `tiers`); standalone tier REST writes remain unaudited. Managers manage own-branch attributes and read quantity tiers; attributes are branch-scoped and cannot be moved to another branch after creation, and the attribute delete endpoint is removed. Branch stock changes are branch-scoped.
  - The category, attribute, and attribute-type master lists sort server-side through `sort` and `direction`. `GET /categories` accepts `name`, `description`, and `is_active`; `GET /attribute-types` accepts `name`, `slug`, `sort_order`, and `is_active`; `GET /attributes` accepts `name`, `price`, `cost`, and `is_active`. Only those persisted columns are offered as clickable headers: `Nama`, `Deskripsi`, and `Status` on categories; `Nama`, `Harga`, `Biaya`, and `Status` on attributes; `Nama`, `Slug`, `Urutan`, and `Status` on attribute types. Computed `Produk` on categories and the `Cabang`, `Bahan`, and `Tipe` columns stay plain. A bare `sort` means ascending, `direction` alone is ignored, and an unknown `sort` or an invalid `direction` returns 422 keyed `sort` or `direction`. Every custom sort appends an `id` tiebreaker. Without `sort`, the order is unchanged: `name` ascending for categories and attributes, and `sort_order` then `name` for attribute types. Access stays Owner/Manager only and no response field, role permission, or money visibility changes.
- **Traceability:** NFR1, NFR7, PB-01.

### FR7 Search, filter, and paginate products
- **Requirement:** Designer and Cashier SHALL search, filter, and browse products with pagination.
- **Acceptance criteria:**
  - Search by name and category; filter by category and active status.
  - Server-side pagination at 20 rows per page by default with numbered pages and previous/next navigation. An explicit `per_page` is honored only on `/products` (1–100) and `/backups` (1–50); values outside those ranges return 422, while endpoints without `per_page` ignore the parameter.
  - Every paginated list endpoint accepts `sort` and `direction` (`asc`/`desc`) from an endpoint-specific allow-list. An unknown `sort` or an invalid `direction` supplied with `sort` returns 422; `direction` without `sort` is ignored and the default order applies. A bare `sort` means ascending, and a valid custom sort adds a deterministic `id` tiebreaker. Branch scope and role visibility are unchanged.
  - No role can sort by a field whose values it cannot see. Hidden invoice payment columns are not sortable at all, and cost/profit fields are not sortable by roles that cannot read them.
  - Numbered pagination shows the first page, a window around the current page, the last page, previous/next arrows, and a clickable ellipsis that opens a page-number jump clamped to `1..last_page`. The Indonesian row summary is kept on every list except the cashier payments page, which filters paid rows client-side; audit-log dropdowns are replaced by sortable headers.
  - Results load within the NFR1 target.
  - Selecting a product feeds the order calculator or checkout.
- **Traceability:** NFR1, PB-01.

---

## 3. Orders

### FR8 Create order
- **Requirement:** Designer SHALL record a new order with customer, items, specifications, quantity, and target completion date; Owner, Branch Manager, and Designer SHALL manage customer masters on one shared screen; Cashier SHALL view customer masters read-only.
- **Acceptance criteria:**
  - Pesanan Baru is search-first: the customer query stays disabled until a non-empty name/phone fragment is typed, and an empty search shows `Cari pelanggan untuk memilih.` with no customer rows. Customer editing happens on the shared `/customers` page; no separate designer create page exists. `Tambah Pelanggan` and the empty-search `Buat pelanggan baru` action open `CustomerCreateModal`, which posts to `POST /customers` in place. On success the new customer is selected on the order form, the draft cart, item, deadline, and source stay intact, and there is no navigation away from the new-order page.
  - On customer create, the shared page issues up to two list requests (`search` with the entered name and, when the phone is non-empty, with the phone), de-duplicates the returned rows by id, and asks for confirmation with `Pelanggan dengan nama atau telepon ini sudah ada. Tetap simpan sebagai pelanggan baru?` when a name matches case-insensitively or a phone matches exactly. Declining aborts the save; confirming proceeds. A failed lookup never blocks saving, only the first 20 rows of each search are inspected, and no trim or locale normalization is applied to either comparison.
  - The shared `/customers` page is paginated and guarded for owner, manager, designer, and cashier. Owner, Manager, and Designer can create and edit customers; Cashier sees a read-only list with no create or edit controls; Production is denied the page and the endpoints.
  - Customer master requires `name` and at least one institution label; phone, email, and address are optional. `PUT /customers/{customer}` is full replacement: every field is overwritten from the request, omitted optional fields are cleared to null, and an omitted `type` resets to `Reguler`.
  - Institution labels are exactly `Masyarakat/Retail`, `Sekolah`, `Universitas`, `Pemerintahan`, `Bisnis/Perusahaan`, and `Organisasi/Yayasan` (in that order). A customer may hold several labels; the first after normalization is mirrored into the legacy singular `institution` field.
  - The order picker shows the chosen customer's labels under `Institusi pesanan`. Invoice creation validates the requested label against that customer's labels (422 on `institution` when it is not a member), defaults to the customer's first label when omitted, and stores a snapshot that later customer edits do not change.
  - Each item stores its own `product_id`, nullable `material_id`, `customer_type`, `reseller_discount_percent`, `quantity_discount_percent`, and `discount_amount` snapshot alongside quantity, area, `unit_price`, `subtotal`, `cost`, `profit`, and file reference. Attribute selections are dynamic across all active types, persisted in `orders.selected_attributes`, and limited to one attribute per type; there is no fixed cap and no `order_attributes` price/cost snapshot. Lines created before the redesign keep their money snapshots but render null product/material names. The nota item line is product-first (product, material, dimensions, and server-resolved `attribute_names` in selection order); no `design_by` field, attribute snapshot table, or client-supplied name is introduced.
  - Item entry follows Product -> Material -> Atribut; machine selection is gone. When a product defines compatible materials (`material_product`), the Designer material selector filters to those mapped materials (falling back to all branch materials when no mapping exists). The option lists hide inactive categories and the products/materials they contain; material options also require the global active flag and an active branch-stock row. The new-order page offers one select per active type in `sort_order`, not a fixed finishing/display pair. The designer edit page requests `include_inactive_attributes=1` with its own query key, so a saved inactive attribute and its inactive type stay selected and removable without being offered for new rows.
  - The designer new-order page offers a client-side `Kategori Produk` select sourced from `/quotes/options`; it filters the product picker locally and is never sent to `/quotes` or `/invoices`. Switching to a category that hides the currently selected product clears the product, material, and attribute selections and invalidates the quote, so the server recomputes any later preview. The `Bahan` and per-type attribute selects stay disabled while `Produk` is empty, with `Pilih produk terlebih dahulu.` shown on `Bahan`; they unlock once a product is chosen.
  - The designer new-order and edit forms filter attribute types and attributes by the product's `attribute_type_ids`/`attribute_ids`, reset incompatible material and attribute selections when the product changes, and send a null `material_id` when the product has `requires_material = false`. A null-material quote skips the material availability check but still requires an active product and a positive quantity; a material-required product without a material returns 422 on `material_id`. A product with `uses_attributes = false` hides the attribute selects, and new lines carrying `selected_attributes[]` are rejected with 422 under `selected_attributes`.
  - New quote and invoice lines require a globally active material with an active branch-stock row. An inactive, branch-inactive, soft-deleted, or missing-stock material returns 422 on `material_id` (quote) or `items.{index}.material_id` (invoice), including manual-price lines. A product whose `branch_id` differs from the invoice branch returns 422 on `items.{index}.product_id` with `Produk tidak tersedia di cabang ini.` on both create and edit.
  - Quote and invoice lines use the authoritative formula from FR6: the product's base `price`/`cost` (default `0.00`) add to the selected material divided by its yield and to each selected attribute's price/cost (plus a linked material's usage-based cost) before the reseller discount, the charge multiplier (`max(area * quantity, 1)` for `m2`, minimum 1 m², otherwise `quantity`), and the highest eligible quantity tier; `design_fee` is added after those discounts; cost is never discounted. The six per-line snapshots and the `/quotes` and `/invoices` response shapes are unchanged, and no client-supplied price is trusted.
  - Manual-price lines (`is_manual_price`) are an explicit override: `CreateInvoice` keeps the submitted `unit_price`/`cost` and skips the server pricing chain, including the 1 m² floor; the floor applies only to server-computed lines. `UpdateInvoiceItems` rejects an edit of any invoice containing a manual-price line (409 `Invoice dengan harga manual tidak dapat diubah.`).
  - Attribute types and attributes are masters with their own `price`/`cost`; the quote/invoice API accepts `selected_attributes[]`, rejects more than one attribute of a type, and stores the selection on the order.
  - Each selected attribute may carry a count in `attribute_quantities`, a map keyed by the selected attribute UUID with an integer value from 1 to 1000 (default `1` when the key is absent). The count scales the attribute's `price`/`cost` by `countFactor` and a linked material's cost by the same factor; `flat` ignores the count, and an attribute without a usage contributes no material cost. Keys are lowercased before validation. A non-UUID key, a count for an attribute not in that line's `selected_attributes`, a numeric string, or a value outside 1..1000 returns 422 under `attribute_quantities` (under `items.{index}.attribute_quantities` on invoice writes, with the offending value at `items.{index}.attribute_quantities.{attribute_id}`). The designer new-order form renders a `Jumlah <name>` number input (min 1, max 1000, default 1) only for attributes linked to a material, coerces the string value to a bounded integer, and sends the map in both `/quotes` and every invoice item. The count map is persisted on `orders.attribute_quantities` and returned by `OrderResource`. The count is per unit (per banner), not per printed square meter: it scales the attribute charge, while production stock uses the attribute's `material_usage_per_unit` (FR16). An `m2` attribute therefore charges per-hole price x count x chargeable area (`max(area x quantity, 1)`, minimum 1 m²), while production deducts raw geometric `area x quantity` scaled by the usage; when no usage is set, an attribute-linked material falls back to `count x line quantity`; this price/stock asymmetry is intentional.
  - For area calculations, width and length are separate inputs; reported area is computed server-side as `width * length` and is never raised by the minimum charge. Only the chargeable multiplier for `m2` uses `max(area * quantity, 1)` (minimum 1 m²); production stock continues to consume raw `area * quantity / yield`.
  - Each item accepts `design_mode` (`design_service` or `file_ready`) and `design_fee` (numeric `0..999999999.99`). An omitted `design_mode` defaults to `design_service` when the product has `requires_design = true`, otherwise `file_ready`. `design_fee` is added once per line to `subtotal` after the reseller and quantity-tier discounts, is never multiplied by quantity, and is forced to `0.00` for a `file_ready` line. A `design_service` line snapshots `requires_design = true` and `design_status = 0` and enters the design queue; a `file_ready` line snapshots `requires_design = false` and `design_status = 2` and never enters it. `design_fee` is not part of `unit_price` or `discount_amount`, and `orders.cost` is unchanged, so `orders.profit` rises by the fee.
  - The designer new-order page previews the authoritative quote live: it sends `POST /quotes` with the current line after a 350 ms debounce, cancels or ignores out-of-order responses, clears the displayed `SUBTOTAL` on input change and shows `Menghitung...`, keeps `AREA` local as `width * length` until the current quote arrives, and disables `Tambah ke keranjang` until the current quote resolves. `Hitung penawaran` forces an immediate request through the same validation; only the server `subtotal` is authoritative, and the cart line total adds `design_fee` once per line (`Jasa desain` row).
  - Area inputs are stored and sent in metres, validated `0 < value <= 999` with an inline error and no request when invalid. The form offers a local `m`/`cm` selector; `cm` is displayed and entered as centimetres but converted to metres (`cm / 100`, rounded to 3 decimals) before the request, and the API never receives centimetres.
  - Submission creates one invoice, its orders (including `width`, `length`, and `selected_attributes`), initial status logs, and an activity log in one transaction. No `order_attributes` rows are written.
  - Invoice number follows `INV-{branch prefix}-{YYYYMMDD}-{NNNN}`.
  - Each order snapshots `requires_design` from `design_mode` (`true` for `design_service`, `false` for `file_ready`) and starts at `design_status = 0` for a service line or `2` for a file-ready line. An item may send `priority` as an integer `1`-`3` with exactly three labels: `1 Normal`, `2 Tinggi`, `3 Urgent`; it is stored per order, is non-null with default `1`, and drives the production queue order. `2026_12_01_000001_normalize_order_priority_scale.php` maps legacy zero-valued rows to `1` and raises the schema default to `1`; `2026_12_01_000002_compress_order_priority_scale.php` then remaps stored `0..5` values to `1,1,1,2,3,3` with no schema, index or default change. Its `down()` is a lossy spread to `3`/`4`/`5`, not a restoration of the original values.
  - The owner/manager Pesanan and designer Daftar Pesanan lists request `GET /invoices?sort=priority&direction=desc` on mount and expose a clickable Prioritas header; priority there is the maximum order priority on the invoice. The no-sort API default is unchanged, so cashier pickup and payment lists keep their existing order. Production and design queues keep their priority-first defaults.
  - On the SPA Pesanan, Daftar Pesanan, and design queue screens, every item label leads with the product name; material, attributes, and file name are secondary muted text, with the file name optional. The invoice submitter is labelled `Diinput oleh` (`invoices.designer`), while the order's design claimant is labelled `Desainer` (`orders.designer`); the two names are independent. The production ticket also leads item labels with the product name, but its header still labels the invoice submitter as `Desainer` (`invoices.designer`); that ticket-header copy is the exception to the SPA identity labels.
  - No A4 customer invoice print is part of the scope. The money-free production ticket and the 80 mm receipt are the print outputs; the A4 PDF format exists only for report export (FR24). The production queue is the production work list and never exposes money.
- **Traceability:** NFR3, NFR9, PB-02.

### FR9 Update order before production
- **Requirement:** Designer SHALL update an order that has not entered production and is not fully paid, including orders that have a down payment, with a change trail.
- **Acceptance criteria:**
  - Allowed only while every order on the invoice has `status = 0` and the invoice status is `0` or `1`.
  - A request on a fully paid invoice (`status = 2`), after production starts, when any existing order has `design_approved_at` set or has `requires_design = true` with `design_status = 2`, or for an invoice containing an `is_manual_price` order is rejected with HTTP 409.
  - The designer list and edit page share one eligibility check with six Indonesian lock reasons: `dibatalkan`, `lunas`, `sudah diproduksi`, `desain sudah disetujui pelanggan`, `tarif tidak tersedia`, and `harga manual`. Cancelled invoices (`status = 3`) are checked before any order-status lock. The approval lock applies when `design_approved_at` is set or `requires_design = true` with `design_status = 2`, so a `file_ready` line with `design_status = 2` stays editable. The list shows a compact `Terkunci` badge with the reason in its tooltip instead of the `Edit` link when locked, and the edit page shows the `Invoice tidak dapat diubah: {reason}.` empty state; the backend returns 409 for the paid, production, approved-design, and manual-price locks (the null-rate lock is client-only).
  - The Designer may add, remove, or change items, quantities, specifications, and the deadline. An omitted `deadline` preserves the stored value; an explicit `null` clears it.
  - A whole unchanged line preserves its stored `requires_design`, `design_status`, `design_approved_at`, `design_mode`, `design_fee`, and `priority`. A new or changed line re-snapshots `requires_design` from `design_mode` (`true` for `design_service`, `false` for `file_ready`), resets `design_status` to `0` or `2` accordingly, and defaults an omitted `design_mode` to the product's `requires_design`; an omitted `design_fee` on a changed line is `0.00` and a `file_ready` line always stores `0.00`. `items.{index}.priority` (`1`-`3`, integer; values outside the scale return 422) is applied when sent; otherwise a new line defaults to `1` and an unchanged line keeps its stored value. The earlier zero default is superseded by the 2026-12-01 three-level scale.
  - The designer edit page exposes a per-line `Mode desain` select (`Jasa desain`/`File siap cetak`) and a `Biaya desain` input, hiding and sending `0` for `file_ready`. It previews the recalculated invoice total with one `POST /quotes` request per line after a 350 ms debounce, enabled only when every line has a product and a positive quantity, and adds each `design_service` fee once; the preview is advisory and the save remains the authoritative recalculation. The `UPDATE` audit payload records each line's `design_mode` and `design_fee` in `before`/`after`.
  - A product whose `branch_id` differs from the invoice branch returns 422 on `items.{index}.product_id` with `Produk tidak tersedia di cabang ini.` on both invoice create and this edit.
  - A whole unchanged line keeps its `designer_id`; any new or changed line clears the claim (`designer_id = null`) together with `design_status`/`design_approved_at`. Changing only `file_name`, `notes`, or `priority` also makes the line changed. For a designer actor, changing or dropping a line claimed by another designer returns 409 `Desain sudah diambil oleh {name}.` (or `Desain sudah diambil oleh desainer lain.` when the name is unavailable). Unchanged lines never trigger that guard, and owner/manager are not subject to it because the invoice-edit endpoint is designer-only.
  - Invoice `grand_total`, `total_cost`, `total_profit`, and `accounts_receivable` are recalculated; existing payments are preserved.
  - Invoice status is recalculated: `2` when the receivable is zero, `1` when a receivable remains after a payment.
  - The remaining receivable cannot become negative. If the new total is less than the total already paid, the request is rejected with HTTP 422.
  - An invoice edit may reuse an inactive material already present on the locked existing invoice, including a new line that reuses that material; a different unavailable material returns 422. A soft-deleted material is always rejected, even when an existing order used it, so the allowance applies only to inactive-but-present materials. The allowance is derived only from the server-locked existing orders; no client flag widens it.
  - An invoice edit may also keep any inactive attribute or inactive attribute type already selected on the locked existing orders. This allowance is applied only to whole unchanged invoice lines (narrowed per plan), not invoice-wide, and is server-derived; no client field widens it. Any other inactive or unavailable attribute returns 422 on `items.{index}.selected_attributes`, and duplicate attributes of one type are rejected. There is no fixed selected-attribute cap; the old `max:3` is gone.
  - Product capability checks are grandfathered only for an entire unchanged line: the server compares the locked order's `product_id`, `material_id`, and normalized (lowercased, de-duplicated, sorted) `selected_attributes` set together with the normalized `attribute_quantities` map; a changed count makes the line enforced. Unchanged lines skip the material requirement, compatible-material, allowed-type, compatible-attribute, and `uses_attributes` checks. Any new line, changed product, changed material, or changed/added attribute selection must satisfy the product and returns 422 on `items.{index}.product_id`, `items.{index}.material_id`, or `items.{index}.selected_attributes` when incompatible. The decision is derived from locked orders, never from a client flag.
  - Before/after values are written to the audit log with the actor and branch.
  - `OrderUpdated` is dispatched after commit.
- **Traceability:** NFR3, NFR9, NFR10, PB-02.

### FR10 Update design status
- **Requirement:** Designer SHALL update the design status of an order in their branch; Owner and Branch Manager SHALL override any transition in scope.
- **Status:** Built (2026-11-30; designer claim/release and claimant lock 2026-12-02).
- **Acceptance criteria:**
  - Statuses: `0` pending, `1` in design (Proses Desain), `2` approved by the customer (Desain Disetujui). The stored field is `design_status`; the request field is `status`.
  - `orders.designer_id` is a nullable UUID FK to `users` (`nullOnDelete`, added with no backfill) naming the user who does the design. `invoices.designer_id` still names who submitted the order; the two identities are independent and are labelled `Desainer` and `Diinput oleh` respectively.
  - `POST /api/v1/orders/{order}/design-claim` is designer-only and own-branch. It accepts an unclaimed order at `design_status` `0` or `1`: at `0` it sets the claimant and moves the status to `1`, while at `1` it adopts the in-progress order without changing the status. It clears `design_approved_at`, writes `DESIGN_CLAIM` with before/after snapshots, and broadcasts `OrderUpdated` after commit. The same designer claiming again is a no-op with no audit row and no action-level broadcast; the API middleware still emits one `OrderUpdated`.
  - `DELETE /api/v1/orders/{order}/design-claim` is owner-any-branch or manager-own-branch and clears the claimant and approval, resets `design_status` to `0`, writes `DESIGN_RELEASE`, and broadcasts after commit. It is allowed at any `design_status`, including `2`, and writes no note; an unclaimed order returns 422 `Pesanan ini belum diambil desainer.`
  - Claim and release both lock the order with `lockForUpdate()` inside one transaction. A claim on an approved order returns 409 `Desain sudah disetujui dan tidak dapat diambil.`; a claim by another designer returns 409 `Desain sudah diambil oleh {name}.`, falling back to `desainer lain` when the name is unavailable. Non-design orders, cancelled invoices, and orders at status `2` or `4` return 422.
  - `PATCH /orders/{order}/design-status` accepts `status` (`0`, `1`, or `2`) and an optional `note` (3-255). A backward move without a valid note returns 422 on `note`.
  - A designer must be the claimant for every move. A claimed order held by another designer returns 409 with the same `Desain sudah diambil oleh {name}.` message. An unclaimed order returns 409 `Desain belum diambil. Ambil desain terlebih dahulu.` for any move except `0 -> 1`, which claims the order implicitly in the same write. A claimed designer may move forward one step (`0 -> 1`, `1 -> 2`) or return an approved design for revision (`2 -> 1`, note required); any other move returns 422.
  - Owner may move any direction in any branch and Branch Manager in their own branch; neither override transfers or clears the claimant. A legacy approved unclaimed order (`design_status = 2`, `designer_id = null`) cannot be claimed, so the operator path is an owner/manager `2 -> 1` move with a revision note followed by a designer claim at status `1`.
  - Approval sets `design_approved_at = now()`; leaving `2` clears it. There is no `design_approved_by` column: the acting user is recorded in the `DESIGN_STATUS` audit row together with the before/after status and the note. No `order_status_logs` row is written.
  - An order whose snapshot `requires_design = false` returns 422 (`Pesanan ini tidak memerlukan desain.`); such an order is created at status `2` and never enters the design queue.
  - `GET /design/queue` lists `requires_design = true` orders at `design_status` `0` and `1` by default (`status` selects one of `0`/`1`/`2`), excludes cancelled invoices and orders, and is branch-scoped (owner all or one branch; manager and designer own branch). Each `DesignOrderResource` row carries `invoice_status`, `designer_id`, `designer` (`{id,name}` or null), `invoice_designer`, `design_mode`, and `design_fee` (the fee is sell-side money, exposed only to the owner/manager/designer roles that can read this queue; cashier and production are denied 403), with no price, cost, or profit keys. `invoice_status` is displayed through `InvoiceStatusBadge` with `Belum Dibayar` for `0` and never gates a transition. Production start requires `design_status = 2` when `requires_design = true`, else 422 `Desain belum disetujui customer.`
  - Design routing follows the line's `design_mode`: `design_service` lines are the only rows with `requires_design = true` and `design_status = 0`, so `file_ready` lines never reach the design queue even when the product's default is `design_service`. Changing the product on a draft resets `design_mode` to the product default and clears the fee.
  - The queue is available to owner, manager, and designer with a branch-neutral subtitle. Designers see `Ambil Desain` on unclaimed rows at `0` or `1`, and see `Setujui`/`Revisi` only when they are the claimant; owner and manager see `Mulai` at `0`, `Setujui`/`Revisi`, and `Lepas` on claimed rows. Mutations invalidate the `['design']`, `['invoice']`, `['production']`, and `['dashboard']` query keys.
  - Each successful claim, release, and status move broadcasts `OrderUpdated` after commit.
- **Traceability:** NFR9, NFR10, PB-02.

---

## 4. Payments and Expenses

### FR11 Process down payment and settlement
- **Requirement:** Cashier SHALL process down payments and settlements with amount validation.
- **Acceptance criteria:**
  - Amount must be numeric, greater than zero, and not exceed the remaining receivable.
  - The first down payment on an invoice with `dp_amount = 0` must be at least `round(grand_total * 0.7, 2)` (the server computes it from the stored `grand_total` and rounds the result to two decimals); a lower amount returns 422 `DP pertama minimal 70% dari total pesanan.` Later down payments keep the greater-than-zero and receivable rules.
  - Settlement requires `cash_received` for every method (`Cash`, `Transfer`, `QRIS`), and it must be at least the server-computed amount `max(0, receivable - discount)` rounded to two decimals. A missing value returns 422 `Kolom uang diterima wajib diisi.` and a lower value returns 422 `Uang diterima kurang dari jumlah pelunasan.`; `cash_received = 0` is valid when the amount is zero. For `Cash` the sent value is stored as `cash_received` and any excess is returned as derived `change_amount`; for `Transfer`/`QRIS` the server stores the computed nominal and ignores any excess, so `change_amount` is `0.00`.
  - Methods: Cash, Transfer, QRIS.
  - A down payment accepts an optional `cash_received` (numeric, minimum `0`). For `Cash` only, a value below the payment amount is rejected with 422 on `cash_received` (`Uang diterima kurang dari jumlah pembayaran.`). For `Transfer`/`QRIS` the field is accepted and normalized to null rather than rejected, so stale clients do not fail. `change_amount` is display-only: it is derived as `max(0, cash_received - amount)` by `PaymentResource` as a two-decimal string, never stored, and is null when `cash_received` is null. The payment audit payload is unchanged.
  - A settlement may include a discount that does not exceed the receivable. Every settlement method applies the short-cash check with 422 on `cash_received` (`Uang diterima kurang dari jumlah pelunasan.`); only `Cash` keeps a sent excess as change, while `Transfer`/`QRIS` persist the server-computed nominal.
  - Invoice status updates to `1` when a receivable remains and `2` when fully paid.
- **Traceability:** NFR3, NFR9, PB-03.

### FR12 Multiple down payments until paid
- **Requirement:** Cashier SHALL register more than one down payment until the invoice is fully paid, with automatic remaining calculation.
- **Acceptance criteria:**
  - Each down payment is a separate `payments` row of type `down_payment`.
  - The 70% floor applies only to the first down payment (`dp_amount = 0`); a later down payment may be below 70% while remaining greater than zero and within `accounts_receivable`.
  - `dp_amount` is the sum of all down payments.
  - `accounts_receivable = max(0, grand_total - sum(all payments))`.
  - A down payment equal to the full total moves the invoice to status `2`.
  - Duplicate or over-limit payments are rejected.
- **Traceability:** NFR3, NFR9, PB-03.

### FR13 Display invoice and print payment receipt
- **Requirement:** Owner, Branch Manager, and Cashier SHALL print the payment receipt; Owner, Branch Manager, Cashier, and Designer SHALL display the invoice detail; every authenticated role SHALL print the money-free production ticket.
- **Acceptance criteria:**
  - `GET /invoices/{invoice}` returns invoice number, customer, items, atribut, quantity, area, price, discount, total, DP history, and remaining receivable for the money-bearing roles. Cashier still sees no per-line `unit_price`/`subtotal`, `quantity_discount_percent`, `discount_amount`, `cost`, or `profit` here or in the invoice list.
  - The `GET /invoices/{invoice}/receipt` payload is the branded product-first 80 mm nota (`@page size: 80mm auto`) with `/images/logo-alja-print.png` centered at about 55 mm above the branch identity and meta lines `Tgl. Pesan`, `Invoice`, and `Pelanggan`. Each item leads with the product name, then one pipe-separated spec line built from material (`m²` price basis), compact dimensions (`width x length m`, otherwise `area m2`, otherwise nothing), and server-resolved `attribute_names` in selection order (soft-deleted included; no UUID or file name prints), followed by optional `Catatan:` and a billing line: area lines print `quantity pcs (area * quantity m²) x unit_price`, zero-area lines print `quantity {selling_unit || pcs} x unit_price`, and a missing `unit_price`/`subtotal` prints no billing line. When `pricing_breakdown.attributes` is present, each item also prints `Harga dasar (produk + bahan)` followed by one row per priced attribute (label and amount from the server: `Name x N pcs` / `Name x N lembar` for a counted `per_pcs`/`per_sheet` row, `Name (X m2)` for `per_m2`, and the bare name for `flat`), plus a `Jasa desain` row when `pricing_breakdown.design_fee` is positive; `base_amount = max(0, subtotal - sum(attribute amounts) - design_fee)`; any historical line whose attribute or material prices changed after creation can clamp the base to `0.00`, not only a legacy manual-price line, and such rows may sum above the stored line total. Cashier receives this on the receipt only, owner/manager on both receipt and detail, designer on detail only, and production or any list endpoint never does. Totals print `Harga Jual` (`grand_total + discount`) and `Diskon` only when the discount is positive, always `TOTAL` (`grand_total`), `DP` (only when positive, labelled `DP (QRIS)`, `DP (Tunai)`, `DP (Transfer)` when every down-payment row shares that method, otherwise plain `DP`), `Pelunasan` (`grand_total - dp_amount`, display-only) when settled with a DP, and `Sisa` (only when positive). No tender row is printed: the block shows `Pembayaran: {method} - {type}` (never ` . `), `Kasir`, `Waktu Bayar` only when its formatted time differs from `Tgl. Pesan`, and `Kembali` only when the latest payment (greatest `created_at`, `id` tie-break) has a derived positive `change_amount`. `Diinput oleh` uses `invoice.designer.name` (the submitter) and is hidden when that id equals the latest payment's `cashier_id`; it is distinct from an order's `Desainer` claimant. The footer maps invoice status `0`/`1`/`2`/`3` to `BELUM DIBAYAR`/`DP`/`LUNAS`/`DIBATALKAN`, then prints the six lines `Syarat & Ketentuan:`, `1. Pesanan ACC & DP tidak dapat dibatalkan.`, `2. Kesalahan desain/ketik pada file siap cetak di luar tanggung jawab kami.`, `3. Toleransi perbedaan warna layar & cetak.`, `4. Komplain maks. 1x24 jam setelah ambil.`, `5. Batas simpan barang maks. 30 hari.`, `6. Wajib tunjukkan nota saat pengambilan.`, followed by `Terima kasih atas pesanan Anda.`. `PrintHeader` (swatches C, M, Y, K and wordmark) stays on the production ticket only; there is no A4 customer invoice (A4 is report export only).
  - Only on the receipt, cashier receives per-line `unit_price` and `subtotal` through a transient flag set in `receipt()`; `cost`, `profit`, `quantity_discount_percent`, and `discount_amount` stay hidden from cashier, and the general invoice detail and list are unchanged. Production and Designer are denied the receipt because it contains money; the money-free production ticket (`GET /invoices/{invoice}/ticket`, SPA `/orders/:id/ticket`) is available to every authenticated role. `ProductionOrderResource` carries the product name on the ticket and on the production invoice detail/list, while every production response stays free of price, cost, profit, discount, receivable, and payment keys.
  - No A4 customer invoice layout is produced. A4 output exists only for report export (FR24).
- **Traceability:** NFR4, PB-04.

### FR14 Record operational expenses
- **Requirement:** Owner, Branch Manager, and Cashier SHALL record branch operational expenses. Every non-voided row is an operating expense; there is no capital/operating split. A cashier is limited to `payment_method = Cash` (sent or defaulted) and may use any category.
- **Status:** Built (2026-11-30; accounting fixes 2026-12-01).
- **Acceptance criteria:**
  - Fields: amount, incurred date, category, payment method, description. `expenses.type` is removed; an extra `type` key on a request is ignored. `payment_method` is `Cash`, `Transfer`, or `QRIS`, defaulting to `Cash`. A cashier sending anything other than `Cash` returns 422; owner and manager may send any of the three.
  - Categories are a fixed list (`App\Support\ExpenseCategory`): `Salary`, `Supplies`, `Maintenance`, `Utilities`, `Office`, `Rent`, `Transport`, `Marketing`, `Other`. `Petty Cash` is not a category. Any value outside the list returns 422. The SPA displays these as `Gaji`, `Perlengkapan`, `Perawatan`, `Listrik & Air`, `Operasional Kantor`, `Sewa`, `Transport`, `Pemasaran`, `Lainnya` without changing the stored or transported value.
  - An owner or manager may omit `category` (stored as `Office`); a cashier must send a category.
  - An owner must send `branch_id`; a manager or cashier writes to their own branch and an explicit other branch returns 403. A branchless manager or cashier is denied.
  - The expense stores the actor's name snapshot in `expenses.cashier_name` and returns it as `cashier_name`; there is no `recorded_by_name` or `expenses.user_id` column.
  - An owner may void an expense in any branch and a manager in their own branch; designer, cashier, and production are denied with 403. `POST /api/v1/expenses/{expense}/void` requires a trimmed `reason` of 3-255 characters; a second void returns 422 `Pengeluaran sudah dibatalkan.`. The action locks the row inside a transaction, writes a `VOID_EXPENSE` audit row with before/after snapshots, and broadcasts `OrderUpdated` after commit. The create is audited as `CREATE` and broadcasts `OrderUpdated` as before.
  - A voided row stays in `GET /expenses` with a `Dibatalkan` badge and is excluded from net profit, the expenses report (total, `by_category`, `by_payment_method`, list), the dashboard expense slices and `stats.expenses_today`, and both exports.
  - Expenses are recognized on a cash basis at `incurred_at` (date-only). There is no accrual, payable, prepaid, or period close; voiding a past-period expense changes that period's totals, with the audit trail as the control.
- **Traceability:** NFR3, PB-04.

---

## 5. Inventory

### FR15 Record raw-material purchases
- **Requirement:** Owner and Branch Manager SHALL record raw-material purchases that add stock to the branch.
- **Status:** Built (PB-05/PB-07, 2026-11-24).
- **Acceptance criteria:**
  - Purchase header: branch, actor, purchase date, optional supplier, notes.
  - Line items: material, quantity, unit cost, subtotal.
  - The purchase, its items, the stock increment, and the stock ledger are written in one transaction.
  - Ledger type is `purchase`, with a reference to the purchase.
  - Activity is written to the audit log.
  - A fresh purchase writes each line's positive `unit_cost` to the purchasing branch's `material_branch_stock.cost` override in the same transaction as the purchase, items, stock increment, ledger, and audit log. Global `materials.cost` is unchanged; pricing, reporting, and exports resolve the branch override with global fallback. For a material on multiple lines the last positive line wins; a line with `unit_cost = 0` is skipped and never overwrites a positive cost, and a replayed `idempotency_key` writes no cost.
  - Owner and Manager Bahan & Stok show the non-blocking note `Biaya dasar lebih besar dari harga dasar — cek kembali` when `cost > price && cost > 0`, and the Manager list gains a read-only `Harga` column from the existing `price` field. There is no blocking validation, new API field, or new role money exposure.
- **Traceability:** NFR9, PB-05.

### FR16 Record material usage on an order
- **Requirement:** Production SHALL record material usage on an order, and stock SHALL decrease automatically. Failed prints SHALL be recorded from the production queue.
- **Status:** Built (PB-05/PB-07 follow-up, 2026-11-25).
- **Acceptance criteria:**
  - Usage references the order, the material stored on that order (`orders.material_id`, eager-loaded as `order.material`), quantity, and operator. A soft-deleted material still keeps the id but renders null, so production start rejects it; a null material is valid only when the order's product has `requires_material = false`, skips stock deduction, and writes `material_usage = []`.
  - Production start also consumes the material linked to each selected attribute (`attributes.material_id`) using the attribute's `pricing_unit`, `material_usage_per_unit` (or the `attribute_product` override), and count from `orders.attribute_quantities` (default `1`). With a usage, consumption is `usage * countFactor * stockMultiplier`: `per_pcs`/`per_sheet` consume `usage * count * line quantity`, `per_m2` consumes `usage * count * raw area * line quantity` (never the 1 m² charge floor), and `flat` consumes `usage` once per line; with no usage, the legacy fallback is `count * line quantity`. A zero usage skips the availability check and the deduction. The order's own material and every attribute-sourced material are aggregated per `(branch_id, material_id)` and sorted by material id, so two attributes sharing one material produce a single ledger and one `material_usage` audit entry. A linked material that is soft-deleted, globally inactive, branch-inactive, or missing its branch-stock row returns 422 on `attributes` with `Bahan atribut pada pesanan ini tidak tersedia.` before any status change or stock deduction. Attributes already on the order are honored even when soft-deleted or inactive, so a grandfathered attribute still consumes its linked material. The fail reversal below covers every aggregated material, including attribute-sourced lines.
  - Production start deducts the order's own material by unit and yield: `m2` deducts `area * quantity / yield`; an `m2` material on a product with no area deducts `quantity / yield` (no more zero-deduction case); every other unit deducts `quantity / yield`. A yield of zero or less falls back to `1` defensively. `m2` still returns 422 when the order area is not greater than zero for an area product.
  - A failed print is recorded from the queue row, not from a separate page. It references the order, material, quantity, operator, optional designer, and notes.
  - Waste is allowed on order status `0`, `1`, or `3`; a completed order (status `2`) is rejected with 422.
  - Failing a processing order (`1 -> 3`) reverses the net usage per `(material_id, branch_id)` across `usage` and `usage_reversal` ledger rows and writes one `usage_reversal` row per material with positive net usage. Reopening (`3 -> 0`) clears the operator and returns the order to the queue.
  - Machine references are removed; there is no machine selection or machine cost.
  - Stock decrement, reversal, and ledger entry happen in one transaction.
  - Ledger type is `usage`, `usage_reversal`, or `waste`, with an order reference.
- **Traceability:** NFR9, PB-07.

### FR17 View branch stock and low-stock warnings
- **Requirement:** Owner, Branch Manager, and Production SHALL view raw-material stock per branch and receive a warning when stock is below the minimum.
- **Status:** Built (PB-05/PB-07, 2026-11-24).
- **Acceptance criteria:**
  - Stock is shown per branch with current stock and minimum stock.
  - Low-stock items are highlighted or listed separately.
  - A warning appears when `current_stock <= min_stock`.
  - Owner and Branch Manager can edit the branch minimum-stock threshold without a stock-ledger movement or activity log; `current_stock` is unchanged by the edit, and the branch-stock row must already exist.
  - The manager materials `Bahan Aktif` stat reads `available_total`, and the manager dashboard `Bahan Tersedia` uses the same available count: globally active materials with an active own-branch stock row. The production list is unchanged and exposes no availability flags or count.
  - Owner may view all branches or one branch.
- **Traceability:** NFR4, NFR9, PB-05.

### FR18 Adjust stock with a reason
- **Requirement:** Owner and Branch Manager SHALL correct branch stock with a mandatory reason.
- **Status:** Built (PB-05/PB-07, 2026-11-24).
- **Acceptance criteria:**
  - The adjustment is available in the materials/stock screen.
  - Adjustment can set a new quantity or apply a signed delta.
  - Reason is required (3–255 characters).
  - New stock cannot be negative.
  - Ledger type is `adjustment` and includes the reason, actor, and branch.
  - Activity is written to the audit log.
- **Traceability:** NFR9, PB-05.

---

## 6. Production

### FR19 Production queue sorted by deadline and priority
- **Requirement:** Owner, Branch Manager, Cashier, Designer, and Production SHALL view a production queue ordered by priority and target completion date, with a status filter and an actionable/waiting split.
- **Status:** Built API-side (2026-11-30); the SPA queue page remains production-only.
- **Acceptance criteria:**
  - Default sort: `priority DESC`, `deadline ASC` (nulls last), `created_at ASC`, then `id`. `sort` accepts the endpoint allow-list, including `priority` and `deadline`. Priority is an integer `1`-`3` with default `1` and higher is more urgent; the earlier six-value and five-level wording is superseded by the 2026-12-01 normalization and compression, and the queue ordering itself is unchanged.
  - The queue returns status `0`, `1`, and `3`; status `2` (Selesai) and `4` (Dibatalkan) are excluded, as are orders whose invoice status is `3` (Dibatalkan).
  - `blocked` omitted or `0` returns actionable rows only: invoice status `1` or `2` and, when `requires_design = true`, `design_status = 2`. `blocked=1` returns gated rows only.
  - Every row returns `is_actionable` and `blocked_reasons` (`payment`, `design`, or both). `payment` means invoice status `0`; `design` means `requires_design` with `design_status != 2`.
  - `status` accepts 0/1/3 (422 otherwise) and `search` matches invoice number, file name, or exact order UUID. The owner may also filter by branch.
  - Each row shows order, customer, deadline, status, priority, designer, operator, and `has_waste`; the payload has no money fields.
  - Branch-bound users see only their branch; the owner may view all or one branch.
  - `/production/summary` returns `queued` (actionable only), `waiting_payment`, `waiting_design`, `processing`, `completed_today`, `failed`, and `waste_today_by_unit`. The dashboard production payload applies the same split.
  - The queue API is open to every role; the SPA keeps `/production/queue` as the only queue screen, so an all-role queue UI remains out of scope.
  - The queue is the production work list. Failed rows offer `Proses Ulang`, waste can be recorded after a failure, and a failed row with no `wasted_materials` row exposes `has_waste: false` with the `Belum ada bahan terbuang` badge; closing its auto-opened waste modal asks `Belum ada bahan terbuang. Tetap tutup?`.
- **Traceability:** NFR1, NFR4, PB-06.

### FR20 Update production status
- **Requirement:** Production SHALL update the order status through the production stages from an explicit status control.
- **Acceptance criteria:**
  - Transitions: `0 -> 1` (start), `1 -> 2` (complete), `1 -> 3` (fail), and `3 -> 0` (reopen). Start requires status `0`; complete and fail require status `1`; reopen requires status `3`. Any other source status returns 422 with no status change and no stock movement. Status `4` (Dibatalkan) is terminal and is never a valid source.
  - Every transition requires the parent invoice status to be `1` (DP) or `2` (Lunas); otherwise 422 `Pesanan belum memiliki DP atau pembayaran lunas.` Start additionally requires `design_status = 2` when the order's `requires_design = true`, otherwise 422 `Desain belum disetujui customer.` Complete, fail, and reopen rely on the start gate and do not re-check design.
  - Fail requires a `note` of 3–255 characters, keeps the operator, and reverses net usage. Reopen takes no body, clears the operator, and writes the status-log note `Production reopened`.
  - Each transition writes `order_status_logs` with actor and timestamp.
  - Stock usage is recorded when processing starts, using the material unit and yield for the order's own material and the aggregated usage-based consumption of attribute-linked materials described in FR16. The availability guard runs before the status change; a mid-loop deduction failure leaves zero ledgers and unchanged stock.
  - `OrderUpdated` is dispatched after commit for every transition.
- **Traceability:** NFR9, PB-06.

### FR21 Mark order as picked up
- **Requirement:** Cashier SHALL mark a paid order as picked up by the customer.
- **Status:** Built (2026-11-30).
- **Acceptance criteria:**
  - `POST /invoices/{invoice}/pickup` accepts an optional `pickup_date` (ISO-8601 datetime, not in the future, default `now()`).
  - Allowed only when the invoice is fully paid (`status = 2`) and not yet picked up. A cancelled invoice (`status = 3`), an unpaid invoice, or an already picked-up invoice returns 422.
  - In one transaction the invoice and every related order store `pickup_status = 1` and the same `pickup_date`, keeping a full timestamp rather than a date only.
  - Branch check is enforced; only the cashier role is allowed.
  - The audit row records the pickup status/timestamp before and after and the affected order ids, and `OrderUpdated` is dispatched.
- **Traceability:** NFR9, PB-06.

---

## 7. Reporting

### FR22 Dashboard summary
- **Requirement:** Owner and Branch Manager SHALL see a dashboard summary with revenue, expenses, order count, and production status. Owner may view all branches or one branch.
- **Acceptance criteria:**
  - Cards: gross revenue, expenses, receivables, order count, queued/processing/completed counts.
  - The production summary exposes `failed` (orders currently in status `3`). The summary and production dashboard expose `waste_today_by_unit`, an array of `{ unit, quantity }` for today grouped by material unit. Mixed units are never summed; an empty result renders as `-`.
  - Period filter: daily, weekly, monthly.
  - Branch filter for owner; manager is fixed to their branch.
  - Data refreshes on `OrderUpdated`.
- **Traceability:** NFR1, NFR4, PB-09.
- **Implementation note (PB-09, 2026-11-27):**
  - `DashboardRequest` validates `period` (`daily|weekly|monthly`) and enforces `403` when a non-owner has no branch or passes `branch_id=all` / another branch.
  - `DashboardQuery` returns `period`, `finance.receivables`, `order_count`, and `production` (`queued`, `processing`, `completed`, `failed`) for both `owner` and `manager` (alongside manager `finance` `gross_revenue` and `expenses`); `OwnerDashboardPage` and `ManagerDashboardPage` render these metrics and refresh via `OrderUpdated`.

### FR23 Periodic financial reports
- **Requirement:** Owner and Branch Manager SHALL view periodic financial reports filtered by period and branch.
- **Acceptance criteria:**
  - Reports include gross revenue, base cost, net profit, expenses, and margin.
  - Period: daily, weekly, monthly, and custom range.
  - Owner may view all branches or one branch; manager is branch-scoped.
  - Values reconcile with payments, invoices, waste, and expenses.
- **Traceability:** NFR1, NFR2, NFR3, PB-09.
- **Implementation note (PB-09, 2026-11-27):**
  - `ReportPolicy::viewFinancialReports` and `ReportFilterRequest` open `/reports/gross-revenue`, `/reports/base-cost`, `/reports/net-profit`, and `/reports/expenses` to both Owner (`branch_id=all` or single branch) and Branch Manager (own branch only; `403` when branchless or targeting `all`/another branch). `/reports/sparkline` remains Owner-only.
  - `ReportFilterBar` provides quick `Harian`, `Mingguan`, `Bulanan`, and `Kustom` presets and hides the branch selector for managers; manager sidebar and routes expose `/manager/{revenue,base-cost,net-profit,expenses}`.

### FR24 Export reports to Excel or PDF
- **Requirement:** Owner and Branch Manager SHALL export filtered reports to Excel or PDF.
- **Acceptance criteria:**
  - Export honors the active period, branch, and report type.
  - Excel exports the summary and detail rows; PDF exports a printable summary.
  - The file is generated server-side and downloaded with a clear filename.
  - Export of 10,000 rows completes within the NFR2 target.
  - Export actions are written to the audit log.
- **Traceability:** NFR2, PB-09.
- **Implementation note (PB-09, 2026-11-27):**
  - `GET /api/v1/reports/{type}/export` (`ExportReportRequest`, `ExportReport` action) exports `gross-revenue`, `base-cost`, `net-profit`, and `expenses` to `.xlsx` via streaming `openspout/openspout` (`ExcelReportExporter`) or A4 `.pdf` via `dompdf/dompdf` (`PdfReportExporter`, capping PDF detail tables at 200 rows per section with an Excel guidance note).
  - Filenames follow `laporan-{type}-{scope}-{start_date}_{end_date}.{xlsx|pdf}`. `AuditLogger` records an `EXPORT` row before streaming starts (`branch_id = null` for owner `all`, or the branch UUID).
  - The 10,000-row staging benchmark remains unmeasured in this environment (see `docs/requirements/nfr.md`).

---

## 8. System

### FR25 Audit log for important changes
- **Requirement:** The system SHALL record an audit trail for important changes, including payments, order changes, and stock adjustments.
- **Acceptance criteria:**
  - Log fields: actor, role, branch, action, model type, model ID, before/after payload, timestamp.
  - Covered actions in code: invoice create/update, payments, pickup, production transitions, expense, purchase create, customer create and update, category and product writes, material create/update/delete/restore/stock and the global active toggle, stock adjustment, material branch-price writes, product/attribute/material copy writes, waste, user and branch writes, backup operations, design-status changes (`DESIGN_STATUS`), invoice cancellation (`CANCEL_INVOICE`), and follow-up changes (`FOLLOW_UP`). Product create/restore records a single flat audit snapshot with `requires_material`, `uses_attributes`, `material_ids`, `attribute_type_ids`, `attribute_ids`, and the ordered `tiers` rows; only product update records `before`/`after`.
  - Owner can view and filter the audit trail.
  - Audit rows are append-only from the application.
  - **Audit debt:** quantity-tier, attribute, and attribute-type master writes, minimum-stock edits, and the material branch-availability toggle are not logged. In particular, `PATCH /materials/{material}/min-stock` and `PATCH /materials/{material}/branch-availability` write no `activity_logs` row (accepted FR25 debt, see `docs/requirements/implementation-gaps.md`). The retired pricing-matrix write path needs no audit coverage.
- **Traceability:** NFR5, NFR9, PB-10.
- **Implementation note (PB-10, 2026-11-26):**
  - `App\Services\AuditLogger` is the single write path. It records actor, role, branch, action, `model_type`, `model_id`, payload, and timestamp; a null actor writes `username = system`, `role = system`, `user_id = null`, and `branch_id = null`. Descriptions are capped at 255 characters; payload keys such as `password`, `token`, and `secret` are dropped.
  - Eloquent updates and deletes throw `LogicException`. Query-builder mass updates and raw SQL still bypass the guard, by convention. `activity_logs.branch_id` is `nullOnDelete`, and `activity_logs.created_at` is indexed.
  - Covered actions: invoice create/update/manual price, down payment/settlement, pickup, production start/complete/fail/reopen, design status, invoice cancellation, invoice follow-up, expense, purchase create, customer create/update, category create/update, product create/update/delete/restore, material create/update/delete/restore/stock and the global active toggle, stock adjustment, waste, user and branch writes, report exports (`EXPORT`), and backup operations. `ACTIVATE` records branch-stock creation and initial stock, and sets an existing inactive stock row active; the global material active toggle writes one `UPDATE` row with the `is_active` before/after. The global toggle audit inherits the actor's `branch_id` (null when the owner has no branch). Product create/restore audit records a single flat `Product::auditSnapshot()` payload; only product update records `before`/`after`. The snapshot carries both flags (`requires_material`, `uses_attributes`) and all three pivot ID arrays (`material_ids`, `attribute_type_ids`, `attribute_ids`).
  - Not covered: quantity-tier, attribute, and attribute-type master writes, minimum-stock edits, and the material branch-availability toggle (accepted FR25 debt). Pricing-matrix writes no longer exist.
  - The owner list/search/sort stays global and owner-only. The SPA adds a "Lihat" detail modal over the list payload; there is no extra detail fetch. Audit rows are kept in full: retention and archive-then-delete are deferred until the first real backup size is known.

### FR26 Manual and scheduled database backup
- **Requirement:** Owner SHALL run a manual database backup, and the system SHALL run scheduled automatic backups.
- **Acceptance criteria:**
  - Manual backup is owner-only and runs outside the request timeout.
  - Scheduled backup runs daily without manual action.
  - Backups are stored outside the application database, with a retention policy.
  - Backup success/failure is logged and visible.
  - A restore procedure is documented and tested.
- **Traceability:** NFR6, PB-10.
- **Implementation note (PB-10, 2026-11-26):**
  - Three backup types, each an independent `backups` row with one `BACKUP` audit row:
    1. Manual by the owner: `POST /api/v1/backups` returns `202` before the dump starts and queues a run with `destination=both` when remote backup is enabled and configured, `destination=local` when remote backup is disabled, and `422` (no row) when remote backup is enabled but unconfigured.
    2. Scheduled local: `backup:tick` queues a local run when the owner-set local time is due and enabled.
    3. Scheduled remote (R2/S3): `backup:tick` queues a remote-only run when the owner-set remote time is due and enabled.
  - Schedules and retention are stored in `backup_settings` and read on every `backup:tick` run, so owner changes apply without a restart; a missed run catches up on the next tick. The tick runs every minute with a five-minute `withoutOverlapping` mutex. Defaults: local 02:00 and remote 02:30 in the application timezone.
  - Retention is GFS per destination: defaults local 30/12/12/3 and remote 7/4/12/3 (daily/weekly/monthly/yearly), owner-editable. Pinned files are exempt, and each destination always keeps its newest file. A window below 1 fails closed with an error instead of deleting extra files.
  - Download is owner-only, local first with R2 fallback, streamed as the stored filename, and returns `410` when neither file exists. Pin/unpin is owner-only. Attempted downloads write a `DOWNLOAD` audit row before streaming.
  - R2 usage against the configured quota is shown with `remote_usage_percent = usage / quota * 100`; the page warns at 80% and 100%. The app never deletes archives to meet the quota.
  - Backups are PostgreSQL-only and never stored in the application database. Storage: the `backupdata` volume at `/var/www/html/storage/app/backups` and an S3-compatible bucket. A queue worker is required; without it a run stays `queued`.
  - Remaining gaps: no in-app restore, no client-side encryption, uploaded files are not backed up, no stale-run cleanup, live R2 upload unverified, dump size unknown, and the restore drill has not been run. See `docs/requirements/nfr.md` and `docs/requirements/implementation-gaps.md`.

### FR27 Cancel an invoice (Phase 1)
- **Requirement:** Owner and Branch Manager SHALL cancel an invoice that has no payment and no started work.
- **Status:** Built (2026-11-30).
- **Acceptance criteria:**
  - `POST /invoices/{invoice}/cancel` requires `reason` (3-255 characters). Owner may cancel in any branch; Branch Manager only in their own branch. Designer, cashier, and production return 403.
  - Guards (422 otherwise): the invoice is not already cancelled, the invoice `status = 0`, no payment row exists, and every order `status = 0` (nothing started, completed, failed, or previously cancelled).
  - Effects in one transaction: invoice `status = 3` (Dibatalkan) with `cancelled_at`, `cancelled_by`, and `cancel_reason`; every order on that invoice `status = 4` (Dibatalkan).
  - A cancelled invoice rejects down payments, settlements, pickup, and item edits with 422, and is excluded from revenue, receivable, dashboard, and report aggregations.
  - The write is audited (`CANCEL_INVOICE` with the invoice and order statuses before and after) and broadcasts `OrderUpdated`.
  - Refunds for a down-paid or paid cancellation are Phase 2 and out of scope: such an invoice cannot be cancelled in this phase. Unreachable customers are handled with the FR28 follow-up flag, not cancellation.
- **Traceability:** NFR9, PB-06 (extension).

### FR28 Flag an invoice for follow-up
- **Requirement:** Owner and Branch Manager SHALL flag an invoice for customer follow-up.
- **Status:** Built (2026-11-30).
- **Acceptance criteria:**
  - `PATCH /invoices/{invoice}/follow-up` accepts `follow_up` (required boolean) and an optional `follow_up_note` (max 1000). Owner may act in any branch; Branch Manager only in their own branch; other roles return 403.
  - Turning the flag off clears the note. The flag changes no money, order status, or production state.
  - `InvoiceResource` returns `follow_up` and `follow_up_note`, and `GET /invoices?follow_up=1` filters flagged invoices.
  - The write is audited (`FOLLOW_UP` with before/after) and broadcasts `OrderUpdated`.
- **Traceability:** NFR9, PB-06 (extension).

---

## 9. Traceability to Product Backlog

| FR | Backlog | Sprint |
| :--- | :--- | :--- |
| FR1, FR2, FR3, FR4, FR5 | PB-08 | Sprint 1 |
| FR6, FR7 | PB-01 | Sprint 1 |
| FR8, FR9, FR10 | PB-02 | Sprint 1 |
| FR11, FR12 | PB-03 | Sprint 1 |
| FR13, FR14 | PB-04 | Sprint 1 |
| FR15, FR17, FR18 | PB-05 | Sprint 2 |
| FR16 | PB-07 | Sprint 2 |
| FR19, FR20, FR21 | PB-06 | Sprint 2 |
| FR27, FR28 | PB-06 (extension) | Sprint 2 |
| FR22, FR23, FR24 | PB-09 | Sprint 3 |
| FR25, FR26 | PB-10 | Sprint 3 |

## Revision History

| Date | Source | Changes |
| :--- | :--- | :--- |
| 2026-11-24 | Sprint Review 1 | FR6, FR8, FR9, FR13, FR14, FR16, FR18, FR19, FR20, and FR25 revised. PB-08 moved to Sprint 1. Details: `docs/requirements/sprint-review-1.md`. |
| 2026-11-25 | PB-05/PB-07 follow-up | FR6 material units and pricing-source truth; FR8 finishing/display truth; FR16 unit-aware usage and reversal; FR19 queue statuses; FR20 fail/reopen transitions; FR22 per-unit waste KPI. Machine masters and tables removed. |
| 2026-11-26 | Unit A catalog cleanup | FR6 category description/active status with no hard delete, attribute types removed, Manager own-branch attributes; FR8/FR9 order-history and inactive-attribute edits; FR17 minimum stock editable per branch; FR25 minimum-stock audit debt. Category quantity-discount tiers removed; product-level tiers move to Unit B. |
| 2026-11-26 | PB-10 | FR25 audit coverage and append-only guard; FR26 three backup types, owner schedules and retention, download, pinning, quota warning. Acceptance text unchanged; implementation notes added. |
| 2026-11-26 | B1a material retirement | FR6 material `is_active` and branch-stock availability toggles with no stock or ledger effect, Hapus removal, `available_total` counts, and designer attribute `cost` omission; FR8 new-line availability enforcement; FR9 invoice-edit allowance for an already-used inactive material; FR17 manager available count; FR25 global toggle audit and branch-availability audit debt. |
| 2026-11-26 | Admin active lifecycle | FR1 login rejection for inactive users and inactive/trashed branches with owner exemption and unchanged null-branch behavior; FR4 active/inactive toggle, owner-only delete/restore, last-active-owner guard on every path, profile deactivation, and status audit. |
| 2026-11-27 | PB-09 | FR22 owner/manager dashboard receivables, order count, and production summary; FR23 branch-scoped financial reports and period presets for managers; FR24 server-side Excel/PDF exports with `AuditLogger` (`EXPORT`). |
| 2026-11-27 | B1b attribute types | FR6 attribute types (Owner CRUD, Manager read), generated immutable slugs, no delete, seed/backfill, `exists` validation, `type_name`, and cut as a first-class type; FR8 dynamic one-per-type selection with no fixed cap and inactive selections preserved on edit; FR9 invoice-wide inactive attribute/type allowance from locked orders; FR25 attribute-type audit debt. |
| 2026-11-27 | B2 product composition | FR6 product requirement/attribute flags, allowed-type and compatible-attribute pivots with empty=all, Owner-only writes and Manager read-only name columns; FR8 product-filtered Designer selections, null-material quote, and `uses_attributes=false` rejection; FR9 whole-unchanged-line invoice-edit grandfathering by `pricing_id` + `material_id` + normalized attributes with new/changed lines enforced (superseded in B4 by order-owned `product_id` + `material_id` + attributes; the column and matrix were dropped); FR16/FR20 no-material production start without stock or usage; FR25 product audit payloads include both flags and both new pivot ID arrays. |
| 2026-11-27 | Customer management | FR8 search-first Pesanan Baru picker, shared paginated `/customers` page (owner/manager/designer write, cashier read-only), six institution labels with multi-label create and full-replacement update, and a server-validated per-order institution snapshot on invoices that survives later customer edits; FR25 customer create and update audited. |
| 2026-11-27 | B4 pricing redesign | FR6 material/attribute price-cost sources, global Owner-managed quantity tiers with Manager read, and removal of the pricing matrix tables, routes, UI, and `orders.pricing_id`; FR8/FR9 server-computed quote formula, per-line product/material/customer-type/discount/money snapshots and order-based whole-line edit grandfathering; FR16 production material sourced from the order; FR25 pricing/attribute audit debt moot with the removed path. |
| 2026-11-28 | Inline product quantity tiers | FR6 optional `tiers[]` on product POST/PUT with one transaction, destructive absent/`[]` PUT semantics, role-gated `tiers` in `ProductResource` (Owner/Manager/Designer), read-only Manager `Lihat` product modal, compatibility boxes hidden via `hideWhen` without dropping pivot IDs, standalone tier pages removed with legacy URLs redirected to products; FR25 product audit snapshots include `tiers`. |
| 2026-11-28 | Service product base price | FR6/FR8 optional product `price` and `cost` (`decimal(12,2)`, default `0.00`), additive to material/attribute price and cost with the reseller/quantity/area chain and undiscounted cost unchanged; role-gated visibility (`price` to Owner/Manager/Cashier/Designer, `cost` to Owner/Manager only, none to Production), global pricing with per-branch deferred at that time (superseded by the 2026-11-28 branch-scoped catalog change), and a non-blocking base-cost hint in the product form. |
| 2026-11-28 | Sortable tables | FR7 20-row default pagination with `sort`/`direction` allow-lists, role-gated sort keys, and a deterministic `id` tiebreaker; numbered pagination with a clamped page jump; sortable table headers including the owner audit log; and a 20-row production queue on the dashboard. |
| 2026-11-28 | Attribute material consumption | FR6 nullable `attributes.material_id` link (Owner/Manager write, exposed in `AttributeResource`); FR8 `attribute_quantities` count map (integer 1..1000, default 1, lowercased keys, count-scaled attribute price/cost, designer `Jumlah <name>` input for linked attributes, 422 on invalid keys/values); FR16/FR20 aggregated production consumption of the order material and attribute-linked materials sorted by material id, availability 422 on `attributes`, grandfathered soft-deleted/inactive attributes, and fail reversal across all materials. |
| 2026-11-28 | Attribute material pricing | FR6/FR8 the linked material's `price`/`cost` is added to the attribute charge as `(attribute price + linked material price) * count` and `(attribute cost + linked material cost) * count`, folded into the base price and unit cost before the reseller/quantity/area/tier chain; a zero or null attribute price is valid, and a missing or soft-deleted linked material adds nothing while production still returns 422. Production stock consumption stays `count * line quantity`. |
| 2026-11-28 | Minimum m2 charge | FR6/FR8 an `m2` order has a minimum chargeable area of 1 m²: the multiplier is `max(area * quantity, 1)` and replaces `quantity * area factor` in gross subtotal, undiscounted reseller subtotal, final subtotal, cost, profit, and discount amount; non-`m2` units keep `quantity`. Reported `area` stays geometric `width * length` and production stock stays raw `area * quantity`. Attribute add-ons are part of base price and inherit the same multiplier, with no special case. |
| 2026-11-28 | Destructive-action confirmation | FR4 account and branch deactivation, FR6 material deactivation and persisted catalog deactivation, and FR26 backup retention reduction use a shared in-app `ConfirmDialog` with `Batal` as initial focus; activation, retention increases, and non-destructive saves stay immediate. Backend contracts, payloads, validation, and role rules are unchanged. |
| 2026-11-28 | Pembelian material cost | FR15 fresh purchases write each line's positive `unit_cost` to the purchasing branch's `material_branch_stock.cost` override in the purchase transaction (last positive line wins, zero skipped, replay writes no cost; global `materials.cost` stays unchanged as the fallback); FR6 Owner/Manager Bahan & Stok show the non-blocking cost note and Manager gains a read-only `Harga` column from the existing `price`, with no new API field or money exposure for other roles. The earlier operating-expense separation decision in `docs/requirements/sprint-review-2.md` is superseded. |
| 2026-11-28 | Branch-scoped catalog | FR6 products carry `branch_id` (Owner writes any branch, Manager creates/edits own branch, delete/restore and all copies Owner-only); material money is resolved from per-branch `material_branch_stock.price`/`cost` with global fallback; new branch-price and copy endpoints with audit on every write; FR8 customer create warns on a suspected duplicate name/phone. The B4 pricing-table drop is deliberately not reversed by restoring those tables. |
| 2026-11-30 | Operations completion | FR8/FR13 drop the A4 customer invoice print (the money-free production ticket and the 80 mm receipt remain; A4 is report export only); FR10 implemented with `design_status`/`design_approved_at`, customer approval, designer forward-plus-revision transitions, owner/manager override, `DESIGN_STATUS` audit, and `GET /design/queue`; FR14 opens expense creation to Owner/Manager/Cashier with a fixed category list and Petty Cash-only cashiers; FR19 priority `0`-`5` with `priority DESC, deadline ASC (nulls last), created_at` ordering, an actionable/waiting split, `waiting_payment`/`waiting_design` summary counts, and cancelled rows excluded; FR20 adds the DP gate on every production write and the design gate on start; FR21 propagates pickup to every order and accepts an optional datetime; FR27 adds Phase 1 invoice cancellation (invoice status `3`, order status `4`, no refunds yet) and FR28 the follow-up flag. |
| 2026-12-01 | Expense accounting fixes | FR14 drops `expenses.type` and the capital/operating split, replaces `Petty Cash` with a nine-category English list, adds a separate `payment_method` (`Cash` default, cashier `Cash` only), and adds an audited branch-scoped void path whose rows stay in the history list but leave every aggregate; reports gain `by_payment_method` and exports a `Metode` column and summary; expenses are recorded cash-basis at `incurred_at`. |
| 2026-12-01 | Order priority scale | FR8/FR9/FR19 supersede the earlier priority scales with exactly `1 Normal`, `2 Tinggi`, `3 Urgent`; `orders.priority` is non-null with default `1`. `2026_12_01_000001_normalize_order_priority_scale.php` remaps legacy zero rows to `1`, raises the schema default and adds the `(invoice_id, priority)` index (its down restores only the default); `2026_12_01_000002_compress_order_priority_scale.php` then remaps stored `0..5` to `1,1,1,2,3,3` with no schema change and a lossy `3`/`4`/`5` down spread. Writes validate `1..3`, with omitted priority defaulting to `1`. `GET /invoices?sort=priority` sorts by the invoice's maximum order priority with `COALESCE(..., 1)` for zero-order invoices, tie-broken by `created_date`, `created_at`, and `id`; the no-sort default is unchanged. The owner/manager Pesanan and designer Daftar Pesanan lists default to `priority desc` with a clickable Prioritas header; permissions and queue ordering are unchanged. |
| 2026-12-01 | Nota, cash received, and design queue | FR8/FR13 rewrite the 80 mm receipt as a product-first nota: product/material/dimension lines, server-resolved `attribute_names`, `quantity x unit_price`/`subtotal` for every receipt role including cashier (receipt-only flag; no `cost`, `profit`, `quantity_discount_percent`, or `discount_amount`, and no change to the invoice detail or list), totals `Harga Jual`/`Diskon`/`Total`/`DP`/`Sisa`, a latest-payment block with `Tunai`/`Kembali` for Cash and the method label for `Transfer`/`QRIS`, `Diinput oleh`, and the footer status mapping `0 BELUM DIBAYAR`/`1 DP`/`2 LUNAS`/`3 DIBATALKAN` plus the three mandated lines. The old `Dibayar`/`Sisa Tagihan` labels are gone; `PrintHeader` stays and there is no color logo image. FR11/FR12 persist `cash_received` on every settlement, optional on Cash DP only (non-cash DP normalizes to null), derive display-only `change_amount`, and keep the payment audit payload unchanged. FR10 adds `invoice_status` to `GET /design/queue` as a read-only badge; the design-before-DP gate is unchanged. |
| 2026-12-01 | Payment DP minimum and settlement cash | FR11/FR12 add a sortable `DP` column to the cashier payment queue, a first-DP floor of `round(grand_total * 0.7, 2)` when `dp_amount = 0` (later DPs may be below 70%), and a required `cash_received` on every settlement method that must reach the server-computed amount. The confirmed value is persisted on `payments`, and `change_amount` is derived on read: Cash returns real change, `Transfer`/`QRIS` return `0.00` and print the method label without `Kembali`; cash above the amount is change, not stored extra. |
| 2026-12-02 | Designer claim, nota, and UI corrections | FR10 adds nullable `orders.designer_id` (`nullOnDelete`, no backfill) with `POST`/`DELETE /orders/{order}/design-claim`, claim only for designers at `design_status` `0` or `1`, owner/manager release at any status, and a claimant lock on every designer `design-status` move (`409` for another claimant or an unclaimed non-`0 -> 1` move). Owner/manager overrides never transfer the claim; `0 -> 1` on an unclaimed order claims implicitly. `UpdateInvoiceItems` clears the claim on a changed line and blocks a designer from changing or dropping another designer's claimed line with `409`. FR8 adds the client-side `Kategori Produk` filter and in-place customer create modal on the new-order page, and product-first item labels with optional muted file names. FR13 removes item file names from the nota, prints `Diskon` only when positive, labels DP with a shared down-payment method (`QRIS`/`Tunai`/`Transfer`) or plain `DP`, drops the tender row, and prints `Kembali` only when the latest payment has positive change. The design queue exposes both identities with a branch-neutral subtitle; production ticket/detail/list carry the product name and no money keys. |
| 2026-12-02 | Receipt and detail-modal redesign | FR13 adds the branded print logo, `Tgl. Pesan`, one pipe-separated spec line, area/zero-area billing lines, always `TOTAL`, `Harga Jual`/`Diskon` only with a discount, display-only `Pelunasan` when settled with a DP, ` - ` payment punctuation, `Waktu Bayar` suppression on identical formatted timestamps, creator/cashier suppression of `Diinput oleh`, and the six-line `Syarat & Ketentuan` footer. `OrderResource.selling_unit`, `PaymentResource.cashier_id`, and `orders.designer` on the receipt are additive identity/unit fields with no role or money-visibility change. Both detail modals print file names on their own line, labelled dimensions, `Catatan:` last, `Desainer:` only with `requires_design`, and full totals rows; `PrintHeader` swatches move to C, M, Y, K on the ticket. Branch `feat/receipt-redesign`. |
| 2026-12-02 | Per-item pricing breakdown | FR13 adds server-computed `Order.pricing_breakdown` (`base_amount`, priced attributes with `quantity`, `line_total`) on the receipt for all four receipt roles and on non-production detail for owner/manager/designer only; no list or production surface exposes it. The nota and both detail modals print `Harga dasar (produk + bahan)` plus one row per attribute, suppress the unpriced attribute line when priced rows exist, and use backend amounts only. Seed reconciliation: product plus material `40.00`/m² over 5 m², `Laminating Glossy x 2` at `930.00`, base `200.00`, line total `1130.00`. Branch `feat/receipt-attribute-lines` (PR #114). |
| 2026-12-04 | Printing catalog and pricing | FR6 branch-scoped attributes (`attributes.branch_id` NOT NULL, no globals), global-to-branch copy with order-JSON remap and duplicate merge, partial `(branch_id, name)` unique indexes on `products` and `attributes`, pricing units and per-product overrides, `material_product.yield_quantity` with product yield/override editors, category `Nota` normalization and seeded descriptions; FR8 `design_mode`/`design_fee`, live debounced quote preview with a stale-response guard, and m/cm input; FR10 design-service routing; FR13 attribute unit labels and the `Jasa desain` row; FR16 usage-based fractional linked-material consumption and yield-aware order material. |
