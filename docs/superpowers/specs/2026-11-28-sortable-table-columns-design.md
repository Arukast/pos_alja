# Sortable table column headers and uniform pagination

Date: 2026-11-28

## Intent and why

Users want to click a table column header to sort the rows by that column, ascending or descending. This applies to every paginated list page in the SPA. Sorting must stay correct across pages, so ordering is done on the server rather than on rows already loaded in the browser. Users also want every list page to show twenty rows per page, with a pagination control that shows page numbers and lets them jump to a chosen page.

## Goals

- Every paginated list page renders clickable headers for columns marked sortable, with a visible indicator of the active column and direction.
- Clicking a header cycles ascending, then descending, then back to the endpoint's default order.
- Sort state is part of the TanStack Query key so changing it refetches and caches correctly.
- Backend list endpoints accept `sort` and `direction`, validated against a per-endpoint allow-list.
- When no `sort` is supplied, each endpoint keeps its current hard-coded default order.
- Every paginated list endpoint defaults to twenty rows per page. An explicit `per_page` supplied by a caller is still honored.
- The existing `Pagination` component gains numbered pages, arrow navigation, and a page-jump control, while keeping its current summary text.
- Header cells are keyboard accessible and expose `aria-sort`.

## Non-goals

- Client-side sorting of the currently loaded page.
- Multi-column sorting.
- Persisting sort choice in the URL or local storage.
- Making computed or derived display columns sortable unless they map to a persisted column.
- Changing any role-based money visibility rules.
- Adding sortable headers to dashboard and report aggregate tables. Those are non-paginated slices of aggregate responses and are explicitly out of scope.

## Anti-goals

- Allowing arbitrary database columns through the sort parameter.
- Breaking pagination by sorting only the visible page, or by using a non-deterministic order.
- Letting row order reveal price, cost, profit, discount, receivable, or payment values to roles that cannot see them.
- Changing the layout of dashboards and reports.
- Breaking the existing intentional `per_page: 1` count query on the admin materials page.

## Constraints

- Existing convention is `sort` (column name) plus `direction` (`asc`/`desc`), established by `AuditLogList` and the audit-log endpoint. Keep it.
- All queries must work on SQLite and PostgreSQL: Eloquent `orderBy` only, no platform-specific raw SQL.
- Branch scope must still apply. Sorting never bypasses `BranchScope` or record-level authorization.
- Money visibility rules from AGENTS.md remain unchanged.
- `Paginated<T>` exposes `current_page`, `last_page`, `per_page`, and `total` in `meta`; the pagination UI builds on those fields.
- Tailwind 4 tokens stay in `frontend/src/styles/app.css`; no `tailwind.config.js`.
- Indonesian UI copy is preserved; code stays English.
- No new dependencies.
- Verification: `php artisan test`, Pint, PHPStan, Composer audit, frontend typecheck/lint/test/build, `./init.sh`, and browser smoke checks at 390, 768, 1440 px.

## Approaches considered

### Frontend

1. Add a small `SortableHeader` primitive plus a sort-state hook and use them in the shared wrappers and each bespoke header cell. Lower layout risk but many separate state-wiring points. Rejected by the human partner.
2. Convert all paginated list pages to `ResourceTable` and extend the shared column type and wrappers with sorting. Chosen. One state path and one header implementation, at the cost of rewriting bespoke table markup on paginated pages. Layout-regression risk is mitigated by preserving wrapper slots (`className`, `cardActions`, `expandedRow`, `emptyMessage`) and verifying at all three breakpoints.
3. Client-side sorting of loaded rows. Rejected by the human partner because it is wrong with pagination.

### Backend

1. Add one `App\Support\Sorting` helper that validates `direction`, checks `sort` against a per-query allow-list, applies role-based restrictions, and adds `orderBy`. Each list query declares its allowed columns and default order. Chosen: the security-sensitive whitelist lives in one place.
2. Copy the inline `AuditLogList` pattern into every list query. Rejected: roughly twenty copies of the same validation invite a mistake.

## Decisions made here

- Sorting is opt-in per column. A column is clickable only when it supplies a sort key; other columns stay plain text.
- Click cycle is ascending, descending, default. The indicator shows an up arrow, a down arrow, or nothing for the default order.
- Sort param rules: `sort` alone means ascending; `direction` without `sort` leaves the endpoint's default order; invalid `sort` or `direction` returns 422.
- Allow-lists are role-aware. A sort key that maps to a field a role cannot see (cost, profit, discount, receivable, payments) is excluded for that role.
- A custom sort keeps a deterministic tiebreaker, normally the row `id`, in the same direction, so pagination never drops or repeats rows.
- "List endpoint" means an endpoint backing a paginated list page, plus the existing audit-log endpoint. Non-list collection helpers such as materials/similar are excluded.
- `ResourceTable` and `CrudPage` share the same column type, so both gain sorting from one type change. Sort state is added to their query keys and passed to `queryFn` as query params. Every affected invalidation call site is updated.
- The audit-log page moves from its two dropdowns to clickable headers; the dropdowns are removed.
- All paginated list endpoints default to twenty rows. Explicit `per_page` parameters are still accepted and honored, including the existing count query that asks for one row.
- `Pagination` keeps its summary line and replaces the two text buttons with a left arrow, numbered pages, a page-jump control, the last page, and a right arrow. With few pages, all page numbers are shown and the jump control is omitted. Otherwise the window shows the first page, the pages immediately around the current page, and the last page, with an ellipsis wherever pages are skipped. Each ellipsis opens a small inline input where a page number can be typed and submitted to jump to that page. Out-of-range values are clamped to the first or last page.
- Arrow indicators and navigation icons use the project's existing icon convention if one exists; otherwise a small inline SVG is added in the shared component. No dependency is added.
- Pages that display aggregates with no single persisted backing column keep those columns non-sortable.

## What is left to the builder

- Enumerate every paginated list page and bespoke table; map each visible column to a persisted sort key or deliberately leave it unsortable.
- Extend `ResourceColumn` with an optional sort key and render a keyboard-accessible header button with `aria-sort` and a direction indicator.
- Add sort state to `ResourceTable` and `CrudPage`, feed it into query params and query keys, and update affected invalidation call sites.
- Implement the `App\Support\Sorting` helper with unit tests for allowed, disallowed, role-restricted, missing, and invalid inputs.
- Add `sort`/`direction` handling to each backend list query using the helper, with tests for guest 401, wrong role 403, cross-branch denial, validation 422, and the happy path in both directions.
- Change backend pagination defaults to twenty where they differ, without removing explicit `per_page` overrides, and update tests that assert page sizes.
- Rewrite `Pagination` with numbered pages and the page-jump control, keeping the summary text, and add component tests for few pages, many pages, current-page window, ellipsis jump, and out-of-range input.
- Convert bespoke paginated tables to `ResourceTable` while preserving their layout, and migrate the audit-log page off its dropdowns.
- Update docs: `docs/requirements/fr.md`, `docs/requirements/nfr.md`, `docs/architecture/api-contracts.md`, `docs/architecture/frontend-architecture.md`, `docs/requirements/implementation-gaps.md`. Update `docs/requirements/access-matrix.md` only if authorization actually changes.
- Verify with the repository's standard checks and browser smoke tests at 390, 768, and 1440 px.

## Risks

- Converting bespoke tables to the shared wrapper can change layouts; browser checks at all three breakpoints are required before completion.
- Changing the query-key shape can silently break cache invalidation; all affected call sites must be updated together.
- Role-aware sort keys must be tested for each restricted role so ordering cannot leak hidden money fields.
- Changing the default page size changes counts and offsets in existing tests and may affect report totals if any are derived from paginated results.
- The explicit `per_page: 1` count query must keep working after defaults change.
