# Design system

Adopted from the root `DESIGN.md` (Unit 1, branch `feat/design-system-unit1-login`). This file describes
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
  only for the decorative screen brand stripe, the PageBanner registration marks, and the logo. Never
  use it for controls, badges, or text.
- The screen brand stripe (`.brand-stripe-bar`) is a 4px bar of four equal cyan/magenta/yellow/ink
  columns. Print keeps its own frozen stripe (see Print).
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
| `768–1279px` (`md`–`<xl`) | Hidden | Visible, default 64px icon rail | Visible; expansion is transient (`tabletExpanded`), never persisted |
| `1280–1439px` (`xl`, incl. 1366) | Hidden | Visible, default 240px expanded | Visible; toggles and persists via `localStorage.sidebarCollapsed` (`true`/`false`; absent = expanded) |
| `>= 1440px` (`2xl`) | Hidden | Fixed 240px expanded | Hidden; stored preference ignored while at this width, preserved for resize-down |

- `MobileDrawer` remains a left navigation drawer (`w-[280px] max-w-[85vw]`, `md:hidden`), closed when
  the viewport crosses into `md+`.
- Right-drawer contract (state plumbing exists; the visual drawer is Unit 2): `ShellContext`
  (`frontend/src/components/shell/ShellContext.tsx`) exposes only `rightDrawerOpen` /
  `setRightDrawerOpen` through `useShell()`; `AppShell` owns the state and provides it around the
  outlet. While a right drawer is open below 1440px the sidebar is forced to the 64px rail (toggle
  disabled) without overwriting the stored/transient preference; closing restores it. At `>=1440px` the
  sidebar stays 240px. The future right drawer is capped at 440px below 1440px and 540px at `>=1440px`
  (`width = min(viewport, cap)`), at `z-40` (sidebar `z-20`, modal `z-50`, toast `z-60`), with flat
  scrim, focus trap/return, Escape close, and 200ms/150ms motion. No visual right drawer ships in
  Unit 1. `useMediaQuery` (`frontend/src/hooks/useMediaQuery.ts`) supplies the 768/1280/1440 viewport
  signals to the resolver.
- Coarse pointers: every control is at least 44px (`coarse:min-h-11`); primary checkout submit and
  print-floor primary status triggers are 48px (`coarse:min-h-12`). Fine-pointer desktop minimum stays
  40px. Page canvas `surface-dim`, max width 1600px, page padding 20px (24px at `2xl`), 24px section gaps.

## Components

Shared primitives (`frontend/src/components/ui/`): Button, Input (with optional `endAdornment` for the
password toggle), Select, Textarea, Checkbox, Card/CardHeader/CardBody/CardFooter, Modal (native
`<dialog>`, flat scrim), ConfirmDialog, EmptyState, Pagination, Spinner, StatCard, Table, Toast, Badge.
Rules that hold across them:

- Heights: 40px fine / 44px coarse (`coarse:min-h-11`); no undersized 32px controls remain. Labels use
  `label-md`; hints and errors use `body-sm`; errors carry `role="alert"`.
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
  stick at any width (`CrudPage.test.tsx` asserts non-sticky after Task 13 removed `sticky right-0`
  because it covered preceding values), and `ResourceTable` actions likewise do not stick (they render
  inline in the first cell below the card breakpoint). Parked sticky observations, unchanged in Unit 1:
  `CategoriesPage` keeps a hand-rolled `sticky right-0` Aksi column at every width and `PurchasesPage`
  keeps its Total column sticky only below `lg:` (`max-lg:sticky`); both still need the same clipping
  check that removed the CrudPage sticky column. No density modes in Unit 1.
- PageBanner: role-tinted panel (`owner` → `primary-container`; manager/cashier/production →
  `info-container`; designer → `secondary-container`; neutral → `surface-container`), four 8px CMYK
  registration squares in `brand-reference-*`, `label-sm` uppercase eyebrow, `headline-lg` title,
  `body-md` description. Headers are copy only, with no actions, filters, or links, and no blurred
  decoration. The eyebrow is a short Indonesian context label (role name on dashboards, section label on
  admin pages); venue badges from the design source were not adopted.
- StatCard: panel tokens, `label-sm` uppercase label, `headline-lg` tabular value, optional 32px
  primary-container icon chip (no dashboard passes one; record it as available, not a page rule).
- Sparkline: one primary area series, 3px line, area gradient 28% to transparent, three quarter
  gridlines plus a dashed zero baseline, 3.5px markers; colors resolve through `var(--color-primary)`
  and outline tokens.
- Login: see Login below. Brand mark: the square mark (white `A` with magenta extrusion on a near-black
  `#252324` tile, `frontend/public/images/logo-alja-mark.png`; 96px derivative for the shell,
  full lockup `logo-alja.webp` on Login/404) is unchanged; favicons/manifest keep
  `theme-color #E91E8C` on white. The lockup on Login is decorative (`alt=""`).

### Role container mapping

| Role/channel | PageBanner tint | Role badge tone |
| :--- | :--- | :--- |
| owner | `primary-container` | `brand` |
| manager, cashier, production | `info-container` | manager `info`, cashier `success`, production `warning` |
| designer | `secondary-container` | `secondary` |
| neutral/system pages | `surface-container` | `neutral` |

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
  toggle (`Tampilkan kata sandi`/`Sembunyikan kata sandi`, `aria-pressed`, `aria-controls`, Eye/EyeOff)
  is local UI state only; remember starts unchecked and is sent as the third `login` argument; submit
  is full-width, minimum 44px, disabled with spinner while submitting. Authenticated users redirect to
  their role home. Footer stacks at 390px and sits side-by-side from `sm`.
- Seven unit tests pin static copy/no-external-URL, empty validation, toggle, remember + payload,
  loading double-submit guard, error path, and the authenticated redirect.

## Dark mode

Same components, token pairs only: `surface` `#0F172A`, `surface-dim` `#020617`, `surface-container`
`#1E293B`, `on-surface` `#F8FAFC`, `on-surface-variant` `#94A3B8`, `outline` `#475569`,
`outline-variant` `#334155`, primary `#FF83B5` with dark on-primary/container pairs, `control-border`
still `#6B7280`. Filled primary/danger controls keep their semantic pairs. Dark mode never changes
composition, only colour. The print backdrop is forced white under `@media print`.

## Print

Print output is frozen: migrating screen tokens must not recolor it. Print-only colors live in dedicated
`print-*` tokens (cyan `#00AEEF`, magenta `#E91E8C`, yellow `#FFF200`, ink `#1A1A2E`) and print-scoped
CSS (`.print-brand-stripe-bar` 3px M/Y/C, `.print-backdrop`, `.print-color-exact`, `@media print`
forcing the backdrop white). Screen `brand-reference-*` values are deliberately different and never
reach print.

- `PrintHeader` keeps four CMYK squares in C, M, Y, K order and the `Alja Digital Printing` wordmark
  with `print-color-exact` on the money-free production ticket only. The thermal nota replaces that
  header with a centered `/images/logo-alja-print.png` at about 55 mm and the branch identity below;
  long product names wrap rather than truncate.
- There is no A4 customer invoice layout and no QR/barcode. The print outputs are the money-free A4
  production work ticket (every authenticated role) and the 80 mm (or 58 mm) nota (owner/manager/
  cashier; denied to production and designer, who use the ticket). A4 output exists only for report
  export (FR24).
- Receipt geometry/content contract is unchanged from the pre-migration system and is specified in full
  in `docs/architecture/frontend-architecture.md` §5 (meta order, item lines, priced attribute rows,
  totals order `Harga Jual`/`Biaya prioritas`/`Diskon`/`TOTAL`/`DP`/`Pelunasan`/`Sisa`, latest-payment
  `Kembali` and payment block, six-line terms footer). Paper is always white.
- Print regression evidence is the existing receipt/ticket/PrintHeader test suites; browser print
  previews were blocked by minimal seeded data (no orders/invoices) in the Unit 1 audit, so no
  browser-verified print claim is made here.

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
balance (the nota prints only `Kembali`, and only when the latest payment has positive derived change).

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

## Out of scope (deferred to Units 2/3)

Split-pane POS, dimension calculator, pipeline stepper, proof card, table density modes, keyboard/`kbd`
badges, the visual right-drawer primitive and any domain drawer, and new print layouts (no QR/barcode,
no A5 SPK, no A4 invoice). The 80 mm/58 mm nota and production ticket stay frozen.

## Rules and bans

- No second action hue; cyan and yellow are supporting marks. `brand-reference-*` only on the screen
  stripe, PageBanner marks, and logo.
- No dark rail, no press-console motifs, no gradients over the page, no glass panels, no fake QR codes
  or barcodes, no glow or card shadows.
- No magenta or cyan at small sizes on white as text; use the strong semantic variants.
- No emojis in UI copy or documentation.
