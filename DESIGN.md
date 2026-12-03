# Workbook UI — Design Standard

The look and feel for the MS Workbook site. It was settled on the job card modal, the Receive shipment modal, the Waiting for Client page, Product overview and RFQ redesigns.

**Claude Code: when building or changing any UI in this repo, follow this file and use the classes and variables in `workbook-ui.css`. Don't add new colors, font sizes, radii or shadows. Use the tokens below.**

---

## 1. Principles

1. **Quiet by default.** White surfaces, thin light borders and soft shadows. Color is for meaning (status, money, the one primary action), not decoration.
2. **One primary action per view.** Only one solid indigo button per modal or section. Every other action is secondary (outlined), soft (tinted) or ghost.
3. **Sentence case everywhere.** No ALL-CAPS labels or headers with letter-spacing. Write "Gross total", not "GROSS TOTAL".
4. **Numbers are tabular and right-aligned.** All money and quantities use `font-variant-numeric: tabular-nums` and are right-aligned in tables.
5. **Don't repeat what's already visible.** Drop columns or stats that are the same on every row, or that the title already says (for example, a Status column that always reads "Awaiting").
6. **No gradients, no emoji, no beige/colored row fills.** Mark a grouped row (such as a kit) with a 3px indigo inset line on its left edge.

---

## 2. Tokens

### Font
- **Inter** (Google Fonts, weights 400/500/600/700), with `system-ui, sans-serif` as the fallback.

| Role | Size / weight | Use |
|---|---|---|
| Page title | 24px / 600, letter-spacing -0.015em | Page headers |
| Modal title | 22px / 600, letter-spacing -0.01em | Modal headers |
| Section title | 15–16px / 600 | Card and section headers |
| Body | 14px / 400–500 | Inputs, table cells |
| Label | 13px / 500, gray-700 | Form labels |
| Column header | 12px / 500, gray-500 | Table headers (sentence case) |
| Meta / helper | 12px / 400, gray-500 | Sub-lines, hints |
| Micro | 11px / 500 | Badges, tiny captions |
| Big number | 22px / 700 | A single headline figure (for example, Actual profit) |

### Colors

**Neutrals**

| Token | Hex | Use |
|---|---|---|
| `--wb-bg` | `#F6F7F9` | Page background |
| `--wb-backdrop` | `#E5E7EB` | Behind modals (mockups); use rgba(17,24,39,.45) live |
| `--wb-surface` | `#FFFFFF` | Cards, modals, inputs |
| `--wb-subtle` | `#FAFAFB` | Table headers, summary panels, footers |
| `--wb-sidebar` | `#F9FAFB` | Side panels (for example, Comments) |
| `--wb-hover` | `#F3F4F6` | Ghost hover, neutral pills |
| `--wb-row-hover` | `#F5F6F8` | Clickable row hover |
| `--wb-border` | `#E5E7EB` | Inputs, outlined buttons |
| `--wb-border-soft` | `#EEF0F3` | Card borders, table borders |
| `--wb-divider` | `#F0F1F3` | Dividers inside cards |
| `--wb-text` | `#111827` | Primary text |
| `--wb-text-2` | `#374151` | Labels, secondary text |
| `--wb-muted` | `#6B7280` | Meta, helper text, column headers |
| `--wb-faint` | `#9CA3AF` | Placeholders, chevrons, "—" empty values |

**Accent (indigo)**

| Token | Hex | Use |
|---|---|---|
| `--wb-accent` | `#4F46E5` | Primary button, links, icons |
| `--wb-accent-hover` | `#4338CA` | Primary hover, soft-button text |
| `--wb-accent-soft` | `#EEF2FF` | Soft buttons, icon tiles |
| `--wb-accent-soft-hover` | `#E0E7FF` | Soft hover, kit-strip border |
| `--wb-accent-tint` | `#F5F7FF` | Tinted strips and column groups |
| `--wb-focus` | `#A5B4FC` | Focus border, plus a 3px ring of rgba(99,102,241,.15) |

**Semantic**

| Meaning | Text | Background | Dot |
|---|---|---|---|
| Profit / success / done | `#15803D` | `#DCFCE7` | `#16A34A` |
| Warning / pre-production / discrepancy | `#92400E` (or `#B45309` for inline text) | `#FEF3C7` | `#D97706` |
| Waiting / client-side | `#6B21A8` | `#F3E8FF` | `#7E22CE` |
| Negative / loss | `#B91C1C` | `#FEE2E2` | `#DC2626` |

Money that means profit (EXT, Profit, Actual profit) is **green `#15803D`**. Plain totals (Gross, Charged, Quote total) stay **gray-900**. If profit goes negative, show it in red.

### Radius
| Token | Value | Use |
|---|---|---|
| `--wb-r-sm` | 6px | Toolbar buttons, small tags |
| `--wb-r` | 8px | Buttons, inputs |
| `--wb-r-md` | 10px | Textareas, collapsible rows, strips |
| `--wb-r-lg` | 12px | Inner cards, tables, panels |
| `--wb-r-xl` | 16px | Modals, page cards |
| pill | 999px | Status pills, avatars, count badges |

### Shadow
- Card: `0 1px 2px rgba(17,24,39,.04)`
- Modal: `0 24px 60px -12px rgba(17,24,39,.28), 0 0 0 1px rgba(17,24,39,.06)`
- Never use heavy drop shadows on buttons or inputs.

### Spacing
A 4px base. Common values are 4, 6, 8, 10, 12, 14, 16, 20, 24, 28 and 32.
- Modal / card padding: **28px 32px** (header) and **24px 32px** (body)
- Gap between sections in a body: **24–28px**
- Gap between a label and its field: **6px**
- Table cell padding: **12–14px vertical, 16px horizontal** (20px on the first and last columns)

---

## 3. Components

All of these exist as classes in `workbook-ui.css`.

### Buttons (height 36px, radius 8px, 13px text)
| Class | Look | When |
|---|---|---|
| `.wb-btn-primary` | Solid indigo, white 600 text | The single main action (Done, Confirm receipt, Create kit) |
| `.wb-btn-secondary` | White, 1px gray border, gray-700 500 text | Other actions (Cancel, Mark done, Open order, Manage) |
| `.wb-btn-soft` | Indigo-50 background, indigo-700 600 text | Repeated row actions (Preview & send, Add line item, Specs) |
| `.wb-btn-ghost` | Transparent, gray hover | Toggles, assignee pickers, collapsible headers |
| `.wb-btn-icon` | 32–36px square, ghost | Close (×), edit, delete; **always add an `aria-label`** |

- Icons are inline stroke SVGs (stroke-width 2, round caps and joins), 14–16px, with an 8px gap to the text.
- Use a check icon for confirm actions. Don't use "✓" text characters.
- Don't add arrows to buttons unless they navigate somewhere.

### Inputs
- `.wb-input`: 36–40px high, 1px `--wb-border`, white background, 8px radius, 0 10–12px padding, 14px text.
- Focus: border `--wb-focus` and a ring of `0 0 0 3px rgba(99,102,241,.15)`.
- Prefixes and suffixes (¥, $, "days") go **inside** the box: use `.wb-input-group` with `.wb-affix`.
- Numeric inputs are right-aligned and tabular.
- Textareas use the `--wb-subtle` background and turn white on focus, with 10px radius and 12px 14px padding.
- Every input has a real `<label>`. When a label shouldn't show (for example, inputs inside table cells), use `.wb-sr-only`.

### Labels and section headings
- Form label: 13px / 500 / gray-700, in sentence case.
- Section heading inside a card: 13px / 600 / gray-700 (for example, "Workbooks" or "Notes").
- An "(optional)" hint follows the label at weight 400 in gray-500.

### Modal
```
[header]  title (22/600) + meta row (status pill · clock icon "16 days in stage")
          right: actions → secondary buttons, then ONE primary button
          optional under the actions: assignee avatar stack
[body]    key-facts panel → content sections → notes
[aside]   (optional) 340px Comments panel, --wb-sidebar background, composer at the bottom
[footer]  (optional) --wb-sidebar background; status line on the left, buttons on the right
```
- The close control is an icon button (×) in the top-right corner, never text on its own line.
- Long descriptions go under the title in 13px gray-500 with a line-height of 1.55.

### Key-facts panel (`.wb-facts`)
- A grid of 2–4 cells inside one rounded box (`--wb-subtle` background, `--wb-border-soft` border, 12px radius), with 1px vertical dividers between cells.
- Each cell has a 12px/500 gray-500 label above a 16px/600 value.
- Example: Client · Gross total · EXT total (green).

### Collapsible section (`.wb-collapse`)
- The header row is a full-width button with:
  - a 32px icon tile (`--wb-accent-soft` background, indigo icon)
  - a title (14px/600) and a meta line (12px gray-500, for example "3 files · no design file")
  - a chevron on the right (gray-400) that rotates when open
- Add `aria-expanded` to the button.
- The box uses a 10px radius, `--wb-border-soft` border and `--wb-subtle` background. The body has padding 4px 16px 16px.
- Examples: Product images, Client logos, RFQ.

### Tables (`.wb-table`)
- Wrap the table in a `--wb-border-soft` box with a 12px radius and hidden overflow.
- Header row: `--wb-subtle` background, 12px/500 gray-500 text in **sentence case**.
- **The header and body rows must use the same column template** (one grid or one `<table>`), so headers line up exactly.
- Rows have a 1px `--wb-divider` bottom border and a `--wb-row-hover` hover.
- Vertically centre each row. Inline status text (like "Matches") is pinned absolutely so it never pushes an input off-centre.
- Number columns are right-aligned and tabular, and their headers are right-aligned too.
- Empty values show "—" in gray-400.
- The primary cell shows the name in 14px/600, with the client or secondary info below in 12px gray-500.
- A footer row (`--wb-subtle` background) holds actions on the left and the total on the right.
- Grouped or kit rows get `box-shadow: inset 3px 0 0 #6366F1` and a background of `#FCFCFF`.
- Group header labels (for example Expected / Received) are 11px/600; the "Received" or editable side is tinted `--wb-accent-tint` and labelled in indigo.
- Show one table with a client column, **not** a separate repeated table per client.

### Status pills (`.wb-pill`)
- 12px/500, padding 4px 10px, pill radius, plus a 6px leading dot in the semantic color.
- Examples: Pre-Production (warning), Done (success), "5 waiting" (waiting).

### Avatars
- An avatar is a circle with a white initial, at 600 weight, on these colors: Parker `#4F46E5`, Jackson `#C2410C`, Ron `#15803D`, Kylie `#BE185D`, Karen `#0369A1`.
- In a header, use a stack of 24px avatars that overlap by -6px, each with a 2px white ring. Put a `title` with the name on each, plus a dashed "+" add button.
- In lists, use a 24px avatar next to the name inside a gray-100 pill.

### Icon tiles
- 32–40px rounded square (8–10px radius), with the `--wb-accent-soft` background and an indigo stroke icon.
- Use it for collapsible headers, page titles and file rows.
- Client "logo" tiles use the client's first letter on a light tint.

### Empty states
- A centred 40px bordered icon tile, a 13px/500 gray-700 headline and a 12px gray-500 hint.
- Never just italic gray text.

### Upload slots
- A dashed 1.5px `#D1D5DB` box with a checkerboard background (to show transparency), a round upload icon, "Upload …" text and "SVG, PNG or PDF".
- Offer a "Preview on dark" switch wherever white or B/W assets appear.

---

## 4. Number and text formatting

- **USD totals:** `$24,380.00`, always **2 decimals**. Never show 3 decimals on totals.
- **USD unit prices:** 3 decimals are OK (`$26.337`).
- **RMB in summaries:** whole yuan (`¥162,814`). RMB unit inputs can keep decimals.
- **Quantities:** thousands separators (`252,000`).
- **Discrepancy:** a signed number in amber (`-2,000`, `+150`), or "—" when it matches.
- **Durations:** "16 days in stage" and "19 days" (amber once a quote is stale).
- **Dates:** `Nov 13, 2026`.
- **Copy:** use sentence case and short helper text. Write "Damaged, short, etc." rather than "Damaged / short / etc.".

---

## 5. Accessibility

- Use real `<button>`, `<a href>`, `<input>` and `<label>` elements. Never put click handlers on divs.
- Icon-only buttons need an `aria-label`. Decorative SVGs get `aria-hidden="true"`.
- Text contrast must be at least 4.5:1, which is why gray-500 `#6B7280` is the lightest color allowed for text on white.
- Touch targets are at least 32px (36px or more for primary actions).
- Collapsibles use `aria-expanded`. Toggles use `aria-pressed`.

---

## 6. How to apply it to an existing screen

1. Swap ALL-CAPS letter-spaced labels for sentence-case 12–13px labels.
2. Replace light-blue filled inputs with white `.wb-input` (and its focus ring).
3. Turn boxed stat cards into one `.wb-facts` panel.
4. Reduce buttons to a single primary; make the rest secondary, soft or ghost.
5. Merge repeated per-group tables into one `.wb-table`, and make sure headers and rows share a column template.
6. Fix number formats (2-decimal USD totals, profit in green).
7. Turn long expandable areas into a `.wb-collapse`.
8. Move small metadata (assignees, days in stage) into the header area instead of giving it its own section.
