# Design system

As built from the Google Stitch project `15712871753929045706` ("POS Alja — Brand Suite v2"). This file
describes the code in `frontend/src`, not the original design source. Where the built system deliberately
differs from that source, both the rule and the reason are recorded. When code and this file disagree, treat it
as a defect.

## Tokens

Tailwind 4 tokens live in `frontend/src/styles/app.css` under `@theme`. There is no `tailwind.config.js`.

The build added eight tokens to the Stitch palette:

| Token | Value | Use |
| :--- | :--- | :--- |
| `--color-brand-fill` | `#D01A7E` | primary buttons, active navigation, focus ring |
| `--color-brand-fill-hover` | `#B0185F` | primary hover, small magenta text |
| `--color-tint-owner` | `#FFF0F3` | owner banner |
| `--color-tint-ops` | `#E6F7FD` | manager, cashier, production banners |
| `--color-tint-designer` | `#F0FDFA` | designer banner |
| `--color-tint-ops-ink` | `#00658D` | ink on the ops tint |
| `--color-tint-designer-ink` | `#0F766E` | ink on the designer tint |
| `--color-light-muted-strong` | `#4B5563` | banner descriptions, strong muted copy |

Everything else reuses the existing `light-*` and `surface-*` scales plus `--color-brand-primary`,
`--color-brand-secondary`, `--color-brand-accent`, and `--color-brand-dark`. No parallel `canvas`, `paper`,
`line`, or `ink` token family exists; those roles are served by `light-bg`, `light-surface`, `light-border`,
and `light-text`.

## Type

Outfit only, with tabular numerals for money and counts.

- Page title: 28px/800 with tight tracking (`PageBanner`).
- KPI value: 22px/800 (`StatCard`).
- Panel heading: caller-owned. `Card` renders no title, so each caller sets the heading size. The nominal size
  is 16px at `font-semibold` (600); `CrudPage` list cards that pass a `create` action render a short `Daftar`
  list title on the left (a leading `Manajemen ` is stripped; `cardTitle` overrides it) with the small create
  action on the right. `ResourceTable` has no `cardTitle` or create action; when given `cardActions` it
  renders the same derived title on the left and those generic actions on the right. The 16px/700
  rule in the design source is a convention for section headers, not something
  a component enforces.
- Body copy: 14px (`text-sm`) on cards, forms, tables, and descriptions. The base element has no global
  14px rule.
- Table text: 14px (`text-sm`). The design source said 13px; the build uses 14px for readability.
- Labels: 10px/600 uppercase with wide tracking. The source allowed 10-12px; the build standardised on 10px.
- Money format `Rp 486.250.000`; dates `20 Nov 2026`.

## Colour

- Brand: magenta `#E91E8C`, filled magenta `#D01A7E`, filled hover `#B0185F`, cyan `#00AEEF`, yellow
  `#FFF200` for the brand stripe and marks only, dark neutral `#1A1A2E`.
- Light surfaces: canvas `#F8F9FA`, card `#FFFFFF`, secondary surface `#F1F3F5`, border `#E5E7EB`, ink
  `#111827`, muted `#6B7280`, muted-strong `#4B5563`.
- Status: soft pill, 6px dot, 11px/600 text in a strong tonal shade (emerald, amber, red, blue, violet).
  Role badges map owner brand, manager info, cashier success, designer violet, production warning, system
  and unknown neutral. User and branch status badges use Aktif success and Nonaktif neutral.
- Soft shadows only. No page gradients, glass panels, or neon glows. A page banner may carry a soft tint and
  one blurred magenta circle.

### Control borders

Controls and secondary buttons use `border-light-muted` (`#6B7280`), not `border-light-border`
(`#E5E7EB`). This is a deliberate deviation from the design source.

Reason: WCAG 1.4.11 requires 3:1 non-text contrast for control boundaries. `#E5E7EB` measured 1.24:1 on the
light canvas, and `surface-300` borders measured 1.35:1 on the dark surface. `#6B7280` clears both. Inputs,
selects, checkboxes, and the secondary button variant all use it; error controls switch to `red-500`.

## Shell

240px white sidebar (`w-60`), 64px collapsed (`w-16`), right border, and a 3px top stripe of magenta 33% /
yellow 22% / cyan 45%. The sidebar header carries the square Alja mark (`logo-alja-mark-96.png`), the `Alja POS`
wordmark, and the current branch name when one is assigned. Navigation groups use 10px uppercase muted captions,
40px rows, 12px radius, and 14px/500 labels.

Active navigation is a solid `#D01A7E` row with white text and a white 3px rail on the left (5.08:1). This
replaced an earlier tinted active row.

Page canvas `#F8F9FA`, no desktop top bar, page padding 16/24/32px by breakpoint, 24px section gaps, max
width 1600px.

## Components

- Page banner: role-tinted, 16px radius, 20px padding, 1px tinted border, four 8px CMYK squares, a 10px
  uppercase eyebrow, title 28px/800, description 14px `light-muted-strong`, and one blurred magenta circle.
  Headers are copy only, with no actions, filters, or links. Tints: owner `#FFF0F3`, operations `#E6F7FD`
  (manager, cashier, production), designer `#F0FDFA`.
- KPI card (`StatCard`): white, 16px radius, 1px border, 20px padding, 10px uppercase muted label, 22px/800
  value, optional hint line. It supports a tinted icon chip (`icon` prop, 32px, `brand-primary/10`), but no
  dashboard passes one; record it as available, not as a page rule.
- Panel (`Card`, `CardHeader`, `CardBody`, `CardFooter`): white, 16px radius, 1px border, 20px body padding,
  16px header/footer padding. Headings are caller-owned and follow the Panel heading rule above.
- Table: 10px uppercase muted headers, 1px row dividers, no zebra, 14px cells. Read-only rows are about 36px.
  Rows that contain an action render about 48px because `Button size="sm"` is 32px tall plus 8px vertical
  cell padding. Numeric columns are right-aligned and tabular, with two exceptions: the production dashboard
  queue table renders `Jml` left-aligned, and the manager materials movements panel (`Pergerakan stok
  terbaru`) renders its stock counts left-aligned. In the CRUD tables the action column is sticky on the right
  at every width; in the production queue the action column and in purchases the total column are sticky only
  below `lg:` (`max-lg:sticky`).
- Pagination: Indonesian copy. `Menampilkan X–Y dari Z` when a total is known, `Menampilkan X dari Z` when
  the window is a single row, and `Halaman X dari Y` for lists whose total cannot be stated honestly
  (client-side filtered lists that only know the current page). Navigation uses icon arrows labelled
  `Halaman sebelumnya` and `Halaman berikutnya` around numbered page buttons, with the current page
  highlighted and `aria-current="page"`. When the page range has a gap, a clickable ellipsis labelled
  `Lompat ke halaman` opens a `Nomor halaman` number input and a `Pergi` submit button; the entered page is
  clamped to `1..last_page`. There are no `Sebelumnya` or `Berikutnya` text buttons.
- Buttons: primary `#D01A7E` with white 14px/600 text, 12px radius, 40px height (`sm` is 32px), soft magenta
  glow; secondary white with a `#6B7280` border; danger red; ghost transparent.
- Forms: 10px/600 uppercase label, 40px control, 12px radius, 1px `#6B7280` border, white surface, 2px
  magenta focus ring at 40%.
- Dialog: centred 560px by default, 16px radius, 1px border, flat `brand-dark/55` dim, one primary and one
  secondary action. The product modal adds an inline `Tier Jumlah` section with repeatable `Jumlah minimum`
  and `Diskon` rows and `Tambah tier`/`Hapus tier` actions, using the same form labels and control sizing;
  it starts with no rows. The Manager's product modal uses the same layout with the branch field omitted
  from the form and tier controls editable for own-branch rows; read-only views stay on categories. The
  former standalone quantity-tier cards were removed with their pages.
- Chart (`Sparkline`): one magenta area series, 3px line, area gradient from 28% to transparent, three
  quarter gridlines plus a dashed zero baseline, and 3.5px point markers.
- Login: light grey canvas (`login-mesh`) with a 4rem grid mesh, a centred 448px (`max-w-md`) white card with
  the 3px brand stripe, the full Alja lockup above the `Masuk` heading below `sm` and beside it at `sm` and
  above, and one primary button. The lockup is decorative (`alt=""`). This screen has no CMYK squares.
- Brand mark: the square mark is the leading `A` glyph cropped from the source artwork's ALJA word, on a 512px opaque near-black (`#252324`) tile (`frontend/public/images/logo-alja-mark.png`). The crop keeps only the white `A` (with its 1px antialias fringe) and its magenta extrusion; every other pixel is `#252324`, so no ghost hairlines or brackets survive at any size. The in-app shell uses a 96px derivative (`frontend/public/images/logo-alja-mark-96.png`). The full lockup (`frontend/public/images/logo-alja.webp`) appears on Login and 404 at 160px wide. Favicons use a flat white `A` at 16px (no extrusion or hairlines) and the detailed mark at 32/48, plus a multi-size ICO carrying the flat 16 and detailed 32/48. Apple 180 is a cleaned scale of the same near-black tile with no maskable inset; PWA 192/512 draw the mark inside the central 80% safe zone (0.85 maskable inset). Manifest theme is `#E91E8C` on `#FFFFFF`.

### Banner deviations

The design source showed venue badges ("Executive Suite", "Branch Operations", and similar) in the banner
eyebrow. They were not adopted. The eyebrow is a short Indonesian context label instead: the role name on
role dashboards (`Kasir`, `Produksi`, `Desainer`, `Manajer Cabang`, `Pemilik`) and a section label
(`Konfigurasi`, `Administrasi`, `Inventaris`, `Ringkasan`) on admin pages.

## Dark mode

The design source is light-only. Dark mode is a required variant of the same system, mapped onto the
`surface-*` palette:

- Canvas `surface-900` (`#0A0A16`); page body text `gray-100`.
- Sidebar and mobile drawer `surface-800`; panels and cards `surface-700`; table headers and nested surfaces
  at `surface-600` with 60% opacity.
- Borders `surface-300`; muted text `gray-400`.
- Brand tints become the brand colour at 10% over the dark surface (`brand-primary/10`, `brand-secondary/10`,
  `teal-400/10`); the banner's blurred circle uses `brand-primary/15`. Tinted borders sit at 25%.
- Filled brand controls keep `#D01A7E` with white text.
- Dark mode never changes composition, only colour.
- The full lockup carries its own white sticker border; the mark and generated icons are opaque near-black (`#252324`) tiles with no white backing and are legible on both themes.

## Print

- `PrintHeader` keeps four CMYK squares in C, M, Y, K order and the `Alja Digital Printing` wordmark with
  `print-color-exact` on the money-free production ticket only. The thermal nota replaces that header with a
  centered `/images/logo-alja-print.png` at about 55 mm and the branch identity below; long product names wrap
  rather than truncate.
- There is no A4 customer invoice layout. The print outputs are the money-free production work ticket and
  the product-first 80 mm nota; A4 output exists only for report export (FR24).
- Production and Designer are denied the receipt because it contains money; the money-free production ticket is
  available to every role. Their work lists are the production queue and the designer order list, which contain no cost or profit field.
- Receipt: 80 mm wide, `@page size: 80mm auto`, about 72 mm content width (80 mm minus 4 mm padding per side).
- Paper is always white, including print output where the dark backdrop is dropped. The on-screen backdrop is
  `brand-dark`; `@media print` forces it white.
- The nota opens with `Tgl. Pesan`, then `Invoice` and `Pelanggan`. Each item prints bahan plus dimensions on
  one line, `material | width x length m` (or `area m2`), and attributes on the next pipe-separated line:
  no file name and no `0 m2` ever print, and a quantity above 1 prints as `Name x N`. The billing line
  reads `qty pcs (area × qty m²) x unit_price` for area lines and `qty {selling_unit || pcs} x unit_price` for
  unit lines, beside a right-aligned `formatMoney(subtotal)`; a missing `unit_price`/`subtotal` prints no
  invented billing line. Attribute names come from server-resolved `attribute_names`, and notes print last as
  `Catatan: ...`. The design queue, designer detail view, order lists, and production ticket also lead with
  the product name and show the file name only as muted optional secondary text.
- When the receipt carries `pricing_breakdown.attributes`, the nota and both detail modals add two-column rows:
  `Harga dasar (produk + bahan)` immediately followed by one row per attribute (`Name x N` for counts
  above 1). Labels sit left and `formatMoney` amounts right in `tabular-nums` `text-right whitespace-nowrap`
  spans; the rows precede `Catatan` and the billing line, and the unpriced attribute line is suppressed.
  The same rows render in the two detail modals after the dimensions line with material-only spec text.
  Without priced rows the existing unpriced line remains. The 80 mm column keeps these rows inside its
  width with no horizontal overflow at 390, 768, or 1440 px.
- Totals print in a fixed order: `Harga Jual` (`grand_total + discount - priority_fee`, the pre-fee,
  pre-discount sell subtotal) when the discount or the priority fee is non-zero, then
  `Biaya prioritas (Tinggi 10%)` for a percent fee or `Biaya prioritas (Urgent)` for a flat fee when
  `priority_fee` is positive, then `Diskon` only when the discount is positive, `TOTAL` (`grand_total`)
  always, `DP` (only when positive), `Pelunasan` (`grand_total - dp_amount`, display-only) when settled
  with a DP, and `Sisa` when the receivable remains. The old `Dibayar`/`Sisa Tagihan` labels are gone.
  The DP row uses `DP (QRIS)`, `DP (Tunai)`, or `DP (Transfer)` when all down-payment rows share one
  method, otherwise plain `DP`.
- Below the totals there is no tender row. `Kembali` appears only when the latest payment (greatest `created_at`,
  `id` tie-break) has a derived positive `change_amount`; a legacy null cash row or zero change prints no
  `Kembali`. No payments means no row here. The payment block prints `Pembayaran: {method} - {type}` with a
  hyphen separator, `Kasir`, and `Waktu Bayar` from that same payment; `Waktu Bayar` is hidden when it formats
  exactly like `Tgl. Pesan`. `Diinput oleh` prints only when the creator id differs from that payment's
  `cashier_id`; the block never lists every DP or settlement.
- The footer centers `Status: {BELUM DIBAYAR|DP|LUNAS|DIBATALKAN}`, then a left-aligned `Syarat & Ketentuan:`
  block with exactly six lines: `1. Pesanan ACC & DP tidak dapat dibatalkan.`, `2. Kesalahan desain/ketik pada
  file siap cetak di luar tanggung jawab kami.`, `3. Toleransi perbedaan warna layar & cetak.`, `4. Komplain
  maks. 1x24 jam setelah ambil.`, `5. Batas simpan barang maks. 30 hari.`, `6. Wajib tunjukkan nota saat
  pengambilan.`, followed by a centered `Terima kasih atas pesanan Anda.`
- The designer and owner/manager detail modals mirror the nota's item order: product name, file name on its own
  muted line, the pipe-joined spec, labelled dimensions (`Lebar ... x Panjang ... m` or `Luas ... m2`),
  `Desainer:` only when `requires_design`, and `Catatan:` last. Both modals print the full totals rows.

## Data honesty

- Compose screens only from data the API returns. Never invent telemetry, and never render a number that
  does not reconcile.
- Loading and error states are distinct from an empty result. A failed request must never render as
  "Belum ada ..." with a zero, especially on money or performance pages. The default is the panel's spinner for
  loading, an `EmptyState` with a `Coba lagi` retry for a failed query, and the empty copy only for a successful
  empty response. Most panels follow it, including the paginated list shell `ResourceTable` and the designer
  order form's `/quotes/options` selectors, which now use the same `EmptyState` + `Coba lagi`. Failures inside
  a control stay inline instead: login and form submit errors render a red alert or field-level text because
  there is no panel to replace.
- Production screens never show price, cost, profit, discount, receivable, or payment fields. Invoice and
  receipt print are denied to production, and the receipt is denied to designer; both use the money-free ticket.
- The production queue table shows `Area` (m²) and `Operator`. Failed print (waste) is
  recorded from the queue row and shows a quantity, never money.
- Money is transported as decimal strings with two places and displayed through `formatMoney`; the SPA never
  submits authoritative line prices.

### Dropped from the design source

These elements appeared in the Stitch screens but were not built, because the API does not return the data
needed to state them honestly:

- Receivables aggregate on the owner dashboard.
- Manager dashboard production-queue and low-stock panels: the dashboard payload already carries three panels,
  and adding two more needs extra queries plus a policy check on the dashboard path.
- Per-branch comparison rows.
- File upload.
- Attendance and on-shift state.
- User last-active timestamp.
- Cash-drawer balance. Cash tendered is persisted on `payments.cash_received`, but the nota prints no tender row: only `Kembali` prints, and only when the latest payment has positive derived change. No drawer balance appears.

Order priority and design status are now implemented (2026-11-30); the invoice print was removed from scope instead, and per-order finishing/display remains future work.

### Known backend follow-ups

These are backend gaps, not UI defects:

- The seeded-date bug is fixed: report-filtered seeded columns now use `toDateString()`, so same-day seeded
  rows appear in daily and monthly reports. `payments.created_at` stays a datetime. (SQLite verified;
  PostgreSQL pending.)

## Rules and bans

- No second action hue; cyan and yellow are supporting marks.
- No dark rail, and no press-console motifs.
- No magenta or cyan at small sizes on white; use the strong variants.
- No gradients over the page, no glass panels everywhere, no fake QR codes or barcodes.
- No emojis in UI copy or documentation.
