# Design system

Adopted from the root `DESIGN.md` (Unit 1, branch `feat/design-system-unit1-login`; Unit 2 domain
patterns on `feat/design-system-unit2-domain`, stacked on Unit 1; Unit 3 print outputs on
`feat/design-system-unit3-print`, stacked on Unit 2 @ `e0d9462`). This file describes
the code in `frontend/src`, not the design source. Where the built system deliberately differs from the
source, both the rule and the reason are recorded. When code and this file disagree, treat it as a defect.
The previous Google Stitch / Outfit as-built system is retired; no legacy token from it remains in the UI.

## Token architecture

Tailwind 4 tokens live in `frontend/src/styles/app.css`. There is no `tailwind.config.js`.

- Semantic colors are CSS variables `--ui-*` under `:root` (light) and `.dark`, registered once via
  `@theme inline` (for example `--color-primary: var(--ui-primary)`). Components use Tailwind semantic
  utilities (`bg-surface`, `text-on-surface`, `border-outline-variant`, ...) and never hard-coded palette
  classes or `dark:` color pairs.
- Static tokens live in `@theme`: fonts, breakpoints, radii, spacing, type scale, and easings.
- Motion durations are plain CSS variables on `:root` (`--duration-state: 100ms`,
  `--duration-drawer-enter: 200ms`, `--duration-drawer-exit: 150ms`); use the bare Tailwind utilities
  (`duration-100` / `duration-150` / `duration-200`). Width changes are instant; animate only
  transform/opacity/color/background/border.
- Dark mode is the same token pairs under `.dark` (`color-scheme: dark`); composition never changes.

### Breakpoints

`sm 640px`, `md 768px`, `lg 1024px`, `xl 1280px`, `2xl 1440px`. The `2xl` breakpoint deliberately
overrides Tailwind's default 1536px, so existing `2xl:` utilities activate from 1440px and layouts were
checked at 1440 and 1536px in the Unit 1 audit.

### Radii, spacing, type, motion

- Radii: `rounded-control` 6px, `rounded-button` 8px, `rounded-panel` 10px, `rounded-modal` 12px,
  `rounded-pill` 9999px. No card shadows; `shadow-overlay` exists only for modal/toast/popover/drawer.
- Spacing tokens: gutters 4/8/16/24/32px, section 40px, page margin 20px (24px at `2xl`), topbar 56px,
  sidebar 240px expanded / 64px rail, drawer caps 440px / 540px.
- Type tokens (`@theme`): `text-display-lg` 36/44, `text-display-lg-mobile` 28/36, `text-headline-lg`
  24/32, `text-headline-md` 20/28, `text-title-lg` 16/24, `text-title-md` 14/20, `text-body-lg` 15/22,
  `text-body-md` 14/20, `text-body-sm` 12/16, `text-label-lg` 14/20, `text-label-md` 12/16,
  `text-label-sm` 11/16, `text-mono-md` 13/18, `text-mono-sm` 12/16. Tabular numerals stay on money and
  counts. Money format `Rp 486.250.000`; dates `20 Nov 2026`.
- Motion: state 100ms `ease-out`, drawer enter 200ms / exit 150ms with the drawer easings in `app.css`.
  `prefers-reduced-motion` collapses transitions and animations. Spinner keeps `animate-spin` with
  `motion-reduce:animate-none` at the call site where required.

## Fonts (self-hosted)

- Instrument Sans 400/500/600/700 and Spline Sans Mono 400/500/600, Latin WOFF2, served from
  `frontend/public/fonts/` (`instrument-sans-{400,500,600,700}.woff2`,
  `spline-sans-mono-{400,500,600}.woff2`) and declared with `@font-face` (`font-display: swap`) in
  `app.css`. `--font-sans` is Instrument Sans with system fallbacks; `--font-mono` is Spline Sans Mono
  with ui-monospace fallbacks.
- Provenance: Fontsource static Latin instances, taken from the Fontsource font distribution (the
  Google Fonts `css2` API serves a single variable file per family, so static instances were taken from
  the Fontsource distribution instead). OFL license notices ship alongside the files:
  `frontend/public/fonts/OFL-InstrumentSans.txt` and `OFL-SplineSansMono.txt`.
- No Google Fonts or other external font request exists; `index.html` carries no font links. Money and
  counts use tabular numerals in the sans/mono tokens as before.

## Colour

Semantic roles (`:root` light values; dark pairs in `app.css`): `primary` `#B60A6B` (hover `#8D0051`),
`on-primary`, `primary-container`, `on-primary-container`; `secondary` `#006497`; `surface` `#FFFFFF`,
`surface-dim` `#F8F9FB`, `surface-container` `#F1F5F9`, `surface-container-high` `#E2E8F0`,
`table-header` `#F8FAFC`; `on-surface` `#0F172A`, `on-surface-variant` `#475569`; `outline` `#CBD5E1`,
`outline-variant` `#E5E7EB`; `focus-ring`; disabled surface/text/border; table row hover/selected;
`success`, `warning`, `error`, `info`, `draft` each with `on-*` and `*-container` pairs; `scrim`.

- `brand-reference-*` (cyan `#00AEEF`, magenta `#D40F7D`, yellow `#FFF200`, ink `#1E1E1E`) is allowed
  only for the decorative screen brand stripe and the logo. Never
  use it for controls, badges, or text.
- The screen brand stripe (`.brand-stripe-bar`) is a 4px bar of four equal cyan/magenta/yellow/ink
  columns. Print keeps its own `print-*` stripe (see Print).
- Status: soft pill, dot or leading alert icon, label text in the tone's container pair. Role badges map
  owner `brand`, manager `info`, cashier `success`, designer `secondary`, production `warning`,
  system/unknown `neutral`. User and branch status badges use Aktif `success` and Nonaktif `neutral`.
- Solid danger is allowed only in confirmation modals. Danger badges and danger buttons always carry a
  leading alert icon. Solid primary is never placed beside solid danger in one toolbar.
- No page gradients, glass panels, neon glows, card shadows, or blurred decoration. Cyan and yellow are
  supporting marks only; there is no second action hue.

### Control borders (deliberate deviation)

Controls and secondary buttons use `border-control-border`, which is `#6B7280` in light **and** dark.
This is a deliberate deviation from `DESIGN.md` recorded in spec §12.2: WCAG 1.4.11 requires 3:1
non-text contrast for control boundaries, and the lighter outline tokens do not clear it (measured
1.24:1 on the light canvas). `outline` / `outline-variant` serve non-control borders only. Error
controls switch to the `error` border.

## Shell

Breakpoints and behavior (implemented in `AppShell`/`Sidebar`/`MobileDrawer` via the pure resolver
`resolveSidebarState` in `frontend/src/components/shell/layout.ts`):

| Viewport | Topbar | Left sidebar | Toggle |
| :--- | :--- | :--- | :--- |
| `< 768px` (`<md`) | Visible, 56px, hamburger opens `MobileDrawer` | Hidden | None (navigation in the drawer) |
| `768–1279px` (`md`–`<xl`) | Hidden | Visible, default 64px icon rail | Brand-header toggle; persists (see below) |
| `>= 1280px` (`xl`/`2xl`, incl. 1366/1440/1600) | Hidden | Visible, default 240px expanded | Brand-header toggle; persists (see below) |

- Resolver contract (2026-12-17 polish; supersedes the fixed-`2xl`/transient-tablet rules): the pure
  `resolveSidebarState({ viewportWidth, storedCollapsed, rightDrawerOpen })` in
  `frontend/src/components/shell/layout.ts` takes `storedCollapsed: boolean | null` and returns
  `{visible, collapsed, canToggle}`. `<768px` is hidden/collapsed/no-toggle. At `>=768px` an absent
  (`null`) preference means the width default (rail below 1280px, expanded at/above 1280px); a stored
  boolean wins at **every** `>=768px` width, including `>=1440px`/`1600px` — there is no fixed-expanded
  `2xl` override and no transient tablet expansion. Widths stay quantized to the `240px`/`64px` tokens.
  `AppShell` is the sole `localStorage.sidebarCollapsed` writer (`'true'`/`'false'`; missing/invalid/
  unreadable storage reads as `null`); `layout.ts` performs no storage access.
- Brand-header toggle: the only collapse toggle lives in the `Sidebar` brand header — expanded: right
  end of the single `h-16 px-3` row; collapsed: stacked under the logo in the `w-16` rail
  (`flex-col items-center gap-1 py-2`, no text). It is 40px fine / 44px coarse
  (`h-10 w-10 coarse:min-h-11 coarse:min-w-11`), labelled `Perluas`/`Sempitkan bilah sisi` with the
  matching `title`, chevrons `aria-hidden`, and `disabled` when the resolver forbids toggling. The old
  floating absolute edge button and the nav `pt-16` are deleted; the nav is `px-2 pb-3` only.
- `MobileDrawer` remains a left navigation drawer (`w-[280px] max-w-[85vw]`, `md:hidden`), closed when
  the viewport crosses into `md+`; it carries no theme toggle.
- Right-drawer contract (state plumbing exists; the visual drawer is parked beyond Unit 2): `ShellContext`
  (`frontend/src/components/shell/ShellContext.tsx`) exposes only `rightDrawerOpen` /
  `setRightDrawerOpen` through `useShell()`; `AppShell` owns the state and provides it around the
  outlet. While a right drawer is open below 1440px the sidebar is forced to the 64px rail (toggle
  disabled via `canToggle: false`) without ever writing storage; closing restores the stored-or-default
  state. At `>=1440px` a right drawer never forces the rail. The future right drawer is capped at 440px
  below 1440px and 540px at `>=1440px` (`width = min(viewport, cap)`), at `z-40` (sidebar `z-20`,
  dropdown/menu `z-30`, modal `z-50`, toast `z-60`), with flat scrim, focus trap/return, Escape close,
  and 200ms/150ms motion. No visual right drawer ships; order detail stays a `Modal` (see Domain patterns
  below). `useMediaQuery` (`frontend/src/hooks/useMediaQuery.ts`) supplies the 768/1280/1440 viewport
  signals to the resolver.
- Coarse pointers: every control is at least 44px (`coarse:min-h-11`); primary checkout submit and
  print-floor primary status triggers are 48px (`coarse:min-h-12`, or `RowAction.coarseSize: 'lg'` on
  row actions). Fine-pointer desktop minimum stays 40px. Page canvas `surface-dim`, max width 1600px,
  page padding 20px (24px at `2xl`), 24px section gaps.

## Components

Shared primitives (`frontend/src/components/ui/`): Button, Input (with optional `endAdornment` for the
password toggle and optional `labelAccessory` in the label row), Select, Textarea, Checkbox (optional
`variant="pill"`), Card/CardHeader/CardBody/CardFooter, Modal (native
`<dialog>`, flat scrim), ConfirmDialog, EmptyState, Pagination, Spinner, StatCard, Table (optional
`density`), Toast, Badge, Kbd, SearchInput, TruncatedText, PosSplitWorkspace, `FilterBar`/`FilterGrid`/
`FilterCheck` (`FilterBar.tsx`), and `RowActions`/`IconActionButton`/`ActionMenu` (`RowActions.tsx`).
`ResourceTable` (in `components/`) and `CrudPage` (in `components/admin/`) compose the row-action
descriptors; `ThemeToggle` (`components/ThemeToggle.tsx`) is the profile-only theme control. Domain display components
live in `frontend/src/components/orders/` (`PipelineStepper` + pure `pipelineState`, `FileProofCard`);
global shortcuts live in `frontend/src/components/shortcuts/` (`GlobalShortcuts` + pure `shortcuts`);
designer-only calculator pieces live in `frontend/src/features/designer/` (`DimensionCalculator`,
`AreaBadge`/`formatArea`). See Domain patterns (Unit 2) below.
Rules that hold across them:

- Heights: 40px fine / 44px coarse (`coarse:min-h-11`); the only intentional sub-40px target is the
  inset password eye (32px, below). Labels use `label-md`; hints and errors use `body-sm`; errors
  carry `role="alert"`. `Input`/`Select`/`Textarea` label rows share one 20px row
  (`min-h-5 flex items-center`); `Kbd` stays `h-5` (20px) and label rows normalize up to it, never
  shrinking the badge.
- Input `endAdornment`: rendered in an `absolute inset-y-0 right-0 flex items-center justify-center`
  wrapper (no `h-full`/`bg-surface-container` fill) with `pr-11` clearance on the field. The Login
  password eye inside it is an inset 32px target (`inline-flex h-8 w-8 mr-1` + `rounded-control`,
  hover `hover:bg-surface-container hover:text-on-surface`, existing focus ring) for **both** fine and
  coarse pointers (binding Task 6 touch decision — no `coarse:min-h-11` on the eye), keeping
  `aria-label` `Tampilkan/Sembunyikan kata sandi`, `aria-pressed`, and `aria-controls="password"`.
- Theme: the single theme control is the profile `Tampilan` card (`ThemeToggle` mounted only by
  `ProfilePage`): a `role="group"` labelled `Tampilan` with two `aria-pressed` buttons, `Terang`
  (Sun, `title="Mode Terang"`) and `Gelap` (Moon, `title="Mode Gelap"`), 40px/44px-coarse. Selecting
  one toggles `.dark` on `<html>` and writes `localStorage.theme` (`dark`/`light`) — the same key/class
  contract as before, with the synchronous classic boot script at `frontend/public/theme-init.js`
  (served as `/theme-init.js`, loaded from `frontend/index.html`; stored theme + `prefers-color-scheme`)
  applying the theme pre-paint. No shell, sidebar, mobile-topbar, or mobile-drawer copy remains (the mobile topbar keeps an
  `aria-hidden` 40px spacer). The card renders for every role, including `must_change_password`.
- Row actions (`RowActions`): callers pass `RowAction` descriptors (`key`, `label`, `icon` required;
  optional `ariaLabel`, `tooltip`, `onSelect` or link `href`/`external`, `disabled`, `loading`,
  `destructive`, `hidden`, plus the extensions `pressed` and `coarseSize: 'lg'`). At most 3
  non-destructive actions render as visible `IconActionButton`s (40px/44px-coarse, `aria-label` +
  native `title`, `h-4 w-4` `aria-hidden` icon, never a danger variant); all remaining actions and
  **every destructive action** go to the `ActionMenu` overflow (`MoreHorizontal`, `Aksi lainnya` /
  `Aksi lainnya untuk {rowLabel}`, `aria-haspopup`/`aria-expanded`/`aria-controls`) as `menuitem`s with
  icon + short text, destructive items in error tokens. A destructive-only row renders only the trigger.
  The menu is a portal to `document.body` with fixed positioning at `z-30`, flips/clamps at viewport
  edges, and supports Enter/Space/Arrow open, Arrow/Home/End cycling, Escape with focus return, Tab
  close, outside-`pointerdown` close, and one-open-at-a-time; the same node serves the sticky desktop
  cell and the mobile inline fallback. Existing confirmation dialogs stay with the caller. `pressed`
  renders `aria-pressed` on the visible icon only (never on menu items); `coarseSize: 'lg'` gives
  48px coarse targets (visible icon and menu item). `CrudPage` composes `Lihat`/`Ubah` → caller
  actions → destructive `Hapus` in overflow; `ResourceTable` renders descriptors in both placements.
- Filter alignment: `FilterBar` (`flex … items-end gap-3`, `actions` slot bottom-aligned
  `sm:ml-auto`), `FilterGrid` (`grid … items-end gap-3` + caller column classes), and `FilterCheck`
  (40px/44px-coarse checkbox wrapper; no ad-hoc `sm:pb-1`) wrap every filter surface; field widths,
  labels, and query params are unchanged. `ReportFilterBar` composes `FilterBar` (preset row kept,
  `extraFilters` as direct row children, Apply/Export in the actions slot). `ResourceTable.cardActions`
  is `items-end`.
- Sortable headers: `SortableHeaderButton` is a bare `<button type="button">` (`inline-flex`, no extra
  padding/min-height/typography classes) inheriting the `<th>` font/colour/casing
  (`[text-transform:inherit]`) at both densities; only the arrow (`h-3.5 w-3.5`, `aria-hidden`,
  `max-sm:hidden`) and clickability differ. `aria-sort` stays on the `<th>` and stacked `subHeader`
  sorts keep their wrapper; right-aligned headers stay right-aligned.
- Pagination: primary full-page record tables use the standard server envelope
  (`{data, links, meta}`, default `per_page` 20, 1–100; `/backups` 1–50) with full-scope totals.
  Intentionally unpaginated: dashboards/previews, modal/option pickers and select loaders (all-pages
  helpers where the backing list paginates), detail-line tables, designer cart/edit line cards,
  `GET /quotes/options`, `GET /attributes` (dual-shape), and exports. Multi-table reports nest
  `Paginated` sections under existing keys (`<section>_page`/`<section>_per_page`; leaderboard standard
  `page`/`per_page`). See `frontend-architecture.md`/`api-contracts.md` for the exact surface list.
- Button variants keep their API (`primary`, `secondary`, `danger`, `danger-outline`, `ghost`; sizes
  `xs`/`sm`/`md`; `loading` disables and shows a spinner with `aria-busy`). Danger variants render a
  leading `TriangleAlert` icon automatically.
- Badge tones: `neutral`/`draft`, `brand`, `success`, `warning`, `danger` (container pair plus leading
  alert icon replacing the dot), `info`, `secondary`. Designer role badges use `secondary`.
- Card: `rounded-panel border border-outline-variant bg-surface`, no shadow; header/body/footer
  padding 20/20/16px vertical rhythm per `Card` implementation. Headings are caller-owned
  (`title-lg`/`title-md`).
- Modal: centred native `<dialog>`, `rounded-modal border border-outline bg-surface shadow-overlay`,
  flat `bg-scrim` (no blur), `Batal` keeps initial focus in `ConfirmDialog`; both buttons disabled
  while pending. The product modal keeps its inline `Tier Jumlah` section; the Manager product modal
  omits the branch field and keeps tier controls editable for own-branch rows.
- Pagination keeps Indonesian copy (`Menampilkan X–Y dari Z`, `Halaman X dari Y` where a total cannot be
  stated honestly), `Halaman sebelumnya`/`Halaman berikutnya` arrows, clickable ellipsis
  (`Lompat ke halaman`) with clamped jump, and `aria-current="page"`. No `Sebelumnya`/`Berikutnya` text
  buttons.
- Table: `table-header` background, label headers, 1px `outline-variant` dividers, no zebra, `body-md`
  cells, numeric columns right-aligned + tabular (exceptions unchanged: production queue `Jml` and the
  manager materials movements panel stay left-aligned). The shared `CrudPage` action column does not
  stick at any width (`CrudPage.test.tsx` asserts non-sticky after the Unit 1 audit removed
  `sticky right-0` because it covered preceding values) — its actions render inline in the table body.
  `ResourceTable` actions differ: they render the same `RowActions` node in a sticky trailing desktop
  `Aksi` cell (`sticky right-0`; `right-16` when an expanded `Rincian` cell is present, preserving the
  Rincian offset) from the card breakpoint up, and inline in the first cell below that breakpoint.
  Every `Aksi` column — `CrudPage` (non-sticky retained), `ResourceTable` (sticky retained, `Rincian`
  `w-16 px-3!` retained), and hand-rolled tables (`CategoriesPage`, `ExpensesPage`,
  `ReceivablesAgingPage`, `CustomerDetailModal`, `ShiftHistoryPage`, designer cart) — is
  content-sized, right-aligned, and single-line (`w-px whitespace-nowrap text-right` on header and
  body cells), so leftover table width never inflates it and icons never wrap; `RowActions` renders
  `flex flex-nowrap items-center gap-1 justify-end` (max-3-plus-overflow, portal `z-30`, and
  destructive-in-overflow rules unchanged). Selection columns use `Checkbox variant="bare"`: a 16px
  block-flex layout box with no visible label and an invisible absolutely-positioned 40px
  fine-pointer / 44px coarse-pointer hit area, so selectable headers/rows keep the standard density
  heights (40px/32px headers, 52px/40px row minimums) at both densities. The owner materials
  `Stok per cabang` cell is a compact summary (`-`, or one branch name/quantity/badges, or a safe
  total with `{n} cabang` and aggregate `{n} menipis`/`{n} nonaktif`/`{n} override` badges — amounts
  never render in the cell) plus a `Kelola stok` button opening a `size="lg"` modal listing every
  `stocks[]` row with its active/`Menipis` badges, branch toggle, inline minimum editor, and
  read-only conditional `Harga:`/`Biaya:` override lines; `Atur harga` remains the row action for
  price/cost editing.
  Parked sticky observations after the 2026-12-17 polish: `CategoriesPage` keeps its hand-rolled
  `sticky right-0` Aksi column (now with `RowActions` and real server pagination) and `PurchasesPage`
  keeps its Total column sticky only below `lg:` (`max-lg:sticky`, verified unchanged). Task 13 browser
  audit sampled RowActions unclipped at 1440+390 (PASS); at 768px with the expanded 240px sidebar,
  tables need inner horizontal scroll to reach `AKSI` (Minor F3, expected behavior, parked).
  Density modes (`compact`/`comfortable`) were added in Unit 2; see Domain patterns below.
- `ResourceTable.hideBanner` (default `false`): omits the internal `PageBanner`; `title` still drives
  the table `aria-label`, loading/error copy, and the `Daftar …` fallback heading. `BackupPage` uses it
  so the single `Backup Data` banner renders once at the page top, above the settings card and the
  history table (settings load/error states no longer precede the banner).
- PageBanner: compact unboxed header (`<header className="min-w-0">`) directly on the page canvas,
  with no box, border, tint/background fill, or box padding. The `<h1>` uses `text-headline-md` in
  `text-on-surface`; the optional description is `text-body-md` in `text-on-surface-variant` with
  `mt-1 max-w-3xl`. No CMYK registration squares and no eyebrow are rendered. Headers remain
  informational only: no actions, filters, or links, and no blurred decoration. The `eyebrow` and
  `tone` props (and the exported `RoleTone` type) are retained as deprecated no-ops for call-site
  compatibility; removing them from callers is a deferred follow-up.
- StatCard: panel tokens, `label-sm` uppercase label, `headline-lg` tabular value, optional 32px
  primary-container icon chip (no dashboard passes one; record it as available, not a page rule).
- Sparkline: one primary area series, 3px line, area gradient 28% to transparent, three quarter
  gridlines plus a dashed zero baseline, 3.5px markers; colors resolve through `var(--color-primary)`
  and outline tokens.
- Login: see Login below. Brand mark: the square mark (white `A` with magenta extrusion on a near-black
  `#252324` tile, `frontend/public/images/logo-alja-mark.png`; 96px derivative for the shell,
  full lockup `logo-alja.webp` on Login/404) is unchanged; favicons/manifest keep
  `theme-color #E91E8C` on white. The lockup on Login is decorative (`alt=""`).

### Role badge mapping

| Role/channel | Role badge tone |
| :--- | :--- |
| owner | `brand` |
| manager, cashier, production | manager `info`, cashier `success`, production `warning` |
| designer | `secondary` |
| neutral/system pages | `neutral` |

## Login

Rebuilt per spec §8 (`frontend/src/features/auth/LoginPage.tsx`), real `/auth` flow unchanged:

- Plain `surface-dim` page (no mesh/grid/glow), centred 420px card, 4px equal CMYK `brand-reference-*`
  stripe. Local `/images/logo-alja.webp` lockup (`alt=""`, never an external URL) opposite a static
  `POS v1.0` chip (reference copy, not derived from a package version).
- Exact copy: title `Masuk ke Alja POS`; helper `Gunakan nama pengguna dan kata sandi yang diberikan
  oleh manajer cabang Anda.`; labels `Nama Pengguna` / `Kata Sandi`; placeholders `Contoh: maya.kasir`
  / `Masukkan kata sandi`; remember `Ingat saya di perangkat ini`; submit `Masuk`; footer
  `Percetakan Alja Digital Printing` and `Kendala akses? Hubungi Manajer Cabang`.
- States: empty/whitespace submit shows the `role="alert"` banner `Masukkan nama pengguna dan kata
  sandi untuk melanjutkan.` without calling `login` (valid submits keep raw untrimmed values); API
  failures show `errorMessage(...)` in the same banner and keep the form values; password visibility
  toggle (`Tampilkan kata sandi`/`Sembunyikan kata sandi`, `aria-pressed`, `aria-controls`, Eye/EyeOff
  at `h-[18px]`) is an inset 32px `h-8 w-8 mr-1` target inside the 40px field for both pointer types
  (see Input `endAdornment` above) and is local UI state only; remember starts unchecked and is sent as the third `login` argument; submit
  is full-width, minimum 44px, disabled with spinner while submitting. Authenticated users redirect to
  their role home. Footer stacks at 390px and sits side-by-side from `sm`.
- Seven unit tests pin static copy/no-external-URL, empty validation, toggle, remember + payload,
  loading double-submit guard, error path, and the authenticated redirect.

## Domain patterns (Unit 2)

Unit 2 (branch `feat/design-system-unit2-domain`, stacked on Unit 1) implements the six `DESIGN.md` §6
POS domain patterns frontend-only, composing only from fields the existing API already returns. No
backend, API, route, role, money-visibility, print, or dependency change ships with Unit 2 (Unit 3 later
changes print presentation and adds the ticket-only backend enrichment documented under Print). Where the API
cannot state a design-source pattern truthfully, the pattern is adapted or parked below — never faked.

### Split-pane new-order workspace (`PosSplitWorkspace`)

- `PosSplitWorkspace` (`frontend/src/components/ui/PosSplitWorkspace.tsx`) is presentational and
  stateless: `customer`, `catalog`, and `cart` slots with region labels `Pelanggan`,
  `Katalog dan kalkulator`, and `Keranjang`. It wires only into `/designer/new-order`
  (`DesignerNewOrderPage`); all quote, cart, customer, delivery, priority, and submit behaviour,
  payloads, and page state order are unchanged.
- Below `xl` the workspace is a single column in DOM order `customer -> catalog -> cart` with normal
  page scroll and the checkout footer at the end of the cart card in normal flow (no height lock).
- At `xl` (1280px+) it becomes a two-column grid (`minmax(0,1fr)_400px`, `440px` at `2xl`) with the
  customer selector fixed at top-right row 1, the catalog pane left spanning both rows with internal
  scroll, and the cart at right row 2 whose middle scrolls while the footer stays pinned. The page
  root is height-locked at `xl`/`2xl` with `calc(100dvh-44px)` / `calc(100dvh-52px)`: the offsets are
  the 4px brand stripe plus the 20px (`p-5`) / 24px (`2xl:p-6`) main padding. There is deliberately no
  desktop `100vh - 56px` assumption — the 56px topbar renders only below `md`.
- The pinned footer shows the `Total Tagihan` label and the existing display total, then the unchanged
  `Buat invoice` submit (48px on coarse pointers). The duplicate `Total` row is removed from the cart
  table footer; `Subtotal`, `Biaya prioritas`, and `Biaya kirim` rows stay there. Long customer-search
  results scroll inside the fixed customer section (`xl:max-h-48`) instead of pushing the footer
  off-screen at 1366x768. `Kategori Produk`/`Produk` stay `Select` controls; no category tabs or
  product search box were invented, and `/designer/orders/:id/edit` keeps its current layout.

### Dimension calculator, area badge, and attribute pills

- `DimensionCalculator` (`frontend/src/features/designer/DimensionCalculator.tsx`) is presentational:
  the page keeps owning state and conversions (`dimensionToMeters`/`dimensionDisplay` unchanged). For
  area products it groups `Panjang × Lebar × Jml` with `×` separators on `sm+` (stacked below `sm`)
  plus the `Satuan dimensi` `m`/`cm` select; for `meter_lari` it groups `Panjang`, read-only
  `Lebar roll`, and `Jml`; products without dimensions keep only the existing `Jml` input. No new
  quantity stepper was added.
- `AreaBadge` (`frontend/src/features/designer/AreaBadge.tsx`, also exporting `formatArea`) shows the
  authoritative server `quote.area` only while the current quote belongs to the current draft
  (`data-area-source="server"`); otherwise it shows the local geometric area explicitly as a preview
  (`data-area-source="local"`, dashed border, `Pratinjau luas lokal` title and perkiraan-lokal aria
  label). `formatArea` uses `id-ID` formatting with at most 3 fraction digits (`0,96 m²`, `6 m²`, `-`
  when unavailable). The server value always wins over geometry when current.
- Truthfulness limits, park them: `/quotes` returns no per-finishing add-on prices, so no
  `+Rp .../m²` finishing price labels are shown, and it exposes no numeric minimum chargeable
  area/amount, so no numeric minimum is displayed — only the existing `Min. tagihan diterapkan` badge
  when `min_charge_applied === true`, plus the existing `Biaya setup` row when positive.
- Attribute pills: `allow_multiple` types render as `Checkbox variant="pill"` (native checkbox kept
  focusable; checked state via Tailwind `has-checked:` classes, verified in the production build — the
  wrapper-div fallback was not needed), preserving labels, `Jumlah <name>` quantity inputs, and
  `attribute_quantities` semantics. Single-select types stay native `Select` controls.

### Pipeline stepper (`PipelineStepper` + `pipelineState`)

- `PipelineStepper` and the pure builder `buildPipelineStages` live in
  `frontend/src/components/orders/` (`PipelineStepper.tsx`, `pipelineState.ts`). Icons come from the
  existing `lucide-react` set with no substitution: completed `Check`, failed `TriangleAlert`, blocked
  `Clock`; the active stage is a `ring-primary`/`primary-container` accent with `aria-current="step"`.
  Every stage also carries `sr-only` state text (state is never colour/icon alone).
- Deliberate deviation from the design source: five displayed nodes — `Antrean`,
  `Desain / Prepress`, `Cetak & Finishing`, `Siap Diambil`, `Selesai`. The API exposes a single
  processing state (`orders.status = 1`), with no separate printing-to-finishing transition and no
  finishing timestamp, so `Cetak` and `Finishing` are one combined truthful stage.
- Timestamps and notes render only from fields the calling context actually has (`ordered_at`,
  `design_approved_at` where the resource supplies it, invoice `pickup_date` as the pickup timestamp,
  `cancel_reason`, and outsource sent/received dates in order-detail contexts). There is no production
  or finishing timestamp and no failure-reason field in any resource, so a failed stage shows only
  `Gagal` with no reason, and cancelled orders show the terminal `Dibatalkan` note (plus
  `Alasan: {cancel_reason}` only when the invoice-detail context supplies it) without guessing a
  stopping stage. Skipped design shows `Tidak diperlukan`; blocked stages show the existing
  `Menunggu pembayaran`/`Menunggu desain` notes from `blocked_reasons`.
- Integrations (display only, no actions, no money): compact variant in the owner/manager
  (`OrdersPage`) and designer (`DesignerOrdersPage`) order-detail modals with invoice context
  (`pickupAt`, `invoiceStatus`, `cancelReason`), and the full variant in the `ProductionQueuePage`
  expanded row built only from `ProductionQueueItem` fields (that resource has no
  `design_approved_at`/`pickup_date`, so none are shown there). Processing outcomes, tabs, action
  gating, and the 48px coarse `Mulai`/`Selesaikan` triggers are unchanged. Production stepper and
  expanded row contain no price, cost, profit, discount, receivable, or payment fields.

### File proof card (`FileProofCard`)

- `FileProofCard` (`frontend/src/components/orders/FileProofCard.tsx`) renders only the existing
  `file_name`: an extension-derived neutral type badge (`PDF`, `CDR`, `TIFF`, `AI`, `JPG`, `PNG`,
  `PSD`, `EPS`, `SVG`, `ZIP`, otherwise the uppercased extension capped at 5 chars, fallback `FILE`)
  and the file name in `font-mono text-mono-sm`, middle-truncated past 44 chars (24 chars for
  `compact`) keeping the extension,
  with `title` and an `sr-only` full name. Empty names are not rendered by callers.
- No file upload, storage, download, preview, size, mime, resolution, bleed, or `Siap Cetak`/
  `Perlu Revisi` verification state exists in the API, so the card has no actions and invents none of
  that metadata. Integrated where file names already display in order detail (`OrdersPage`,
  `DesignerOrdersPage`), the production queue item column/mobile line, `DesignQueuePage`, and
  `OutsourceQueuePage`. Deferred optional consistency spots: `ProductionDashboardPage` and the
  read-only stored-order file line on `DesignerEditOrderPage` (recorded follow-up, not silently
  skipped). Print outputs never use the card.

### Table density modes and truncation

- `Table` accepts `density?: 'compact' | 'comfortable'` (default `comfortable`) via a small context
  consumed by header/body cells; `ResourceTable` and `CrudPage` forward the same prop. `compact` is
  `h-10 px-3 py-2` (40px rows, 8px/12px padding); `comfortable` is `h-[52px] px-4 py-3` (52px rows,
  12px/16px padding). Scroll region, sorting/`aria-sort`, pagination, selection, and expanded rows
  are unchanged; the trailing `Aksi` column (and the fixed `w-16` `Rincian` toggle column when
  expanded rows exist) is pinned `sticky` to the scroll-region right edge in `ResourceTable` so
  primary actions stay reachable when a wide table scrolls internally. The designer/production/
  design queues and the owner invoice list merge lower-priority columns (`Ubah Item`, `Diinput
  oleh`, `Pelanggan`, `Operator`, `Desainer`, `Area`, `Diterima`) into leading cells so
  `Total`/status badges and actions fit at 1440px without horizontal scrolling; invoice IDs and
  numeric values are never truncated. On the production queue `Area` is merged under `Jml` and
  `Diterima` under `Tenggat` as fully visible sub-lines, each with a stacked `ResourceTable`
  `subHeader` sort button (`Urutkan Area`, `Urutkan Diterima`) in the same header cell, so merging
  a column away never drops its Unit 1 sort affordance. Selectable tables keep these same standard
  heights through the bare selection checkbox (16px layout, 40px/44px invisible hit area, no visible
  label): comfortable headers measure 40px and compact headers 32px with or without a selection
  column, and row minimums stay 52px/40px unless other cell content is legitimately taller.
- Screen mapping: `compact` on `CashierPaymentsPage` (`Antrean Pembayaran`), `CashierPickupPage`
  (`Antrean Pengambilan`), `ProductionQueuePage` (`Antrean Cetak`), `DesignQueuePage`
  (`Antrean Desain`), `OutsourceQueuePage` (`Makloon / Vendor Luar`), and the cart item table in the
  POS right rail. `comfortable` (default) on invoice lists, all `CrudPage` master lists, reports, and
  standalone tables. No CRUD page switched to compact in Unit 2.
- `TruncatedText` (`frontend/src/components/ui/TruncatedText.tsx`) keeps the full text in the DOM with
  single-line ellipsis classes and a supplementary `title`, so assistive tech still receives the full
  value. It applies to single-line item/file/spec text in queues only; it is never applied to invoice
  IDs/numbers or numeric columns (`Jml`, `Total`, `DP`, `Subtotal`, `Harga`, `Sisa Tagihan`, `Area`),
  which stay fully visible, right-aligned, and tabular.

### Keyboard shortcuts (`Kbd`, `SearchInput`, `GlobalShortcuts`)

- `Kbd` (`frontend/src/components/ui/Kbd.tsx`) is a 20px semantic `<kbd>` (`rounded-control`,
  `border-outline`, `bg-surface-container`, `font-mono text-mono-sm`) with optional accessible
  label/title. The label is never an `aria-label` on the `<kbd>` (axe `aria-prohibited-attr`):
  the visible key text is `aria-hidden` and the label is exposed as `sr-only` text, with `title`
  kept for hover. `Input` gained a backward-compatible `labelAccessory` rendered in the label row.
  `SearchInput` (`frontend/src/components/ui/SearchInput.tsx`) wraps `Input` unchanged, adds
  `data-shortcut-search="true"` and `aria-keyshortcuts="/ Control+K"`, and shows a `/` `Kbd` badge
  labelled `Pintasan / atau Ctrl+K untuk fokus ke pencarian`. It replaced the existing visible
  `Cari...` fields across list/queue/master/report pages, including `Cari pelanggan` on the new-order
  page; no global search box or command palette exists or was added.
- `GlobalShortcuts` (`frontend/src/components/shortcuts/GlobalShortcuts.tsx`, pure helpers in
  `shortcuts.ts`) is mounted once in `AppShell` and renders nothing. Safety guards come first: it
  ignores repeated/composing/already-handled keys, any key while an editable target
  (input/textarea/select/contenteditable) is focused, `/` with any modifier, `Ctrl+K` with Meta/Alt,
  and all global shortcuts while a `<dialog open>` exists.
  - `/` (no modifiers) and `Ctrl+K` (Ctrl only; no Cmd+K binding) focus the first visible enabled
    registered search field in document order. With no target they are a no-op and do not call
    `preventDefault`.
  - `F2` (designer only, not already on `/designer/new-order`, no dialog/editable target) navigates to
    `/designer/new-order`. `Kbd` `F2` badges with `aria-keyshortcuts="F2"` sit next to the real
    `Pesanan Baru` triggers on `DesignerOrdersPage` and `DesignerDashboardPage`; the button children
    stay the exact string `Pesanan Baru`. Non-designers get a no-op.
  - `F8` is scoped to the mounted `CheckoutDialog` (Task 8): it focuses the mode's amount field —
    `Jumlah Pembayaran` in DP mode, `Uang diterima`/`Nominal dibayar` in settlement — marked with
    `data-shortcut-payment="true"`, `aria-keyshortcuts="F8"`, and a `Kbd` `F8` badge. Outside an open
    checkout dialog `F8` does nothing. Guards: no Alt/Meta/Ctrl, no repeat/composing/already-handled.
  - `Esc` precedence is unchanged and modal-first: native `<dialog>` cancel closes modals, and
    `MobileDrawer` ignores Escape while any modal dialog is open (`shouldCloseMobileDrawerOnEscape`).
    No right drawer exists in Unit 2, so there is no drawer step. No `Esc` badge is rendered.
- `F9` is active inside `CheckoutDialog` as `Bayar & Cetak Nota` (2026-12-19): it runs the same
  payment validation/mutation as `Konfirmasi`, then navigates to the thermal receipt; it is not bound
  on the designer-only new-order page, where designers cannot print receipts. Parked shortcut (documented,
  never stubbed): queue `↑`/`↓` + `Enter` row navigation is parked because queues have no shared
  selected-row/focus state or detail/drawer target; existing buttons/links and native tab order remain
  the keyboard path.

### Unit 2 parked and deferred items

- Visual right slide-over drawer and order-detail drawer conversion: parked. Order detail stays a
  `Modal`; `ShellContext.rightDrawerOpen` remains plumbing only (440px/540px width contract above).
- Backend-dependent proof/file features: upload/storage, `file_path`/`preview_path`, download/preview
  endpoints, file size/mime/resolution/bleed, verification state, and revision workflow.
- Backend-dependent pricing/dimension features: per-finishing add-on prices and quote price breakdown,
  numeric minimum chargeable area/amount display, and client-side authoritative estimates from
  `/quotes/options`.
- Backend-dependent pipeline data: separate `Cetak`/`Finishing` stages, production/finishing
  timestamps, failure-reason field/resource, and any `OrderStatusLog` read endpoint.
- Optional `FileProofCard` spots on `ProductionDashboardPage` and the read-only line of
  `DesignerEditOrderPage`: deferred follow-up (minimum integration points shipped).
- Unchanged by Unit 2: backend/API/access matrix, print outputs and CSS, new-order category Selects,
  the designer edit page layout, and the dependency set (no new package, icon, font, or
  `tailwind.config.js`).

## Dark mode

Same components, token pairs only: `surface` `#0F172A`, `surface-dim` `#020617`, `surface-container`
`#1E293B`, `on-surface` `#F8FAFC`, `on-surface-variant` `#94A3B8`, `outline` `#475569`,
`outline-variant` `#334155`, primary `#FF83B5` with dark on-primary/container pairs, `control-border`
still `#6B7280`. Filled primary/danger controls keep their semantic pairs. Dark mode never changes
composition, only colour. The mode is chosen only from the profile `Tampilan` card (`Terang`/`Gelap`);
the synchronous classic boot script at `frontend/public/theme-init.js` (served as `/theme-init.js`, loaded from `index.html`) still applies the stored theme (or `prefers-color-scheme`) before paint,
and no shell surface renders a second toggle. The print backdrop is forced white under `@media print`.

## Print

Unit 3 (branch `feat/design-system-unit3-print`, stacked on Unit 2 @ `e0d9462`) restyles the two
existing browser print outputs in place; routes, role guards, branch scope, receipt copy/totals logic,
and money rules are unchanged. Unit 1/Unit 2 statements that print was untouched are historical for
those units and are superseded by this section. There is still no A4 customer invoice layout: A4
remains report export only (FR24). That removed A4 customer invoice is distinct from the production
ticket, which Unit 3 changes from its pre-Unit-3 A4 layout to the new A5 SPK below. Print-only colors
live in dedicated `print-*` tokens (cyan `#00AEEF`, magenta `#E91E8C`, yellow `#FFF200`, ink
`#1A1A2E`) and print-scoped CSS (`.print-brand-stripe-bar` 3px M/Y/C, `.print-backdrop`,
`.print-color-exact`, `@media print` forcing the backdrop white). Screen `brand-reference-*` values
are deliberately different and never reach print.

### Global print CSS and shell hooks

- `frontend/src/styles/app.css` `@media print` hides `.sidebar`, `.topbar`, `.drawer-scrim`, and
  `.no-print`; forces `html`/`body` and `.print-backdrop` white in print (the screen backdrop stays
  dark `#1A1A2E`); resets the receipt sheets (`.receipt-thermal-80mm`, `.receipt-thermal-58mm`,
  `.receipt-58mm`) and the SPK sheet (`.spk-job-ticket-a5`) to auto/100% width with no padding, margin,
  shadow, or SPK min-height; and provides `.print-avoid-break` (`break-inside: avoid`) for SPK item and
  sign-off blocks. Both sheets carry `print-color-exact`.
- Shell hooks are non-visual classes only: `Sidebar`'s `<aside>` carries `sidebar`, `AppShell`'s mobile
  `<header>` carries `topbar`, and `MobileDrawer`'s root carries `drawer-scrim`. Screen layout is
  unchanged.
- `app.css` contains no `@page` rule. Each print page mounts exactly one route-local inline
  `@media print { @page { ... } }` rule (receipt width-dependent, ticket A5); because the routes are
  mutually exclusive, only one `@page` rule exists per document.

### Thermal receipt (`/orders/:id/receipt`, 80mm/58mm)

- Owner/manager/cashier only, same-branch; designer and production are denied. Query key
  `['invoice','receipt',id]` and `api.receipt(id)` are unchanged. Preserved copy/logic (logo, meta,
  item lines, priced rows, totals order, chronological payment history with latest-Cash `Tunai`/`Kembali`,
  cancellation, terms/footer, `Kembali` / `Cetak nota` toolbar) is specified in
  `docs/architecture/frontend-architecture.md` §5.
- Sheet classes: `receipt-sheet receipt-thermal-80mm` for 80mm; `receipt-sheet receipt-thermal-58mm
  receipt-58mm` for 58mm (80mm never carries `receipt-58mm`). `font-mono` (self-hosted Spline Sans
  Mono) at `text-[11px]` (80mm) / `text-[10.5px] leading-tight` (58mm), black on white,
  `print-color-exact`; screen preview keeps
  `w-[80mm]`/`w-[58mm]` and `p-2` (80mm) / `p-1.5` (58mm). Route-local `@page { size: 80mm auto; margin: 2mm; }` or the
  `58mm` equivalent. `RECEIPT_COLUMNS` is `{ '80mm': 44, '58mm': 32 }`, exposed as `data-columns`
  (44 inside DESIGN's 42-48 budget; 32 for 58mm). Dividers are 1px black dashed (`border-dashed
  border-black`). The centered `/images/logo-alja-print.png` stays (`w-[55mm]` 80mm / `w-[40mm]`
  58mm) with branch identity below; long names wrap, never truncate.
- Bottom barcode: after the footer, a dashed-top centered wrap renders `Code128Barcode` of the exact
  `invoice_number` (pure TypeScript Code-128B in `frontend/src/lib/code128.ts`, component in
  `frontend/src/features/print/Code128Barcode.tsx`; `data-testid="receipt-barcode"` is on the SVG only,
  `role="img"`, `aria-label="Barcode {invoice_number}"`, `shape-rendering="crispEdges"`, 20-module
  quiet zones on each end, `h-[10mm]` capped at `max-w-[68mm]` (80mm) / `max-w-[48mm]` (58mm)). An
  empty or non-printable-ASCII value renders nothing — never placeholder bars. QR is not implemented
  (parked alternative; see below).

### A5 SPK job ticket (`/orders/:id/ticket`)

- Every authenticated role, same-branch, money-free in both payload and UI. Query key
  `['invoice','ticket',id]` and `api.ticket(id)` are unchanged; `PrintHeader` plus the
  `print-brand-stripe-bar` stay at the top of the sheet, with the priority badge and the `Makloon`
  badge only when `is_outsourced === true`.
- Sheet class `spk-job-ticket-a5` (screen preview `w-full max-w-[148mm] min-h-[210mm]`; print resets
  min-height/width/padding/margin/shadow so it fills the A5 content box). Route-local
  `@page { size: A5 portrait; margin: 8mm; }`. The grid is 1px solid black (`border-black` cells; no
  gray grid text/borders for the new grid content); long/multi-item content flows across A5 pages with
  `print-avoid-break` blocks instead of shrinking or clipping.
- Identity/meta: large bold `Invoice` (`invoice_number`, tabular), `Tenggat` and `Dibuat` date-only
  via `formatDate` (never a time/`WIB`; deadline time-of-day is parked), `Pelanggan` (name/phone, `-`
  when absent), `Diinput oleh` (`invoice.designer?.name ?? '-'`; the ticket submitter label is
  `Diinput oleh`, not the `Desainer` claimant label), and `Sumber: Online`/`Offline`.
- Per-item grid labels are exactly `Bahan`, `Dimensi`, `Finishing`, `File`, and `Operator`, plus the
  preserved `Jml` and per-item `Tenggat` (`effective_deadline` with invoice-deadline fallback, date
  only). `Dimensi` uses `lib/ticket.ts` `ticketDimensions`: stored metres as `W × L cm` (e.g.
  `300 × 100 cm`), else area as `m²`, else `-`. `Finishing` shows accessible empty-square checkboxes
  with server-resolved names and counts (`[ ] Name x N`) via `ticketFinishingLabels`, never attribute
  UUIDs, else `-`. Missing material/file/operator shows `-`; `Catatan` renders only when the trimmed
  `notes` value is non-empty. Empty orders keep `Belum ada item.`
- `Daftar periksa produksi` keeps the `Antrean`/`Diproses`/`Selesai` counts from `orders.status`
  0/1/2 with `{count} item` copy. `Tanda tangan` has three blank sign-off boxes: `Desainer`,
  `Produksi`, and `Operator` — no fabricated names or signatures.
- Truthful fields come from a ticket-only backend enrichment: `InvoiceController::ticket()` sets a
  transient `ticket_visibility` flag on each order and `ProductionOrderResource` emits `material`,
  `width`, `length`, `selected_attributes`, `attribute_names`, `attribute_quantities`, and `operator`
  only when that flag is true (see `docs/architecture/api-contracts.md`). Production detail/list
  payloads and `ProductionInvoiceResource` are unchanged; no price/cost/profit/discount/receivable/
  payment/vendor key is added. There is no schema change (`docs/architecture/erd.md` untouched).

### Evidence and parked items

- Unit-tested in Tasks 1-6: Code-128B encoding/vectors, ticket helpers, global print CSS/shell hooks,
  receipt geometry/`data-columns`/barcode placement, and the A5 grid/money-free ticket (backend +
  frontend suites named in `docs/requirements/implementation-gaps.md`).
- Task 8 audit (run): Chromium `ui-design-reviewer` audit at 390/768/1024/1280/1366/1440 light/dark.
  It found a Critical ticket crash on QA-BDG-0003/0006/0008 (null width/length plus numeric `area`),
  fixed in `eecc984` (`positiveDimension` in `lib/ticket.ts` now accepts
  `string | number | null | undefined`; `Order.area` is `string | number` and `Order.width`/`length`
  are `string | number | null`; behavior-preserving `String(...)` coercion in
  `DesignerEditOrderPage.tsx` and its test helpers; new numeric-dimension tests). Targeted Chromium
  recheck PASS: owner/designer tickets 0003/0006/0008 plus regression ticket 0001 and receipt 0006;
  axe 0 violations / 23 passes with 1 incomplete (checklist contrast). Parked Low items: 390 `FILE`
  mid-extension `break-all` wrap (cosmetic), checklist tick contrast incomplete on axe (manual
  black-on-white pass), and the pre-existing login placeholder contrast 2.9:1 (outside Unit 3 scope).
- Task 9 final verification (run): frontend typecheck PASS, lint PASS exit 0 (58
  `only-export-components` warnings, 0 errors), tests 1584 passed / 154 files / 0 failed, build PASS;
  backend `php artisan test` 2357 passed / 31801 assertions, Pint PASS, PHPStan 0 errors, composer
  audit PASS; print regression 107/107 plus extra 64/64; grep gates zero real legacy/palette hits;
  `./init.sh` PASS (backend 2357/31801, frontend 1584/1584, typecheck/lint/build); no `@page` in
  `app.css`. Evidence lives under `/tmp/ai-work/pos_alja/unit3/` (including `EVIDENCE.md`), never in
  the repo.
- Not verified: actual print-media/PDF export/print emulation was not captured (tool permission
  limitations: `agent-browser pdf` permission-denied, `set media` offers no print emulation, and no
  physical printer/scanner is available), so print claims rest on source/CSS/unit tests plus screen
  captures only. The 58mm live receipt was not exercised because the seeded branch setting is 80mm
  (unit tests cover the 58mm classes/`@page`/columns/barcode width); the live positive-numeric-area
  fallback was not exercised by the seed (unit tests cover it); and cashier/production ticket role
  rendering was not individually browser-audited (route guards/tests cover all roles).
- Parked: QR as an alternative symbology (Code-128B shipped instead), deadline time-of-day (the
  contract/UI is date-only), physical thermal printer and barcode scanner validation (unverified —
  no hardware claim), and an A4 customer invoice (still out of scope; A4 is report export only).

## Data honesty

- Compose screens only from data the API returns. Never invent telemetry, and never render a number that
  does not reconcile.
- Loading, error, and successful-empty states are distinct. A failed request must never render as
  "Belum ada ..." with a zero, especially on money or performance pages. The default is the panel
  spinner for loading, an `EmptyState` with a `Coba lagi` retry for a failed query, and the empty copy
  only for a successful empty response. `CrudPage`/`ResourceTable` and the report pages pause queries
  offline instead of blanking. Failures inside a control stay inline (login and form submit errors
  render a red alert or field-level text).
- Production screens never show price, cost, profit, discount, receivable, or payment fields.
- Money is transported as decimal strings with two places and displayed through `formatMoney`; the SPA
  never submits authoritative line prices.

### Dropped from the design source (unchanged)

These were not built because the API does not return the data needed to state them honestly: receivables
aggregate on the owner dashboard; manager dashboard production-queue and low-stock panels; per-branch
comparison rows; file upload; attendance and on-shift state; user last-active timestamp; cash-drawer
balance (the nota prints latest-Cash `Tunai` when the latest payment has positive `cash_received`, and `Kembali` only when that payment has positive derived change).

### Known backend follow-ups (unchanged)

The seeded-date bug is fixed (`toDateString()` on report-filtered seeded columns; SQLite verified,
PostgreSQL pending).

## Unit 1 audit evidence and parked items

UI/UX audit (Task 13) captured light/dark at 390/768/1024/1280/1366/1440 plus a 1536 spot-check across
login, shell, role dashboards, CRUD/modal/confirm/forms, error and offline states, a report page, and
the print-blocked-by-data state. Fixed: High — users-page sticky actions clipping the `Cabang` column;
Medium — invisible checkbox checked state and offline paused queries rendering blank in
`CrudPage`/`ResourceTable` and report pages; Low — checkbox focus ring, sidebar toggle overlapping the
rail, error toast persisting after modal cancel. Targeted re-check passed for the fixed items.

Parked (not fixed in Unit 1; do not treat as verified): Indonesian validation-copy localization beyond
the login message; successful-empty CTA/copy polish; unverified `UserPopover` synthetic-click behavior;
sticky-actions horizontal-scroll observation and the same-pattern `CategoriesPage`/`PurchasesPage`
sticky observation; loading visuals and a true server 500 were not directly observed; `impeccable`
detection lacked Chrome; coarse-pointer variants were verified by CSS/tests, not browser emulation.
Focused verification: full frontend suite 1356 passing, typecheck/lint/build pass (baseline 1300
passing); no backend changes.

## Out of scope (deferred beyond Unit 3)

The six Unit 2 domain patterns above (split-pane POS, dimension calculator, pipeline stepper, proof
card, table density modes, keyboard/`kbd` badges) shipped in Unit 2. Unit 3 then shipped the new
print layouts (80mm/58mm thermal receipt with Code-128B barcode; A5 SPK ticket) documented under
Print. Still deferred: the visual right-drawer primitive and any order-detail drawer conversion, the
backend-dependent items listed under Unit 2 parked and deferred items, a QR alternative to the shipped
Code-128B barcode, deadline time-of-day, physical printer/scanner validation, and an A4 customer
invoice (A4 remains report export only).

## Rules and bans

- No second action hue; cyan and yellow are supporting marks. `brand-reference-*` only on the screen
  stripe and logo.
- No dark rail, no press-console motifs, no gradients over the page, no glass panels, no fake QR codes
  or placeholder barcodes (the receipt barcode is a real Code-128B encoding of `invoice_number`;
  QR is not implemented), no glow or card shadows.
- No magenta or cyan at small sizes on white as text; use the strong semantic variants.
- No emojis in UI copy or documentation.
