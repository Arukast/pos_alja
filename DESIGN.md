---
name: "Alja POS"
version: "1.0.0"
target: "Coding Agent / Production Implementation"
description: "Complete Light-Mode-first (Dark-Mode-ready) design system and operational UI specification for Alja Digital Printing POS, engineered for 1366×768+ counter terminals, print-shop workflows, and thermal/SPK print output."
---

# Alja POS Design System

## 1. Overview & Architecture Principles

Alja POS is the operational Point-of-Sale and print-production management system for **Percetakan Alja Digital Printing**. Built for counter cashiers, graphic designers, print-floor operators, branch managers, and business owners, the interface prioritizes rapid counter throughput, high legibility on budget TN counter displays, and zero-ambiguity data density.

The visual language follows a **Corporate / Modern Precision** direction inspired by Stripe Dashboard, Linear, and Square POS:

* **Light Mode First (Dark Mode Tokenized):** A soft neutral canvas (`#F8F9FB`) anchors pure-white (`#FFFFFF`) work surfaces separated by `1px` hairline borders (`#E5E7EB`) instead of heavy drop shadows. All semantic tokens are defined for both `light` and `dark` themes.
* **Disciplined Brand Accent:** Derived from the Alja Digital Printing logo (`#D40F7D`), **Alja Magenta** is darkened to `#B60A6B` to guarantee WCAG AA (6.47:1) contrast with white text. It is reserved strictly for primary CTAs, active navigation states, and focus rings—keeping 85–90% of the workspace calm and neutral.
* **Anti-Clutter Guardrails:** No neon gradients, no `backdrop-blur` glassmorphism, no glowing shadows, no decorative stock illustrations, and no placeholder mini-charts.

## 2. Colors & Contrast Tokens

All semantic UI colors are scoped under `light:` and `dark:` groups.

### Critical Hue Separation & Contrast Rules

1. **Primary vs. Error Separation:** `light.primary` (`#B60A6B`, hue 326°) is separated from `light.error` (`#DC2626`, hue 0° true red) to prevent misclicks between primary CTAs and destructive/urgent states. Container tints (`#FFECF0` vs. `#FEF2F2`) must never appear adjacent without structural separation.
2. **Destructive Action Guardrail:** Never place a solid `button-primary` next to a solid `button-destructive` in the same toolbar. Use `button-destructive-ghost` or `button-destructive-outline` inline, and reserve solid `#DC2626` fill strictly for confirmation modals. All error badges and destructive buttons MUST include a leading icon (`AlertTriangle` or `XCircle`).
3. **Glare-Safe Disabled Contrast:** `light.disabled-text` is set to `#64748B` against `#F1F5F9` (~4.3:1 contrast) so locked prices, dimensions, and read-only specs remain legible on washed-out TN monitors.
4. **Surface Differentiation:** Table headers use a dedicated `table-header` token (`#F8FAFC` with a `1px solid #E2E8F0` bottom border) to remain visually distinct from `disabled-surface` (`#F1F5F9`) and `draft-container` (`#F1F5F9`).
5. **Brand CMYK Reference Guardrail:** `brand-reference` tokens exist strictly for rendering the Alja logo and documenting CMYK print specs. **Never** use `logo-yellow` or `logo-cyan` for UI controls, badges, or text.

```yaml
brand-reference:
  # Logo & print asset reference ONLY — do NOT apply to UI elements
  logo-magenta: "#D40F7D"
  logo-cyan: "#00AEEF"
  logo-yellow: "#FFF200"
  logo-ink: "#1E1E1E"

colors:
  light:
    # Brand & Actions
    primary: "#B60A6B"
    primary-hover: "#8D0051"
    on-primary: "#FFFFFF"
    primary-container: "#FFECF0"
    on-primary-container: "#640038"
    secondary: "#006497"
    secondary-hover: "#004E77"
    on-secondary: "#FFFFFF"
    secondary-container: "#E7F2FF"
    on-secondary-container: "#003351"

    # Surfaces & Borders
    surface: "#FFFFFF"
    surface-dim: "#F8F9FB"
    surface-container: "#F1F5F9"
    surface-container-high: "#E2E8F0"
    table-header: "#F8FAFC"
    on-surface: "#0F172A"
    on-surface-variant: "#475569"
    outline: "#CBD5E1"
    outline-variant: "#E5E7EB"

    # Interactive & Table States
    focus-ring: "#B60A6B"
    disabled-surface: "#F1F5F9"
    disabled-text: "#64748B"
    disabled-border: "#CBD5E1"
    table-row-hover: "#F8FAFC"
    table-row-selected: "#FFF5F8"

    # Semantic Status (True Red for Error to separate from Magenta Primary)
    success: "#047857"
    on-success: "#FFFFFF"
    success-container: "#ECFDF5"
    on-success-container: "#065F46"
    warning: "#B45309"
    on-warning: "#FFFFFF"
    warning-container: "#FFFBEB"
    on-warning-container: "#92400E"
    error: "#DC2626"
    error-hover: "#B91C1C"
    on-error: "#FFFFFF"
    error-container: "#FEF2F2"
    on-error-container: "#991B1B"
    info: "#0369A1"
    on-info: "#FFFFFF"
    info-container: "#F0F9FF"
    on-info-container: "#075985"
    draft-container: "#F1F5F9"
    on-draft-container: "#334155"

  dark:
    # Brand & Actions
    primary: "#FF83B5"
    primary-hover: "#FFB0CC"
    on-primary: "#3E0020"
    primary-container: "#640038"
    on-primary-container: "#FFD9E4"
    secondary: "#51B3F9"
    secondary-hover: "#7CC7FB"
    on-secondary: "#001D31"
    secondary-container: "#003351"
    on-secondary-container: "#CCE5FF"

    # Surfaces & Borders
    surface: "#0F172A"
    surface-dim: "#020617"
    surface-container: "#1E293B"
    surface-container-high: "#283548"
    table-header: "#1E293B"
    on-surface: "#F8FAFC"
    on-surface-variant: "#94A3B8"
    outline: "#475569"
    outline-variant: "#334155"

    # Interactive & Table States
    focus-ring: "#FF83B5"
    disabled-surface: "#1E293B"
    disabled-text: "#94A3B8"
    disabled-border: "#334155"
    table-row-hover: "#1E293B"
    table-row-selected: "#3B0A24"

    # Semantic Status
    success: "#10B981"
    on-success: "#022C22"
    success-container: "#064E3B"
    on-success-container: "#A7F3D0"
    warning: "#F59E0B"
    on-warning: "#451A03"
    warning-container: "#451A03"
    on-warning-container: "#FDE68A"
    error: "#F87171"
    error-hover: "#FCA5A5"
    on-error: "#450A0A"
    error-container: "#450A0A"
    on-error-container: "#FECACA"
    info: "#38BDF8"
    on-info: "#082F49"
    info-container: "#0C4A6E"
    on-info-container: "#BAE6FD"
    draft-container: "#1E293B"
    on-draft-container: "#CBD5E1"
```

## 3. Typography & Font Bundling

* **Offline Resilience:** Self-host `Instrument Sans` and `Spline Sans Mono` as local WOFF2 subsets (`font-display: swap`) so shop internet outages never cause FOIT, layout shift, or loss of `tabular-nums`. Always define system fallback stacks.
* **UI & Headings (`Instrument Sans`):** Neo-grotesque clarity across headings, KPI figures, navigation, forms, and dense tables.
* **Mono (`Spline Sans Mono`):** Fixed-width precision for invoice codes (`INV-BDG-20261215-0649`), print dimensions (`120 × 80 cm`), shortcut keys (`F2`), and file names.
* **Tabular Numerals:** All currency values (`Rp 150.450`), quantities, dimensions, and table metrics MUST apply `font-variant-numeric: tabular-nums` and right-align in tables.

```yaml
font-stacks:
  sans: "'Instrument Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, system-ui, sans-serif"
  mono: "'Spline Sans Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace"

typography:
  display-lg:
    fontStack: sans
    fontSize: 36px
    fontWeight: 700
    lineHeight: 44px
    letterSpacing: -0.75px
  display-lg-mobile:
    fontStack: sans
    fontSize: 28px
    fontWeight: 700
    lineHeight: 36px
    letterSpacing: -0.5px
  headline-lg:
    fontStack: sans
    fontSize: 24px
    fontWeight: 700
    lineHeight: 32px
    letterSpacing: -0.4px
  headline-md:
    fontStack: sans
    fontSize: 20px
    fontWeight: 600
    lineHeight: 28px
    letterSpacing: -0.25px
  title-lg:
    fontStack: sans
    fontSize: 16px
    fontWeight: 600
    lineHeight: 24px
    letterSpacing: -0.1px
  title-md:
    fontStack: sans
    fontSize: 14px
    fontWeight: 600
    lineHeight: 20px
    letterSpacing: 0px
  body-lg:
    fontStack: sans
    fontSize: 15px
    fontWeight: 400
    lineHeight: 22px
    letterSpacing: 0px
  body-md:
    fontStack: sans
    fontSize: 14px
    fontWeight: 400
    lineHeight: 20px
    letterSpacing: 0px
  body-sm:
    fontStack: sans
    fontSize: 12px
    fontWeight: 400
    lineHeight: 16px
    letterSpacing: 0px
  label-lg:
    fontStack: sans
    fontSize: 14px
    fontWeight: 600
    lineHeight: 20px
    letterSpacing: 0px
  label-md:
    fontStack: sans
    fontSize: 12px
    fontWeight: 600
    lineHeight: 16px
    letterSpacing: 0.2px
  label-sm:
    fontStack: sans
    fontSize: 11px
    fontWeight: 600
    lineHeight: 16px
    letterSpacing: 0.4px
  mono-md:
    fontStack: mono
    fontSize: 13px
    fontWeight: 500
    lineHeight: 18px
    letterSpacing: 0px
  mono-sm:
    fontStack: mono
    fontSize: 12px
    fontWeight: 400
    lineHeight: 16px
    letterSpacing: 0px
```

## 4. Layout, Breakpoints & `1366×768` Viewport Budget

Alja POS is engineered to operate without horizontal page clipping on **`1366×768`** Indonesian retail counter monitors while scaling cleanly to `1920×1080` and touch tablets.

### Responsive Breakpoints & Shell Behavior

* **`< 768px` (`sm`):** Mobile topbar (56px) + left navigation drawer (`drawer-mobile-nav`, hamburger); sidebar hidden; KPI cards stack 1-column; drawers become full-width sheets (`100vw`).
* **`768px – 1279px` (`md` / `lg` Tablet):** Sidebar visible, defaulting to a `64px` icon rail; the brand-header toggle expands it. KPI cards stack 2-column; touch targets automatically expand to `44px–48px` (`@media (pointer: coarse)`).
* **`>= 1280px` (`xl`, incl. standard `1366×768` POS Monitor):** Sidebar visible, defaulting to `240px` expanded; the brand-header toggle collapses it to the `64px` rail.
* **Persisted preference at all desktop widths:** `localStorage.sidebarCollapsed` (`storedCollapsed: boolean | null`; missing/invalid = absent = width default above) is honored at every `>= 768px` width, including `>= 1440px` and `1600px` — there is no fixed-expanded `2xl` override and no transient tablet expansion. Widths are quantized to the `240px`/`64px` sidebar tokens.
* **Brand-header toggle:** The only collapse toggle lives in the sidebar brand header (expanded: right end of the `h-16 px-3` header row; collapsed: stacked under the logo in the `64px` rail) at `40px` fine / `44px` coarse, with `Perluas/Sempitkan bilah sisi` labels. The `64px` rail layout stays usable with the toggle visible. There is no floating edge button and no nav top gap (`pt-16` removed).
* **Right drawer:** When a right slide-over drawer opens on viewports `< 1440px`, its width is capped at **`440px`** AND the left sidebar is forced to the `64px` rail with the toggle disabled, without writing storage (`1366 - 64 - 440 = 862px` of visible queue workspace); closing restores the stored-or-default state. At `>= 1440px` the drawer (up to `540px`) never forces the rail and the toggle stays enabled (`1920 - 240 - 540 = 1140px` of visible queue workspace when expanded).

```yaml
breakpoints:
  sm: 640px
  md: 768px
  lg: 1024px
  xl: 1280px     # Minimum supported desktop POS viewport (1366x768)
  "2xl": 1440px  # Full expanded sidebar + wide drawer threshold

shell:
  topbar-height: 56px
  sidebar-expanded: 240px    # Default >= 1280px; rail default 768-1279px
  sidebar-collapsed: 64px
  sidebar-toggle: brand-header  # 40px fine / 44px coarse; no floating edge button, no nav pt-16
  sidebar-preference: localStorage.sidebarCollapsed  # boolean|null; honored at all >= 768px incl. >= 1440px
  drawer-compact: 440px    # Used on viewports < 1440px; forces rail + disables toggle while open
  drawer-wide: 540px       # Used on viewports >= 1440px; never forces the rail

spacing:
  gutter-xs: 4px
  gutter-sm: 8px
  gutter-md: 16px
  gutter-lg: 24px
  gutter-xl: 32px
  section: 40px
  page-margin: 20px        # 20px on <=1366px; 24px on >=1440px
```

### Touch & Pointer Target Rules

* **Desktop Mouse/Keyboard (`@media (pointer: fine)`):** Minimum control height `40px` (`h-10`) to preserve vertical density on `768px`-tall screens.
* **Touch/Tablet (`@media (pointer: coarse)`):** Minimum control height `44px` (`h-11`), with `48px` (`h-12`) for primary checkout and print-floor status triggers.

## 5. Elevation, Z-Index, Shapes & Motion

### Elevation & Z-Index Layering

* **Canvas vs. Panel:** Pure white `#FFFFFF` cards and tables sit on `#F8F9FB` with a `1px solid #E5E7EB` border and zero box shadow.
* **Overlays:** Right drawers, confirmation modals, and dropdowns use `1px solid #CBD5E1` + subtle ambient shadow (`0 10px 30px -10px rgba(15, 23, 42, 0.12)`) and a flat `rgba(15, 23, 42, 0.25)` scrim—never `backdrop-blur`.
* **Keyboard Focus:** Interactive controls render a `2px` outer ring (`focus-ring`) with `2px` offset (`ring-offset-2`).

```yaml
z-index:
  base: 0
  sticky-header: 10      # Sticky table headers & POS cart footer
  sidebar: 20            # Persistent desktop sidebar
  dropdown: 30           # Select, combobox, action menus
  drawer: 40             # Right slide-over order/payment drawer
  modal: 50              # Confirmation dialogs (can launch above drawer)
  toast: 60              # Non-blocking operational notifications

radius:
  control: 6px           # Inputs, selects, status badges, kbd tags
  button: 8px            # Buttons, sidebar nav items
  panel: 10px            # Cards, table wrappers
  modal: 12px            # Drawers, confirmation modals
  pill: 9999px           # Avatars, compact status dots
```

### Motion & Micro-interactions

Hover, focus, and active states resolve within `100ms` so counter staff never feel UI lag. Allowed transition properties explicitly include `transform`, `opacity`, `color`, `background-color`, and `border-color`. All transitions honor `prefers-reduced-motion`.

```yaml
motion:
  state-change:
    duration: 100ms
    timingFunction: ease-out
    properties: [transform, opacity, color, background-color, border-color]
  drawer-enter:
    duration: 200ms
    timingFunction: cubic-bezier(0.2, 0, 0, 1)
    properties: [transform, opacity]
  drawer-exit:
    duration: 150ms
    timingFunction: cubic-bezier(0.3, 0, 1, 1)
    properties: [transform, opacity]
```

## 6. Print-Shop POS Domain Patterns

In addition to standard CRUD views, the coding agent MUST implement these six domain-specific patterns:

### 6.1 Split-Pane POS Order Entry (`pos-split-workspace`)

* Used on the **Buat Pesanan (New Order)** page instead of a slide-over drawer.
* **Viewport Height Lock:** The workspace container MUST lock to `height: calc(100vh - 56px); overflow: hidden;` (subtracting `topbar-height`), with independent vertical scrolling (`overflow-y: auto`) for the left catalog pane and the right cart item list. This keeps the pinned bottom checkout bar (`Total Tagihan` + `Buat Invoice`) permanently visible on `1366×768` screens.
* **Horizontal Grid:** Two-column grid (`minmax(0, 1fr) 400px` on `1366px`, `minmax(0, 1fr) 440px` on `>= 1440px`) with `16px` gap.
* **Left Pane:** Category tabs, instant product/material search, and the Dimension & Area Pricing Calculator.
* **Right Pane:** Flex-column layout (`h-full flex flex-col`) with fixed customer selector at top, scrollable itemized cart in the middle, and pinned checkout footer at bottom.

### 6.2 Dimension & Area Pricing Calculator (`dimension-calculator`)

* Digital printing items priced by area (`m²`) use a compound horizontal control group:
  * `Panjang (cm)` numeric input × `Lebar (cm)` numeric input × `Qty` integer stepper.
  * Read-only live badge showing calculated area (`0,96 m²`, minimum chargeable area rule applied if configured) in `mono-md`.
  * Multi-select finishing pills (`Laminasi Doff`, `Mata Ayam 4 Sudut`, `Selongsong`, `Potong Pas`) with unit add-on prices (`+Rp 5.000/m²`).
  * Live line-item subtotal (`Rp 48.000`) right-aligned in `tabular-nums`.

### 6.3 Production Pipeline Stepper (`pipeline-stepper`)

* Used inside the Order Detail Drawer and Production Queue to visualize multi-stage print progress:
  * **Stages:** `1. Antrean` → `2. Desain / Prepress` → `3. Cetak` → `4. Finishing` → `5. Siap Diambil` → `6. Selesai`.
  * **Visual States:** Completed stages show `success` (`#047857`) check icon; active stage shows `primary` (`#B60A6B`) ring + timestamp; blocked/failed stage shows `error` (`#DC2626`) alert icon with reason note.

### 6.4 Print File & Proof Attachment Card (`file-proof-card`)

* Displays customer artwork files attached to an order (`banner_grand_opening_300x100.pdf`, `.cdr`, `.tiff`, `.ai`, `.jpg`):
  * File type badge (`PDF`, `CDR`, `TIFF`), file name (`mono-sm`, truncated middle), file size, resolution/bleed verification status (`Siap Cetak` vs. `Perlu Revisi`), and one-click `Unduh File` / `Pratinjau` actions.

### 6.5 Table Density & Truncation Rules

* **Compact Queue Mode (Default for Cashier & Operator Queues):** `40px` row height, `8px 12px` cell padding—fits 10–12 visible rows above the fold on `1366×768`.
* **Comfortable Mode (Invoices & Master Price Lists):** `52px` row height, `12px 16px` cell padding when multi-line item specs appear under the primary title.
* **Truncation:** Item specs truncate to 1 line (`text-ellipsis overflow-hidden whitespace-nowrap`) with full spec visible on hover tooltip or inside the right drawer. Invoice IDs and numeric columns NEVER truncate.
* **Table row actions (`RowActions`):** At most 3 visible icon-only actions (40px fine / 44px coarse, `aria-label` + native `title` tooltip, icon `aria-hidden`); every remaining action renders in an overflow `MoreHorizontal` menu (`Aksi lainnya` / `Aksi lainnya untuk {rowLabel}`) as icon + short text. Destructive actions are NEVER bare visible icons — they live only in the overflow menu and keep their existing confirmation dialog. The menu renders through a portal with fixed positioning at `z-30` (dropdown layer) so table scroll wrappers and sticky `Aksi` cells never clip it; it supports Arrow/Home/End/Escape/Tab keyboard navigation, outside-click close, and focus return to the trigger. The same pattern applies in the mobile card fallback. Optional descriptor extensions: `pressed` (visible-icon `aria-pressed` only) and `coarseSize: 'lg'` (48px coarse targets, e.g. production queue triggers). Inline edit controls (designer cart/line cards) are not row-action menus and get no invented confirmation.
* **`Aksi` column sizing:** Every action column is content-sized, right-aligned, and single-line (`w-px whitespace-nowrap text-right` on header and body cells; `RowActions` is `flex-nowrap`), so leftover table width never inflates it and icons never wrap. Existing sticky behavior is preserved per primitive (`ResourceTable` sticky, `CrudPage` non-sticky, hand-rolled sticky where already present); the fixed `w-16` `Rincian` column is unchanged.
* **Selection checkbox:** Table selection columns use a bare checkbox variant — 16px layout box, no visible label, invisible 40px fine-pointer / 44px coarse-pointer hit area — so selectable tables keep the standard header/row heights above at both densities. Labelled form/filter checkboxes keep their full 40px/44px label rows.
* **Sortable-header parity:** A sortable header is a bare button that inherits the `<th>` typography, padding, height, and alignment at both densities; only the arrow icon and clickability differ from a plain header label. `aria-sort` on the header cell and stacked `subHeader` sorts are preserved; right-aligned numeric headers stay right-aligned.
* **Filter alignment:** Filter rows share one 20px label row (`min-h-5 flex items-center`; `Kbd` stays `h-5` at 20px and label rows normalize up to it), 40px controls (44px coarse), bottom alignment (`items-end`, consistent `gap-3`). Use the shared `FilterBar` / `FilterGrid` / `FilterCheck` primitives (and `ReportFilterBar` on reports) instead of per-page `items-center`/`sm:pb-1` workarounds; `ResourceTable.cardActions` is bottom-aligned the same way.
* **Server pagination:** Every primary full-page record table uses server pagination with the standard envelope `{data, links: {first, last, prev, next}, meta: {current_page, last_page, per_page, total}}`, default `per_page` 20 (validated 1–100; `/backups` keeps 1–50), deterministic ordering with an `id` tiebreaker before slicing, and totals/stat cards computed over the full filtered scope — never the current page. Intentionally unpaginated: dashboards and embedded previews/queues, modal/option pickers and select loaders (fed by all-pages helpers where the backing list paginates), single-record detail-line tables, designer cart/edit line cards, `GET /quotes/options` (full active lists), `GET /attributes` (documented dual-shape), and all export endpoints (full data with their existing caps). Multi-table reports paginate each section as a nested `Paginated` envelope under its existing key with `<section>_page` / `<section>_per_page` params (single-table leaderboard uses standard `page`/`per_page`).

### 6.6 Keyboard-First POS Conventions & `kbd` Badges

* Render subtle `kbd` badges (`20px` height, `1px solid outline`, `surface-container` fill, `mono-sm`) next to primary shortcut triggers:
  * `/` or `Ctrl+K`: Focus global order/invoice/customer search or barcode scanner input.
  * `F2`: Open New Order (`Buat Pesanan`).
  * `F8`: Focus Payment / DP amount field in active checkout/drawer.
  * `F9`: `Bayar & Cetak Nota` (CheckoutDialog only; submits payment then navigates to the thermal receipt).
  * `Esc`: Close active modal first, or active right drawer if no modal is open.
  * `↑` / `↓` + `Enter`: Navigate queue rows and open Order Detail Drawer.

## 7. Print Output Stylesheets (`@media print`)

Alja POS generates two physical print formats directly from the browser without external PDF services. The coding agent must include dedicated `@media print` stylesheets that hide all app chrome (`.sidebar`, `.topbar`, `.drawer-scrim`, `.no-print`):

1. **Thermal POS Receipt (`80mm` default and `58mm` compact):**
   * `@page { size: 80mm auto; margin: 2mm; }` (route-local, with `58mm` override at `58mm`; no `@page` in global CSS).
   * **Character Column Budgets:** Exact budgets are **44 monospace columns** on `80mm` (`w-[80mm]`, `data-columns="44"`, `.receipt-thermal-80mm`) and **32 columns** on `58mm` (`w-[58mm]`, `data-columns="32"`, `.receipt-thermal-58mm receipt-58mm`) so item specs and right-aligned Rupiah totals never wrap awkwardly.
   * **Itemized structure:** Numbered item blocks with two-line formula sub-rows (label on line 1, indented `qty x rate` formula + right-aligned amount on line 2) so currency/grosir groups never collide horizontally at either width; flat fees/discounts stay single-line. Always-printed `Subtotal item`, emphasized double-ruled `TOTAL`, a bordered status stamp box (`STATUS: ...`), chronological two-line payment history (label line, then method/date + amount per payment, with latest-Cash `Tunai`/`Kembali`), dashed `payment_info` box when unpaid/DP, terms/footer, and a Code-128B barcode of `invoice_number` at the bottom.
   * **Typography:** Monochrome `#000000` on `#FFFFFF`, `11px` `Spline Sans Mono` at 80mm and `10.5px`/`leading-tight` at 58mm (`font-mono`, `tabular-nums`, `whitespace-nowrap` currency groups), dashed `1px` dividers (`border-bottom: 1px dashed #000`), branch header, `INV` code, item lines with `P × L` dimensions, DP/Lunas status, and cashier timestamp.
   * **Meta date & screen toolbar:** Meta `Tgl. Pesan` is date-only (via `formatDate`, e.g. `15 Des 2026`, never a `00.00` time); payment-history times render wall-clock with no timezone shift. The screen-only `.no-print` toolbar stays `max-w-[80mm]` while previewing 58mm — only the sheet (`<article>`) resizes to `w-[58mm]`.
2. **SPK / Job Ticket (`A5` Portrait or `A4` Half-Sheet):**
   * `@page { size: A5 portrait; margin: 8mm; }`.
   * High-contrast `1px solid #000` bordered grid for print-floor operators: large bold Order Number, Deadline time, Material (`Flexi China 280gr`), Dimensions (`300 × 100 cm`), Qty, Finishing checkboxes (`[ ] Mata Ayam`, `[ ] Laminasi Glossy`), File Name, and Operator sign-off box.

## 8. Voice, Localization & Content Standards

* **Language & Tone:** Direct, polite, unambiguous Indonesian operational copy (`Catat Pembayaran`, `Tandai Diambil`, `Mulai Cetak`, `Kirim ke Produksi`).
* **Capitalisation:** Sentence case for subtitles, table cells, and helper text; Title Case for navigation items, page titles, and button labels; uppercase tracked `label-sm` for table column headers and KPI eyebrows.
* **Action Labels:** Verb-first labels (`Bayar Tagihan`, `Buat Invoice`, `Tandai Diambil`, `Selesaikan`) rather than vague nouns.
* **Formatting:**
  * Currency: `Rp 150.450` (dot thousands separator, no trailing `,00`).
  * Dimensions: `120 × 80 cm` (and area `0,96 m²` using comma decimal separator per Indonesian standard).
  * Dates & Time: `15 Des 2026` and `14:30 WIB`.
* **Empty & Error States:** Every queue or table must render an actionable `empty-state` explaining why no items appear and a direct CTA (e.g., *Reset Filter* or *Buat Pesanan Baru*).

## 9. Component Inventory

Implement each component as modular, accessible HTML/JSX primitives adhering to the tokens above:

* **Badge** (`@components/badge.html`): `badge-success`, `badge-warning`, `badge-error` (with mandatory leading icon), `badge-info`, `badge-draft`, `kbd-shortcut`.
* **Button** (`@components/button.html`): `button-primary`, `button-secondary`, `button-ghost`, `button-destructive` (modal only), `button-destructive-outline` (inline toolbars, with leading icon), `button-icon`, `button-with-icon`.
* **Card** (`@components/card.html`): `card-bordered`, `card-kpi`, `card-action`, `card-interactive`.
* **Drawer & Shell** (`@components/drawer.html`): `app-shell` (responsive `240px`/`64px` sidebar, brand-header toggle, persisted `sidebarCollapsed` at all `>=768px` widths), `drawer-right` (`440px` `<1440px` forcing the rail, `540px` `>=1440px`), `drawer-mobile-nav`.
* **Theme Setting** (`theme-setting`, profile only): `Tampilan` card on `/profile` with two `aria-pressed` options `Terang` / `Gelap` (titles `Mode Terang` / `Mode Gelap`); the single theme control — no shell, sidebar, topbar, or drawer copies. The `index.html` boot script (stored `theme` + `prefers-color-scheme`) is untouched.
* **Feedback** (`@components/feedback.html`): `modal-confirm`, `toast`, `empty-state`.
* **Form Controls** (`@components/form-controls.html`): `input-text`, `input-icon` (endAdornment inset: the password eye is a 32px `h-8 w-8 mr-1` target inside the 40px field for both fine and coarse pointers, keeping hover/focus tokens and `aria-pressed`; the adornment wrapper is `absolute inset-y-0 right-0 flex items-center justify-center` with `pr-11` clearance), `input-currency` (`Rp` prefix, `tabular-nums`), `dimension-calculator` (`P × L × Qty` + `m²`), `select`, `combobox`, `textarea`.
* **Filters** (`filter-bar` / `filter-grid` / `filter-check`): shared bottom-aligned filter rows (`items-end`, `gap-3`, 20px label row, 40px/44px-coarse controls) for every list/report filter surface; `ReportFilterBar` composes `FilterBar`.
* **POS Workflow** (`@components/pos-workflow.html`): `pos-split-workspace`, `pipeline-stepper`, `file-proof-card`.
* **Table** (`@components/table.html`): `table-compact` (`40px` rows), `table-comfortable` (`52px` rows), `table-selectable` (active row highlighted with `table-row-selected`), `ResourceTable` (`hideBanner` omits the internal banner — used by Backup so its single `Backup Data` banner sits at the page top above settings; `title` still drives the table `aria-label`), sortable headers with parity to plain headers, and server pagination per §6.5.
* **Row Actions** (`row-actions` / `icon-action-button` / `action-menu`): descriptor-driven `RowActions` composing at most 3 visible `IconActionButton`s plus a portal/fixed `z-30` `ActionMenu` overflow (icon + text; destructive only inside, with confirmation); see §6.5. Used directly and through `CrudPage`/`ResourceTable` action columns.
* **Print Templates** (`@components/print-templates.html`): `receipt-thermal-80mm`, `receipt-thermal-58mm`, `spk-job-ticket-a5`.