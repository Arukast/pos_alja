# Frontend Architecture

- **App:** `frontend/`, React 19 + TypeScript + Vite.
- **Styling:** Tailwind CSS 4 with `@theme` tokens in `frontend/src/styles/app.css`.
- **Server state:** TanStack Query.
- **Routing:** React Router with role guards.
- **API:** `apiFetch` and `apiDownload` in `frontend/src/lib/api.ts`, handling cookies, CSRF, `X-XSRF-TOKEN`, 401 handling, file downloads from `Content-Disposition`, and typed errors.

## 1. Routes

| Route | Role | Screen |
| :--- | :--- | :--- |
| `/login` | guest | Login |
| `/` | authenticated | Redirect to role home |
| `/profile` | authenticated | Profile, password, account deactivation |
| `/customers` | owner, manager, designer (write); cashier (read) | Shared "Pelanggan" management: paginated list with institution multi-label create/edit; production is denied and redirects to its role home |
| `/owner` | owner | Finance dashboard |
| `/owner/revenue` | owner | Gross revenue detail |
| `/owner/base-cost` | owner | Base cost detail |
| `/owner/net-profit` | owner | Net profit detail |
| `/owner/expenses` | owner | Expense entry and detail |
| `/owner/audit` | owner | Audit trail with a search filter, sortable column headers instead of sort dropdowns, and a per-row payload detail modal |
| `/owner/backups` | owner | Backup history, manual run, download, pin/unpin, schedule and retention settings |
| `/owner/purchases` | owner | Purchase history and purchase entry |
| `/owner/users`, `/owner/branches`, `/owner/categories`, `/owner/products`, `/owner/attributes`, `/owner/materials` | owner | Administration CRUD; quantity tiers are global `min_qty`/`discount_percent` rows edited inline in the product modal |
| `/manager` | manager | Branch dashboard with period selector and branch finance/production KPIs |
| `/manager/revenue`, `/manager/base-cost`, `/manager/net-profit`, `/manager/expenses` | manager | Branch-scoped periodic financial reports with Excel/PDF export |
| `/manager/materials`, `/manager/ledgers` | manager | Inventory and stock ledgers |
| `/manager/finishing` | manager | Atribut page: own-branch attribute writes plus a read-only Tipe Atribut tab; global rows read-only |
| `/owner/quantity-tiers`, `/manager/quantity-tiers`, `/manager/pricing` | owner, manager | Removed standalone tier pages; URLs now redirect to `/owner/products` or `/manager/products` |
| `/manager/purchases` | manager | Purchase history and purchase entry, own branch only |
| `/manager/leaderboard`, `/manager/users` | manager | Performance and user administration |
| `/cashier` | cashier | Cashier dashboard |
| `/cashier/payments` | cashier | Payment queue and checkout |
| `/cashier/pickup` | cashier | Pickup queue |
| `/designer` | designer | Designer dashboard |
| `/designer/new-order` | designer | Search-first customer picker, institution choice, quote, cart, invoice |
| `/designer/orders` | designer | Invoice list and print links |
| `/designer/orders/:id/edit` | designer | Edit invoice items while unpaid and before production |
| `/production` | production | Production dashboard |
| `/production/materials` | production | Read-only Bahan & Stok with low-stock filter |
| `/production/queue` | production | Start/complete/fail/reopen controls, inline waste modal, server-side status and search filters |
| `/production/waste` | production | Read-only Riwayat Bahan Terbuang history |
| `/orders/:id/ticket` | authenticated | A4 work ticket (`Tiket Perintah Kerja`), no money fields |
| `/orders/:id/receipt` | owner, manager, cashier, designer | 80 mm receipt (`Nota`) |
| `/dashboard?tab=...` | authenticated | Legacy redirect to role routes |

## 2. Structure

```
src/
  api/            client, queries, mutations, shared types
  auth/           AuthProvider, useAuth, RequireAuth, roleHome
  components/     AppShell, Sidebar, MobileDrawer, PageBanner, PrintHeader, ThemeToggle, UserPopover
  components/ui/  Button, Input, Select, Checkbox, Modal, Table, Card, ...
  components/admin/CrudPage
  features/       owner, manager, cashier, designer, production, customers, print
  hooks/          useBranches, useOrderUpdates, useReportExport
  lib/            api, money, dates, errors, echo, pagination, sorting, units, backups, cn
  routes/         router, legacy redirects
  styles/         app.css tokens
```

## 3. Authentication And Guards

- `AuthProvider` loads `GET /auth/me` on mount and exposes `user`, `login`, `logout`, and `refresh`.
- `RequireAuth` redirects guests to `/login`.
- `RequireRole` redirects a role to its home route.
- A 401 clears auth state and sends the user to login.
- The SPA uses relative `/api` and `/sanctum` requests; Vite proxies them in development and Nginx proxies them in production.

## 4. Data And Mutations

- Query keys follow `[module, resource, params]`.
- Mutations invalidate the relevant list, dashboard, and queue keys.
- `OrderUpdated` invalidates all queries; the event carries no data.
- Forms use `mapApiErrors` to render field-level 422 errors.
- Server-owned money is always displayed through `formatMoney`; the SPA never submits authoritative line prices. `apiFetch` exposes `/product-quantity-discounts` for tier reads/writes (the REST endpoints are kept even though the standalone tier UI is gone); the removed `Pricing` type and `api.pricing` calls have no replacement, and quote/cart lines carry `product_id`/`material_id` instead of a pricing identity. Quote previews, designer cart lines, and invoice item details show a muted `Diskon jumlah (n%)` line from `quantity_discount_percent`; no client-side price is computed. Per-attribute counts (`attribute_quantities`) are sent for the server to charge `(attribute.price + linked material.price) * count` and `(attribute.cost + linked material.cost) * count` into the base before the charge multiplier (`max(area * quantity, 1)` for `m2`, minimum 1 m²; `quantity` for every other unit), like a product line's material; the SPA never multiplies attribute or linked-material prices locally. The product catalog form does submit the optional base `price`/`cost` master values; the server adds them to the material/attribute chain before the reseller, charge-multiplier, and tier discounts, so they are not authoritative quote line prices. `Product.price` is typed as a required two-decimal string and `Product.cost` as optional, matching role-gated resource output: designers receive `price` only through `/quotes/options`.

## 5. UI Conventions

- Design tokens and component specifications live in `docs/architecture/design-system.md`. Read it before
  adding a token, a primitive, or a new page layout.
- Sidebar navigation, collapsible desktop rail, mobile drawer.
- Light/dark mode with `dark` class and `theme` in `localStorage`.
- Responsive layouts checked at 390, 768, and 1440 px.
- Native `<dialog>` modals with focus handling.
- Tables scroll horizontally on small screens. In CRUD tables the action column sticks to the right at every width; in the production queue the action column and in purchases the total column stick only below `lg:` (`max-lg:sticky`).
- Pagination copy is Indonesian: `Menampilkan X–Y dari Z` when a total is known, with `Halaman X dari Y` for
  lists whose total cannot be stated honestly. The numbered control shows the first page, a window around
  the current page, the last page, previous/next arrows (`Halaman sebelumnya`/`Halaman berikutnya`), and a
  clickable ellipsis (`Lompat ke halaman`) that opens a number input (`Nomor halaman`). The jump is clamped
  to `1..last_page` by `clampPage`. Pages default to 20 rows, matching the server. The summary is hidden on
  `/cashier/payments`, which filters paid invoices out of the fetched page, so its displayed count would not
  match the server `meta`.
- Sortable headers are buttons labelled `Urutkan {label}` that cycle ascending -> descending -> default
  (`nextSort`) and set `aria-sort` to `ascending`, `descending`, or `none` (`ariaSort`). Only keys the role
  may read are offered; the server rejects anything outside its per-endpoint allow-list with 422. Changing
  a filter (query-key change) resets the page to 1 and restores the initial sort (`null` in `ResourceTable`,
  `initialSort` in `CrudPage`); a `pageResetKey` change resets only the page and keeps the current sort.
- A failed query renders an `EmptyState` with a `Coba lagi` retry that refetches; `ResourceTable` and the
  designer order form's `/quotes/options` selectors follow it. A successful empty result uses the empty copy,
  and errors inside a control stay inline. The states are never merged.
- `/production/queue` shows `Area` (m²) and `Operator` at `lg:` and above with a `Gagal` badge for status `3`. A failed order with no waste shows a `Belum ada bahan terbuang` warning badge in its invoice cell at every width, and closing its auto-opened waste modal asks `Belum ada bahan terbuang. Tetap tutup?`. Status `0` offers `Mulai`, status `1` offers `Selesaikan` and `Gagal`, and status `3` offers `Proses Ulang`; status `0`, `1`, and `3` offer `Bahan Terbuang`. Failing opens the waste modal with the failed order. It never shows money. `/production/materials` is a read-only Bahan & Stok list: no create/edit/delete or money fields, with the same low-stock filter. `/production/waste` is read-only history titled "Riwayat Bahan Terbuang" with no create form.
- Print views have dedicated `@media print` CSS: the production work ticket (`/orders/:id/ticket`, available to every authenticated role) and the 80 mm payment receipt (`/orders/:id/receipt`, denied to production), with `PrintHeader` CMYK marks on white paper. There is no dedicated A4 invoice layout.
- `/customers` is one shared `CrudPage<Customer>` for owner, manager, designer, and cashier, guarded by `RequireRole roles={['owner','manager','designer','cashier']}` and fed by `api.customers({ page })` with `queryKey: ['customers']`. It shows `Nama`, `Institusi` (`row.institutions.join(', ')`), `Tipe`, and `Telepon`. `canEditCustomer(role)` allows owner, manager, and designer to create/edit; cashier sees rows with no create button and `canEditRow` false, and production has no route or sidebar link. The form offers all six labels from `CUSTOMER_INSTITUTIONS` as a required multi-select defaulting to `Masyarakat/Retail`, with `Reguler`/`Reseller` type and optional phone, email, and address. `getValue` drops unknown legacy labels for editing while keeping at least one valid label. Both create and update invalidate `['customers']`; update uses `api.updateCustomer(id, values)` (`PUT /customers/{id}`), which is full replacement on the server.
- `/designer/new-order` is search-first: the customer query is `enabled: !customer && customerSearch.trim() !== ''`, so an empty search renders `Cari pelanggan untuk memilih.` with no rows, no spinner, and no `/customers` request. Typing a name or phone fragment shows matches by name or phone. Selecting a customer reveals an `Institusi pesanan` select built from `institutionOptions(customer)` (customer labels, with a legacy singular fallback) and defaults to `defaultInstitution(customer)`; the chosen label is sent as `institution` on `api.createInvoice` only when it is one of `CUSTOMER_INSTITUTIONS`; a legacy label outside that list is omitted so the server falls back to the customer's first stored label. Both "Tambah Pelanggan" and "Buat pelanggan baru" navigate to `/customers`; the old `/designer/customers/new` page and route are removed. The cart stays local component state with no draft persistence.
- The designer order form follows Product -> Material -> Atribut, deriving dimension inputs from `selectedProduct.selling_unit === 'm2'` and filtering the Material dropdown to `selectedProduct.material_ids` when mapped (falling back to all branch materials when empty). With `requires_material = false`, the `Bahan` select is hidden, the material guard is skipped, and the quote/cart sends `material_id: null`; with `uses_attributes = false`, all attribute selects are hidden. When `attribute_type_ids`/`attribute_ids` are mapped, only those active types/attributes are offered (empty mapping means all active options). Changing the product clears an incompatible material and resets the attribute selections. Cart lines omit the ` · ` separator when there is no material name. The `/quotes/options` lists follow the active catalog filters: active categories only, active products in an active or null category, and globally active materials in an active category with an active branch-stock row. The new-order page renders one select per active type in `sort_order` (not a fixed finishing/display pair), sends `selected_attributes[]` with at most one attribute per type, and has no fixed cap. For a selected attribute whose `material_id` is set, the form renders an additional `Jumlah <name>` number input (`min=1`, `max=1000`, default `1`); attributes without a material link show no count input. `frontend/src/features/designer/attributeQuantities.ts` holds the draft/cart `attribute_quantities` map and coerces number-input strings to bounded integers (`normalizeAttributeCount`, falling back to `1`) so the strict-integer API rule accepts them. The map is sent in the `/quotes` body through `quoteRequestBody()` and on every invoice item through `invoiceItemRequestBody()`; it is never used to compute a client-side price. The count is per banner: the server adds the linked material's price/cost to the attribute's per count and multiplies the combined base by the `m2` charge multiplier `max(area * quantity, 1)` (minimum 1 m²), while production stock consumption stays `count * line quantity` and is unchanged. Changing the product clears the map along with incompatible selections. The designer edit page requests `include_inactive_attributes=1` through its own `['quote-options','edit']` key: inactive attributes and their inactive types appear only when a row already selected them and stay removable, labelled `(nonaktif)`, while the new-order page keeps `['quote-options']` without the flag. Each edit option carries product metadata (`requires_material`, `uses_attributes`, `attribute_type_ids`, `attribute_ids`, `material_ids`); the product select is always labelled `Produk`, a separate `Bahan` select is hidden only when `requires_material = false`, and attribute selects hide when `uses_attributes = false`. A saved material that is inactive or no longer compatible stays selectable with a `(nonaktif)` or `(tidak kompatibel)` suffix. Changed or newly selected lines are filtered by the line's product metadata, while existing selections remain visible even when inactive or outside the current mapping; the server grandfathers only whole unchanged lines (product, material, and normalized attributes). Attribute types and attributes are managed at `/owner/attributes` (own-branch rows are also editable at `/manager/finishing`), and the quote/invoice API accepts and persists `selected_attributes[]` on `orders.selected_attributes`; there is no separate `order_attributes` snapshot table. Customer creation and editing use the shared `/customers` page described above, not a separate designer screen. The owner product form and products table show `Satuan Jual` through `unitOptions`/`unitLabel` from `lib/units.ts`: new products default to `pcs`, and `m2` renders as `m²`. The `/designer/orders` detail modal uses the existing `['invoice', 'detail', selectedInvoiceId]` query to show `Diskon`, `DP`, `Sisa tagihan`, `Total`, `Harga satuan`, `Subtotal`, and payment rows (`Jumlah`, `Metode`, `Jenis`, `Kasir`, `Waktu`), without any cost or profit field.
- The material screen includes the `unit` dropdown with the seven values, dynamic `Biaya per {unit}` and `Harga per {unit}` labels, a reason-required stock adjustment action, and a low-stock filter. Owner, manager, and production lists render quantities through `unitLabel`/`quantityWithUnit` from `lib/units.ts`, so `m2` shows as `m²` and a null unit falls back to `pcs`. The owner marks low rows with a `menipis` text cue; manager and production also apply a row tint. Owner rows edit each branch's minimum threshold inline through `MinimumStockInline` (`Ubah` -> number input -> `Simpan`/`Batal`, sending that row's `branch_id`); the manager edits the single own-branch Minimum column and its mobile copy without a branch id. A successful save invalidates the owner/manager material lists, the shared `materials` key, and the dashboard without changing `current_stock` or writing a stock-ledger row. A material in an inactive category shows a `Kategori nonaktif` badge under its name on both pages. The materials screen has no Hapus action; the Owner-only delete/restore API remains recovery-only. The Owner Aksi column carries a global `Nonaktifkan global`/`Aktifkan global` toggle, and each Owner `stocks[]` row carries a branch `Nonaktifkan`/`Aktifkan` toggle under the branch name; both include the material name in the accessible label. The Manager Aksi column carries one own-branch toggle (the manager list has no per-stock rows); its Status column shows `Nonaktif` first when the material is globally inactive, and the mobile Bahan block shows a `Nonaktif di cabang` badge when the own-branch row is inactive. Owner rows show a global `Aktif`/`Nonaktif` badge; branch rows show their own badge. Inactive materials and branch rows stay visible with a `Nonaktif` badge and are never filtered out. A toggle invalidates the material lists, quote options, and dashboard. The manager `Bahan Aktif` stat reads `available_total`, and the manager dashboard `Bahan Tersedia` shows the same available count. `/production/materials` is unchanged and exposes no availability flags or count. `/owner/attributes` and `/manager/finishing` copy and types are unchanged.
- `/owner/products` and `/owner/categories` provide Owner create/edit without delete (products include 20-per-page pagination, compatible-material multi-select, `Perlu bahan` and `Gunakan atribut` checkboxes (both default true), `Tipe Atribut yang Kompatibel` and `Atribut yang Kompatibel` multiselects from active options (labels `Nama · Tipe`); the material multiselect is disabled when `Perlu bahan` is off and both attribute multiselects are disabled when `Gunakan atribut` is off, their labels gain `(diabaikan)` while disabled, and the stored IDs remain submitted so the server-side pivots are preserved. The form also has a `Kategori nonaktif` badge with `(nonaktif)` option labels when the category is inactive; categories include `name`, `description`, the derived `products_count`, and `is_active`, with no tiers). `/manager/products` and `/manager/categories` render read-only views for Branch Manager. The Manager product table shows `Semua bahan`, `Semua tipe`, and `Semua atribut` when the corresponding arrays are empty, otherwise comma-separated names from `productCompositionLabels` (types at `xl:` and above); the arrays are display-only and the ID arrays stay authoritative for writes and quote filtering. Product create and update invalidate `['quote-options']` in addition to the product/dashboard keys. The owner product modal renders an inline `Tier Jumlah` section from `ProductTiersField.tsx` with repeatable `Jumlah minimum` and `Diskon` rows, `Tambah tier`/`Hapus tier` actions, and no default row; `productPayload()` always emits `tiers` (an empty array clears all tiers). Compatibility boxes are hidden with `hideWhen` when their toggle is off, but their stored IDs remain in form values and the submitted payload. The manager product list exposes a read-only `Lihat` action that opens the same modal with tier rows disabled. `/owner/attributes` is titled "Atribut" and has two tabs: Atribut (Owner create/edit of `name`, a dynamic `type` select, `price`, `cost`, `is_active`, and an optional branch, where no branch means global, without delete) and Tipe Atribut (Owner type create/edit of `name`, `sort_order`, `is_active`; the generated slug is shown in the table, immutable, and the tab has no Hapus). `/manager/finishing` shares the attribute tab but creates only for the manager's own branch and edits only own-branch rows, so global rows and the Tipe Atribut tab are read-only. The attribute table shows `type_name` instead of the raw slug, the linked material name or `Tanpa bahan` in a `Bahan` column, and formats price/cost through `formatMoney`. The attribute form has a `Bahan` select for both Owner and Manager (the same `AttributesPage` component serves `/owner/attributes` and `/manager/finishing`), with options from `api.materials()` through the shared `['materials','all-options']` query and a `Tanpa bahan` empty option; `attributePayload()` from `attributePayload.ts` sends `material_id` on both create and update, converting an empty selection to `null`. Because an update that omits `material_id` preserves the stored link, the SPA always sends the key so an explicit `null` unlinks. Attribute and type mutations invalidate `['attribute-types']`, `['quote-options']`, and both `['owner','attributes']`/`['manager','attributes']` keys. Sidebar labels are `Atribut` and the routes (`/owner/attributes`, `/manager/finishing`) are unchanged. `/owner/branches` includes the branch `reseller_discount_percent` field. The standalone `QuantityTiersPage` and its owner/manager wrappers are deleted; `/owner/quantity-tiers`, `/manager/quantity-tiers`, and `/manager/pricing` now redirect to the respective products page. Tier rows are configured only in the product modal, and the tier REST endpoints remain available through `api.productQuantityDiscounts`. The product modal always shows two plain number fields, `Harga dasar (ditambahkan ke harga bahan & atribut)` and `Biaya dasar (ditambahkan ke biaya bahan & atribut)`, both defaulting to `'0.00'` and sent as strings by `productPayload()`; a `type: 'custom'` field renders the non-blocking hint `Biaya dasar lebih besar dari harga dasar — cek kembali` only when base cost exceeds base price and cost is greater than zero, and never blocks saving. The manager `Lihat` modal shows the same fields read-only. Material price/cost stays editable on `/owner/materials`, and attribute price/cost on `/owner/attributes` or a manager's own rows at `/manager/finishing`. The pricing-matrix, clone, and machine pages and endpoints are removed; no screen shows `Matriks Harga`.
- `/owner/users` and `/manager/users` (`Manajemen Pengguna`) have no Hapus. Rows render `RoleBadge`, an Aktif/Nonaktif `Badge`, and an `ActiveToggleButton`: deactivation confirms that access ends on the next authenticated `/api/v1` request, activation does not confirm, and the owner's own row has no toggle. `/owner/branches` has no Hapus and no `is_active` checkbox; rows toggle status with branch-specific confirmation. In the user form, inactive branches are labelled `(nonaktif)`, and trashed branches are excluded from the selector and from store/update validation.
- `/owner` and `/manager` dashboards display receivables (`Piutang Usaha`), `Jumlah Pesanan`, and a 4-status production panel (`Antre`, `Diproses`, `Selesai`, `Gagal`), with `Harian`, `Mingguan`, and `Bulanan` period buttons refreshing automatically on `OrderUpdated`. The four shared financial report pages (`GrossRevenuePage`, `BaseCostPage`, `NetProfitPage`, `ExpensesPage`) use `ReportFilterBar` with `Harian`/`Mingguan`/`Bulanan`/`Kustom` presets, hide the branch selector for `manager`, and export `.xlsx`/`.pdf` via `useReportExport` and `apiDownload` with `<Toast>` feedback.
- `/owner/audit` keeps the owner-only global audit table with 20-row pagination. The `Urutkan` and `Arah` dropdowns are removed: `Waktu`, `Pengguna`, `Peran`, and `Aksi` are sortable headers (`created_at`, `username`, `role`, `action`) inside `ResourceTable`. A `Cari` input remains in the card header area; changing the search resets the page to 1 and clears the sort. The `search`, `sort`, `direction`, and `page` query parameters are unchanged. Each row has a `Lihat` button that opens `AuditDetailModal` from the already-loaded row: metadata plus a payload table (`before`/`after` as a three-column comparison, other payloads as key/value rows). There is no extra detail request.
- `/owner/backups` (`BackupPage`) has a `PageBanner` and a "Pengaturan Backup" card header carrying
  `Jalankan Backup`. The card has local/R2 enable toggles, `time` inputs, and four retention numbers per destination with the server's 7-90 / 4-52 / 6-24 / 1-10 bounds. The card shows "Penggunaan R2: X dari Y (Z%)", amber at 80% and red at 100%, the pinned count, "R2 nonaktif, backup lokal saja." when remote is off, and a warning when R2 is enabled but unconfigured (credentials stay operator-only in `.env`).
  - "Riwayat Backup" is a paginated table: Waktu, Jenis (Manual/Terjadwal), Tujuan (Lokal/R2/Keduanya), Status (Menunggu/Berjalan/Berhasil/Sebagian/Gagal), Ukuran, Aksi. Status carries `R2 dilewati`, `Retensi gagal: ...`, and the run error; a `running` row older than 30 minutes shows `Mungkin macet`.
  - `Unduh` is a normal same-origin link to `/api/v1/backups/{id}/download` and only renders when `local_available` or `remote_available`; otherwise the row shows `Tidak tersedia`. `Sematkan`/`Lepas` is a TanStack mutation that invalidates the list and settings.
  - The list refetches every 5 seconds while any queued/running row is at most 2 minutes old; after that it stops and shows "Belum ada hasil. Periksa worker." when every active row is older. The run button is disabled while any queued/running row is under 30 minutes old. A finished run refreshes the settings query so usage updates.
  - The page uses the shared `Card`, `Table`, `Pagination`, `Input`, `Checkbox`, `Badge`, `EmptyState`, `Spinner`, `Toast`, and `Button`; the settings grid stacks below `sm`. Copy is Indonesian.
- `Card` follows the Panel spec (white, 16px radius, 1px border, 20px padding), and `StatCard` follows the KPI
  spec (10px uppercase label, 22px/800 value). Controls are 40px tall, labels 10px uppercase.
- `CrudPage` provides create/edit/delete for admin resources, plus an optional read-only mode (`readOnly`, `viewTitle`) that swaps create/edit/delete for a `Lihat` action and disables every built-in control. Fields accept `hideWhen(values)` to hide a field while keeping its form value, and `type: 'custom'` with `render(values, setValues, errors)` for domain-specific editors; `valuesForFields()` is exported so hidden keys survive seeding and payload mapping.
- `CrudPage` provides create/edit/delete for admin resources; `ResourceTable` handles paginated read-only
  lists. `CrudPage` always renders a `PageBanner`, and only when `create` is provided does it render a card
  header with a short derived `Daftar` list title on the left (a leading `Manajemen ` is stripped, a title
  already starting with `Daftar ` is kept as-is, and the optional `cardTitle` prop overrides the result) and
  its small create button on the right; a read-only `CrudPage` without `create` (for example manager
  Products) renders no list header. It supports `summary`, `footer`, and `toolbar` slots, `rowClassName` for
  row tinting, `canEditRow` to hide the Ubah action per row while keeping the action column, and
  `pageResetKey` to return to page 1 when a filter changes; both wrappers own the `page` and `sort` state and
  include them in the query key. `ResourceTable` accepts an optional `cardActions` node; only when present
  does it render a card header with the same derived `Daftar` list title above the table, so read-only tables
  without `cardActions` start directly in the card body. A column with `sortKey` renders `SortableHeader`;
  `initialSort` sets the starting sort, and `showSummary={false}` hides the row-count text (used only by
  `/cashier/payments`). The four original Indonesian list card headings are unchanged: `Pesanan`,
  `Antrean tagihan`, `Pekerjaan aktif`, and `Riwayat bahan terbuang`.
- `/owner/purchases` and `/manager/purchases` share `PurchasesPage`: a paginated history table plus a "Catat Pembelian" modal with date-only `purchased_at`, supplier, notes, dynamic line items, a running total, and an `idempotency_key` generated once when the modal opens. Each history row expands to its line items: material name, quantity with unit, unit cost, subtotal, notes, and the recorder. `ResourceTable` takes an optional `expandedRow` renderer; existing tables are unchanged. The owner selects a branch; the manager has no branch selector. The purchase modal labels quantity with the selected material's unit.
- `/manager/ledgers` adds type, reason, and user columns to the stock quantities.
- Copy is hardcoded Indonesian; there is no i18n layer. Code identifiers, API fields, and database values stay English, with one exception: `expense.category` is a fixed dropdown, not free text, so reports group by the selected category.
- Shared copy lives in `roleLinks`, `admin/CrudPage`, `admin/ActiveToggleButton`, `components/RoleBadge`, `components/ui`, `lib/labels.ts`, and `lib/units.ts`.
- Dates format with `id-ID`; money already formats with `id-ID`.
- Page headers are informational only. `PageBanner` renders eyebrow, title, description, tone, and decoration; it has no actions or children slot. Primary actions render top-right in the relevant list `CardHeader`, in a compact toolbar row directly under the banner on dashboards, or in the settings card header. List card headers show a short `Daftar` title derived from the page title on the left and use the small button size (`size="sm"`, 32 px); the backup settings-header action keeps the default size. Filters sit in the card header when the list wrapper exposes `cardActions` (as the `Cari` input on `/owner/audit`) or in the page's existing filter area; no labelled filter row is added inside the list card body. No page header contains inputs, selects, buttons, or links acting as buttons.
- The sidebar shows the signed-in user's branch name only when `user.branch` is set; an owner without an assigned branch has no subtitle. `Semua cabang` remains a reporting filter option, not a sidebar fallback.
- Brand assets live in `frontend/public/` so Vite copies them to `dist/` unchanged: `images/logo-alja.webp` (source lockup, used on login and 404), `images/logo-alja-mark.png` (512px square master), `images/logo-alja-mark-96.png` (96px shell mark used by the sidebar, mobile header, and drawer), `icons/favicon-{16,32,48}.png` (flat 16, detailed 32/48), `icons/apple-touch-icon.png`, `icons/icon-{192,512}.png`, `favicon.ico`, and `site.webmanifest` (name `Alja POS`, standalone, white background, theme `#E91E8C`). `index.html` links the ICO, 16/32/48 PNGs, Apple 180, and the manifest, and declares `theme-color` `#e91e8c`. There is no service worker. Regenerate the icons from the webp when the artwork changes.

## 6. Realtime

`useOrderUpdates` subscribes owners to `private-owners` and branch users to `private-branch.{id}`. It requires `VITE_REVERB_APP_KEY`; without it, realtime stays disabled and the app remains usable. Stock mutations (purchase, adjustment, usage, waste) and production fail/reopen use the existing `OrderUpdated` broadcast; there is no separate `StockUpdated` event or listener.

## 7. Verification

```bash
npm --prefix frontend run typecheck
npm --prefix frontend run lint
npm --prefix frontend run test
npm --prefix frontend run build
```

Use `agent-browser` for role and viewport smoke checks. The UI is served by Vite in development and by Nginx from `frontend/dist` in production.
# Sales UI revision

The designer starts a new order by searching customers; an empty search shows no rows and no request. Customer registration and editing use the shared `/customers` management page (owner/manager/designer write, cashier read-only), reached from both "Tambah Pelanggan" and "Buat pelanggan baru" on the order page; the separate `/designer/customers/new` page is removed. The selected institution label is sent with invoice creation. Print navigation is labeled “Nota”/“Cetak Nota”; production ticket data remains restricted to non-financial fields.
