# Sortable Tables And Uniform Pagination Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add clickable, server-side sorted column headers and a numbered pagination control with 20-row pages to every paginated list in the SPA.

**Architecture:** A single `App\Support\Sorting` helper validates `sort`/`direction` against a per-query allow-list, applies role restrictions, and adds a deterministic tiebreaker. On the frontend, `ResourceTable` and `CrudPage` render sortable headers from one shared column type and carry sort state in the query key and query params; every bespoke paginated table is converted to the shared wrapper. `Pagination` gains numbered pages and a jump control while keeping its summary line.

**Tech Stack:** Laravel 13, PHP 8.5, Eloquent, SQLite `:memory:` tests, PHPUnit; React 19, TypeScript 7, TanStack Query, Tailwind CSS 4, lucide-react, Vitest with `renderToStaticMarkup` (no jsdom).

**Spec:** `docs/superpowers/specs/2026-11-28-sortable-table-columns-design.md`

## Global Constraints

- Default page size is exactly 20 rows on every paginated list endpoint; an explicit `per_page` is still honored.
- Sort params are `sort` and `direction`; direction is `asc` or `desc`. `sort` alone means ascending. `direction` without `sort` leaves the endpoint's default order. Invalid values return 422.
- A role must not be able to sort by a field whose values it cannot see.
- A custom sort keeps a deterministic tiebreaker, normally `id`.
- No new dependency. Icons come from the installed `lucide-react`.
- Queries work on SQLite and PostgreSQL; Eloquent `orderBy` only, no raw SQL.
- Keep Indonesian UI copy. Code and identifiers stay English.
- UUID keys; no platform-specific SQL.
- Commits are signed and Conventional. Stage explicit paths only. Never use `git add -A` or `git add .`. No `Co-Authored-By` or AI attribution.
- No emojis in docs.
- Verification baselines: `./init.sh` (composer install, npm ci, migrate, `php artisan test`, frontend typecheck/lint/test/build); also `./vendor/bin/pint --test`, `./vendor/bin/phpstan analyse --memory-limit=1G`, `composer audit`.
- Browser smoke checks at 390, 768, and 1440 px are required before completion.

## Review Focus

These inputs are not fully covered by the task tests below unless noted; each is pinned to the owning task.

- A restricted money column requested by a role that cannot see it must return 422 and never reorder rows. Pinned in Task 2, Task 3, Task 4 via a `sort` request as a restricted role.
- A non-owner sending `sort` must remain branch-scoped, including a cross-branch attempt. Pinned in Task 2, Task 3, Task 4 by reusing the existing cross-branch test with sort params added.
- Duplicate sort values must not drop or repeat rows between pages. Pinned in Task 1 (`test_apply_adds_requested_order_then_id_tiebreaker`) and in Task 3's invoice list test with two rows sharing a sort value.
- An out-of-range jump input must clamp to the first or last page instead of requesting an empty page. Pinned in Task 6 (`test_clamp_page_bounds_values`).
- A mutation after sorting must invalidate the cache key that includes sort state. Pinned in Task 5 by seeding and asserting the exact key `[...queryKey, sort, direction, page]` in the invalidation call site test.

## Preflight

- Current branch is `staging`, a protected branch. Before Task 1, create a feature branch from it: `git switch -c feat/sortable-tables`. Do not commit on `staging`.
- Do not change verification rules to make checks pass.

## File Structure

- `app/Support/Sorting.php` — new; all sort validation, role restriction, and `orderBy` application.
- `tests/Unit/SortingTest.php` — new; pure tests for the helper.
- `app/Modules/{Identity,Catalog,Inventory,Sales,Production,Reporting}/...` — list controllers and Queries gain sort filters; `paginate` defaults become 20.
- `tests/Feature/Api/*ApiTest.php` — existing endpoint tests gain sort, 422, and updated page-size assertions.
- `frontend/src/lib/sorting.ts` — new; pure sort-state transition helpers.
- `frontend/src/lib/sorting.test.ts` — new; tests for the transitions.
- `frontend/src/lib/pagination.ts` — gains `pageItems` and `clampPage`; existing `pageWindow` stays.
- `frontend/src/lib/pagination.test.ts` — gains tests for the new helpers.
- `frontend/src/components/ui/Table.tsx` — gains a shared `SortableHeader` used by both wrappers.
- `frontend/src/components/ui/Pagination.tsx` — numbered pages and jump control; props unchanged.
- `frontend/src/components/ui/Pagination.test.tsx` — new; static markup tests.
- `frontend/src/components/ResourceTable.tsx` — owns `TableQueryParams`, sort state, and query key.
- `frontend/src/components/admin/CrudPage.tsx` — same contract as `ResourceTable`.
- `frontend/src/features/**` — every paginated list page passes sort params and declares `sortKey` per column.
- Docs listed in Task 9.

---

### Task 1: Backend sorting helper

**Files:**
- Create: `app/Support/Sorting.php`
- Test: `tests/Unit/SortingTest.php`

**Interfaces:**
- Consumes: Laravel `ValidationException`, Eloquent `Builder`, the actor's string `role`.
- Produces: `Sorting::resolve(array $filters, string $role, array $allowed, array $restricted = [], string $defaultDirection = 'asc'): ?array` returning `['column' => string, 'direction' => 'asc'|'desc']` or `null`. `Sorting::apply(Builder $query, ?array $sort, array $tiebreakers = ['id']): Builder`.

- [ ] **Step 1: Write failing tests in `tests/Unit/SortingTest.php` extending PHPUnit `TestCase`**

Test names and assertions:
- `test_resolve_returns_null_when_no_sort_is_requested` — assert `null` for empty filters.
- `test_resolve_defaults_direction_to_asc` — assert `['column' => 'name', 'direction' => 'asc']`.
- `test_resolve_accepts_allowed_column_and_desc_direction` — assert `['column' => 'created_at', 'direction' => 'desc']`.
- `test_resolve_rejects_unknown_column` — expect `ValidationException`, assert error key `sort`.
- `test_resolve_rejects_invalid_direction` — expect `ValidationException`, assert error key `direction`.
- `test_resolve_rejects_column_restricted_for_role` — `cost` restricted, role `production`, expect `ValidationException` with key `sort`.
- `test_apply_adds_requested_order_then_id_tiebreaker` — assert the SQL order is `name asc, id asc` using a query on a test model.
- `test_apply_leaves_default_order_untouched_when_sort_is_null` — assert no added `orderBy`.

- [ ] **Step 2: Run the tests**

Run: `php artisan test --filter=SortingTest`
Expected: FAIL because `App\Support\Sorting` does not exist.

- [ ] **Step 3: Implement `app/Support/Sorting.php`**

Follow the `final class` + `public static` convention used by `App\Support\BranchScope` and `App\Support\Decimal`, with `declare(strict_types=1);`. `resolve()` reads `sort`/`direction` from `$filters`, ignores `direction` when no `sort`, checks `in_array(..., true)` against `$allowed`, checks `$restricted` against `$role`, and throws `ValidationException::withMessages()` for invalid input. `apply()` does nothing when `$sort` is `null`; otherwise applies each `orderBy` for the requested column and the tiebreakers in the same direction.

- [ ] **Step 4: Run the tests again**

Run: `php artisan test --filter=SortingTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Support/Sorting.php tests/Unit/SortingTest.php
git commit -m "feat: add server-side sorting helper"
```

---

### Task 2: Identity and Catalog list endpoints

**Files:**
- Modify: `app/Modules/Identity/Http/Controllers/BranchController.php`, `app/Modules/Identity/Http/Controllers/UserController.php`, `app/Modules/Identity/Queries/BranchList.php`
- Modify: `app/Modules/Catalog/Http/Controllers/ProductController.php`, `MaterialController.php`, `ProductQuantityDiscountController.php`, `StockLedgerController.php`, `app/Modules/Catalog/Queries/CatalogQueries.php`, `MaterialQueries.php`
- Test: `tests/Feature/Api/BranchApiTest.php`, `tests/Feature/Api/UserApiTest.php`, `tests/Feature/Api/CatalogApiTest.php`, `tests/Feature/Api/ProductQuantityDiscountApiTest.php`

**Interfaces:**
- Consumes: `Sorting::resolve()` and `Sorting::apply()` from Task 1.
- Produces: list endpoints accepting `sort`/`direction` and returning 20 rows by default.

- [ ] **Step 1: Update failing tests**

For each of the four test files, change existing page-size assertions from 15 or 10 to 20 and add:
- `test_list_rejects_unknown_sort_column` — `?sort=not_a_column` returns 422 with `errors.sort`.
- `test_list_rejects_invalid_direction` — `?sort=<allowed>&direction=sideways` returns 422 with `errors.direction`.
- `test_list_sorts_by_allowed_column_in_both_directions` — seed two rows, assert ascending and descending order of the chosen field.
- `test_non_owner_cannot_sort_by_a_restricted_money_field` — as `production` or `cashier`, `?sort=cost` returns 422.
- In the existing cross-branch test, append `&sort=created_at&direction=desc` and assert the same denial.
- Keep `CatalogApiTest`'s explicit `per_page=100` and `per_page=101` tests unchanged; change only the default-page-size test to 20.

- [ ] **Step 2: Run the tests**

Run: `php artisan test --filter='BranchApiTest|UserApiTest|CatalogApiTest|ProductQuantityDiscountApiTest'`
Expected: FAIL on the new assertions and old 15/10 assertions.

- [ ] **Step 3: Implement the endpoint changes**

In each controller, add `sort` and `direction` from `$request->query()` to the existing filters array passed to the query (or pass `$request->only(['sort', 'direction'])` where no filters array exists). In each query, call `Sorting::resolve($filters, $actor->role, $allowed, $restricted)` then `Sorting::apply($query, $sort)` before `paginate()`. Allowed columns are the persisted fields backing visible headers in that list; money fields are listed in `$restricted`. Change default `paginate(15)` and `paginate(10)` calls to 20. In `ProductController` change the `per_page` default from 10 to 20 while keeping its validation and max 100. Keep the empty-result branch of `MaterialQueries` at 20.

- [ ] **Step 4: Run the tests again**

Run: `php artisan test --filter='BranchApiTest|UserApiTest|CatalogApiTest|ProductQuantityDiscountApiTest'`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Identity app/Modules/Catalog tests/Feature/Api/BranchApiTest.php tests/Feature/Api/UserApiTest.php tests/Feature/Api/CatalogApiTest.php tests/Feature/Api/ProductQuantityDiscountApiTest.php
git commit -m "feat: sort identity and catalog lists with 20 row pages"
```

---

### Task 3: Inventory and Sales list endpoints

**Files:**
- Modify: `app/Modules/Inventory/Http/Controllers/PurchaseController.php`, `app/Modules/Inventory/Queries/PurchaseList.php`, `Inventory/Queries/WasteList.php`, `app/Modules/Sales/Http/Controllers/CustomerController.php`, `InvoiceController.php`, `ExpenseController.php`, `app/Modules/Sales/Queries/CustomerList.php`, `InvoiceList.php`, `ExpenseList.php`
- Test: `tests/Feature/Api/PurchaseApiTest.php`, `tests/Feature/Api/CustomerApiTest.php`, `tests/Feature/Api/InvoiceApiTest.php`, `tests/Feature/Api/ExpenseApiTest.php`

**Interfaces:**
- Consumes: `Sorting::resolve()` / `Sorting::apply()`, and the existing `BranchScope` calls in these queries.
- Produces: sorted lists with 20 rows by default; customer list already at 20 and unchanged in size.

- [ ] **Step 1: Update failing tests**

Add the same five new tests from Task 2 to each of the four test files, using a field visible on that list. In `InvoiceApiTest`, add a test that two invoices with the same `created_date` keep a stable order across pages 1 and 2. Append sort params to the existing cross-branch test. Assert 20 rows and `per_page=20` where the old value was 15.

- [ ] **Step 2: Run the tests**

Run: `php artisan test --filter='PurchaseApiTest|CustomerApiTest|InvoiceApiTest|ExpenseApiTest'`
Expected: FAIL.

- [ ] **Step 3: Implement the endpoint changes**

Apply the same controller/query pattern as Task 2. Keep `BranchScope::apply()` untouched and place the sort call after branch filtering. Restrict `total_amount`, `grand_total`, `receivable`, `amount`, `discount`, and payment fields for the roles that cannot see them per `AGENTS.md`. Change default page size from 15 to 20; leave `CustomerList` at 20.

- [ ] **Step 4: Run the tests again**

Run: `php artisan test --filter='PurchaseApiTest|CustomerApiTest|InvoiceApiTest|ExpenseApiTest'`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Inventory app/Modules/Sales tests/Feature/Api/PurchaseApiTest.php tests/Feature/Api/CustomerApiTest.php tests/Feature/Api/InvoiceApiTest.php tests/Feature/Api/ExpenseApiTest.php
git commit -m "feat: sort inventory and sales lists with 20 row pages"
```

---

### Task 4: Production, audit and backup list endpoints

**Files:**
- Modify: `app/Modules/Production/Http/Controllers/ProductionController.php`, `WasteController.php`, `app/Modules/Production/Queries/ProductionQueue.php`, `app/Modules/Inventory/Queries/WasteList.php`, `app/Modules/Reporting/Http/Controllers/AuditController.php`, `app/Modules/Audit/Queries/AuditLogList.php`, `app/Modules/Audit/Http/Controllers/BackupController.php`
- Test: `tests/Feature/Api/ProductionApiTest.php`, `tests/Feature/Api/AuditApiTest.php`, `tests/Feature/Api/BackupApiTest.php`

**Interfaces:**
- Consumes: `Sorting::resolve()` / `Sorting::apply()`.
- Produces: all remaining paginated list endpoints sorted with 20 rows by default.

- [ ] **Step 1: Update failing tests**

Add the same five new tests from Task 2 to each test file. Update `BackupApiTest` default-page assertions from 10 to 20 and change offsets from `data.0`/`data.9` to `data.0`/`data.19`; keep its explicit `per_page=50` and `per_page=51` tests. Add an audit test that an invalid `sort` now returns 422 instead of silently falling back. Append sort params to the existing cross-branch/role tests.

- [ ] **Step 2: Run the tests**

Run: `php artisan test --filter='ProductionApiTest|AuditApiTest|BackupApiTest'`
Expected: FAIL.

- [ ] **Step 3: Implement the endpoint changes**

Apply the same pattern as Task 2. Replace `AuditLogList`'s inline `in_array` fallback and `desc` coercion with `Sorting::resolve()` / `Sorting::apply()`; keep its allowed columns `created_at`, `username`, `role`, `action`. Change default page size from 15 or 10 to 20. In `BackupController` change the `per_page` default from 10 to 20 while keeping validation and max 50. Do not change the production queue's default order when no `sort` is supplied.

- [ ] **Step 4: Run the tests again**

Run: `php artisan test --filter='ProductionApiTest|AuditApiTest|BackupApiTest'`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Production app/Modules/Reporting/Http/Controllers/AuditController.php app/Modules/Audit tests/Feature/Api/ProductionApiTest.php tests/Feature/Api/AuditApiTest.php tests/Feature/Api/BackupApiTest.php
git commit -m "feat: sort production audit and backup lists with 20 row pages"
```

---

### Task 5: Shared frontend sort state and headers

**Files:**
- Create: `frontend/src/lib/sorting.ts`, `frontend/src/lib/sorting.test.ts`
- Modify: `frontend/src/components/ui/Table.tsx`, `frontend/src/components/ResourceTable.tsx`, `frontend/src/components/admin/CrudPage.tsx`, `frontend/src/components/admin/CrudPage.test.tsx`

**Interfaces:**
- Consumes: `Paginated<T>` from `frontend/src/api/types.ts`; lucide-react icons; `Button` from `frontend/src/components/ui/Button.tsx`.
- Produces: `TableSort = { sort: string; direction: 'asc' | 'desc' }`; `nextSort(current: TableSort | null, key: string): TableSort | null`; `ariaSort(current: TableSort | null, key: string): 'ascending'|'descending'|'none'`; `TableQueryParams = { page: number; sort?: string; direction?: 'asc' | 'desc' }`; `ResourceColumn<T>` gains optional `sortKey?: string`; both wrappers' `queryFn` takes `(params: TableQueryParams)`; query key becomes `[...queryKey, sort ?? '', direction ?? '', page]`.

- [ ] **Step 1: Write failing pure tests**

In `frontend/src/lib/sorting.test.ts`:
- `test_next_sort_starts_ascending_for_a_new_column` — assert `{ sort: 'name', direction: 'asc' }`.
- `test_next_sort_cycles_to_descending_then_default` — assert desc then `null`.
- `test_next_sort_resets_when_a_different_column_is_clicked` — assert asc for the new key.
- `test_aria_sort_maps_state_to_attribute_values` — assert `ascending`, `descending`, `none`.

In `frontend/src/components/admin/CrudPage.test.tsx`, add a test that seeds query data under the new key `[...queryKey, 'name', 'asc', 1]` and asserts the active header carries `aria-sort="ascending"`.

- [ ] **Step 2: Run the tests**

Run: `npm --prefix frontend run test -- src/lib/sorting.test.ts src/components/admin/CrudPage.test.tsx`
Expected: FAIL because the module and prop do not exist.

- [ ] **Step 3: Implement the frontend sort contract**

Add the pure helpers in `frontend/src/lib/sorting.ts`. Add `SortableHeader` to `frontend/src/components/ui/Table.tsx`: it renders `TableHeaderCell` with `aria-sort`, a `button type="button"`, the label, and a lucide arrow (`ArrowUp`, `ArrowDown`, or `ArrowUpDown`); it is rendered only when a `sortKey` is supplied. Update `ResourceColumn<T>` and both wrappers to use `TableQueryParams`, hold sort state, pass `sort`/`direction` into `queryFn`, include them in the query key, and call `nextSort` on header click. Update both invalidation sites to invalidate the base `queryKey` so all sort/page variants are covered.

- [ ] **Step 4: Run the tests again**

Run: `npm --prefix frontend run test -- src/lib/sorting.test.ts src/components/admin/CrudPage.test.tsx`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/lib/sorting.ts frontend/src/lib/sorting.test.ts frontend/src/components/ui/Table.tsx frontend/src/components/ResourceTable.tsx frontend/src/components/admin/CrudPage.tsx frontend/src/components/admin/CrudPage.test.tsx
git commit -m "feat: add sortable headers to shared table wrappers"
```

---

### Task 6: Pagination control

**Files:**
- Modify: `frontend/src/lib/pagination.ts`, `frontend/src/lib/pagination.test.ts`
- Modify: `frontend/src/components/ui/Pagination.tsx`
- Create: `frontend/src/components/ui/Pagination.test.tsx`

**Interfaces:**
- Consumes: `pageWindow` from `frontend/src/lib/pagination.ts`; `Button` and lucide icons.
- Produces: `PageItem = number | 'gap'`; `pageItems(current: number, last: number): PageItem[]`; `clampPage(value: number, last: number): number`. `Pagination` keeps its existing props: `{ page, lastPage, total?, perPage?, onPageChange }`.

- [ ] **Step 1: Write failing tests**

In `frontend/src/lib/pagination.test.ts`:
- `test_page_items_shows_all_numbers_for_five_or_fewer_pages` — `pageItems(1, 4)` equals `[1, 2, 3, 4]`.
- `test_page_items_windows_around_current_page` — `pageItems(150, 313)` includes `1`, `'gap'`, `149`, `150`, `151`, `'gap'`, `313`.
- `test_page_items_omits_gaps_when_pages_are_adjacent` — no `'gap'` between 1 and the current window when the window starts at 2.
- `test_clamp_page_bounds_values` — `clampPage(0, 313)` is 1, `clampPage(999, 313)` is 313.

In `frontend/src/components/ui/Pagination.test.tsx`, use `renderToStaticMarkup` with a QueryClient-free render:
- `test_renders_arrows_numbers_and_summary` — markup contains previous/next `aria-label`s, page numbers, and the existing `Halaman`/`Menampilkan` summary text.
- `test_renders_gap_for_many_pages` — markup contains an ellipsis element with an accessible label for page jump.

- [ ] **Step 2: Run the tests**

Run: `npm --prefix frontend run test -- src/lib/pagination.test.ts src/components/ui/Pagination.test.tsx`
Expected: FAIL because the helpers and markup do not exist.

- [ ] **Step 3: Implement the pagination control**

Add `pageItems` and `clampPage` to `frontend/src/lib/pagination.ts` without changing `pageWindow`. Rewrite `Pagination` to render the summary line, a `ChevronLeft` button, the `pageItems` sequence, and a `ChevronRight` button, each with an `aria-label`. Active page uses the existing primary button styling. Each `'gap'` is a button showing `MoreHorizontal` that opens a small inline input; submitting clamps the typed value with `clampPage` and calls `onPageChange`. Keep the existing `null` return conditions.

- [ ] **Step 4: Run the tests again**

Run: `npm --prefix frontend run test -- src/lib/pagination.test.ts src/components/ui/Pagination.test.tsx`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/lib/pagination.ts frontend/src/lib/pagination.test.ts frontend/src/components/ui/Pagination.tsx frontend/src/components/ui/Pagination.test.tsx
git commit -m "feat: add numbered pagination and page jump"
```

---

### Task 7: Migrate wrapper-based list pages

**Files (modify):**
- `frontend/src/features/purchases/PurchasesPage.tsx`
- `frontend/src/features/manager/AdminPages.tsx`
- `frontend/src/features/owner/AdminPages.tsx`
- `frontend/src/features/catalog/ProductsPage.tsx`
- `frontend/src/features/customers/CustomerManagementPage.tsx`
- `frontend/src/features/catalog/AttributesPage.tsx`
- Test: `frontend/src/features/catalog/ProductsPage.test.tsx`

**Interfaces:**
- Consumes: `ResourceColumn.sortKey`, `TableQueryParams`, and the new query key from Task 5.
- Produces: all wrapper-based list pages sorted server-side.

- [ ] **Step 1: Update tests**

In `ProductsPage.test.tsx`, seed query data under the new key shape with a sort value and assert that a sortable header is present with `aria-sort`. Keep existing assertions intact.

- [ ] **Step 2: Run the tests**

Run: `npm --prefix frontend run test -- src/features/catalog/ProductsPage.test.tsx`
Expected: FAIL because the page still uses the old query key.

- [ ] **Step 3: Migrate the pages**

Change each `queryFn` from `(page) => api.x({ page })` to `(params) => api.x({ page: params.page, sort: params.sort, direction: params.direction })`. Add `sortKey` to columns whose header maps to a persisted column accepted by that endpoint's allow-list from Tasks 2–4; leave other columns plain. For `AttributesPage`, keep `paginated={false}` and omit `sortKey` on all columns. Do not change visible copy or column order.

- [ ] **Step 4: Run the tests and typecheck**

Run: `npm --prefix frontend run test -- src/features/catalog/ProductsPage.test.tsx` then `npm --prefix frontend run typecheck`
Expected: PASS for both.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/features/purchases/PurchasesPage.tsx frontend/src/features/manager/AdminPages.tsx frontend/src/features/owner/AdminPages.tsx frontend/src/features/catalog/ProductsPage.tsx frontend/src/features/catalog/AttributesPage.tsx frontend/src/features/customers/CustomerManagementPage.tsx frontend/src/features/catalog/ProductsPage.test.tsx
git commit -m "feat: sort wrapper-based list pages"
```

---

### Task 8: Migrate bespoke paginated pages

**Files (modify):**
- `frontend/src/features/production/ProductionQueuePage.tsx`, `ProductionWastePage.tsx`, `ProductionMaterialsPage.tsx`
- `frontend/src/features/cashier/CashierExpensesPage.tsx`, `CashierPickupPage.tsx`, `CashierPaymentsPage.tsx`
- `frontend/src/features/owner/AuditPage.tsx`, `BackupPage.tsx`
- `frontend/src/features/designer/DesignerOrdersPage.tsx`
- Test: `frontend/src/features/designer/DesignerOrdersPage.test.tsx`

**Interfaces:**
- Consumes: `ResourceTable`, `ResourceColumn.sortKey`, `TableQueryParams`.
- Produces: every paginated list page renders through the shared wrapper with sorting and the new pagination control; audit page dropdowns removed.

- [ ] **Step 1: Update tests**

In `DesignerOrdersPage.test.tsx`, seed the new query key shape and assert a sortable header with `aria-sort` is rendered. Remove any assertion tied to the old `Pagination` text buttons.

- [ ] **Step 2: Run the tests**

Run: `npm --prefix frontend run test -- src/features/designer/DesignerOrdersPage.test.tsx`
Expected: FAIL because the page still uses bespoke headers.

- [ ] **Step 3: Migrate the pages**

Replace each bespoke `Table` + `Pagination` pair with `ResourceTable`, preserving the existing layout through `className`, `cardActions`, `expandedRow`, `emptyMessage`, and column `className` values. Convert every `queryFn` to `(params) => api.x({ page: params.page, sort: params.sort, direction: params.direction })`. Add `sortKey` only for columns backed by an allowed persisted field. In `AuditPage`, remove the `Urutkan`/`Arah` selects and their local state; sorting is now driven only by headers. Do not change Indonesian copy or column order.

- [ ] **Step 4: Run the tests, typecheck, lint and build**

Run: `npm --prefix frontend run test -- src/features/designer/DesignerOrdersPage.test.tsx`, then `npm --prefix frontend run typecheck`, `npm --prefix frontend run lint`, `npm --prefix frontend run build`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/features/production frontend/src/features/cashier frontend/src/features/owner/AuditPage.tsx frontend/src/features/owner/BackupPage.tsx frontend/src/features/designer/DesignerOrdersPage.tsx frontend/src/features/designer/DesignerOrdersPage.test.tsx
git commit -m "feat: sort all paginated list pages"
```

---

### Task 9: Documentation and final verification

**Files:**
- Modify: `docs/requirements/fr.md` (FR7 around line 118–125), `docs/requirements/nfr.md` (NFR1 row line 9), `docs/requirements/access-matrix.md` (`## Rules`), `docs/requirements/implementation-gaps.md` (new dated evidence heading), `docs/architecture/api-contracts.md` (`## 1. Conventions` line 17 and each list endpoint), `docs/architecture/frontend-architecture.md` (`## 5. UI Conventions` pagination and ResourceTable sections)

**Interfaces:**
- Consumes: the behavior delivered in Tasks 1–8.

- [ ] **Step 1: Update docs**

Record: 20 rows per page as the default; `sort`/`direction` query params with allow-lists and 422 behavior; role-restricted sort keys; the new pagination control and page jump; audit page now uses headers instead of dropdowns. Change the existing 10-per-page statements in `fr.md` FR7 and `nfr.md` NFR1. Add a dated verification-evidence section to `implementation-gaps.md`. Leave `access-matrix.md` unchanged if authorization did not change.

- [ ] **Step 2: Run the full verification**

Run: `./init.sh`, then `./vendor/bin/pint --test`, `./vendor/bin/phpstan analyse --memory-limit=1G`, `composer audit`
Expected: all PASS.

- [ ] **Step 3: Browser smoke check**

Open each role's list pages at 390, 768, and 1440 px. Verify header click order, active arrow, page numbers, jump input, and 20 rows per page. Fix any layout regression found before committing.

- [ ] **Step 4: Commit**

```bash
git add docs/requirements/fr.md docs/requirements/nfr.md docs/requirements/access-matrix.md docs/requirements/implementation-gaps.md docs/architecture/api-contracts.md docs/architecture/frontend-architecture.md
git commit -m "docs: record sortable tables and 20 row pagination"
```
