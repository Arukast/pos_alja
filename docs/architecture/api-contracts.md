# API Contracts

- **Status:** Target contract after Sprint Review 1. Implemented endpoints are tracked in `docs/requirements/implementation-gaps.md`.
- **Base path:** `/api/v1`.
- **Authentication:** Laravel Sanctum stateful cookie plus CSRF. No bearer tokens are issued by the SPA.
- **Format:** JSON only. Keys are `snake_case`.

## 1. Conventions

| Topic | Convention |
| :--- | :--- |
| Authentication | `GET /sanctum/csrf-cookie`, then `POST /api/v1/auth/login`. Session cookie is sent on subsequent requests. |
| CSRF | Send `X-XSRF-TOKEN` on unsafe methods. The SPA obtains it from the CSRF cookie. |
| IDs | UUID strings. |
| Money | Decimal strings with two places, e.g. `"125000.00"`, formatted by `App\Support\Decimal`. A material's branch override (`material_branch_stock.price`/`cost`) wins over the global `materials.price`/`cost` when present; a null override field or missing stock row falls back to the global value. |
| Dates | `Y-m-d` for filters and date fields; ISO-8601 for timestamps. |
| Pagination | `?page=`; every paginated list defaults to 20 rows. Response includes `data`, `links`, and `meta` (`current_page`, `last_page`, `per_page`, `total`). `per_page` is accepted only on `/products` (1-100) and `/backups` (1-50); out-of-range values return 422. |
| Sorting | `?sort=<allowed key>&direction=asc|desc` on every paginated list and on `GET /categories`, `GET /attribute-types`, and `GET /attributes`; each endpoint has its own allow-list (below). An unknown `sort` or an invalid `direction` supplied with `sort` returns 422; `direction` without `sort` is ignored and the default order applies. A bare `sort` with no `direction` means ascending; omitting `sort` keeps the endpoint's documented default order. A valid custom sort appends an `id` tiebreaker in the same direction for stable pages. Role-restricted keys return 422 for roles that cannot read the values. The three catalog master lists have no restricted keys and return `{data:[...]}` with no `links`/`meta` or `per_page`. |
| Errors | `{ "message": "...", "errors": { "field": ["..."] } }` with 401, 403, 404, 409, 410, 419, 422, or 429. |
| Language | All user-facing messages are Indonesian. Field names, route paths, enum values, and action codes remain English. |
| Error rendering | Framework-generated 401/403/404/500 on `/api/*` and `/broadcasting/*` render as `{"message": "..."}` in Indonesian. App-authored `abort()` messages with explicit **401/403** text are preserved; 404 route/model errors use the fixed message. 500 hides internals unless `APP_DEBUG=true`. 422 keeps `message` plus `errors`; 419 and 429 keep default rendering; non-JSON requests keep default rendering. |
| Branch scope | Derived from the authenticated user. Owner may use `branch_id=all` in reporting. |
| Rate limits | Named `api` limiter: 60/min per user or IP. `sensitive` limiter: 5/min on password routes. Login is 5 attempts per username + IP. |
| Broadcast auth | `POST /broadcasting/auth` with Sanctum session; private channels only. |

### Sorting keys by endpoint

All endpoints below except the three catalog master lists use the paginated envelope. `/categories`, `/attribute-types`, and `/attributes` return the collection envelope `{data:[...]}` with no `links`/`meta` and no `per_page`. The default order applies only when `sort` is absent; a bare `sort` is ascending (so `?sort=created_at` on `/audit-logs` is now ascending, while no `sort` still returns `created_at` descending). A restricted key is a 422 for the listed roles; roles not named may use it.

| Endpoint | Allowed `sort` keys | Default order (no `sort`) | Restricted keys |
| :--- | :--- | :--- | :--- |
| `/users` | `name`, `username`, `email`, `role`, `is_active`, `branch_id`, `created_at` | `name` asc | — |
| `/branches` | `name`, `code`, `address`, `phone`, `is_active`, `reseller_discount_percent`, `created_at` | `name` asc | `reseller_discount_percent`: manager, cashier, designer, production |
| `/categories` | `name`, `description`, `is_active` | `name` asc | — |
| `/attribute-types` | `name`, `slug`, `sort_order`, `is_active` | `sort_order` asc, then `name` asc | — |
| `/attributes` | `name`, `price`, `cost`, `is_active` | `name` asc | — |
| `/products` | `name`, `selling_unit`, `is_active`, `price`, `cost`, `created_at` | `name` asc, then `id` | `price`: production; `cost`: cashier, designer, production |
| `/materials` | `name`, `type`, `dimensions`, `unit`, `is_active`, `cost`, `price`, `created_at` | `name` asc | `cost`, `price`: production |
| `/stock-ledgers` | `logged_at`, `type`, `reason`, `branch_id`, `notes`, `reference_type`, `created_at` | `logged_at` desc | — |
| `/product-quantity-discounts` | `product_id`, `min_qty`, `discount_percent`, `created_at` | `product_id` asc, then `min_qty` | `discount_percent`: cashier, designer, production |
| `/customers` | `name`, `phone`, `email`, `address`, `institution`, `type`, `created_at` | `name` asc | — |
| `/invoices` | `invoice_number`, `created_date`, `deadline`, `pickup_date`, `status`, `pickup_status`, `source`, `branch_id`, `customer_id`, `designer_id`, `discount`, `dp_amount`, `accounts_receivable`, `grand_total`, `total_cost`, `total_profit`, `created_at`, `priority` | `created_date` desc, then `created_at` desc | `discount`, `dp_amount`, `accounts_receivable`, `grand_total`: production; `total_cost`, `total_profit`: cashier, designer, production. `priority` is unrestricted and every role may sort by it. Payment columns are not in the allow-list at all. |
| `/expenses` | `incurred_at`, `amount`, `description`, `cashier_name`, `payment_method`, `category`, `branch_id`, `created_at` | `incurred_at` desc | `amount`: designer, production |
| `/purchases` | `purchased_at`, `supplier`, `total_amount`, `notes`, `created_at` | `purchased_at` desc, then `created_at` desc | `total_amount`: cashier, designer, production |
| `/waste` | `logged_at`, `material_id`, `designer_id`, `operator_id`, `quantity`, `dimensions`, `created_at` | `logged_at` desc | — |
| `/production/queue` | `file_name`, `notes`, `area`, `quantity`, `ordered_at`, `status`, `pickup_status`, `created_at`, `priority`, `deadline` | `priority` desc, `deadline` asc (nulls last), `created_at` asc, then `id` | — |
| `/design/queue` | `priority`, `deadline`, `ordered_at`, `design_status` | `priority` desc, `deadline` asc (nulls last), `ordered_at` asc, then `id` | — |
| `/audit-logs` | `created_at`, `username`, `role`, `action` | `created_at` desc | — |
| `/backups` | `created_at`, `trigger`, `status`, `destination` | `created_at` desc | — |

The dashboard's embedded production queue calls the same query with no filters, so it also returns 20 rows. Branch scope is applied before sorting and is unchanged by these parameters.

## 2. Authentication

| Method | Path | Access | Purpose |
| :--- | :--- | :--- | :--- |
| POST | `/auth/login` | guest | Username, password, remember. 422 on failure, 429 when throttled. |
| POST | `/auth/logout` | authenticated | Invalidate session. 204. |
| GET | `/auth/me` | authenticated | User, role, branch. |
| PUT | `/auth/profile` | owner, manager | Name and email. |
| PUT | `/auth/password` | authenticated | Current password plus confirmed new password. 204. |
| POST | `/auth/confirm-password` | authenticated | Validate current password and record confirmation time. 204. |
| DELETE | `/auth/profile` | owner, manager | Current password required; sets `is_active = false`, then logs out and invalidates the session. 204. 422 when the owner is the last active owner. |

`UserResource` never returns `password` or `remember_token`.

Profile deactivation writes an `UPDATE` audit row with description `Menonaktifkan akun sendiri: {username}` and before/after `is_active`.

Login returns 422 with the generic `username` error (`auth.failed`) for invalid credentials, an inactive user, and a non-owner whose assigned branch is inactive, trashed, or missing. Owners skip the branch check; a non-owner with no branch keeps the previous behavior (login succeeds, and branch-scoped actions keep their documented 403/422/empty results).

`EnsureAccountIsActive` runs after `auth:sanctum` on every authenticated `/api/v1` route. An inactive user, or a non-owner whose assigned branch is inactive, trashed, or missing, gets `401` `{ "message": "Akun atau cabang Anda tidak aktif. Silakan hubungi pemilik." }` after the web guard logs out and the session and CSRF token are invalidated. Open Reverb sockets are not revoked; the next authenticated `/api/v1` request rejects the session, and broadcasts carry no money data. `/broadcasting/auth` is outside the `active` middleware, so a deactivated session can still re-authorize a private channel until its next authenticated `/api/v1` request.

## 3. Identity

### Branches

| Method | Path | Access |
| :--- | :--- | :--- |
| GET | `/branches` | owner |
| POST | `/branches` | owner |
| GET | `/branches/{branch}` | owner |
| PUT | `/branches/{branch}` | owner |
| PATCH | `/branches/{branch}/status` | owner |
| DELETE | `/branches/{branch}` | owner |

Branch create/update accept `reseller_discount_percent` (`0–100`, default `0`) and `settings`; the column and `settings.reseller_discount_percent` are kept in sync and read by pricing.

`PATCH /branches/{branch}/status` toggles `is_active` and writes an `UPDATE` audit row with before/after values; it is the normal SPA toggle. Branch store/update still accept `is_active` (`sometimes`, boolean), but the SPA omits it, so create defaults active and update preserves the current state. Soft-deleted branches are converted to visible inactive rows by `2026_11_26_140000_add_is_active_to_users_and_convert_trashed_branches.php`. `DELETE /branches/{branch}` remains an administrative escape hatch with no restore route.

### Users

| Method | Path | Access |
| :--- | :--- | :--- |
| GET | `/users` | owner all; manager own branch staff |
| POST | `/users` | owner; manager creates cashier/designer/production in own branch |
| GET | `/users/{user}` | owner; manager own branch staff |
| PUT | `/users/{user}` | same as show |
| PATCH | `/users/{user}/status` | owner any user except self; manager own-branch cashier/designer/production |
| DELETE | `/users/{user}` | owner (administrative; no SPA action) |
| POST | `/users/{user}/restore` | owner (administrative; no SPA action) |

`UserResource` includes `is_active` (boolean, default `true`). Store and update requests do not accept `is_active`; the status route, profile deactivation, and user restore change it. `branch_id` must reference a non-trashed branch.

`PATCH /users/{user}/status` toggles `is_active` and writes an `UPDATE` audit row with `before`/`after` `is_active`. An owner cannot toggle their own status (`422` on `is_active`); a manager targeting themselves is denied `403` by the policy before the service runs. The status route cannot emit the last-active-owner guard: a sole owner toggling themselves hits the self-toggle rule, and any other target implies a second active owner. The shared guard blocks profile deactivation (`is_active` key), `DELETE /users/{user}` (`user` key), and demotion through `PUT /users/{user}` (`role` key) with `Pemilik aktif terakhir tidak dapat dinonaktifkan, dihapus, atau diturunkan perannya.`, inside the caller's transaction with `lockForUpdate()`, and is tested at service level. `DELETE` and restore are owner-only administrative APIs with no normal UI; restore also sets `is_active = true`. Managers cannot create or manage owner/manager accounts or assign another branch. Passwords are never included in audit payloads.

## 4. Catalog And Inventory

| Method | Path | Access |
| :--- | :--- | :--- |
| GET | `/categories` | owner, manager |
| POST/PUT | `/categories`, `/categories/{category}` | owner |
| GET | `/attribute-types` | owner, manager |
| POST | `/attribute-types` | owner |
| PUT | `/attribute-types/{type}` (slug-bound) | owner |
| DELETE | `/attribute-types/{type}` (slug-bound) | none (404 tombstone; the row is kept) |
| GET | `/attributes` | owner, manager |
| POST/PUT | `/attributes`, `/attributes/{attribute}` | owner or manager (manager branch forced when omitted; a different branch is 403; branch immutable after creation) |
| POST | `/attributes/{attribute}/copy` | owner ({branch_id}) |
| GET | `/products` | owner, manager, cashier, designer, production (production reads products with no money keys: `price`, `cost`, and `tiers` are absent; outside production `tiers` goes only to owner/manager/designer); owner may pass `branch_id=<uuid>` |
| POST/PUT | `/products`, `/products/{product}` | owner any branch; manager own branch only |
| DELETE | `/products/{product}` | owner |
| POST | `/products/{product}/restore` | owner |
| POST | `/products/{product}/copy` | owner |
| GET | `/materials` | owner all; manager/production own branch |
| POST | `/materials` | owner; manager creates for own branch |
| PUT | `/materials/{material}` | owner |
| DELETE | `/materials/{material}` | owner |
| POST | `/materials/{material}/restore` | owner |
| POST | `/materials/{material}/copy` | owner ({branch_id, source_branch_id}) |
| POST | `/materials/{material}/stock` | owner, manager (manager branch forced) |
| POST | `/materials/{material}/adjustments` | owner, manager (manager branch forced) |
| POST | `/materials/{material}/activate` | owner, manager (branch-stock activation) |
| PATCH | `/materials/{material}/min-stock` | owner names the branch; manager own branch (other branch 403) |
| PATCH | `/materials/{material}/active` | owner (global active toggle) |
| PATCH | `/materials/{material}/branch-availability` | owner any branch; manager own branch (other branch 403; branchless manager denied) |
| PATCH | `/materials/{material}/branch-price` | owner any branch; manager own branch (other branch 403; branchless manager denied) |
| GET | `/materials/similar?name=` | owner, manager |
| GET | `/product-quantity-discounts` | owner, manager (global rows; no branch filter) |
| POST | `/product-quantity-discounts` | owner only |
| PUT/DELETE | `/product-quantity-discounts/{tier}` | owner only |
| GET | `/stock-ledgers` | owner all; manager own branch |
| GET | `/purchases` | owner all; manager own branch |
| POST | `/purchases` | owner, manager (manager branch forced) |

Categories accept `name`, `description` (nullable, max 255), and `is_active`; `GET /categories` also returns the derived `products_count` (soft-deleted products excluded), while `POST/PUT` return `{id,name,description,is_active}` only. `calculation_archetype` and `allowed_attribute_types` are omitted from category requests and `CategoryResource`. `DELETE /categories/{category}` is removed and returns 404. `DELETE /attributes/{attribute}` is removed and returns 404; `DELETE /attribute-types/{type}` is a 404 tombstone and the row is kept. Attribute types accept `name` (required, max 100, unique), `sort_order` (optional nullable integer, default `max(sort_order) + 1`), and `is_active` (optional boolean, default true). `slug` is generated from the name on create (lowercase, non-empty, unique with a numeric suffix on collision, capped at 100 characters) and is immutable; it is the route key. `GET /attribute-types` returns `{data:[...]}` ordered by `sort_order`, then `name` by default; `POST` returns `{attribute_type:{...}}` with 201 and `PUT` returns the updated type. `AttributeTypeResource` returns `id`, `name`, `slug`, `sort_order`, and `is_active`. Products accept `name`, `product_category_id`, `selling_unit` (`m2`, `pcs`, `lembar`, `roll`, `kg`, `liter`, `batang`), `is_active`, and `material_ids[]?` (UUIDs of compatible non-deleted materials), plus optional `price` and `cost` (`sometimes|numeric|min:0`, two-decimal `decimal(12,2)` columns defaulting to `0.00`, independent of each other and additive to the material/attribute price and cost) and `requires_material`, `uses_attributes`, and `requires_design` (`sometimes`, boolean, all defaulting to true) and `attribute_type_ids[]?`/`attribute_ids[]?` (UUIDs, `distinct`; types must exist, attributes must exist and not be soft-deleted). An omitted `price` or `cost` on update preserves the stored value; a create defaults it to `0.00`. `selling_unit` is validated with `Rule::in(MaterialUnit::VALUES)`; the stored column defaults to `pcs`, but a create request must send `selling_unit` and a missing key returns 422. This is a hard API break: a client sending only the legacy `pricing_type` key is ignored, so a create without `selling_unit` is 422. New type IDs must reference active `attribute_types`; new attributes must be active, belong to an active type, and be inside the final allowed types. IDs already mapped to the product stay valid on update even when now inactive. The two B2 pivot ID arrays (`attribute_type_ids`, `attribute_ids`) are synced to `attribute_type_product`/`attribute_product`, alongside the existing `material_ids`, in the same transaction as the product row, and writes are Owner-only (Manager gets 403). `ProductResource` returns `materials[]` (`{id,name}`), `material_ids[]`, `attribute_types[]` (`{id,name}`), `attribute_type_ids[]`, `compatible_attributes[]` (`{id,name,type,type_name}`), `attribute_ids[]`, `requires_material`, `uses_attributes`, and `requires_design`; the name arrays are display-only and the ID arrays stay authoritative. `ProductResource` also emits `price` (two-decimal string) to Owner, Manager, Cashier, and Designer and `cost` only to Owner and Manager; Cashier, Designer, and Production never receive `cost`, and Production receives neither field. Empty mappings mean all active types/attributes; `uses_attributes = false` disables attributes but keeps the mappings. Product create/restore records a single flat audit snapshot and only product update records `before`/`after`; both carry both flags, all three pivot ID arrays, and `price`/`cost`. Product create/update (not restore) invalidates `['quote-options']` in the SPA. Pricing formulas use `product.selling_unit`; only `m2` selects area (`width * length`) pricing. B2/B4 add no capability-write route: product flags, pivots, and the product's own base `price`/`cost` use `/products`, material and attribute price/cost edits use `/materials` and `/attributes`, and tiers use `/product-quantity-discounts`. Product base price/cost are global across branches; per-branch service pricing is deferred. Materials accept `name`, `product_category_id`, `type`, `dimensions`, `unit`, `cost`, `price`, `initial_stock`, and `min_stock`. `unit` is required on create and optional on update; allowed values are exactly `m2`, `pcs`, `lembar`, `roll`, `kg`, `liter`, and `batang`. The column defaults to `pcs`, and existing rows are backfilled; `m2` displays as `m²`. Attributes accept `name`, `type` (the `attribute_types.slug`; required, max 100, `exists:attribute_types,slug`), `branch_id` (create only; immutable after creation), `price`, `cost`, and `is_active`. Creating an attribute requires an active type; updating keeps the current type even when it is inactive, and a changed type must be active. `AttributeResource` adds `type_name` (the type's display name, or the raw slug when unresolved) and keeps the `cost` rule below. A manager omitting `branch_id` is forced to the manager's own branch; an explicit different branch returns 403. A manager may create a material; the action initializes `material_branch_stock` only for the manager's branch. A manager without a branch creates the material with no branch stock row. Material create and update requests are unchanged and do not accept `is_active`; availability changes only through the two availability PATCH routes described below. `MaterialResource` adds `is_active` at the top level and in each `stocks[]` row. `GET /materials` adds a top-level integer `available_total` for Owner and Manager: globally active, non-deleted materials, and when a branch is resolved it also requires an active branch-stock row there. An owner omitting `branch_id` (or sending `all`) gets the global-only count; a manager is forced to the own branch and a branchless manager gets 0. `available_total` ignores `search`, `low_stock`, `include_deleted`, and pagination. Production responses are unchanged: they omit `is_active`, `available_total`, and money. `AttributeResource` includes `cost` only for Owner and Manager; every other role, including cashier and production, receives attributes without `cost` (only designers can read quote options), while `price` stays.

`GET /categories`, `GET /attribute-types`, and `GET /attributes` accept two optional query parameters: `sort` (an allow-listed persisted column, listed in section 1) and `direction` (`asc` or `desc`). A bare `sort` is ascending; `direction` without `sort` is ignored and the default order applies. An unknown `sort` or an invalid `direction` returns 422 with `errors.sort` = `Invalid sort column.` or `errors.direction` = `Invalid sort direction.`; an array-valued `sort` also returns 422 under `sort`. Those two messages are generic English strings, a deviation from the otherwise Indonesian API validation copy that this change leaves as-is. A valid custom sort appends an `id` tiebreaker in the same direction. These three endpoints have no restricted keys, keep their existing role and branch rules, expose no new field, and return `{data:[...]}` without pagination links or `meta`.

Attribute create/update (`POST/PUT /attributes`) additionally accept `material_id` (`nullable|uuid|exists:materials,id`), an optional link to one material used for stock consumption at production start. Owners and Managers may set or clear it (`material_id: null`); a cashier, designer, or production request that includes the key is denied 403 by the FormRequest even if the actor could otherwise manage the attribute, and an unknown UUID returns 422 on `material_id`. `AttributeResource` includes `material_id` for every role that reads attributes, including designers through `/quotes/options` (where `cost` stays omitted). The linked material's `price`/`cost` is added to the attribute charge in quote and invoice pricing: a linked material contributes `(attribute.price + material.price) * count` to base price and `(attribute.cost + material.cost) * count` to unit cost; a missing or soft-deleted link contributes nothing. On `PUT /attributes/{attribute}`, an omitted `material_id` preserves the stored link; only an explicit `null` clears it. The Owner and Manager SPA forms send the key on both create and update, with an empty `Bahan` selection sent as `null`.

Material responses include `unit`, `current_stock`, `min_stock`, and `stocks` per branch for owner/manager. Production material responses omit `cost`, `price`, and per-branch price data, but include `unit`, `current_stock`, `min_stock`, and `is_low_stock`. The pricing-matrix endpoints are removed (404). Global product quantity tiers are paginated at 20 rows and ordered by `product_id`, then `min_qty`; `GET` is owner/manager and every write is owner-only (guest 401, cashier/designer/production 403). A tier accepts `product_id` (existing product UUID), `min_qty` (integer >= 1), and `discount_percent` (0–100); `(product_id, min_qty)` is unique, so duplicates and an out-of-range discount return 422. `POST` returns `{tier}` with 201, `PUT /product-quantity-discounts/{tier}` returns `{tier}`, and `DELETE` returns 204 and hard-deletes the row. `ProductQuantityDiscountResource` returns `id`, `product_id`, `product {id,name}`, `min_qty`, and `discount_percent` as a two-decimal string. Tiers have no branch or customer-type dimension; the highest eligible tier wins at quote time. The standalone tier endpoints remain unchanged and tested. In addition, product POST/PUT accept an optional `tiers[]` array of `{min_qty, discount_percent}` (with an optional `id` on update) written inside the product transaction; `min_qty` is an integer `1..100000` with `distinct`, and `discount_percent` is numeric `0..100`. Validation errors use dotted keys (`tiers.0.min_qty`, `tiers.1.id`, ...). A duplicate tier `id` or an `id` belonging to another product returns 422. On PUT, a missing `tiers` key or `tiers: []` deletes all tier rows; rows whose `id` is omitted are deleted, retained ids are updated, and id-less rows are inserted, with deletes before updates/inserts. `ProductResource` emits `tiers` (`id`, `min_qty`, `discount_percent` as a two-decimal string, ordered by `min_qty`) only to Owner, Manager, and Designer. Product create/update audit snapshots include the ordered `tiers` rows under the `tiers` key in both `before` and `after`. `MaterialResource.cost` and `MaterialResource.price` are already returned to Owner and Manager and are unchanged by the pembelian cost integration: no API field or migration was added, and the price<cost note is computed in the SPA.

`GET /materials?low_stock=1` returns only materials whose resolved branch stock has `current_stock <= min_stock`. For an owner with `branch_id=all`, the filter uses OR semantics: a material is returned when at least one branch is low. In that case the top-level `is_low_stock` is always null, even when the response loads one stock row, and each `stocks[]` row carries its own boolean `is_low_stock`. For a single resolved branch the top-level `is_low_stock` is a boolean. Each `stocks[]` row always carries its own boolean. Manager and production are forced to their own branch. The filtered list is paginated like the normal list.

Stock adjustment accepts exactly one of `new_quantity` (0-99999999.99) or `delta` (non-zero signed value, -99999999.99 to 99999999.99), plus `reason` (3-255 characters). `branch_id` is required for an owner and forced from the manager's account. It writes a `stock_ledgers` row of type `adjustment` with the reason and actor, and an activity log entry. The resulting stock must stay between 0 and 99999999.99; a negative result, a zero delta, both or neither mode, or a value over the cap is 422. The response is `{ material: MaterialResource }` with the updated stock, not the ledger row. For an owner adjusting one branch, the updated value appears in `stocks[]`; the top-level `is_low_stock` may be null when several branch rows are loaded. `POST /materials/{material}/stock` remains for a quick positive restock and writes ledger type `restock`.

`PATCH /materials/{material}/min-stock` accepts `min_stock` (0-99999999.99, at most two decimals) and `branch_id` (a UUID). The owner must name the branch; a manager omitting it is forced to the manager's own branch, an explicit different branch returns 403, and a manager without a branch is denied. It updates only `material_branch_stock.min_stock` on an existing row; a missing branch-stock row returns 422 on `branch_id` and is not created. The action writes no `stock_ledgers` row and no activity log, and `current_stock` is unchanged. The response is `{ material: MaterialResource }` with the updated threshold. For an owner whose response loads multiple branch rows, the top-level `min_stock` is `null` and the updated value appears in `stocks[]`; the manager response resolves only the own-branch row and exposes its `min_stock` at the top level.

`PATCH /materials/{material}/active` accepts `is_active` (required boolean) and is Owner-only; other roles get 403 and a missing or non-boolean value gets 422. It locks the material, writes one `UPDATE` audit row with the `is_active` before/after, and leaves stock, ledger, and other master fields untouched. The response is `{ material: MaterialResource }`. The audit row inherits the actor's `branch_id` (null when the owner has no branch).

`PATCH /materials/{material}/branch-availability` accepts `is_active` (required boolean) and `branch_id` (required for an owner, UUID, existing). A manager is forced to the own branch; an explicit different branch is 403 and a branchless manager is denied. An owner omitting `branch_id`, an unknown branch, or a missing branch-stock row returns 422 on `branch_id`, and no row is created. It locks the stock row, updates only `is_active`, and writes no audit row and no stock-ledger row; `current_stock` and `min_stock` are unchanged (accepted FR25 debt). The response is `{ material: MaterialResource }`.

`POST /materials/{material}/activate` creates the branch-stock row when it is missing and sets `is_active = true` on an existing inactive row. Its `ACTIVATE` audit payload keys are unchanged; when the row exists, stock is unchanged and no ledger row is written.

`PATCH /materials/{material}/branch-price` accepts `branch_id` (required UUID, existing branch), `price`, and `cost` (each required numeric `0..999999999.99`). Owner may target any branch; a manager is forced to their own branch and an explicit other branch returns 403 (a branchless manager is denied). Missing or invalid fields return 422. Inside one transaction `MaterialBranchStock::updateOrCreate()` writes the two overrides and an `UPDATE` audit row with `{branch_id, price, cost}` and the actor's branch; creating a missing stock row gives it zero stock and `is_active = true`. Audit payload money is the raw submitted string, not the normalized two-decimal value. The response is `{material: MaterialResource}`. **Write-response asymmetry:** this endpoint pins `resolved_stock_branch_id` on its response, so an owner sees the override just written; the other material write responses (`min-stock`, `active`, `branch-availability`, `activate`, `stock`, `adjustments`, and `copy`) do not pin it, so an owner without a resolved branch sees global master `price`/`cost` even after a branch override write, while a manager always sees their own branch override. `stocks[].price`/`stocks[].cost` are two-decimal strings or `null`; a deactivated branch-stock row still supplies override money in pricing.

`POST /products/{product}/copy` and `POST /attributes/{attribute}/copy` accept `{branch_id}` and return `201 {product: ProductResource}` / `201 {attribute: AttributeResource}` for a new row in the target branch. Product copy clones composition, pivots, and tiers; attribute copy clones name, type, money, `material_id`, and active status. `POST /materials/{material}/copy` accepts `{branch_id, source_branch_id}` with `different:branch_id`, resolves the source branch's effective money through `MaterialPricing::effective()`, and returns `201 {material: MaterialResource}` for the source material after the write. A new target stock row is created with zero `current_stock` and `min_stock`; an existing target row keeps both values and is set active. All three writes are Owner-only, audited as `CREATE` (product and attribute copies include `source_id` plus before/after; material copy includes `source_branch_id`, resolved `price`/`cost`, and `created_stock_row`), and broadcast `OrderUpdated` on the target branch via `SafeBroadcast`. The SPA copy modals hide the source branch, but there is no `unique(name, branch_id)` index, so the server accepts a same-branch copy; with a single branch the modal offers no target and submit stays disabled.

`GET /products` accepts an additional owner-only `branch_id` filter: a UUID returns only that branch's product rows, while `all` or an omitted value returns every branch; non-owners are always forced to their own branch and a non-owner `branch_id` is ignored. Product writes accept `branch_id` (`sometimes|uuid|exists:branches,id`): an owner create must name a branch (else 422 from `BranchScope::writeBranchId()`), a manager is forced to their own branch on create/update and gets 403 when naming another branch or updating another branch's product. `ProductResource` now includes `branch_id` and `branch_name` for every role; money visibility (`price` for Owner/Manager/Cashier/Designer, `cost` for Owner/Manager, `tiers` for Owner/Manager/Designer, nothing for Production) is unchanged. Product delete/restore and all copy actions remain Owner-only.

### Purchase Rules

- `GET /purchases` is paginated at 20 rows by default and ordered by `purchased_at` descending, then `created_at` descending when `sort` is absent; its `sort`/`direction` keys are listed in section 1. An owner omitting `branch_id` (or sending `all`) gets all branches. A manager is forced to their own branch. Cashier, designer, and production get 403; a manager with no branch also gets 403.
- `POST /purchases` requires `idempotency_key` (UUID) and `items` (1-50 lines). `branch_id` is required for an owner and forced for a manager. `purchased_at` is date-only (`Y-m-d`), optional and not after today; any other format, including an ISO timestamp, returns 422. `supplier` is optional max 255; `notes` optional max 1000. Each line has `material_id` (active, non-deleted material), `quantity` 0.01-999999.99, and `unit_cost` 0-9999999.99.
- The server computes each line `subtotal` with integer-cent arithmetic, rounds every line to two decimals, and sums the rounded lines into `total_amount`. Client subtotals and totals are ignored.
- One transaction creates the purchase and items, increments branch stock, writes one `stock_ledgers` row per line (`type=purchase`, `reference_type=purchase`, `reference_id`, actor), and writes an activity log entry. A missing branch stock row is created with `min_stock=0`. Duplicate material lines are allowed as separate lines and each increments stock. For a fresh purchase, each line's positive `unit_cost` is also written to the purchasing branch's `material_branch_stock.cost` override inside the same transaction (last positive line wins for a repeated material; `unit_cost = 0` is skipped), and a failure rolls the cost write back with the purchase. The global `materials.cost` is unchanged; pricing and reporting resolve the branch override first and fall back to the global master per field.
- The unique key is `(branch_id, idempotency_key)`. A replay in the resolved branch returns the stored purchase with 200 and no stock or ledger change, even when the payload differs, provided the new payload still validates; an invalid payload returns 422 before the replay lookup. A new purchase returns 201. The replay lookup is branch-scoped, so a manager cannot read another branch's key. An idempotent replay performs no cost write.
- The response is `{ purchase: PurchaseResource }`. Fields: `id`, `branch {id,name}`, `user {id,name}`, `purchased_at` (`Y-m-d`), `supplier`, `total_amount`, `notes`, `items[]` (`id`, `material {id,name,unit}`, `quantity`, `unit_cost`, `subtotal`), and `created_at`. Purchase history keeps the name and unit of a soft-deleted material. The `{ purchase: PurchaseResource }` shape and `MaterialResource` are unchanged; the price<cost note is computed client-side from the returned `cost`/`price` strings.
- There is no purchase detail, update, or delete route. Purchases are immutable after creation and there is no reversal flow.
- Over-cap values, a soft-deleted material, or an invalid payload return 422.

### Stock Ledger Rules

- `GET /stock-ledgers` is owner all; manager own branch.
- `StockLedgerResource` returns `id`, `branch_id`, `branch`, `material {id,name,unit}`, `type`, `reason`, `user {id,name}`, `reference_type`, `reference_id`, `logged_at`, `initial_stock`, `added_stock`, `used_stock`, `wasted_stock`, `remaining_stock`, and `notes`.
- `type` is one of `initial`, `purchase`, `usage`, `usage_reversal`, `waste`, `adjustment`, or `restock`. Legacy rows may have a null `type`, `user`, and reference. `usage_reversal` is written when a failed processing order returns its net usage; it references the order and records `added_stock`.

`GET /products` uses server-side pagination at 20 products per page by default (`meta.per_page = 20`); `per_page` accepts 1-100 (above 100 is 422) so admin selects can request a full active catalog in one page. Its `sort`/`direction` keys and role restrictions are listed in section 1. It supports `search` (case-insensitive match on product name and category name), `category_id`, `is_active` (`1`/`0`), and `include_deleted` (`owner` only). `GET /quotes/options` returns active categories only; active products in an active or null category; globally active materials in an active category with an active branch-stock row in the designer's branch; and active attributes unless `include_inactive_attributes=1` (still branch-scoped). It also returns `attribute_types` (all types, ordered by `sort_order`, then `name`) so the SPA can render one select per active type. Attribute objects include `type_name`. Its categories omit `products_count`; product `category` objects include `is_active`, while quote-option material categories return only `{id,name}`. The top-level `materials` list is authoritative for availability. `products[].materials` and `products[].material_ids` are the compatible-material mapping and may still include globally or branch-inactive materials. Each product also carries `requires_material`, `uses_attributes`, `requires_design`, `attribute_type_ids[]`, `attribute_ids[]`, and the display-only `attribute_types[]`/`compatible_attributes[]` name arrays, plus a two-decimal `price` (default `0.00`) and no `cost` for designers. Options are not filtered by those mappings; the Designer SPA filters the selects, and the quote/invoice API enforces compatibility server-side. Attribute objects omit `cost` for designers and keep `price`. Product `price` is additive to the selected material/attribute price in the authoritative quote formula; product `cost` is never exposed here. Each product's `tiers` array is present only for Owner, Manager, and Designer; Cashier and Production responses omit the key entirely. `GET /categories` includes `description`, `is_active`, and the derived `products_count` (soft-deleted products excluded).

## 5. Sales

| Method | Path | Access |
| :--- | :--- | :--- |
| GET | `/customers?search=&page=` | owner, manager, cashier, designer |
| POST | `/customers` | owner, manager, designer |
| PUT | `/customers/{customer}` | owner, manager, designer |
| GET | `/quotes/options` | designer |
| POST | `/quotes` | designer |
| POST | `/invoices` | designer with a branch |
| PUT | `/invoices/{invoice}/items` | designer, branch-scoped; only before production and not fully paid |
| GET | `/invoices` | all roles, branch-scoped |
| GET | `/invoices/{invoice}` | all roles, branch-scoped |
| GET | `/invoices/{invoice}/ticket` | all roles, branch-scoped (money-free) |
| POST | `/invoices/{invoice}/down-payments` | cashier |
| POST | `/invoices/{invoice}/settlements` | cashier |
| POST | `/invoices/{invoice}/pickup` | cashier |
| GET | `/invoices/{invoice}/receipt` | owner, manager, cashier, designer; branch-scoped |
| POST | `/invoices/{invoice}/cancel` | owner any branch; manager own branch |
| PATCH | `/invoices/{invoice}/follow-up` | owner any branch; manager own branch |
| PATCH | `/orders/{order}/design-status` | designer own branch (claimant only; implicit claim on unclaimed `0 -> 1`); owner all; manager own branch (any direction, no claim transfer) |
| POST | `/orders/{order}/design-claim` | designer own branch; unclaimed design status `0` or `1` |
| DELETE | `/orders/{order}/design-claim` | owner all; manager own branch; any design status |
| GET | `/design/queue` | owner all; manager, designer own branch |
| PATCH | `/orders/{order}/priority` | owner all; manager, designer own branch |
| GET | `/expenses` | owner all; manager, cashier own branch (voided rows included with a `voided_at` value) |
| POST | `/expenses` | owner, manager, cashier (cashier `Cash` only) |
| POST | `/expenses/{expense}/void` | owner any branch; manager own branch; others 403 |

### Customers

- `GET /customers?search=&page=` is server-side paginated at 20 rows per page and returns the paginated envelope `{data, links, meta}` with `meta.per_page = 20`. `search` is NOT trimmed in `CustomerList` (the SPA trims only its product-search input); it matches `name` with a case-insensitive `whereLike` and `phone` with a raw `like` that stays case-sensitive on PostgreSQL (digits are unaffected). Rows are ordered by `name`, or by the allowed `sort`/`direction` pair from section 1. Each `data[]` record carries `id`, `name`, optional `phone`/`email`/`address`, the legacy primary `institution`, the full `institutions: string[]` list, and the customer price class `type` (`Reguler`/`Reseller`). Guests get 401 and production gets 403.
- On create, the shared `/customers` SPA page issues up to two 20-row list requests (`search` = entered name and, when non-empty, `search` = entered phone), merges rows by id, and confirms `Pelanggan dengan nama atau telepon ini sudah ada. Tetap simpan sebagai pelanggan baru?` when a returned name equals the entered name case-insensitively or a phone equals it exactly. Cancelling aborts the save; confirming proceeds. A rejected lookup is ignored (fail-open), only the first 20 rows of each search are inspected, and no trim or locale normalization is applied to the comparison. This advisory check is client-side only; the API has no uniqueness constraint on name or phone.
- Institution labels are exactly, in order: `Masyarakat/Retail`, `Sekolah`, `Universitas`, `Pemerintahan`, `Bisnis/Perusahaan`, `Organisasi/Yayasan`. `Customer::INSTITUTIONS` on the server and `CUSTOMER_INSTITUTIONS` in the SPA must both use this list.
- `POST /customers` requires `name` plus either `institutions` (non-empty array of allowed labels) or the legacy singular `institution` (one allowed label); when both are sent, `institutions` wins. Labels are deduplicated and sorted into constant order; the first normalized label is mirrored into `institution`. Phone, email, and address are optional; `type` is optional and accepts `Reguler` (default) or `Reseller`. Owner, manager, and designer may create; cashier and production get 403, guests 401. An unknown label returns 422 on `institutions` (or `institutions.0`) or `institution`; an empty/missing label pair returns 422. A successful create writes an `ActivityLog` `CREATE` row with actor, role, and branch and returns `{customer: CustomerResource}` with 201.
- `PUT /customers/{customer}` is **full replacement**, not a patch: the server rewrites `name`, `phone`, `email`, `address`, `institution`, `institutions`, and `type` from the request. Omitted optional fields become null and an omitted `type` resets to `Reguler`; send the complete desired state. It uses the same validation pair and label precedence as `POST`, resolves the route-model binding to 404 for an unknown UUID, and writes one `UPDATE` `ActivityLog` row with the actor, role, branch, and the resulting `institutions`. Access mirrors create (owner, manager, designer; cashier/production 403, guest 401). Invalid labels return 422 and write no audit row. The response is `{customer: CustomerResource}` with 200.
- Customers are global: neither index, create, nor update applies a branch filter. The no-branch non-owner write gap is recorded as remaining debt in `docs/requirements/implementation-gaps.md`.

### Quote And Invoice Input

`POST /quotes` accepts `product_id`, `material_id` (nullable), `selected_attributes[]?`, `quantity`, `width?`, `length?`, and `customer_type?`. `material_id` is required when the product has `requires_material = true` and must be absent or null when it is false; the controller uses `$data['material_id'] ?? null` and skips `MaterialAvailability` when null. Product capability material errors (missing/incompatible material, material on a no-material product) return 422 on `material_id`; product capability attribute errors (attribute outside the allowed types/compatible attributes, or any attributes on a `uses_attributes = false` product) return 422 on `selected_attributes`. Request-validation failures on unknown IDs stay under `selected_attributes.*`; inactive/branch-inactive/duplicate attribute errors and product/service errors stay on `quote`; availability errors stay on `material_id`. No client flag widens these checks. It returns `quote` with `unit_price`, `area`, `quantity`, `quantity_discount_percent` (the applied tier as a decimal string), `discount_amount` (the total discount as a decimal string), and `subtotal`: `unit_price = (products.price + materials.price + sum((selected attributes.price + linked material.price, or 0) * count)) * (1 - reseller%/100)` for Reseller lines, `subtotal = unit_price * charge_multiplier * (1 - highest eligible tier%/100)`, where `charge_multiplier = max(area * quantity, 1)` for `selling_unit = m2` with `area = width * length`, and `charge_multiplier = quantity` for every other unit. The 1 m² minimum applies only to the chargeable multiplier: `quote.area` stays the geometric `width * length` (a 0.25 m² line reports `0.25`) and production stock stays raw `area * quantity`. `products.price` defaults to `0.00` and is additive to the material/attribute price; the reseller, charge-multiplier, and tier order is unchanged. Cost mirrors `products.cost + materials.cost + sum((selected attributes.cost + linked material.cost, or 0) * count)` multiplied by the same charge multiplier without commercial discounts. Cost, profit, pricing identity, and tier identity are never returned to the designer. Attribute selection is dynamic across all active types and limited to one attribute per type; there is no fixed cap (no `max:3`). `customer_type` defaults to `Reguler`. It returns 422 on `material_id` when the material is globally inactive, soft-deleted, missing, or has no active branch-stock row in the designer's branch. An unknown attribute ID returns 422 under `selected_attributes.*`; an attribute or type that is inactive, belongs to another branch, or repeats a type returns 422 under `quote`. `GET /quotes/options` returns categories, products, materials, and attributes, filtered to active catalog entries; pass `include_inactive_attributes=1` to keep inactive attributes visible in the designer edit page.

`POST /invoices` accepts `customer_id`, `institution?`, `discount?`, `deadline?`, `source?` (`Offline`/`Online`), and `items[]` with `product_id`, `material_id` (nullable), `file_name?`, `notes?`, `width?`, `length?`, `quantity`, `selected_attributes[]?`, `priority?` (integer `1`-`3`; `1 Normal`, `2 Tinggi`, `3 Urgent`; omitted defaults to `1`), `is_manual_price`, `unit_price?`, and `cost?`. A value outside `1`-`3` returns 422 on `items.{index}.priority`; the earlier scales and their defaults are superseded by the 2026-12-01 normalization and compression. The legacy `pricing_id` key is ignored; a line without `product_id` is 422 on `items.{index}.product_id`. Attribute selection follows the same dynamic one-per-type rule as `/quotes`. Order rows persist `width`, `length`, `selected_attributes`, and the server-computed identity/money snapshots so later edits can reprice from the saved specifications. The optional `institution` is the per-order institution choice: it must be one of that customer's `institutions` (or the legacy singular `institution` for an unbackfilled row) and is stored as a snapshot on `invoices.institution`.

Both `/quotes` and each `/invoices` item accept an optional `attribute_quantities` map keyed by attribute UUID with strict integer values `1..1000`. `prepareForValidation()` lowercases all keys; `AttributeQuantities::normalize()` then keeps only selected attributes and drops invalid entries before pricing and persistence. A key that is not a UUID or is not present in that line's `selected_attributes` returns 422 on `attribute_quantities` (quotes) or `items.{index}.attribute_quantities` (invoices) with `Kunci jumlah atribut tidak valid.` or `Jumlah hanya dapat ditentukan untuk atribut yang dipilih.`; a numeric string, a non-integer, or a value outside 1..1000 returns 422 under `attribute_quantities.{attribute_id}` or `items.{index}.attribute_quantities.{attribute_id}`. An omitted count defaults to `1`. The count multiplies the attribute's combined `price`/`cost` and linked material `price`/`cost` in `QuotePricingService`; an unlinked attribute contributes only its own values. The map is persisted on `orders.attribute_quantities`, participates in the invoice-edit whole-unchanged-line signature, and is returned by `OrderResource`. On an invoice edit that omits `attribute_quantities`, the stored map is re-normalized against that line's `selected_attributes`, so keys for attributes no longer selected are dropped. Invoice create validates `selected_attributes[]` with `distinct` and stores every id lowercased. The count is per unit (per banner), not per square meter: it scales price/cost, and because attribute add-ons are folded into base price and unit cost they inherit the `m2` charge multiplier including its 1 m² floor, while production stock deducts raw `area * quantity` for the order material and `count * line quantity` with no area factor for a linked material.

`PUT /invoices/{invoice}/items` (designer, own branch) replaces the desired item list. Each update item accepts `id?` for an existing order, `product_id`, `material_id` (nullable), `file_name?`, `notes?`, `width?`, `length?`, `quantity`, `selected_attributes[]?`, and `priority?` (integer `1`-`3`, validated on every supplied line). When `priority` is omitted a new line defaults to `1`, while an unchanged line keeps its stored value; an out-of-range value returns 422. An update item also accepts `attribute_quantities`, validated and defaulted as on invoice create; an omitted key preserves the stored count map, and a changed count makes the line fail the grandfather check described below. An update item may reuse an inactive material already on the locked existing invoice, including a new line with that material; another unavailable material returns 422 on `items.{index}.material_id`. A soft-deleted material is always rejected, even when an existing order used it. The material allowance applies only to inactive-but-present materials and is material-level and server-derived from the locked existing orders; no client field widens it. The update also keeps any inactive attribute or inactive attribute type already selected anywhere on the locked existing invoice (invoice-wide allowance, server-derived, no client flag). Another inactive or unavailable attribute returns 422 on `items.{index}.selected_attributes`, duplicate attributes of one type are rejected, and there is no fixed selected-attribute cap. The action also accepts an optional `deadline`; when the key is absent the stored deadline is preserved, while an explicit `null` clears it.

`GET /invoices/{invoice}` includes each order's own `product_id`, `product`, `material_id`, `material` name (resolved with `withTrashed()`, so a soft-deleted material still shows its name), `customer_type`, `selected_attributes`, `attribute_quantities`, geometry, `requires_design`, `design_status`, `design_approved_at`, `designer_id`, `designer` (when loaded), `priority`, and money snapshots; there is no `pricing` object. `unit_price`, `subtotal`, `quantity_discount_percent`, and `discount_amount` are visible to owner/manager/designer, while `cost` and `profit` are owner/manager only; cashier and production see no per-line money fields. The designer edit page derives `selling_unit` (one of the seven SATUAN values) from the product in `/quotes/options`; only `m2` selects area (`width * length`) pricing. Lines created before B4 keep their money snapshots but render null product/material identity. `GET /invoices` (the `/api/v1/invoices` list endpoint) eager-loads `orders` for all roles: non-production roles receive the safe `OrderResource` (order-owned product/material identity, `status`, `is_manual_price`, and money allowed for the role, with no `pricing` object), while production receives the money-free `ProductionOrderResource` subset; `GET /invoices/{invoice}` remains the detail endpoint that loads the full order snapshots.

Server rules:

- New quote and invoice lines require a globally active material with an active branch-stock row. `POST /quotes` returns 422 on `material_id` and `POST /invoices` returns 422 on `items.{index}.material_id` for an inactive, branch-inactive, soft-deleted, or missing-stock material, including manual-price lines. The invoice-edit allowance above is the only exception.
- Invoice create and item updates enforce the product's own composition: a `null` `material_id` is accepted only for a product with `requires_material = false`; a non-null material requires a material product and must be compatible; `uses_attributes = false` rejects new attributes under `items.{index}.selected_attributes`; allowed types/compatible attributes are enforced. Material requirement and compatibility errors return 422 on `items.{index}.material_id`; product errors return 422 on `items.{index}.product_id`; capability attribute errors return 422 on `items.{index}.selected_attributes`. A null-material line skips the availability check; active product, positive quantity, branch reseller percent, and tier eligibility still apply.
- An invoice edit grandfathers only a whole unchanged line: the locked order's `product_id`, `material_id`, and normalized (lowercased, de-duplicated, sorted) `selected_attributes` set plus the normalized `attribute_quantities` map must all match. Unchanged lines skip the product capability checks and keep the locked-order-derived inactive material/attribute allowances. Any new line, changed product, changed material, or changed/added selection is enforced; no client field or flag widens the grandfather decision. `selected_attributes` in the request is used for the comparison, while the signature is derived from locked orders.
- Invoice edits interact with the design claim: a whole unchanged line keeps `designer_id`, `design_status`, `design_approved_at`, and `priority`, while a new or changed line clears the claim (`designer_id = null`) and resets the design fields. For a designer actor, changing a line claimed by another designer or omitting a claimed line (dropping it from the list) returns 409 `Desain sudah diambil oleh {name}.` (fallback `desainer lain`). The guard is inside the locked transaction, runs before any quote or write for that line, and leaves the invoice unchanged; owner/manager do not have the invoice-edit ability and are unaffected.
- `QuotePricingService::calculate()` recomputes base, both discounts, reported geometric area, the charge multiplier (with the 1 m² floor for `m2`), cost, profit, and `discount_amount`; client prices are ignored unless `is_manual_price` is true, and even then the server persists the snapshot and recomputes totals.
- Manual-price lines (`is_manual_price = true`) are an explicit override of server pricing: `CreateInvoice` uses the submitted `unit_price`/`cost` with raw `area` for `m2` and skips the reseller, charge-multiplier, and tier chain, so the 1 m² floor does not apply to them; it applies only to server-computed lines. `UpdateInvoiceItems` returns 409 `Invoice dengan harga manual tidak dapat diubah.` for an invoice containing a manual-price line, so no edit reprices it.
- Invoice creation reads the customer type from the customer record. The branch reseller percent applies to Reseller lines and the highest eligible product tier applies to every line; both percentages and the combined `discount_amount` are snapshotted on each order.
- Invoice creation resolves the allowed labels from `customer.institutions`, falling back to `[customer.institution]` for legacy rows. A requested `institution` outside that set returns 422 on `institution` (`Institusi tidak termasuk pilihan pelanggan ini.`) and creates no invoice; when omitted, the first allowed label is used, including for legacy labels outside the six-label allow-list. The SPA therefore omits the field when the selected label is not in `CUSTOMER_INSTITUTIONS`, so an unbackfilled legacy label still produces a valid invoice. The chosen label is stored on `invoices.institution`. `InvoiceResource` returns this snapshot as the nested `customer.institution`, falling back to the live customer label for legacy invoices, so later customer edits never rewrite existing invoice history. No top-level invoice field, receipt field, ticket field, or print change is introduced.
- Manual lines require both `unit_price` and `cost`; `unit_price` must be positive, `cost` must be non-negative, and `cost` must not exceed `unit_price`.
- `selected_attributes[]` is the only attribute selection: every selected active attribute contributes its own `price`/`cost` to the computed base; a deactivated attribute is accepted only for an unchanged invoice line already using it. Legacy `finishing_id`/`cut_id`/`display_id` keys are not request fields. The selection is persisted on `orders.selected_attributes`; there is no `order_attributes` snapshot table.
- Discount cannot exceed the computed subtotal.
- Invoice numbers use the unique branch code and a per-branch daily sequence.
- Invoice creation and item updates lock the invoice and its order rows in a transaction. Item updates recalculate line quotes and invoice totals on the server, preserve payment rows, and audit before/after totals and item IDs.
- An invoice item update is rejected with 409 when any order is already in production, the invoice is fully paid, or any existing order has `is_manual_price` set; manual lines are never repriced at list price.
- An invoice item update is rejected with 422 when the discount exceeds the new subtotal or the new total is less than the amount already paid.
- Production may read the invoice detail only with money fields redacted; the 80 mm receipt is denied to production, while the money-free production ticket is available to every role.

Customer input requires `name` and at least one institution label via `institutions[]` or legacy `institution`; `phone`, `email`, `address`, and `type` are optional. `type` defaults to `Reguler` and accepts `Reguler` or `Reseller`. Institutions: `Masyarakat/Retail`, `Sekolah`, `Universitas`, `Pemerintahan`, `Bisnis/Perusahaan`, `Organisasi/Yayasan`. Both POST and PUT follow the rules in the Customers section above, including `institutions` precedence and PUT full-replacement semantics.

### Invoice List Filters

- `GET /invoices` accepts `status` (`0`, `1`, `2`, or `3`; 422 otherwise), `pickup_status` (`0`/`1`), `unpaid` (boolean), `follow_up` (boolean), `search`, and the endpoint `sort`/`direction` keys, now including `priority`. Branch and role gating is unchanged.
- `?sort=priority&direction=asc|desc` is valid for every role and is not a money-restricted key. Invoices are ordered by the portable correlated expression `COALESCE(MAX(orders.priority), 1)` over their own orders, so an invoice with no orders sorts as priority `1`; ties break by `created_date`, `created_at`, and `id` in the requested direction. Branch scope is applied before sorting, the subquery adds no join, and production still receives the money-free `ProductionInvoiceResource`. A bare `sort=priority` means ascending; omitting `sort` keeps the unchanged `created_date desc, created_at desc` default so cashier pickup and payment lists are unaffected.
- The owner/manager Pesanan and designer Daftar Pesanan SPA lists send `sort=priority&direction=desc` on mount and expose a clickable Prioritas header; the production and design queues keep their existing priority-first defaults.
- `unpaid=1` filters `status IN (0, 1)`; `status=3` filters cancelled invoices; `follow_up=1` filters flagged invoices. Filters combine, so a contradictory pair returns no rows.
- Both the list and the detail use `InvoiceResource`, which returns `follow_up` and `follow_up_note` in addition to `status`, `pickup_status`, and `pickup_date` (`cancelled_at` and `cancel_reason` are added by cancellation). Production receives `ProductionInvoiceResource` (or `ProductionOrderResource` inside it) with no money keys.
- The cashier payments page sends `unpaid=1` and keeps `showSummary={false}`; the list is server-filtered, so pagination meta and rows agree.

### Payment Rules

- Down payments cannot exceed the receivable.
- Settlement amount is computed server-side as `receivable - discount`.
- A first down payment on an invoice with `dp_amount = 0` must be at least `round(grand_total * 0.7, 2)`; a lower amount returns 422 on `amount` with `DP pertama minimal 70% dari total pesanan.` The check runs under the invoice lock after the greater-than-zero check and before the receivable cap. Once `dp_amount > 0`, later down payments skip the floor and only need to be greater than zero and within the receivable.
- Because the floor is keyed on `dp_amount = 0` rather than on the payment type, a legacy invoice whose receivable was reduced by non-DP `partial` payments but has no `down_payment` row cannot take a first DP when `round(grand_total * 0.7, 2) > accounts_receivable`; the minimum check runs before the receivable cap, so it returns the 70% 422. Such an invoice must be closed by settlement. No backfill or retroactive rejection is applied.
- `cash_received` is `required|numeric|min:0` on `POST /invoices/{invoice}/settlements` for every method (`Cash`, `Transfer`, `QRIS`) and must be at least the server-computed settlement amount (`max(0, receivable - discount)`, rounded to two decimals). A missing or null value returns 422 on `cash_received` with `Kolom uang diterima wajib diisi.`; a lower value returns 422 with `Uang diterima kurang dari jumlah pelunasan.`. Cash above the amount is accepted as change, and `cash_received = 0` is valid when the amount is zero. `SettleInvoice` persists the sent value for `Cash` but forces the server-computed amount for `Transfer`/`QRIS`, so a non-SPA excess can never become change; every method still stores a two-decimal `payments.cash_received`. `RegisterDownPayment`/`SettleInvoice` leave the payment audit payload unchanged.
- On `POST /invoices/{invoice}/down-payments`, `cash_received` stays optional (`nullable|numeric|min:0`): it is stored only for `Cash`, a short Cash value returns 422 on `cash_received` (`Uang diterima kurang dari jumlah pembayaran.`), and `Transfer`/`QRIS` values normalize to null.
- `PaymentResource` returns `amount`, `cash_received`, and `change_amount` as two-decimal strings (both null for legacy rows with no stored cash), plus `payment_method`, `type`, `cashier_name`, `cashier_id` (from `payments.user_id`, nullable for legacy rows), and timestamps. `change_amount = max(0, cash_received - amount)` is computed on read and never persisted; it is display-only. Cash therefore returns real change and `Transfer`/`QRIS` return `'0.00'`. The nota uses only the latest payment (greatest `created_at`, `id` tie-break) for its method/type/cashier/timestamp block and prints no tender row at all. `Kembali` is printed only when that payment's derived `change_amount` is non-null and greater than zero; a legacy null cash row or a zero change prints no `Kembali` row. The DP line is labelled `DP (QRIS)`, `DP (Tunai)`, or `DP (Transfer)` when all `down_payment` rows share one method and plain `DP` otherwise. Production receives neither money key; `cashier_id` is an identity key and does not widen any role's money visibility.
- The invoice row is locked during payment and pickup.
- A paid invoice has `status=2` and zero receivable.
- Pickup (`POST /invoices/{invoice}/pickup`) is cashier-only and branch-scoped. It accepts an optional `pickup_date` (ISO-8601 datetime, `before_or_equal:now`, 422 when in the future) and defaults to `now()`. It requires invoice `status = 2` and `pickup_status = 0`; an unpaid, cancelled (`status = 3`), or already picked-up invoice returns 422.
- In the same transaction pickup sets `pickup_status = 1` and the same `pickup_date` timestamp on the invoice and every related order, writes a `PICKUP` audit row with the before/after status and timestamp plus the order ids, and broadcasts `OrderUpdated`. The response is `{invoice: InvoiceResource}`.
- A cancelled invoice (`status = 3`) rejects down payments, settlements, pickup, and item edits with 422.

### Receipt

- `GET /invoices/{invoice}/receipt` (owner, manager, cashier, designer; branch-scoped; production 403) returns `{invoice: InvoiceResource}` for the product-first 80 mm nota. It eagerly loads each order's product and material with `withTrashed()` plus `orders.designer` and adds `attribute_names: string[]` to each `OrderResource` from `SelectedAttributeNames::resolveMany()`, one `withTrashed()->whereIn()` query per receipt, in `selected_attributes` order with duplicates dropped and soft-deleted attributes still resolved. No UUID or client-supplied name prints, and there is no attribute snapshot table or `design_by` field. `OrderResource` emits `selling_unit` beside `product` only when that product relation is loaded: a unit string from the seven SATUAN values (`m2`, `pcs`, `lembar`, `roll`, `kg`, `liter`, `batang`), `null` when the product is absent or a soft-deleted product has no unit.
- The receipt sets a transient `receipt_sell_visibility` attribute on each order before serialization. On this endpoint only, cashier receives per-line `unit_price` and `subtotal` (two-decimal strings); `quantity_discount_percent` and `discount_amount` remain gated to owner/manager/designer, and `cost`/`profit` to owner/manager. `GET /invoices/{invoice}` and `GET /invoices` are unchanged: cashier sees no per-line money there, and production sees no money or payment keys anywhere. The added `selling_unit`, `cashier_id`, and `orders.designer` keys are identity/unit data, not money; no role, route, or permission changes.
- `pricing_breakdown` is `{base_amount, attributes[{id,name,quantity,amount}], line_total}`. `OrderPricingBreakdown` computes it from persisted order snapshots and authoritative attribute/material pricing using the invoice's stored `branch_id` (never a request `branch_id` or `all`) plus the order's reseller and quantity-tier percentages. Each amount is a two-decimal string from `Decimal::money()`; `base_amount = max(0, subtotal - sum(attribute amounts))`, so any historical line whose attribute or material prices changed after creation can clamp to `0.00`, not only a legacy manual-price line, and such rows may sum above the stored line total. It is attached on `receipt()` for owner, manager, cashier, and designer, and on non-production `show()` for owner, manager, and designer only; it is absent from cashier detail, production detail/ticket, and every list endpoint. No new route is introduced.
- The SPA derives display values only: `Harga Jual = grand_total + discount` and `Diskon` (both printed only when `Number(invoice.discount) > 0`), `TOTAL = grand_total` always, `DP` (only when positive), `Pelunasan = grand_total - dp_amount` (display-only, when DP is positive and the receivable is zero), `Sisa` (only when positive), the conditional `Kembali` row described above, a payment block (`Pembayaran: {method} - {type}`, `Kasir`, `Waktu Bayar` only when its formatted value differs from `Tgl. Pesan`, plus `Diinput oleh` from `invoice.designer.name` when the creator id differs from the latest payment's `cashier_id`), and a footer status mapping `0 BELUM DIBAYAR`, `1 DP`, `2 LUNAS`, `3 DIBATALKAN` followed by six `Syarat & Ketentuan` lines and `Terima kasih atas pesanan Anda.`. Area item lines print the piece count as `pcs` plus `area * quantity` in `m²`; zero-area lines use the product `selling_unit` (default `pcs`), and a missing `unit_price`/`subtotal` prints no invented billing line. Item file names are not printed; product name leads every item. A cancelled invoice still returns a status-3 payload and prints `DIBATALKAN`; no refund behavior is implied. The old `Dibayar`/`Sisa Tagihan` labels are gone, as is the tender row.

### Cancel Invoice (Phase 1)

`POST /invoices/{invoice}/cancel` is owner any branch or manager own branch; designer, cashier, and production get 403. It requires `reason` (3-255 characters, 422 otherwise).

Guards (422, no change):
- the invoice is not already cancelled;
- invoice `status = 0`;
- no `payments` row exists;
- every order on the invoice has `status = 0`.

Effects in one transaction: invoice `status = 3`, `cancelled_at = now()`, `cancelled_by = actor`, `cancel_reason = reason`; every order `status = 4`. The action locks the invoice and its orders, writes a `CANCEL_INVOICE` audit row with the invoice and order statuses before and after, and broadcasts `OrderUpdated`. The response is `{invoice: InvoiceResource}`. Refunds for a down-paid or paid cancellation are Phase 2 and are not implemented.

### Follow-Up Flag

`PATCH /invoices/{invoice}/follow-up` is owner any branch or manager own branch; other roles get 403. The body requires `follow_up` (boolean) and accepts an optional `follow_up_note` (max 1000); turning the flag off clears the note. It changes no money, order status, or production state, writes a `FOLLOW_UP` audit row with before/after, and broadcasts `OrderUpdated`. The response is `{invoice: InvoiceResource}`.

### Expense Rules

- `GET /expenses` is owner all branches, manager and cashier own branch, and supports `branch_id`, `from`, `to`, `sort`, and `direction`. Voided rows remain in the list; `ExpenseList` is deliberately not filtered by `Expense::notVoided()`. The `sort` allow-list dropped `type` and added `payment_method`; `voided_at` is not sortable.
- `POST /expenses` requires `amount` (`> 0`) and `incurred_at` (date, normalized to `Y-m-d` on write); `description` is optional (max 1000). Owner, manager, and cashier may create; designer and production get 403. An extra `type` key is ignored because `expenses.type` was dropped; there is no capital/operating split and every non-voided row is an operating expense.
- `category` must be one of the nine `App\Support\ExpenseCategory::VALUES`: `Salary`, `Supplies`, `Maintenance`, `Utilities`, `Office`, `Rent`, `Transport`, `Marketing`, `Other`; any other value, including `Petty Cash`, returns 422. An owner or manager may omit it (stored as `Office`); a cashier must send one.
- `payment_method` must be one of `Cash`, `Transfer`, `QRIS` (`App\Support\PaymentMethod`), is nullable with default `Cash`, and is validated against `[Cash]` for a cashier, so a cashier sending `Transfer` or `QRIS` gets 422 on `payment_method` even if the UI is bypassed. Owner and manager may send any of the three. The method is informational; recognition stays cash-basis at `incurred_at` with no accrual, payable, or period close.
- An owner must send `branch_id`; a manager or cashier is forced to their own branch and an explicit other branch returns 403. A branchless manager or cashier is denied.
- The action stores the actor's name in `expenses.cashier_name`; the response returns `cashier_name` and there is no `recorded_by_name` or `expenses.user_id` field. The write is audited (`CREATE`) with amount, category, method, and normalized date, and broadcasts `OrderUpdated`.
- `ExpenseResource` returns `id`, `branch_id`, `branch` (`{id,name}` or null), `incurred_at` (`Y-m-d`), `amount` (two-decimal string), `description`, `cashier_name`, `category`, `payment_method`, `voided_at` (ISO-8601 or null), and `void_reason`. There is no `type` key.

#### Void Expense

`POST /expenses/{expense}/void` is owner any branch or manager own branch; cashier, designer, and production get 403, as does a branchless manager or one targeting another branch (including a legacy row with null `branch_id`). It accepts `reason` (required string, trimmed, 3-255). A second void returns 422 on `expense` with `Pengeluaran sudah dibatalkan.`.

Inside one transaction the action locks the expense with `lockForUpdate()`, builds a `before` snapshot (`voided_at = null`, two-decimal `amount`, `category`, `payment_method`, date-only `incurred_at`), sets `voided_at = now()`, `voided_by = actor`, and `void_reason`, writes one `VOID_EXPENSE` audit row with `before`/`after` and the branch id, and returns `{expense: ExpenseResource}` with 200. No audit row is written for a rejected void. `SafeBroadcast::orderUpdated()` runs after commit. Voided rows stay in `GET /expenses` and are excluded from `net_profit`, `GET /reports/expenses` (`expenses_total`, `by_category`, `by_payment_method`, list), manager/cashier dashboard expense slices, `stats.expenses_today`, and both export sections.

## 6. Production

| Method | Path | Access |
| :--- | :--- | :--- |
| GET | `/production/queue?branch_id=` | all roles, branch-scoped |
| GET | `/production/summary` | production |
| POST | `/orders/{order}/start` | production, branch-scoped |
| POST | `/orders/{order}/complete` | production, branch-scoped |
| POST | `/orders/{order}/fail` | production, branch-scoped |
| POST | `/orders/{order}/reopen` | production, branch-scoped |
| GET | `/waste` | production, branch-scoped |
| POST | `/waste` | production, branch-scoped |
| GET | `/waste/options` | production, branch-scoped |

The queue returns statuses `0`, `1`, and `3` (Gagal) and excludes order status `2` (Selesai) and `4` (Dibatalkan), as well as orders whose invoice status is `3` (Dibatalkan). It accepts an optional `status` (`0`, `1`, or `3`; any other value returns 422), an optional `search` (matched against the invoice number, file name, or exact order UUID), and for an owner `branch_id`. A non-UUID `search` value never touches the UUID `id` column. Default order is `priority DESC`, `deadline ASC` (nulls last), `created_at ASC`, then `id`; `sort` accepts the section 1 allow-list, including `priority` and `deadline`. The list is paginated at 20 rows, the same default used by the dashboard's embedded queue.

`blocked` selects the visibility tab: omitted or `0` returns actionable rows only (invoice status `1` or `2`, and `design_status = 2` when `requires_design = true`); `blocked=1` returns gated rows only. Each item carries `has_waste`, `priority`, `requires_design`, `design_status`, `is_actionable`, and `blocked_reasons`, where `payment` means invoice status `0` and `design` means `requires_design` with `design_status != 2`, and a row can carry both. `has_waste` is eager-loaded (`withExists`) so the queue does not run per-row queries. A gated row is never startable: the write gates below are authoritative. Every production write requires the parent invoice status to be `1` (DP) or `2` (Lunas), else 422 with `Pesanan belum memiliki DP atau pembayaran lunas.` Starting an order requires status 0 and the invoice/design gates above, and deducts material stock once by unit: `m2` deducts `area * quantity` and 422s when `area <= 0`; every other unit deducts `quantity`. An order with `material_id = null` may start only when its own product has `requires_material = false`: no stock deduction, no usage ledger, `material_usage = []` in the audit payload, and the existing status/operator/log/broadcast path unchanged. A null-material order for a material-required product, or a soft-deleted material (`material_id` set but `material` null), returns 422 on `material` with `Bahan untuk pesanan ini tidak ditemukan.` Material and unit come from the order snapshot. Waste remains material-only. No new route or permission is added. It sets status 1, writes a status log, and broadcasts. Completing requires status 1 and sets status 2.

Starting an order also consumes the material linked to each selected attribute (`attributes.material_id`) at that attribute's `attribute_quantities` count (default `1`). `ProductionMaterialUsage::usageLines()` combines those lines with the order's own material, aggregates quantities per `(branch_id, material_id)`, and sorts the result by material id, so two attributes sharing a material produce one ledger and one `material_usage` audit entry; attribute-linked quantities are multiplied by the order line `quantity` (the count is per banner) and are never multiplied by `m2` area; attribute plus linked-material price uses the same charge multiplier, so an `m2` line is charged combined per-hole price x count x `max(area * quantity, 1)` (minimum 1 m²) while stock deducts only count x quantity; the order's own `m2` material deducts raw `area * quantity`, never the floored charge. Linked materials are loaded with `withTrashed()`, so an attribute soft-deleted or deactivated after the order was saved is still honored. A linked material that is soft-deleted, globally inactive, branch-inactive, or has no branch-stock row returns 422 on `attributes` with `Bahan atribut pada pesanan ini tidak tersedia.`; the guard runs before the status change and before any deduction, so an unavailable material leaves status `0`, stock, and ledgers unchanged. A deduction failure partway through the loop likewise leaves zero ledgers and unchanged stock. Because attribute-sourced consumption is written as ordinary `usage` ledgers with the order reference, `POST /orders/{order}/fail` reverses it through the existing per-`(material_id, branch_id)` net-usage rule. No route or permission is added.

`GET /production/summary` is production-only and branch-scoped. It returns `queued` (actionable status-0 orders only), `waiting_payment` (status-0 orders whose invoice status is `0`), `waiting_design` (status-0 orders on a DP/paid invoice that require design and are not approved), `processing`, `completed_today`, `failed` (orders currently in status `3`), and `waste_today_by_unit`, an array of `{ unit, quantity }` for today grouped by material unit, including soft-deleted materials. The old flat waste number no longer exists. Every count excludes cancelled invoices (`status = 3`) and cancelled orders (`status = 4`). `completed_today` still counts order status `2` while the queue excludes it, so full queue/summary parity is not claimed.

`POST /orders/{order}/fail` requires `note` (3–255 characters) and status `1`; any other status returns 422. It reverses the net usage per `(material_id, branch_id)` (`usage` minus `usage_reversal`), writes one `usage_reversal` row for each material with positive net usage, sets status `3`, keeps the operator, writes the status log with the note verbatim, and broadcasts. It returns 200 `{ order }`. `POST /orders/{order}/reopen` takes no body and requires status `3`; any other status returns 422. It sets status `0`, clears the operator, writes the status log note `Production reopened`, and broadcasts. It returns 200 `{ order }`. Both are production-only and branch-scoped: guest 401, wrong role or other branch 403.

Waste is recorded from the queue row and requires `order_id`; the order must belong to the operator's branch and have status `0`, `1`, or `3`. A completed order (status `2`) returns 422. `material_id` must have a branch stock row, `quantity` must be positive, at most two decimals, and at most 99999999.99, `dimensions` and `notes` are optional, and `designer_id` is optional (a designer in the same branch). Waste writes a `stock_ledgers` row of type `waste` with the order reference and actor, and may push stock negative but not below -99999999.99. `GET /waste` returns paginated history; `WasteResource` has `id`, `branch`, `material {id,name,unit}`, `order_id`, `designer`, `operator`, `quantity`, `dimensions`, `notes`, and `logged_at`. `GET /waste/options` returns branch materials and branch designers only. The SPA records waste from the queue row; `/production/waste` is read-only history.

Production responses omit all money fields. Quantities are numeric. `ProductionOrderResource` now carries the order's `product` name (from `orders.product_id`) on the invoice detail and the money-free ticket, as well as on the production invoice list; none of these payloads contains price, cost, profit, discount, receivable, or payment keys. The `/production/queue` and dashboard queue use `ProductionQueueResource`, which keeps `file_name` and has no `product` key. The queue is the production work list; the money-free production ticket is `GET /invoices/{invoice}/ticket`, and there is no separate ticket table or ticket resource under `/orders`.

### Design Status

`PATCH /orders/{order}/design-status` accepts `status` (`0`, `1`, or `2`) and an optional `note` (3-255). `0` is pending, `1` in design, and `2` approved by the customer. The response is `{order: OrderResource}`; `OrderResource` returns `requires_design`, `design_status`, `design_approved_at`, `priority`, `designer_id`, and, when the relation is loaded, `designer` (`{id,name}` or null).

- Owner may move any direction in any branch and manager in their own branch; neither changes `designer_id`. A designer must be the claimant: another claimant returns 409 `Desain sudah diambil oleh {name}.` (`desainer lain` fallback). An unclaimed order returns 409 `Desain belum diambil. Ambil desain terlebih dahulu.` for every move except `0 -> 1`, which sets `designer_id` to the actor in the same write. A claimed designer may move one step forward (`0 -> 1`, `1 -> 2`) or return an approved design for revision (`2 -> 1`); any other move is 422.
- A backward move (`status` below the current value) requires a `note` of at least 3 characters, for every role; otherwise 422 on `note`.
- An order with `requires_design = false` returns 422 (`Pesanan ini tidak memerlukan desain.`).
- Entering `status = 2` sets `design_approved_at = now()`; leaving `2` clears it. There is no `design_approved_by` column. The action locks the order with `lockForUpdate()` inside one transaction and writes one `DESIGN_STATUS` audit row with `before`, `after` (both including `designer_id`), and `note`, no `order_status_logs` row, and broadcasts `OrderUpdated` after commit.
- A legacy approved unclaimed order (`design_status = 2`, `designer_id = null`) cannot be claimed; the operator path is an owner/manager `2 -> 1` revision with a note, then a designer claim at status `1`.
- Production start requires `design_status = 2` when `requires_design = true`; complete, fail, and reopen do not re-check it.
- `CreateInvoice` and `UpdateInvoiceItems` snapshot `requires_design` from the product: a new or changed line starts at `design_status = 0`, or `2` for a no-design product, and clears `designer_id`, while a whole unchanged line preserves `requires_design`, `design_status`, `design_approved_at`, `designer_id`, and `priority`. See the invoice-edit claim guard in section 5.

### Design Claim And Release

`POST /api/v1/orders/{order}/design-claim` and `DELETE /api/v1/orders/{order}/design-claim` take no body and return `{order: OrderResource}` (200). The claim is designer-only and branch-scoped by the order's invoice; release is owner any branch or manager own branch. Cashier and production get 403, guests 401, and a non-owner without a branch is denied.

- Claim guards inside the locked transaction, in order: `requires_design = false` -> 422 on `design_status` (`Pesanan ini tidak memerlukan desain.`); missing or cancelled (`status = 3`) invoice -> 422 on `invoice`; order `status` `2` or `4` -> 422 on `status`; `design_status = 2` -> 409 `Desain sudah disetujui dan tidak dapat diambil.`; already claimed by the actor -> 200 no-op with no audit row and no action-level broadcast (the API middleware still emits one `OrderUpdated`); claimed by another designer -> 409 `Desain sudah diambil oleh {name}.`, falling back to `desainer lain` when the name is missing.
- An accepted claim at `design_status = 0` sets `designer_id` to the actor and moves the status to `1`; at `1` it adopts the in-progress order without changing the status. Both clear `design_approved_at`, write `DESIGN_CLAIM` with before/after `designer_id` and `design_status`, then broadcast `OrderUpdated` after commit.
- Release requires a claimant (else 422 on `designer` with `Pesanan ini belum diambil desainer.`). It is allowed from any `design_status`, including `2`: it clears `designer_id` and `design_approved_at`, sets `design_status = 0`, writes `DESIGN_RELEASE` with the previous claimant's id/name and status in `before`, and broadcasts after commit. It takes no note and does not touch the invoice submitter.
- `orders.designer_id` came from `2026_12_01_000004_add_designer_id_to_orders_table.php`: a nullable UUID FK to `users` with `nullOnDelete`, no index and no backfill. `invoices.designer_id` remains the submitter (`Diinput oleh`); the order claimant is shown as `Desainer`. No claim is inferred for historical rows.

### Design Queue

`GET /design/queue` is owner any branch, manager and designer own branch; cashier and production get 403. It returns a 20-row paginated `DesignOrderResource` collection.

- Filters: `status` (`0`, `1`, or `2`; omitted returns `0` and `1`), `search` (invoice number, file name, or customer name), and `branch_id` (owner only; `all` or omitted means every branch).
- Only `requires_design = true` orders in status `0`, `1`, or `3` are listed; cancelled invoices (`status = 3`) and cancelled orders (`status = 4`) are excluded.
- Default sort: `priority DESC`, `deadline ASC` (nulls last), `ordered_at ASC`, then `id`; `sort` accepts `priority`, `deadline`, `ordered_at`, and `design_status`.
- `DesignOrderResource` fields: `id`, `designer_id`, `designer` (`{id,name}` or null, the claimant), `invoice_designer` (`{id,name}` or null, the submitter), `invoice_number`, `customer_name`, `product_name`, `file_name`, `notes`, `area`, `quantity`, `ordered_at`, `deadline`, `priority`, `invoice_status` (`invoices.status`, or `null`), and `design_status`. No money keys. The SPA renders `Desainer` from `designer` and `Diinput oleh` from `invoice_designer`, leads item text with the product name, and uses the branch-neutral description `Antrean desain diurutkan berdasarkan prioritas dan tenggat.`; owners and managers see `Lepas` on claimed rows, designers see `Ambil Desain` on unclaimed rows at `0` or `1`, and `Setujui`/`Revisi` appear to a designer only when that designer is the claimant. The payment badge does not gate design on payment.

### Order Priority

`PATCH /orders/{order}/priority` requires `priority` as an integer `1`-`3` (`1 Normal`, `2 Tinggi`, `3 Urgent`); zero, negative, non-integer, or above-three values return 422. The earlier six-value and five-level scales are superseded by the 2026-12-01 normalization and compression; permissions are unchanged: Owner may write any branch, Manager and Designer their own branch, cashier and production get 403. The action locks the order, updates `orders.priority` and returns `{order: OrderResource}`, then broadcasts `OrderUpdated`. Invoice create and item updates also accept `items.{index}.priority` with the same bounds, defaulting an omitted create priority to `1` and preserving a stored value on an unchanged edit line.

## 7. Reporting And Audit

| Method | Path | Access |
| :--- | :--- | :--- |
| GET | `/dashboard` | all roles; role-shaped payload |
| GET | `/reports/gross-revenue` | owner, manager (own branch) |
| GET | `/reports/base-cost` | owner, manager (own branch) |
| GET | `/reports/net-profit` | owner, manager (own branch) |
| GET | `/reports/expenses` | owner, manager (own branch) |
| GET | `/reports/{type}/export` | owner, manager (own branch) |
| GET | `/reports/sparkline?period=daily|weekly|monthly` | owner |
| GET | `/reports/designer-leaderboard` | manager |
| GET | `/audit-logs` | owner |
| GET | `/audit-logs/{activityLog}` | owner |
| GET | `/backups` | owner |
| POST | `/backups` | owner |
| GET | `/backups/{backup}/download` | owner |
| PATCH | `/backups/{backup}/pin` | owner |
| GET | `/backup-settings` | owner |
| PUT | `/backup-settings` | owner |

Dashboard and report scoping:

- `GET /dashboard` (`DashboardRequest`): accepts `period` (`daily|weekly|monthly`, default `daily`) and `branch_id` (owner only; defaults to `all`). Non-owner users without a branch or non-owners sending `branch_id=all` or another branch's UUID receive `403`. Both `owner` and `manager` receive `period`, `finance.receivables`, `order_count`, and `production` (`queued`, `processing`, `completed`, `failed`); `manager` also receives branch `finance` (`gross_revenue`, `expenses`, `receivables`), `counts`, `stock_ledgers`, `expenses`, and `leaderboard`. For a manager, `counts.materials` is the same available material count as `GET /materials.available_total` for the own branch: globally active materials with an active own-branch stock row; a branchless manager gets 0.
- The production dashboard payload returns `queued` (actionable status-0 orders only), `waiting_payment`, `waiting_design`, `processing`, `completed_today`, `waste_today_by_unit`, and the embedded actionable queue; `failed` is returned by `/production/summary`. The same split applies to `/production/summary`, and cancelled invoices (`status = 3`) and orders (`status = 4`) are excluded everywhere.
- Financial reports (`gross-revenue`, `base-cost`, `net-profit`, `expenses`) use `ReportFilterRequest`: `period` (`daily|weekly|monthly|custom`), `branch_id` (owner only; managers are locked to their own branch and receive `403` on `branch_id=all` or another branch), `start_date`, and `end_date` (`after_or_equal:start_date`). Preset periods (`daily`, `weekly`, `monthly`) derive `start_date`/`end_date` automatically when omitted; `custom` requires both dates. Net profit subtracts invoice HPP, wasted material cost, and operating expenses. `GET /reports/expenses` returns `expenses_total`, `by_category`, `by_payment_method` (two-decimal strings keyed by `Cash`, `Transfer`, or `QRIS`), and `expenses`; every one excludes voided rows. `GET /reports/net-profit` keeps its shape, with `expenses_total` and `expenses` excluding voided rows.
- `GET /reports/{type}/export` (`ExportReportRequest`, `ExportReport` action): `type` in `gross-revenue`, `base-cost`, `net-profit`, `expenses`; required `format` in `xlsx|pdf` (`422` otherwise); same period, date, and branch authorization rules as financial reports. Generates `.xlsx` via streaming `openspout/openspout` (`ExcelReportExporter`) or printable A4 `.pdf` via `dompdf/dompdf` (`PdfReportExporter`, detail tables capped at 200 rows per section) with `Content-Disposition: attachment; filename="laporan-{type}-{scope}-{start_date}_{end_date}.{xlsx|pdf}"`. Records an `EXPORT` `ActivityLog` entry via `AuditLogger` before streaming starts. Both expense sections add a `Metode` column after `Kategori` (net profit's `Biaya Operasional` and the expenses report's `Catatan Biaya Operasional`), and the expenses export summary adds `Metode: <value>` lines after the category lines; voided rows are absent from both sections.

Audit logs support `search`, `sort` (`created_at`, `username`, `role`, `action`), `direction`, and 20-row pagination. A bare `sort` is ascending, so `?sort=created_at` now returns oldest first; omitting `sort` keeps the previous `created_at` descending order. An invalid `sort` or `direction` returns 422. The SPA replaced the `Urutkan`/`Arah` dropdowns with sortable column headers.

`ActivityLogResource` returns `id`, `branch {id,name}` or null, `user {id,name}` or null, `username`, `role`, `action`, `description`, `model_type`, `model_id`, `payload`, and `created_at`. Eloquent audit rows are append-only: updates and deletes throw. Query-builder mass updates and raw SQL bypass the guard by convention. The list is global and owner-only; no branch filter exists. The SPA renders a detail modal from the same list payload; there is no extra detail fetch.

### Backup Runs

`GET /api/v1/backups`

- Owner only. Paginated at 20 rows by default, `created_at` descending when `sort` is absent. `per_page` is 1-50 and defaults to 20; `sort` accepts `created_at`, `trigger`, `status`, or `destination`, with `direction` `asc`/`desc` (bare `sort` is ascending, invalid values 422).
- `BackupResource` fields: `id`, `trigger` (`manual`/`scheduled`), `destination` (`local`/`remote`/`both`), `status` (`queued`/`running`/`success`/`partial`/`failed`), `filename` (null while `queued`), `size_bytes`, `local_available`, `remote_available`, `is_pinned`, `error`, `user {id,name}` or null, `started_at`, `finished_at`, `created_at`, and `meta`.
- `local_available` is a live existence check on the local disk. `remote_available` only means `remote_path !== null`; no per-row R2 HEAD is issued, so the download endpoint's `410` remains authoritative.
- `meta` carries `pruned` counts per destination, `duration_ms`, `remote_skipped`, and `retention_error`. Transient keys starting with `pending_` (job cleanup targets) are stripped from the response.

`POST /api/v1/backups`

- Owner only. No request body.
- If a manual run is `queued` or `running` and was created within the last 30 minutes, returns `409` with `{ "message": "Backup manual sedang berjalan." }`. Scheduled runs never block a manual run.
- Remote backup disabled: creates `trigger=manual`, `destination=local`, `status=queued` with the owner as `user_id`.
- Remote backup enabled and configured: creates `destination=both`.
- Remote backup enabled but unconfigured (bucket, endpoint, key, or secret missing): returns `422` with `{ "message": "Backup remote belum dikonfigurasi." }` and creates no row.
- Dispatches the queued job and returns `202` with `{ "message": "Backup dimulai.", "backup": BackupResource }`. The dump never runs inside the request.
- If dispatch throws, the row is marked `failed`, one `BACKUP` audit row is written, and the response is `500` with `{ "message": "Backup gagal dimulai." }`.

`GET /api/v1/backups/{backup}/download`

- Owner only. Streams the stored dump as `filename`. Prefers `local_path` when the file exists, then `remote_path`. The request never supplies a path.
- Writes a `DOWNLOAD` audit row before streaming starts; the row means an attempted download, so a client abort after the headers still leaves it.
- Returns `410` with `{ "message": "Berkas backup tidak ditemukan." }` when neither file exists.

`PATCH /api/v1/backups/{backup}/pin`

- Owner only. Body `{ "pinned": true|false }` (`pinned` is required and boolean); unknown fields are ignored.
- Locks the row, updates `is_pinned`, writes `PIN` or `UNPIN` with before/after, and returns `200` `{ "backup": BackupResource }`.
- Pinned files are exempt from retention. They still count toward usage and can still be downloaded.

### Backup Settings

`GET /api/v1/backup-settings` returns `{ "settings": BackupSettingResource }` for the owner. `PUT /api/v1/backup-settings` is a full replace: all twelve fields are required, and partial updates return `422`.

| Field | Rule |
| :--- | :--- |
| `local_enabled`, `remote_enabled` | boolean |
| `local_time`, `remote_time` | `H:i` |
| `local_daily_days`, `remote_daily_days` | integer 7-90 |
| `local_weekly_weeks`, `remote_weekly_weeks` | integer 4-52 |
| `local_monthly_months`, `remote_monthly_months` | integer 6-24 |
| `local_yearly_years`, `remote_yearly_years` | integer 1-10 |

`BackupSettingResource` returns the twelve fields plus `local_usage_bytes`, `remote_usage_bytes`, `remote_quota_bytes`, `remote_usage_percent`, `remote_configured`, and `pinned_count`.

- Usage sums `size_bytes` of rows whose matching path is not null; pinned files count. `remote_usage_percent = remote_usage_bytes / remote_quota_bytes * 100`, rounded to one decimal, and is `0` when the quota is `0`.
- `remote_configured` only says whether bucket, endpoint, key, and secret are present; values are never exposed.
- Saving with remote enabled but unconfigured is allowed; the first remote run fails visibly and the page shows a warning.
- The update writes one `UPDATE` audit row with `before` and `after` for the submitted fields and returns `{ "settings": ... }`.
- Changes apply on the next `backup:tick`; no scheduler restart is needed. A time moved earlier than now catches up on the next tick if today's run has not happened.

### Reporting And Backup Audit Actions

| Action | Subject | Payload | Notes |
| :--- | :--- | :--- | :--- |
| `EXPORT` | None (`model_type`/`model_id` null) | `report_type`, `format`, `period`, `branch_id`, `start_date`, `end_date` | Written via `AuditLogger` before streaming; `activity_logs.branch_id` is null when owner exports `all` branches. |
| `BACKUP` | `Backup` | `backup_id`, `trigger`, `destination`, `status`, `filename`, `local_path`, `remote_path`, `size`, `error`, `meta` | One row per run. Scheduled runs use the system actor. `RunBackup::failed()` is idempotent by checking for an existing row. |
| `DOWNLOAD` | `Backup` | `backup_id`, `filename`, `source` (`local` or `remote`) | Written before streaming; it records the attempt, not completion. |
| `PIN` / `UNPIN` | `Backup` | `backup_id`, `is_pinned_before`, `is_pinned_after` | Inside the pin transaction. |
| `UPDATE` | `BackupSetting` | `before`, `after` | Keys limited to the submitted settings fields, e.g. `local_time` or `remote_daily_days`. |

## 8. Realtime

| Item | Value |
| :--- | :--- |
| Event | `App\Events\OrderUpdated` with optional `branchId`. |
| Branch channel | `private-branch.{branchId}` |
| Owner channel | `private-owners` |
| Payload | Empty; clients refetch authenticated endpoints. |
| Authorization | Owner may join any branch and the owners channel. Branch users may join only their own branch. |
| Dispatch | After every successful non-GET API request, and after transaction commit in the write Actions. |
| Failure handling | `App\Support\SafeBroadcast` logs broadcaster failures; it does not fail the write. |

The SPA subscribes to `owners` for owners and `branch.{id}` for branch users, then invalidates all relevant queries on `OrderUpdated`.

## 9. Frontend Routes

The SPA routes and role guards are documented in `docs/architecture/frontend-architecture.md`. API clients must send relative `/api`, `/sanctum`, and `/broadcasting` requests so the Vite proxy and Nginx keep cookies same-origin.
