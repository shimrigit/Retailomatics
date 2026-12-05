# POAgent — Development Notes

**Project Location:** `C:\xampp\htdocs\website\POAgent`
**Spec:** `pre-demo` build, based on *Purchase Order & Delivery Note Matching System — Pre-Demo Development Spec (v3)* (Priority DB → 3 local directories, WhatsApp bot → web interface).
**Last Updated:** November 5, 2026 (latest: Priority connection step 3 — goods receipt "קבלת סחורה מספק בפריוריטי", §10)
**Status:** Phase 1 complete (PO creation flow). DN ingestion pipeline complete end-to-end,
including the human-in-the-loop Review screen and DN/VS visibility from the history list — photo
import, OCR, manual correction, Diff Engine/VS generation, status transitions, and now DN/VS
lookup from `po_list.php` are all wired and verified (see §2, §6).

---

## 1. What This Is

A pre-demo stand-in for the full Priority-integrated PO/Delivery-Note matching system. Same
architecture principles as the eventual system, but:
- Priority DB → three local directories (`SuppliersDB/`, `POdir/`, `DNdir/`)
- WhatsApp bot → plain PHP web UI (thin client, no business logic)
- Single user session at a time, single laptop, no auth/security hardening (matches spec §8.9 —
  revisit only when deployed to a real server)

All business logic lives in `lib/` (the "brain"); UI screens only call into it and render.

---

## 2. Build Order Progress (spec §9)

| # | Item | Status |
|---|---|---|
| 1 | `SuppliersDB` reader + `SupplierStore` adapter | ✅ Done |
| 2 | `POStore` adapter + atomic PO counter + PO creation flow (Screens 1–2 + PO flow) | ✅ Done |
| 3 | DN upload + storage (no OCR yet) | ✅ Done |
| 4 | Wire in Retailomatics OCR + OCRsanity gate | ✅ Done — simplified single-shot vision call, not the full harmonizedFlow pipeline (see §6) |
| 5 | Barcode matching + Review screen | 🟡 Mostly done — editable Review screen built (`dn_review.php`/`dn_confirm.php`), correcting any field or deleting/adding a row all work; the one piece not built is "add to supplier catalog" for a genuinely-new item (spec §4.3's other half) — see §6 |
| 6 | Diff Engine (fused) — VS generation | ✅ Done |
| 7 | Status lifecycle transitions (`open`→`prcv`/`closed`) | ✅ Done |
| 8 | UI: status/history view, VS display | ✅ Done — `po_list.php`'s unified column links to `po_view.php`, the single PO+DN+VS 3-panel view |
| 9 | End-to-end test incl. multi-delivery + unknown-barcode + exact-match cases | 🟡 Partial — exact-match case verified for real (see §6); multi-delivery and unknown-barcode cases await the user's own variance-testing pass |

---

## 3. Directory Structure

```
POAgent/
├── index.php            Screen 1 — user select (user1/user2/user3 → generator_id)
├── select_user.php       Handles Screen 1 submit, stores generator_id in session
├── main_menu.php         Screen 2 — Create PO / Upload DN
├── po_supplier.php       PO flow step 1 — supplier list
├── po_items.php          PO flow step 2 — item list w/ prices + qty inputs
├── po_confirm.php        PO flow step 3 — confirm screen, re-derives prices server-side
├── po_create.php         PO flow step 4 — writes the PO via POStore, flash-redirects
├── po_success.php        PO flow step 5 — confirmation screen (one-time session flash)
├── po_view.php           Unified PO+DN+VS view (from po_list.php) — 3 panels side by side: PO on
│                         the right (always, sticky, same rendering as po_success.php), then one
│                         row per delivery with the DN photo+data in the middle and its VS on the
│                         left. Replaces the earlier separate dn_view.php/vs_view.php (deleted)
├── po_list.php           Status/history view — filename-glob backed, totals per PO, one unified
│                         "תעודות ודוחות" column (DN/VS counts folded into the po_view.php link).
│                         Defaults to ALL users' POs — pass ?mine=1 to narrow to the current
│                         session's user (demo-debugging default, revisit after the demo)
├── dn_select_po.php      DN flow step 1 — pick the open/prcv PO this delivery is against
│                         (shows ALL users' eligible POs, not just the current session's — by
│                         explicit request, for demo purposes)
├── dn_browse.php         DN flow step 2 — server-side folder browser (defaults to Desktop\DN
│                         pictures; no OS file-picker can be defaulted from a webpage)
├── dn_import.php         DN flow step 3 — copies the photo into DNdir/, OCRs it (one vision call),
│                         sanity-checks it, stashes the draft in session, redirects to dn_review.php
│                         (GET-only from here on — refreshing never re-runs OCR)
├── dn_review.php         DN flow step 4 — human-in-the-loop Review screen: editable table over the
│                         OCR draft (invalid cells highlighted red), correct/delete any row, 3 blank
│                         spare rows for anything OCR missed entirely — shown side by side with the
│                         actual DN photo (sticky, stays in view while the form column scrolls) so
│                         corrections can be made by eye against the source, not from memory
├── dn_confirm.php        DN flow step 5 — re-validates the (possibly hand-corrected) posted rows
│                         server-side, finalizes the DN JSON, runs DNPipeline::finalizeDelivery()
│                         (Diff Engine + VS + status), flash-redirects to dn_result.php
│                         (POST/redirect/GET, same pattern as po_create.php)
├── dn_result.php         DN flow step 6 — shows the OCR extraction + VS + status transition from
│                         the one-time flash
├── lib/
│   ├── ui_common.php      Shared HTML shell (RTL/Hebrew card layout) + session helper +
│   │                      poagent_render_po_detail() (shared by po_success.php/po_view.php) +
│   │                      poagent_render_dn_detail()/poagent_render_vs_detail() (shared by
│   │                      dn_result.php/po_view.php) + poagent_render_zoom_panel() (inline
│   │                      zoom/pan photo panel) + poagent_agorot_to_ils()
│   ├── filename_utils.php Sanitize-for-filename + write-to-temp-then-rename helpers
│   ├── SupplierStore.php  DataStore adapter — reads SuppliersDB/*.xlsx catalogs
│   ├── POStore.php        DataStore adapter — atomic counter, PO JSON read/write/status
│   ├── DNStore.php        DataStore adapter — DN image import (importImage) + finalized DN JSON
│   │                      write (finalize) + per-PO DN listing (listForPo) in DNdir/
│   ├── DNOcr.php          Single-shot OpenAI vision call (gpt-4.1-mini) on a whole DN photo,
│   │                      including the document's own printed grand total (dn_total, nullable) —
│   │                      reuses AIocr/config.json's key; NOT the harmonizedFlow pipeline (see §6)
│   ├── DNSanity.php       Lightweight validation gate (numeric qty/price, barcode digits/length) —
│   │                      OCRsanity's validation *concept*, reimplemented against JSON not xlsx;
│   │                      dn_confirm.php re-applies the same rules to hand-corrected values
│   ├── VSStore.php        DataStore adapter — per-PO delivery-index counter (in POcounter/,
│   │                      prefixed vs_...), VS JSON write/list into DNdir/
│   ├── DiffEngine.php     Fused qty+price comparison, cumulative across a PO's VS history, plus
│   │                      total_check (declared-vs-expected, declared-vs-computed) — ALWAYS
│   │                      produces a VS, matched or not (spec §4.4)
│   └── DNPipeline.php     Shared tail — finalize the (reviewed) DN record, run the Diff Engine,
│                          write the VS, apply the PO status transition. One implementation, called
│                          only from dn_confirm.php today, but factored out so a future caller
│                          (e.g. a "skip review" fast path) wouldn't have to duplicate it
├── tools/
│   └── seed_demo_suppliers.php   Dev-only: (re)writes 3 placeholder supplier catalogs
├── SuppliersDB/          <supplier name>.xlsx catalogs — the file name IS the supplier name (pure name:
│                         no "מחירון", no "בע״מ"). Columns found by header text (ברקוד / שם מוצר /
│                         מחיר מחירון, or Barcode / ItemName / Price). Gitignored (real client data).
│                         See the Oct 29, 2026 entries at the end of §6
├── POdir/                PO JSON records — gitignored (generated data, not source; see §4)
├── POcounter/             Atomic counter files — PO##### counter (.po_counter) AND, per explicit
│                          request, every other POAgent counter lives here too (VSStore's per-PO
│                          delivery-index counters, prefixed vs_<po_core_name>.count) — deliberately
│                          its own dir, gitignored, so it can never be wiped as a side effect of
│                          clearing POdir/ or DNdir/
└── DNdir/                DN photos (dn_import.php) + finalized DN JSON + VS JSON (dn_confirm.php,
                         after the Review screen), gitignored
```

---

## 4. Key Implementation Decisions

- **DataStore adapters** (`SupplierStore`, `POStore`) are the only code that knows about the
  filesystem layout, per spec §7 — UI screens never touch `SuppliersDB/`/`POdir/` directly.
- **Prices are re-derived server-side, always.** Every step that receives a barcode+qty from a
  form (`po_confirm.php`, `po_create.php`) looks the price back up in the supplier catalog by
  barcode — client-submitted price/name values are never trusted, even though they're only
  echoed back as hidden fields.
- **Filename-glob is the index** (spec §8.1) — `POStore::listPOs()` just globs `POdir/`, no
  separate index file.
- **Atomic PO counter** (spec §8.2) — `POStore::nextPoId()` uses `flock()` on `.po_counter`
  around read-increment-write.
- **Counter lives in its own gitignored directory, `POcounter/`, separate from `POdir/`** (Aug
  18, 2026) — both `POdir/` (generated PO records) and `POcounter/` (the counter) are gitignored,
  each with its own `*` / `!.gitignore` (matches the convention already used by `downloads/`,
  `uploads/`, `ocrDir/`, etc. elsewhere in this repo). Splitting them into separate directories
  means clearing/regenerating `POdir/` (e.g. resetting demo data) can never take the counter down
  with it. `nextPoId()` does **not** try to reconstruct a missing counter from existing PO files
  in `POdir/` — if `.po_counter` is lost, it silently restarts at `PO00001`, colliding with any
  higher-numbered POs already on disk (reproduced deliberately — see Fix 4 below). Recovery is
  manual: write the desired last-used number as plain text into `POcounter/.po_counter`.
- **Write-to-temp-then-rename** (spec §8.6) — `poagent_write_json_atomic()` in
  `filename_utils.php`, used by every PO write.
- **PO status rename is a single code path** (spec §8.7) — `POStore::setStatus()` exists for
  later phases; nothing else is allowed to rename a PO file.
- **POST/redirect/GET on PO creation** — `po_create.php` writes the PO then redirects to
  `po_success.php`, which reads a one-time `$_SESSION['poagent_last_po']` flash and clears it.
  Refreshing the success page never creates a duplicate PO (verified).
- **Deviation from spec's own example:** the spec's pattern is `PO#####` (5 digits) but its
  worked example shows `PO0004` (4 digits) — implementation follows the 5-hash pattern literally
  (`PO00001`, `PO00002`, …). Flag if 4-digit is actually wanted.

---

## 5. Placeholder Supplier Data

`tools/seed_demo_suppliers.php` (re-runnable, overwrites) seeds 3 supplier catalogs reusing
supplier IDs already present in the root `suppliers.json` (so IDs stay consistent across the
codebase) with **fictional** items/prices, ≤10 per supplier, per explicit request:

| Supplier ID | Hebrew name | Items |
|---|---|---|
| `Osem` | אסם | 10 |
| `Tnuva` | תנובה | 8 |
| `Dansell` | דנסל | 6 |

~~Real supplier catalogs can replace these files directly — same filename convention
(`supplier_<SupplierID>.xlsx`) and column layout (`Barcode \| ItemName \| Price`), no code changes
needed.~~ Superseded Oct 29, 2026: real catalogs are named by supplier name and use the Priority
export's columns. See "Supplier name = catalog file name" at the end of §6.

---

## 6. Fixes Applied Since Initial Build

### Fix 1 — quantities lost on "back to items" from confirm screen
**Symptom:** clicking "חזרה לעריכת כמויות" on `po_confirm.php` reloaded `po_items.php` with every
quantity reset to 0, discarding the user's original picks.
**Fix:** the back link is now a POST form (`po_confirm.php`) carrying `supplier_id` + the
confirmed `qty[barcode]` values as hidden fields. `po_items.php` now accepts `supplier_id` from
either GET (fresh pick, all qty=0) or POST (return trip), and pre-fills each quantity `<input>`
from the posted values when present.
**Verified:** curl round-trip — entered 2×/3× on two items → confirm → simulated back-click →
items screen returned with those exact values, everything else at 0.

### Fix 2 — no order totals in the history view
**Symptom:** `po_list.php?all=1` listed POs but not their value.
**Fix:** added `POStore::totalAgorot($po)` (sum of `qty × unit_price_agorot` across a PO's line
items) and a "סה"כ" column in `po_list.php`.
**Verified:** rendered list shows correct per-PO totals (e.g. PO00001 → 36.30 ₪, matching its
confirm-screen total).

### Fix 3 — item picker didn't scale past ~20 SKUs (Aug 18, 2026)
**Symptom:** `po_items.php` rendered one `<tr>` per catalog item with a qty box next to each —
fine for the 6-10 item demo catalogs, unusable once a real supplier has hundreds of SKUs.
**Fix:** rebuilt `po_items.php` around a search/typeahead box: the full catalog is embedded once
as JSON and filtered client-side in vanilla JS (no per-keystroke round trip). Typing filters by
name or barcode (prefix matches ranked above substring matches, capped at 40 results); focusing
the box with nothing typed shows the catalog from the top so the user can scroll/browse instead
of searching. Clicking (or arrow-keys + Enter on) a result adds it to a running "picked items"
table below, where qty defaults to 1 and is edited/removed per-row. An exact barcode match on
Enter always adds directly, regardless of what's highlighted — covers a barcode-scanner feeding
the search box. On submit, JS generates one hidden `qty[<barcode>]` input per picked item, i.e.
**the POST shape to `po_confirm.php` is unchanged** from the old per-row table — `po_confirm.php`
still re-derives prices/names server-side by barcode and needed no changes. The "back to edit"
round trip from `po_confirm.php` (Fix 1) still works: posted `qty[]` values are matched back
against the catalog server-side into an `INITIAL_SELECTED` JSON blob that the JS renders as the
starting picked-items table.
**Verified:** `php -l` on both changed files; curl smoke test — loaded picker page for supplier
`Osem` (catalog JSON + picker markup present), POSTed `qty[barcode]=n` for two real barcodes
straight to `po_confirm.php` (unchanged — correct lines/total rendered), then replayed the same
POST to `po_items.php` (the "back" shape) and confirmed `INITIAL_SELECTED` carried the exact
qty=2/qty=3 back.
**Not yet done:** no visual/browser check of the JS itself (dropdown rendering, keyboard nav,
add/remove/qty-edit interactions) — curl can't drive JS. Worth an manual click-through in a
browser before the next demo, and worth revisiting once a supplier catalog actually reaches
hundreds of rows (current fake catalogs are 6-10 items, so the "scroll to browse hundreds" path
is unexercised at real scale).

### Feature — PO detail view from history (Aug 18, 2026)
**Gap:** `po_list.php` only ever showed the summary row per PO (id/supplier/user/date/status/
item-count/total) — the only way to see a PO's actual line items again (like the confirmation
screen shown right after creation) was gone once you navigated away from `po_success.php`.
**Fix:** extracted the id/status/supplier/generator/date/core-name header + items table (with
per-line and grand totals) out of `po_success.php` into a shared renderer,
`poagent_render_po_detail()` in `lib/ui_common.php`. Added `po_view.php?core_name=<core_name>`,
a read-only detail screen that calls `POStore::loadByCoreName()` (existing adapter method,
previously unused) and renders through the same shared function — so a PO looks identical
whether you just created it or you're looking it up later. `po_list.php` now has a "🔍 צפייה"
link per row pointing at it. `po_success.php` shrank to a thin wrapper around the shared
renderer and, as a side effect, now also shows a grand total (it didn't before).
**Security note:** `core_name` arrives via GET and feeds a `glob()` call inside
`loadByCoreName()`. `po_view.php` whitelists it to `^[A-Za-z0-9_-]+$` before calling in — blocks
`/`, `..`, and glob wildcards (`*`, `?`, `[`) — since core names are always plain
`<user>_<supplier>_<ddmmyy-His>_PO#####` segments built server-side.
**Verified:** `php -l` on all 4 touched/added files; curl smoke test — loaded the history list,
pulled a real `core_name` (PO00005 / Tnuva / user1, matching the screenshot that prompted this),
opened `po_view.php` with it and confirmed the id, all 3 line items, and the grand total render;
confirmed a path-traversal-shaped `core_name` (`../../etc/passwd`) gets redirected to
`po_list.php` instead of reaching `glob()`.

### Fix 4 — POdir/counter gitignored, counter moved to its own directory (Aug 18, 2026)
**Trigger:** while investigating "what happens if `.po_counter` gets deleted?" — reproduced it
(backed up the real counter, deleted it, called `nextPoId()` twice, saw it return `PO00001` then
`PO00002` again, restored the backup after). No crash: `fopen($file, 'c+')` silently recreates a
missing counter file and treats empty content as `0`. Since `POdir/` already had real
`PO00001`-`PO00005` on disk, a fresh PO created after such a loss would silently collide with an
existing PO number (different `core_name`/timestamp, so no file gets overwritten, but the
human-facing `PO#####` reference stops being unique).
**Fix:** (1) moved the counter out of `POdir/` into a new sibling directory, `POcounter/`, so
`POdir/` can be treated as fully disposable/regenerable without risking the counter — updated
`POStore.php`'s `POAGENT_COUNTER_DIR`/`POAGENT_PO_COUNTER_FILE` constants and added a
`mkdir()`-if-missing for the new directory alongside the existing one for `POdir/`. (2) Added
`.gitignore` (`*` / `!.gitignore`, same convention as `downloads/`, `uploads/`, etc.) to both
`POdir/` and `POcounter/`, and ran `git rm -r --cached` on the previously-tracked `POdir/`
entries (3 old PO json records + the old `.po_counter` path) so the ignore rule actually takes
over — working-tree files were untouched, this only stopped git from tracking them going
forward, and nothing was committed. Both directories are now fully local/untracked and evolve
together per machine, which also sidesteps the collision risk above in the common case: a fresh
clone starts both `POdir/` and the counter empty together, rather than getting a stale counter
next to someone else's committed PO history. Explicitly **not** implemented: reconstructing the
counter from existing `POdir/` files on startup — deletion still means a silent restart at
`PO00001`; recovery is manual (write the desired last number into `POcounter/.po_counter`), by
this ask's explicit choice.
**Verified:** `php -l` on `POStore.php`; confirmed all 5 real PO json files + the counter
survived the directory move/untrack with byte-identical content; ran a full PO creation through
the real HTTP flow (login → `po_create.php` → `po_success.php`) and confirmed it correctly
allocated `PO00006` (counter was at 5) from the new `POcounter/.po_counter` location, then
deleted that one test PO record afterward (counter intentionally left at 6, not rolled back —
rolling counters backward is exactly the collision risk being guarded against, so `PO00006` is
now a harmless gap, not reused).

### Feature — DN ingestion Stage 1: photo import, no OCR yet (Aug 18, 2026)
**What:** first stage of the DN/OCR/Diff Engine build (spec §9 steps 3–9), staged per explicit
request so each stage is testable before the next lands. This stage: `main_menu.php`'s "Upload DN"
button enabled (was disabled/"coming soon"); `dn_select_po.php` lists open/prcv POs to attach the
delivery to (originally scoped to the current session's user only, later widened to all users —
see the dated entry below); `dn_browse.php` is a **server-side folder browser** (not
a plain `<input type=file>` — browsers deliberately don't let a page preset the OS file-picker's
starting folder, so a real default wasn't achievable that way) defaulting to
`DNStore::defaultBrowseDir()`, which resolves the real Desktop's "DN pictures" folder — on this
machine that's `C:\Users\shimr\OneDrive\Desktop\DN pictures` (OneDrive-redirected, **not**
`C:\Users\shimr\Desktop`; the resolver tries OneDrive-redirected → plain Desktop → Desktop root →
home dir, so a machine without the folder yet still opens somewhere sane); a "שנה תיקייה" field
lets the user jump anywhere else on the local machine (no chroot/allowlist — free local browsing
is the point, matching spec §8.9's "no security hardening needed" for this single-user demo).
`dn_import.php` copies the chosen photo into `DNdir/` as `<PO_core_name>_DN_<ddmmyy-hhmmss>.<ext>`
(spec §6.3) via new adapter `lib/DNStore.php::importImage()` — original extension kept (`.jpeg`
for real WhatsApp-sourced photos, matching the convention already used in
`NPharmonized/process.php`). Stage 1 stops there: no OCR, no DN JSON, no PO status change — those
are Stages 2–5 of a plan agreed with the user (not currently saved as a repo file — see the
Claude Code plan-mode history for the full staged breakdown if it's needed again).
**Verified:** `php -l` on all 5 touched/added files; curl smoke test with a cookie jar — logged in
as `user1`, confirmed the enabled DN link on `main_menu.php`, confirmed `PO00001` (open) listed on
`dn_select_po.php`, loaded `dn_browse.php` for it and confirmed the folder browser opened on the
real Desktop\DN pictures path and listed all 5 real `.jpeg` files there, POSTed one
(`Osem 18-08-26 A.jpeg`) to `dn_import.php` and confirmed it landed in `DNdir/` as
`user1_Osem_130826-113128_PO00001_DN_180826-122946.jpeg` with the confirmation screen showing the
correct PO linkage and DN core name; deleted the test-imported file afterward so `DNdir/` stays
empty for the user's own first real test pass.

### Feature — DN picker shows all users' POs (Aug 18, 2026)
**What:** `dn_select_po.php` was scoped to `POStore::listPOs($generatorId)` — only the logged-in
session's own POs. Changed to `POStore::listPOs(null)` (list all) still filtered to open/prcv,
with a "משתמש" column added (mirroring `po_list.php`'s own all-users toggle) so it's clear whose
PO each row belongs to. **Why:** explicit request — for demo purposes a delivery should be
loggeable against any user's PO, not just whichever user happens to be "logged in" in this browser
session. `dn_import.php` needed no change — it already looks up the PO by core name regardless of
owner.
**Verified:** curl smoke test — logged in as `user2`, confirmed all 5 POs (spanning user1/2/3)
listed on `dn_select_po.php`, not just user2's own.

### Feature — OCR + Diff Engine + VS + status transitions, end-to-end (Aug 18, 2026)
**What:** Stages 2, 4, and 5 landed together in one pass, per explicit request ("continue to OCR,
and also the stage after where you compare DN to PO and create VS"). Stage 3 (the manual-review UI
for correcting a bad OCR read or adding an unmatched item to the catalog) is deliberately NOT
built yet — barcode matching happens, but everything auto-proceeds with no human-in-the-loop
screen, since these demo DN photos are literal screenshots of their own PO and are expected to
match exactly for now ("for now all will be zero but later i will change the DN to test the
variations").
- **`lib/DNOcr.php`** — one OpenAI vision call (`gpt-4.1-mini`, same call shape as
  `harmonizedFlow/step3_process_ocr.php`, reusing `AIocr/config.json`'s existing key) on the whole
  DN photo, no crop marking, no `suppliers.json` dependency. Prompted for
  `{supplier_name, dn_number, dn_date, items:[{barcode,name,qty,unit_price}]}`.
- **`lib/DNSanity.php`** — the OCRsanity validation *concept* (numeric qty/price, barcode all-digits
  ≤13 chars), reimplemented directly against the JSON instead of an xlsx; coerces invalid
  numeric fields to 0 so downstream code never re-checks `is_numeric()`.
- **`lib/DNStore.php::finalize()`** — writes the finalized DN JSON to `DNdir/`.
- **`lib/VSStore.php`** (new) — atomic per-PO delivery-index counter (in `POcounter/`, prefixed
  `vs_<po_core_name>.count` — consolidated into the existing counter directory per explicit
  request rather than a new `VScounter/` sibling), VS JSON write (spec §6.3 filename convention,
  never overwritten) and `listForPo()` (ordered by `delivery_index`, not filename timestamp, per
  spec §5).
- **`lib/DiffEngine.php`** (new) — `compare()` matches each DN item to the PO's own item list by
  barcode (not the supplier catalog directly — the PO already carries the catalog price it was
  created with); computes cumulative `po_qty_remaining_before` from every prior VS's `line_items`
  (spec §5's cumulative-quantity rule); integer-agorot price diff; items not on the PO land in
  `unmatched_dn_items`, never dropped. **Always** returns a VS body, `"matched"` or `"variance"` —
  no skip-if-matched branch (spec §4.4).
- **`dn_import.php`** rewritten to run the whole pipeline in one POST (import → OCR → sanity →
  finalize → diff → VS write → status transition), then flash-redirect to new **`dn_result.php`**
  (POST/redirect/GET, same pattern as `po_create.php`/`po_success.php` — refreshing the result page
  can't re-run the pipeline or duplicate a VS). Status transition: sums `dn_qty` received per
  barcode across ALL of a PO's VS records (including the one just written); `closed` if every PO
  item's cumulative received ≥ its ordered qty, `prcv` if some but not all received, unchanged if
  the PO's own items received nothing at all (e.g. a DN that came back entirely unmatched — a real
  VS still gets generated per spec §4.4, but no PO progress happened, so status stays whatever it
  already was).
**Verified with a real OpenAI call** (not mocked): PO00001 (Osem, open, 2×פסטה פנה @6.90 +
3××אסם קוסקוס @7.50) against the real `Osem 18-08-26 A.jpeg` (a screenshot of that same PO,
standing in for a photographed DN per this project's whole premise). OCR correctly read both
barcodes/qty/prices exactly (item *names* came back slightly off — "אסם" prefix dropped on one,
second item read as "זוקיני" instead of "קוסקוס" — harmless since matching is barcode-only, names
are display-only). VS generated with `delivery_index: 0`, `status: "matched"`, both line items at
`qty_diff: 0`/`price_diff_agorot: 0`, `unmatched_dn_items: []` — confirmed on disk byte-for-byte
matching spec §6.3's JSON shape. PO status flipped `open` → `closed` (file renamed
`..._PO00001_closed.json`), confirmed on disk. `dn_result.php` rendered the full breakdown
correctly (OCR fields, item table, VS table, status transition arrow). `php -l` clean on all 8
touched/added files.
**Known gap surfaced by this run:** once PO00001 is `closed`, it drops out of `dn_select_po.php`'s
open/prcv list — so testing a second delivery (multi-delivery/variance case) against the *same* PO
needs a fresh open PO, since there's no "reopen" path built. The other 4 seeded POs (PO00002–5,
Dansell/Tnuva) are still open for that.

### Feature — human-in-the-loop Review screen (Aug 18, 2026)
**Why:** without a review step, an OCR misread (wrong barcode digit, misread qty/price) and a
genuine supplier variance land in the VS looking identical — no way to tell them apart after the
fact. Explicit request to build spec §9 step 5's Review screen now rather than defer it further,
specifically as "an excel-like table... with the option to manually correct what the OCR missed."
**What:** split the previously-single-shot `dn_import.php` pipeline into three steps —
`dn_import.php` (copy + OCR + sanity → session draft), **`dn_review.php`** (new — editable table,
invalid cells highlighted red per `DNSanity`'s flags, any field correctable, per-row delete
checkbox, 3 blank spare rows for an item OCR missed entirely), **`dn_confirm.php`** (new —
re-validates every posted row with the *same* rules `DNSanity::check()` uses, never trusts a
correction blindly, then calls the finalize→diff→VS→status tail). That tail was factored out into
new **`lib/DNPipeline.php::finalizeDelivery()`** so there's exactly one implementation of it
(previously inlined in `dn_import.php`). Splitting the flow this way also means refreshing
`dn_review.php` never re-triggers an OCR API call — free to revisit, not just safe against
duplicate imports.
**Not built (scoped out on purpose):** "add to supplier catalog" for a genuinely-new/unordered
item (spec §4.3's other half of Review) — today an unmatched item just rides through to
`unmatched_dn_items` in the VS; permanently adding it to `SuppliersDB/supplier_<id>.xlsx` would
need a `SupplierStore::appendItem()` this pass didn't build. Worth adding once a real unmatched
item shows up worth keeping.
**Bug caught during testing, fixed same pass:** `DNPipeline::finalizeDelivery()`'s return value
was missing the `'po'` key that `dn_result.php` expects (`$flash['po']`) — the refactor moved the
finalize/diff/status logic out of `dn_import.php` without carrying that key along, so the first
real test threw `Undefined array key "po"` and rendered a blank PO line. Fixed by having
`finalizeDelivery()` return the original `$po` record alongside `dn`/`vs`/`old_status`/`new_status`.
**Verified with two more real OpenAI calls:** (1) PO00002 (Dansell) with a *deliberate* manual
correction on the Review screen — bumped one item's qty 3→5 and added an unordered item — confirmed
the edit actually reaches the VS (`qty_diff: +2`, flagged; unordered item in
`unmatched_dn_items`; badge "⚠ נמצאה שונות"). This is the exact scenario motivating the ask: a
human adjusting a value before it hits the Diff Engine. (2) PO00003 (Tnuva), submitted unedited
(pure pass-through) — all 3 items matched exactly, VS `matched`, PO closed; confirmed the
`'po'` fix held (no warning, correct PO/supplier line rendered). Both runs done via a small PHP
curl test harness (not manual browser clicking) to keep the human-edit and pass-through cases
scripted and repeatable; scratch test files deleted after. `php -l` clean on all 5 touched/added
files.
**Post-test cleanup:** the 3 real test deliveries above (PO00001/2/3) were reset back to `open` —
their DN images/JSON, VS JSON, and per-PO `vs_...` delivery-index counters deleted, status flipped
back via the real `POStore::setStatus()` code path (not a raw file edit) — so all 5 seeded POs are
open and untouched for the user's own testing, per explicit request rather than leaving 3 of the 5
already closed out from under them.

### Feature — po_list.php default to all users; DN/VS indicator columns (Aug 23, 2026)
**What (two related requests, same session):**
1. `po_list.php` now defaults to showing **all users' POs** (was: current session's user only) —
   explicit request, "will help with the debug for now... after the demo we might need full
   separation" (flagged with a `TODO` comment in the code, not just here). `?mine=1` narrows back
   to the logged-in user; the toggle button/label swapped accordingly. `dn_select_po.php` already
   did this (see the dated entry above) — `po_list.php` was the one screen still scoped to one user.
2. Two new columns, "תעודת משלוח (DN)" and "דוח שונות (VS)" — a dash when a PO has neither, else a
   count (📷 N / ✔ N or ⚠ N — the latter icon flips to a warning if ANY of that PO's VS records
   have `status: "variance"`) linking to two new read-only pages, **`dn_view.php`** and
   **`vs_view.php`** (both `?core_name=<po_core_name>`, same whitelist-regex guard as
   `po_view.php`'s `core_name` param). Both list every DN/VS the PO has, oldest/lowest-delivery-
   index first — not just the latest — since a PO can have more than one delivery (spec §5).
**Refactor alongside it:** `dn_result.php`'s DN-fields/item-table and VS-status/diff-table markup
was duplicated verbatim into what would have become `dn_view.php`/`vs_view.php` — pulled out into
two new shared renderers, `poagent_render_dn_detail()` and `poagent_render_vs_detail()` in
`lib/ui_common.php` (plus `poagent_agorot_to_ils()`, previously a local function in
`dn_result.php`), matching this file's existing `poagent_render_po_detail()` convention exactly.
`dn_result.php` now calls these too instead of its own inline copy — and picked up showing the
actual DN photo inline for free, which it didn't do before (`poagent_render_dn_detail()` takes an
optional `$imageUrl`). Images are served directly from `DNdir/` (confirmed no `.htaccess`
restriction blocks it — matches spec §8.9, no security hardening needed at this stage).
**Verified:** `php -l` on all 6 touched/added files; curl smoke test — confirmed `po_list.php`
defaults to all 5 seeded POs and `?mine=1` narrows correctly; confirmed the DN/VS columns show "—"
for POs with neither and a working count+link for one that has real data (PO00001, from earlier
manual testing); followed both links and confirmed `dn_view.php` renders the actual photo + OCR
table and `vs_view.php` renders the correct delivery index + matched/variance badge.

### Feature — total verification (Aug 23, 2026)
**What:** explicit request to add a "does the total add up" check on top of the existing per-item
qty/price diffs — two checks, both anchored on the DN document's own declared (OCR'd) grand total:
(a) does it match what this delivery was expected to be worth (the PO's remaining value for the
items it actually contains), (b) does it match the sum of the DN's own rows (catches a document
math error / OCR misread independently of any PO comparison). Requested to show in both
`dn_view.php` and `vs_view.php`.
- **`lib/DNOcr.php`** — the vision prompt didn't ask for a total at all before; added `"dn_total":
  number or null` to the requested JSON shape, instructed to read the printed grand total (often
  labeled סה"כ) as-is, never computed by the model itself, `null` if none is visible. Deliberately
  nullable end-to-end (not defaulted to 0) so "no total on this document" stays distinguishable
  from "total is genuinely zero" — a missing total must skip the checks, not false-flag them.
- **`lib/DNSanity.php`** — passes `dn_total` through unchanged (not a per-item field, doesn't
  affect `sanity_ok`).
- **`dn_review.php`/`dn_confirm.php`** — `dn_total` is now an editable field on the Review screen
  (same human-in-the-loop philosophy as everything else there) and re-validated server-side on
  confirm (empty/non-numeric → `null`, never trusted blindly).
- **`lib/DiffEngine.php`** — both checks computed once, in agorot (exact match, no tolerance, same
  convention as the qty/price diffs), added as a new `total_check` object on the VS record:
  `po_expected_total_agorot` (Σ `po_qty_remaining_before × po_price_agorot` over matched line items
  only — an unordered item legitimately makes the real total diverge from what was expected, and
  that's supposed to surface, not get averaged away), `dn_declared_total_agorot` (nullable),
  `dn_computed_total_agorot` (Σ over ALL DN rows, matched + unmatched — the document's total
  presumably includes everything printed on it), and the two diff/flagged pairs. A total mismatch
  now also counts toward the VS's overall `matched`/`variance` status, not just its own display.
- **`lib/ui_common.php`** — new shared renderer `poagent_render_total_check()` (single source of
  display, matching this file's existing `poagent_render_*_detail()` convention), called from
  `poagent_render_vs_detail()` automatically when `$vs['total_check']` is set. `dn_view.php` has no
  PO-comparison context of its own (a DN record alone can't know what it was compared against), so
  it matches each DN to its own VS by `dn_reference === dn_core_name` (they're always written
  together in one `dn_confirm.php` call) and renders that VS's `total_check` — same numbers,
  same function, single source of truth in `DiffEngine`, not recomputed twice.
- **Backward compatibility:** VS records written before this change have no `total_check` key —
  `vs_view.php`/`dn_result.php` simply skip the block (`isset()` guard), `dn_view.php` shows "אין
  נתוני בדיקת סה"כ עבור תעודה זו" instead of erroring.
**Bug caught while writing this, fixed before it ran:** `($dn['dn_total'] ?? null) !== null` in
`poagent_render_dn_detail()`'s new info-line addition — first draft omitted the parens
(`$dn['dn_total'] ?? null !== null`), and PHP's `??` binds looser than `!==`, so it silently
parsed as `$dn['dn_total'] ?? (null !== null)` = `$dn['dn_total'] ?? false`. Caught on
re-reading the diff, not by a test failure — fixed immediately.
**Verified with a real OpenAI call:** PO00002 (Dansell, full PO value 155.40 ₪) against the real
`Dansell 18-08-26 A.jpeg` — confirmed the review screen's `dn_total` field came back "155.4" (OCR
correctly read the screenshot's own "סה"כ להזמנה" row rather than needing anyone to sum it),
confirmed `dn_result.php`/`dn_view.php`/`vs_view.php` all rendered the same total-check block: all
three totals (expected/declared/computed) at 155.40 ₪, both checks ✔ at a 0.00 ₪ diff. Also
confirmed backward compatibility directly: `dn_view.php`/`vs_view.php` on PO00001's real
pre-existing VS (written before this feature) rendered with no errors and the expected fallback
text. `php -l` clean on all 8 touched files. Test PO00002 delivery reset back to `open` afterward
(same cleanup convention as the dated entry above) — PO00001's real data from the user's own
earlier testing was left untouched.

### Feature — dn_review.php side-by-side with the DN photo (Aug 23, 2026)
**Why:** explicit request — the Review screen had no image on it at all (the photo only appeared
later, on `dn_result.php`/`dn_view.php`), so correcting an OCR miss meant working from memory or
juggling a separate image tab. "Only then the user will be able to actually correct the DN."
**What:** widened the card (900→1500px, still capped at 92vw so it degrades on narrow viewports)
and wrapped the existing content in a two-column flex layout: the DN photo on one side
(`position:sticky; top:20px` — stays in view while the form/table column scrolls past it,
`object-fit:contain` capped at 85vh so a tall photo doesn't force the whole page to scroll past
it), the editable form/table on the other (`flex-wrap:wrap` so it drops to a stacked single column
on narrow screens rather than squeezing). Wrapped the item table itself in `overflow-x:auto` so it
scrolls independently instead of forcing the whole page wider on small screens. No new files —
same form/fields/table as before, same POST target (`dn_confirm.php`), purely a layout change.
**Verified:** `php -l` clean; real import (no re-confirmation needed — a pure layout check) —
confirmed the photo renders at a real, working `DNdir/...jpeg` URL, the flex/sticky CSS is present
in the output, and the form still posts to the same place. Left the review unconfirmed on purpose
(no PO/VS touched by this check) and deleted the one leftover unconfirmed image afterward.

### Feature — live per-row line total on dn_review.php (Aug 23, 2026)
**Why:** explicit request — the review table showed unit price per row but not qty×price, so
comparing a row against the photo's own "סה"כ" column (every DN photo has one — see spec §6.3's
worked table) meant doing the multiplication by hand. Needed to stay live, not just an initial
snapshot, since the whole point of the table is editing qty/price — a static total would go stale
the moment a value is corrected.
**What:** new "סה"כ שורה" column, server-rendered from the OCR draft's initial values (correct even
before JS runs) and recalculated live via a small vanilla-JS block (event-delegated on the table's
`input` event — no per-row listeners to wire up, works for the 3 blank spare rows too the moment
something is typed into them). Added a footer row, "סה"כ לפי שורות", summing all row totals —
server-rendered initially, kept in sync by the same JS — so the existing "סה"כ בתעודה" field just
above the table can be eyeballed against it directly during review, without waiting for
`dn_result.php`'s post-confirm `total_check` block. Purely additive to the table (`<td>` display
elements, not new form fields) — no change to what gets POSTed to `dn_confirm.php`.
**Verified:** `php -l` clean; real import against a correctly-matched photo (PO00004/Dansell,
5×7.90 + 2×8.90) — confirmed both row totals (39.50 ₪, 17.80 ₪) and the footer sum (57.30 ₪)
render server-side exactly matching the photo's own printed values before any JS executes. Left
unconfirmed on purpose (pure display check); leftover image deleted afterward, PO00004 confirmed
still `open`/untouched.

### Fix — PO items missing from a DN entirely were silently invisible in the VS (Aug 24, 2026)
**Symptom (found by the user's own testing, not by us):** deliberately deleted one row from a
3-item DN on the Review screen (barcode ending 77386, simulating an item genuinely not delivered)
against real PO00003. The confirmed VS/`dn_result.php` correctly showed the 2 delivered items and
correctly flagged the total mismatch, but the 3rd PO item just... wasn't mentioned anywhere. Not
in `line_items`, not in `unmatched_dn_items` — completely absent, no indication the PO ever had a
3rd item at all.
**Root cause:** `DiffEngine::compare()`'s only loop was `foreach ($finalizedDn['items'] as $dnItem)`
— it can only ever discover PO items that the DN actually mentions. A PO item the DN never
mentions at all has no code path that touches it, so it silently falls out of the VS entirely.
Under-delivery (0 received when qty was still owed) is exactly the kind of gap spec §4.4 says must
never be hidden — same standing rule that made over-delivery/price mismatches get flagged, just
missed for the "completely absent" case specifically.
**Fix:** added a second pass over the PO's own item list — any PO barcode NOT covered by the first
pass (i.e. not present in this DN) AND still owed (`po_qty_remaining_before > 0`, so an item
already fully settled by a *prior* delivery correctly does NOT get re-flagged every time some
other item ships) gets an explicit zero-delivery `line_items` entry: `dn_qty: 0`,
`qty_diff: -remaining`, `qty_flagged: true`, `not_delivered: true`, price fields shown as "—"
(nothing was delivered, so there's no DN price to meaningfully compare). `poagent_render_vs_detail()`
highlights these rows (red background + "⚠ לא נכלל בתעודה זו" note) so they read as "missing from
this delivery," not as a data error. Nice side effect on `total_check`: `po_expected_total_agorot`
now legitimately includes every owed item whether delivered or not, which makes the two total
checks mean something sharper — "expected vs declared" now correctly passes when a reviewer leaves
a document's original total untouched after deleting a row (the total still reflects the *whole*
order), while "declared vs computed-from-rows" correctly catches exactly that situation (the
printed total no longer matches what was actually itemized as received).
**Bug caught while testing the fix (unit test, not the app):** PHP silently casts a purely-numeric
array key back to `int` — `foreach ($poItems as $barcode => ...)` handed back an `int` barcode
even though the DN-item loop's `'barcode'` field is always an explicit `(string)` cast, an
inconsistency a strict `===` assertion in the test caught immediately (rendering itself wouldn't
have crashed — `htmlspecialchars()` coerces silently — so this would have stayed invisible without
the test). Fixed with an explicit `(string) $barcode` re-cast in the new loop.
**Verified with unit tests against `DiffEngine::compare()` directly** (no files touched, no API
cost — deliberately chosen over a real end-to-end run specifically to avoid adding another
delivery to the user's real PO00003 test data): (1) the user's exact scenario reproduced
synthetically — confirmed all 3 items now appear, the missing one flagged correctly
(`dn_qty=0, remaining_before=7, qty_diff=-7`), overall status `variance`, and `total_check` now
shows `po_expected_total_agorot` = 70.80 (was 40.70) with "expected vs declared" passing and
"declared vs computed" correctly catching the +30.10 gap. (2) A separate 2-delivery scenario
confirming an item fully settled in delivery #0 does NOT get re-flagged as missing in delivery #1.
(3) Rendered `poagent_render_vs_detail()` directly against a fully-not-delivered item and confirmed
the red-highlighted row, warning note, and dashed price columns all render correctly. `php -l`
clean on both touched files.
**Decision, asked explicitly:** the user's real pre-existing PO00003 VS (the one in the bug report
itself) predates this fix and still won't show the missing item if reopened — left as-is
(historical record, matches this app's own "VS is never overwritten" rule) rather than
regenerated, per the user's explicit choice when asked.

### Feature — zoomable DN photo lightbox (Aug 24, 2026)
**Why:** explicit request — the DN photo everywhere (`dn_result.php`, `dn_view.php`, `dn_review.php`)
was capped at a fixed display size, too small to actually read a barcode or a handwritten
correction against. "The picture is too small to detect."
**What:** a single shared zoom/pan lightbox, added once to `poagent_render_foot()` (so every page
that calls it — i.e. every POAgent screen — gets the overlay markup/CSS/JS for free, cost is
negligible on pages with no images) rather than pulling in an external library — no CDN dependency,
matches this codebase's existing all-vanilla-JS convention. Click any image tagged
`class="poagent-zoomable" data-src="..."` to open it full-screen: scroll-wheel zoom (toward
cursor), ＋/－ toolbar buttons, drag-to-pan once zoomed past fit, "100%" reset, close via button/
Escape/clicking the backdrop. Event-delegated on `document`, so it works for any number of
zoomable images on one page without per-image setup — matters for `dn_view.php`, which can render
several DN photos (one per delivery) on the same page.
Wired the class onto the two places a DN photo actually renders: `poagent_render_dn_detail()`'s
`<img>` (covers `dn_result.php` and `dn_view.php` in one edit, per this file's existing shared-
renderer convention) and `dn_review.php`'s own separate `<img>` (it doesn't go through that shared
function — it's rendering a still-in-session draft, not a finalized DN record).
**Verified:** `php -l` clean on all 4 touched files; confirmed via `dn_view.php` (real existing
PO00001 data, no new API call needed) and a fresh `dn_review.php` import that both pages render the
`poagent-zoomable` class + `data-src`, and the shared overlay/toolbar/viewport markup and script are
present and correctly structured. Left the `dn_review.php` test unconfirmed on purpose (pure
markup check); leftover test image deleted afterward. Noticed real user activity on PO00002 (now
`closed`, real confirmed DN/VS, plus a couple of unconfirmed leftover review images) from testing
done in parallel — left entirely untouched, not mine to clean up.

### Feature — unified PO+DN+VS view; inline zoom replaces the lightbox (Aug 24, 2026)
**Shorter entries from here on** — user flagged the write-ups were getting long; keeping to
what changed + why, skipping the step-by-step verification narrative.

- **`po_list.php`**: the DN column / VS column / view column merged into one ("תעודות ודוחות") —
  one link to `po_view.php`, with the DN/VS counts folded into the link text instead of separate
  cells.
- **`po_view.php`** is now the single unified page (replaces `dn_view.php`/`vs_view.php`, both
  deleted): three panels side by side — PO on the right (always, sticky), then one row per
  delivery with the DN photo+data in the middle and its VS on the left. Confirmed via screenshot
  (RTL flex DOM-order reasoning alone wasn't trusted after getting bitten once already).
- **Zoom mechanism changed**: replaced the click-to-open lightbox (previous session's approach)
  with an always-inline `poagent_render_zoom_panel()` — explicit request, "should not have the
  picture open in another screen." Same zoom/pan mechanics, just embedded in-page instead of a
  modal; multi-instance safe (each panel gets independent state).
- **Real bug fixed**: `max-width/max-height: 100%` on the panel's `<img>` only ever shrinks an
  oversized image, never enlarges a small one — these demo photos are tiny (~400×200px), so they
  rendered at native size and looked blank in a huge panel. Fixed with `width/height: 100%` +
  `object-fit: contain`, which scales both directions. Caught by screenshot, not by code review.
- **Data-loss incident**: an `rm -f *PO00004*` glob during test cleanup deleted the user's own real
  confirmed DN/VS records for PO00004 (not just the intended test leftover) — not recoverable (Git
  Bash `rm` bypasses the Recycle Bin). The PO record itself (`POdir/`) was untouched; only the
  delivery history (photo/OCR data/VS) was lost. Lesson: verify each match before a wildcard
  delete, don't glob-delete against directories holding real user data.

### Feature — plain-language variance summary (Aug 24, 2026)
The raw VS/total-check tables weren't "clear enough" — added a "סיכום" section below them (both
`po_view.php` and `dn_result.php`) that rolls findings up into plain sentences: 4 problem types
(unordered item / missing item / qty mismatch / price mismatch, one bullet per finding, a product
can have more than one) or a single "✔ ההזמנה סופקה במלואה" when nothing's wrong.
`DiffEngine::summarizeForPo($po, $allVs)` computes it — new method, cumulative by design (missing
= 0 received across ALL given VS records, not just one delivery). Callers pass an increasingly
complete slice of VS records per delivery row (`po_view.php`) or every VS on record including the
one just confirmed (`dn_result.php`), so the summary always reflects "everything received up to
this point," same philosophy as the qty `remaining` math elsewhere in `DiffEngine`.
Caught the same PHP numeric-array-key-coercion bug as before (barcode silently becoming an `int`)
in two more spots in the new method — fixed with the same `(string)` re-cast pattern.
Verified against real production data: PO00001 (backward-compat VS with no `total_check`) rendered
the summary fine regardless; PO00003 — the user's own original bug-report PO, re-tested by them
today — correctly produced "תעודת המשלוח חסרה את המוצר 7290000077386", confirming the missing-item
fix from earlier this session end-to-end.

---

## 7. Testing Notes

- No automated test suite yet — verification so far is manual smoke-testing via `curl` with a
  cookie jar (simulating the session across the multi-step flow) plus `php -l` syntax checks on
  every changed file, run after each change.
- Local dev server: XAMPP Apache, served at `http://localhost/website/POAgent/`. Apache is not
  installed as a Windows service in this environment — start via `C:\xampp\apache_start.bat` (or
  `apache\bin\httpd.exe -D FOREGROUND`) if it isn't already running.
- Real usage during development left PO00001–PO00003 in `POdir/` (Osem/Dansell/Tnuva across
  user1/2/3) — harmless leftover test data, safe to delete before a clean demo run, or leave as
  sample history.

---

## 8. Known Open Items / Next Steps

- DN upload/storage, OCR, the human-in-the-loop Review screen, Diff Engine (VS generation), and
  status-lifecycle transitions are all done and verified end-to-end with real OpenAI calls (see
  §6). The one remaining piece from spec §9 step 5's list is **adding an unmatched item to the
  supplier catalog** from the Review screen (`SupplierStore::appendItem()` doesn't exist yet) —
  today an unmatched item still surfaces correctly in the VS's `unmatched_dn_items`, it just can't
  be permanently added to `SuppliersDB/` from that screen. Build it once the user hits a real
  case worth keeping in the catalog.
- `po_view.php` (the per-PO detail screen, not the list) still doesn't surface its own DN/VS links
  the way `po_list.php` now does — only reachable today via `po_list.php`'s columns. Small
  follow-up if it turns out to matter (`po_view.php` already loads the PO by core name, so it's
  just adding the same two links `po_list.php` has).
- No "reopen a closed PO" path exists — see the known gap noted in §6's dated entry, relevant to
  planning multi-delivery test scenarios against a specific PO.
- No automated tests exist; consider adding a lightweight PHP test script now that DN/VS logic has
  landed, since manual curl smoke-tests won't scale well to the barcode-matching/variance paths
  the user is about to start exercising by hand.

---

## 9. WhatsApp Bot — Router + Benchmark Handler (Sept 2, 2026)

First slice of the real WhatsApp entry point. The **menu reply itself is still a benchmark**
(no branching on the user's A/B answer yet), but it now sits behind a real multi-app router so
adding future WhatsApp apps is a config change, not a webhook edit.

### The Meta constraint this works around
One App/WABA = exactly **one** webhook callback URL, and Meta fans **every** event for **every**
business number to it. So there can only ever be one physical endpoint; separating apps has to
happen inside our code.

### Layering (shared transport in `whatsapp_app/`, app logic in each app's folder)
| Layer | File(s) | Role |
|---|---|---|
| Ingress | `whatsapp_app/webhook.php` | The single Meta-registered URL. GET handshake unchanged. POST: append raw payload to `whatsapp_images/webhook_log.txt` (**unchanged — NP's `MessageFetching.php` still scrapes it**), ack Meta (`fastcgi_finish_request()` when available), then `WaRouter::handle($body)` in a `try/catch` that can't break the 200. Knows nothing about any app. |
| Router | `whatsapp_app/lib/WaRouter.php` | Parses the envelope once, matches each event's **business number** against `apps.json`, normalizes the message, calls the matched app's handler. Per-handler `try/catch` so one app failing can't stop the others. Logs every decision to `whatsapp_app/logs/router_YYYY-MM-DD.log` (`dispatch` / `unrouted` / `no_handler` / `handler_error` / `ignored_type`). |
| Registry | `whatsapp_app/apps.json` | Data, not code. One entry per app: `match.phone_number_id[]` + `match.display_phone_number[]`, and `handler.file` / `handler.function`. |
| Session store | `whatsapp_app/lib/WaSessionStore.php` | `wa_id → {app,state,data,expires_at}`, one JSON file per number under `wa_sessions/`, TTL-on-read (default 1h, sliding). **Wired but nothing consumes it yet** — it's there for the A/B-answer slice. Router does *not* route by session. |
| Outbound | `whatsapp_app/lib/WaClient.php` | `WaClient::text()` / `::buttons()`. One place that knows the Graph endpoint + token. Token still from `whatsapp_app/config.json` → `meta_key`. Failures logged to `whatsapp_app/logs/send_YYYY-MM-DD.log`. |
| POAgent handler | `POAgent/whatsapp/bot.php` | `poagent_whatsapp_handle_event(array $event)` — registered in `apps.json`. Gets the **normalized** event (never the raw body, does no number filtering). Replies with the menu, writes `state=awaiting_menu_choice` to the session, logs to `POAgent/whatsapp/logs/bot_YYYY-MM-DD.log`. |

All the new dirs are git-ignored (`*` + `!.gitignore`), same pattern as `POcounter/`.

### Routing = business number only
`WaRouter::matchApp()` checks `phone_number_id` first (exact), then `display_phone_number`
(digits-only) as a fallback for a number whose id we haven't recorded. Current registry:

| App | Match | Handler |
|---|---|---|
| `poagent` | pnid `1239615559241608` / display `972522649555` (052-2649555) | `poagent_whatsapp_handle_event` |
| `np` | display `15551732464` (+1 555 173 2464) | **none** — raw log in `webhook.php` is all NP needs; router logs `no_handler` and moves on |

NP's id is unknown until a real NP webhook arrives; grab it from `webhook_log.txt` then and add it
to `apps.json`. NP number will be replaced later (user's note) — that's just an `apps.json` edit.

### Normalized event (what a handler receives)
`app_id`, `business_phone_number_id` (reply "from" this), `business_display_number`, `from` / `wa_id`
(digits), `contact_name`, `message_id`, `timestamp`, `type`, `text` (best-effort: body / button title /
interactive reply title|id), `reply_id`, `raw_message`, `session` (current `WaSessionStore` record or
null).

### Behavior (POAgent handler)
Any `text` / `interactive` / `button` message on the POAgent line → the menu below (content
ignored; other types logged as `ignored_type`):
```
שלום 👋 הגעת ל-POAgent, מערכת ההזמנות ותעודות המשלוח.

מה תרצה לעשות?

A – הקם הזמנה חדשה
B – סריקת תעודת משלוח

השב/י באות A או B.
```

### Verified
- **Sept 2, 2026 — offline**, token blanked so no real send: `WaRouter::handle()` against synthetic
  payloads — POAgent line → `dispatch` + bot menu-reply + session written; display-only match works;
  NP line → `no_handler`, never reaches POAgent; unknown number → `unrouted`; reaction on POAgent
  line → `ignored_type`. `WaClient` cleanly logged `send_skipped` with no network call.
- **Sept 2, 2026 — live**: real round-trip confirmed from `webhook_log.txt` ("הי" → menu, "A" →
  menu again). The Meta app is in **Live mode** — user confirmed any phone (not just app
  admin/dev/tester roles) can text 972522649555 and get the menu. Status callbacks
  (`sent`/`delivered`/`read`) arrive as `value.statuses[]` and the router correctly skips them
  (no `value.messages`).

### Feature — sender allowlist, two modes (Sept 6, 2026)
**Why:** app is Live and open to any number. Not a laptop-security concern (traffic is
controllable at the source), but two other reasons to have the gate ready now: (1) a Live
business number carries a Meta quality score — strangers texting it and never replying can drag
that down; (2) once real PO/DN logic sits behind the handler, an unauthorized message could write
a real record. Cheap to add now, annoying to retrofit later.
**What:** per-app field in `apps.json`, checked in `WaRouter::handle()` right after an event is
normalized (per-message, since the sender is per-message) and before the handler is called:
- `allowlist_mode: "open"` (default — **also the behavior if the key is omitted entirely**, so
  existing registry entries need no change) — every sender is handled, current benchmark behavior.
- `allowlist_mode: "enforced"` — only wa_ids (digits, no `+`) listed in that app's
  `allowed_senders` get handled; everyone else is **silently dropped** (logged as `unauthorized`,
  no reply sent — doesn't spend messages on spam, doesn't confirm to a prober that the number is a
  live bot).
`WaRouter::isAllowed()` digit-strips both the incoming `from` and every entry in `allowed_senders`
before comparing, so a number can be entered in the list with or without formatting/`+`.
Both registry apps (`poagent`, `np`) currently have `allowlist_mode: "open"` — nothing changes
until someone flips `poagent`'s to `"enforced"` and populates `allowed_senders` with tester
numbers.
**Verified:** `php -l` clean; reflection-based unit test directly against `isAllowed()` (6 cases:
open mode, key omitted entirely, enforced+listed digits-only, enforced+listed
unformatted/`+`-prefixed, enforced+unlisted, enforced+empty `from`) — all passed.
### Feature — idle-session reminder + auto-close (Sept 6, 2026)
**Why:** once real branching lands, a user who goes quiet mid-flow needs a way back to a known
state rather than being stuck forever in `awaiting_menu_choice` (or whatever state they left off
in) until the 1h session TTL silently expires with no warning.
**What:** every inbound message now stamps `data.last_inbound_at` (+ resets
`data.reminder_sent_at` to null, + stores `data.business_phone_number_id` so a later sweep knows
which of our numbers to reply "from") in `bot.php`'s `WaSessionStore::set()` call. A new function,
`poagent_whatsapp_sweep_idle_sessions()`, scans every open POAgent session
(`WaSessionStore::allForApp()`, new shared method) and: **5 minutes** of silence → sends one Hebrew
"still there?" reminder ("עדיין שם/ה? אם לא נמשיך את השיחה, היא תיסגר בעוד דקה."), stamps
`reminder_sent_at`; **1 more minute** of silence after that → sends a Hebrew close message ("השיחה
הסתיימה. כדי להתחיל שיחה חדשה, פשוט שלח/י לנו הודעה.") and `WaSessionStore::clear()`s the session.
Any inbound message in between cancels both, since it resets `last_inbound_at`/`reminder_sent_at`.
**Trigger mechanism — deliberately not OS-specific:** there's no code path that runs without an
inbound webhook hit, so something external has to call the sweep on a timer. Discussed Windows
Task Scheduler vs. a manual loop; **explicit choice: a manual loop script**
(`POAgent/whatsapp/session_sweeper.php`, `while(true){ sweep(); sleep(15); }`, run by hand in a
terminal, Ctrl+C to stop) — this project may move off Windows to a real server later, and the
timing *logic* (`poagent_whatsapp_sweep_idle_sessions()`) doesn't know or care what wakes it up, so
swapping the runner for cron/systemd later is a one-file change. Not meant to survive as the
production mechanism — fine for the single/low-volume test sessions this is being exercised with
now, per explicit request.
**Verified:** `php -l` clean on all 3 touched/added files; functional test against real
`WaSessionStore` records (not mocked) — (1) a session idle 6 minutes with no reminder yet →
reminder sent, `reminder_sent_at` stamped, session still open; (2) same session with
`reminder_sent_at` 2 minutes in the past → close message sent, session file deleted; (3) a
just-touched ("fresh") session → sweep takes no action. Test used a throwaway wa_id, cleaned up
after.
**Side effect caught during that test, cleaned up immediately:** the sweep also scans *every* open
POAgent session, not just the test one — it picked up a real leftover session from the Sept 2 live
test (`972546997729.json`), which predates the `last_inbound_at` field and fell back to its stale
`updated_at`, triggering a (harmless - no `business_phone_number_id` on that old record, so
`WaClient` logged `send_skipped`, no real message went out) reminder attempt against it. Deleted
that stale leftover session file afterward so it doesn't linger half-mutated.
### Feature — A/B branching, stub flows (Sept 6, 2026)
**What:** closes the "read the A/B reply and branch" item, as an explicit stub — no real PO/DN
logic yet, per explicit request ("later i will add the actual logic"). `poagent_whatsapp_handle_event()`
now checks `$event['session']` (already supplied by `WaRouter`, no extra lookup): no open session →
unchanged greet-with-menu behavior. In `awaiting_menu_choice`, reply normalized (trim + uppercase)
to `A` → sends "מתחיל תהליך הקמת הזמנה" then immediately "הזמנה הושלמה" and clears the session
(`poagent_whatsapp_run_stub_flow()`, shared by both branches, `flow` param `'po'`/`'dn'` for
logging); `B` → same shape with "מתחיל תהליך סריקת תעודה" / "סריקת תעודה הושלמה"; anything else →
"עליך לשלוח A - להזמנה חדשה או B לסריקת תעודת משלוח", session stays in `awaiting_menu_choice` so
the user can retry (also keeps the idle-timeout fields — `last_inbound_at` reset,
`reminder_sent_at` cleared — same as every other inbound touch, so a retry-loop doesn't trip the
5-minute idle reminder prematurely).
**Verified:** `php -l` clean; functional test driving `poagent_whatsapp_handle_event()` directly
with a real `WaSessionStore` behind it (not mocked) — fresh contact → menu + session opens;
lowercase `a` → both stub messages logged + session cleared; a **fresh** contact sending `b` as
their very first message correctly gets the greeting menu instead of being treated as an answer
(no session existed yet); invalid reply → nudge text, session stays `awaiting_menu_choice`;
uppercase `B` → dn-flow stub + session cleared. Confirmed via the log file, no stray session files
left behind afterward.
### Feature — menu as tappable WhatsApp reply buttons (Sept 6, 2026)
**Why:** explicit request, prompted by a screenshot of a real business (ELAL) using WhatsApp's
native "reply buttons" for a language picker - asked whether POAgent could offer its menu the same
way instead of "type A or B".
**What:** the menu send now calls `WaClient::buttons()` (already existed, unused until now) with
two buttons - `הזמנה חדשה` (id `po_new`) and `סריקת תעודה` (id `dn_scan`) - instead of
`WaClient::text()` with the old spelled-out "A – ... / B – ..." instructions. Matching moved to the
button's **id** (`POAGENT_WA_BTN_PO_NEW`/`POAGENT_WA_BTN_DN_SCAN` constants), not its title text, so
a later wording/translation change can't silently break the branch. **Typed `A`/`B` is kept as a
fallback alongside the buttons** - free text always reaches a WhatsApp bot regardless of how the
menu rendered, and it's what the existing offline/dev test harness exercises without simulating a
real button tap.
**Verified:** `php -l` clean; functional test driving `poagent_whatsapp_handle_event()` directly -
button tap (`type: interactive`, `reply_id: po_new`, title text deliberately different from "A") →
po-flow stub fires; `reply_id: dn_scan` → dn-flow stub fires; typed `a`/unrecognized text still work
via the existing fallback/nudge paths. Also surfaced (not caused by this change): your own real
phone was live-testing the bot in parallel while this was being tested - a real open session
(`972546997729.json`, `awaiting_menu_choice`, sent as the old plain-text menu since it went out
before this edit landed) exists on disk; left untouched since it's real conversation state, not
test data - replying `A`/`B` to it will still work correctly via the typed fallback.
**Not done yet (next slices):**
- The real PO-creation and DN-scanning logic behind the menu (this session's explicit "later").
- `X-Hub-Signature-256` verification in `webhook.php` (currently any POST is trusted).
- Move the outbound send off the webhook request (queue / worker).

### Feature — real PO session over WhatsApp (Sept 6, 2026)
Replaces the A/B stub with the full mobile PO flow, driving the **same** `POStore` /
`SupplierStore` the laptop screens use — a PO created from the phone is byte-identical in shape to
a laptop one and shows up in `po_list.php` / `po_view.php` with no special-casing.

**Identity (apps.json + WaRouter):**
- `allowed_senders` entries may now be `{ "number": "...", "name": "..." }` objects (bare strings
  still accepted). `WaRouter::allowedNumbers()` digit-strips either shape; new
  `WaRouter::senderNameFor()` resolves the name and `normalizeEvent()` surfaces it as
  `event['allowlist_name']`. `normalizeEvent()`'s first param changed `string $appId` → `array $app`.
- `poagent` flipped to `allowlist_mode: "enforced"` with one seeded tester
  (`972546997729` → name `שמרי` — **edit the name / add testers in `apps.json`; an unlisted number
  now gets no reply at all**).
- **The PO's `generator_id` is the sender's phone number** (`$from`, digits) — the unique, stable
  identity, and the hook a later step will use to match a laptop user to their phone. The
  `allowlist_name` is only a **display nickname** for greeting text / the "נוצר ע"י" line,
  carried on the session as `data.user_name`; it may change or repeat and is never stored as
  identity. `poagent_wa_list_pos_for($from)` filters history by exact `generator_id` in the PO's
  JSON body. (A digits-only `generator_id` also sanitizes cleanly into the `core_name` —
  `972546997729_Osem_<ts>_PO#####` — unlike a Hebrew name, which `poagent_sanitize_segment`
  would strip to `x`.)

**Next step this sets up:** authenticating a laptop user by a message from their phone — the
phone-number `generator_id` written here is what that match will key on.

**Menu (bot.php):** first message → a WhatsApp **interactive list** (new `WaClient::list()`, since
`buttons()` caps at 3) mirroring the laptop `main_menu.php` minus "switch user":
`צור הזמנה חדשה` / `העלה תעודת משלוח` / `היסטוריית הזמנות` / `סיים תהליך`. DN is intentionally
**not** built on mobile — that option replies "use the browser" and returns to the menu. Typed
`1`–`4` / keyword fallback works for clients that render the list as plain text.

**PO conversation (`POAgent/whatsapp/po_flow.php`, new — bot.php is now just dispatch + menu +
idle sweep + logging):** states `main_menu → po_pick_supplier → po_build → po_confirm`.
- `po_pick_supplier` — supplier list (interactive list; `data.supplier_list` = ordered ids for the
  typed-number fallback).
- `po_build` — free-text search (prefix-ranked-above-substring, same ranking as `po_items.php`'s
  JS typeahead, capped at 9 shown; `data.last_results` = ordered barcodes). Reply `<n>` or
  `<n>*<qty>` (also `x` / `×` / space) adds result #n to `data.cart` (`{barcode: qty}`, qty
  merges on repeat). Only treated as a pick when `<n>` indexes the result set — otherwise it's a
  search, so pasting a full barcode still works. `סיום` → confirm, `ביטול`/`תפריט` → menu.
- `po_confirm` — server-side re-derived summary + 3 reply buttons
  (`po_confirm_yes`/`_add`/`_no`). `אשר` → `POStore::createPO($userName, $supplierId, $items)`
  (prices/names re-derived from the catalog by barcode one last time — cart never trusted for
  pricing), success text, back to the menu.
- History option → `poagent_wa_format_history()` (this user's own POs, newest-first, ≤10).
- Every inbound message refreshes the idle-timeout fields via `poagent_wa_set_state()`, so the
  existing 5-min-reminder / +1-min-close sweep keeps working unchanged.

**Verified:** `php -l` clean on all 4 touched/added files. Three functional tests (real
`WaSessionStore` + real `POStore`/`SupplierStore`, WaClient tokenless so nothing sends):
(1) full flow `first-contact → menu → pick supplier (list id) → search → add 1*2 → search another
by barcode → add → סיום → confirm (button id)` — PO written to `POdir/` with
`generator_id` = the sender's **phone number** (core_name `972555550001_Osem_…_PO#####`), both
line prices matching the catalog exactly, qty-merge correct, session back to `main_menu`, cart
cleared; history option (`poagent_wa_list_pos_for($from)`) then lists it; `סיים תהליך` clears the
session. Test PO records deleted afterward (counter left advanced — harmless gap).
(2) `WaRouter::isAllowed()`/`senderNameFor()` reflection test — object + bare-string entries,
digit-stripping, enforced-drop, name resolution, plus the real `apps.json` (enforced, tester
listed). (3) `WaRouter::handle()` integration against synthetic Meta payloads — listed number
dispatches + opens a `main_menu` session with the resolved name, unlisted number silently dropped
(logged `unauthorized`, no session), NP line still `no_handler` with no crash. Synthetic sessions
cleaned up after.

**Still not done:** real DN scanning on mobile; `X-Hub-Signature-256` in `webhook.php`; outbound
send still on the webhook request; `>10` suppliers would overflow the interactive list (only the
first 10 are tappable — a typed exact supplier name still works).

### Pivot — mobile users drive the real web pages via a WhatsApp login link (Sept 6, 2026)
Explicit change of direction: **no in-chat PO flow.** The phone user opens the actual PO web
screens (`po_supplier.php` → … → `po_create.php`, `po_list.php`) in their mobile browser,
authenticated as their phone number. The chat conversation from the entry above is **parked** —
`po_flow.php` stays on disk with a "NOT WIRED IN" banner, `bot.php` no longer requires it, and the
idle-session sweep (`poagent_whatsapp_sweep_idle_sessions`, still called by `session_sweeper.php`)
goes dormant since the bot now writes no sessions.

**Reachability:** Apache already `Listen 80` on all interfaces with `htdocs` = `Require all
granted`, so the pages are served on the LAN (`http://<PC-IP>/website/POAgent/…`, needs a Windows
Firewall rule for TCP 80) and on whatever public host already fronts `webhook.php` for Meta
(same Apache — `https://<that-host>/website/POAgent/…`). `localhost` from the phone does **not**
work (that's the phone itself).

**Token login (`POAgent/whatsapp/mobile_link.php`, new):**
- `poagent_wa_issue_token($phone, $name, $ttl=900)` — `base64url(json{p,n,iat,exp}) . "." .
  base64url(HMAC-SHA256(body, secret))`. Secret auto-generated once into
  `POAgent/POcounter/.link_secret` (that dir is already git-ignored) — zero config.
- `poagent_wa_verify_token()` — structure + `hash_equals` signature check + `exp` check; returns
  `['phone','name','exp']` or `null`. 60 s minimum TTL floor.
- `poagent_wa_mobile_link()` — `base_url + app_web_base + /POAgent/m/?t=<token>`. `base_url`:
  `POAGENT_WA_LINK_BASE_URL` env → `POAgent/POcounter/.link_base_url` file → the host of the
  webhook request (`X-Forwarded-Host`/`Host`). `app_web_base` (`/website`) derived from the
  webhook `SCRIPT_NAME`. Drop a one-line `.link_base_url` file if tunnel host-detection is wrong.
- Not one-time-use — short TTL is the mitigation for a pre-demo (noted for later).

**Bot (`bot.php`, rewritten):** any actionable inbound → greeting + a fresh link, `WaClient::text`,
log `mobile_link_sent`. No session. `allowlist_mode: "enforced"` still gates who gets a link.

**Landing (`POAgent/m/`, new):**
- `index.php` — verifies `?t=`; bad/expired → a Hebrew "ask the bot for a new link" page; valid →
  `session_set_cookie_params(lifetime 86400, SameSite=Lax)`, `session_regenerate_id(true)`, sets
  `$_SESSION['poagent_generator_id'] = <phone>` + `poagent_display_name` + `poagent_mobile=true`,
  redirects to `../main_menu.php`.
- `logout.php` — clears the session.

**`main_menu.php`** is now audience-aware: `poagent_mobile` in session → greet by nickname, show
only **צור הזמנת רכש** / **היסטוריית הזמנות** (`po_list.php?mine=1`) / **יציאה**; desktop is
unchanged (adds Upload-DN + "switch user"). Downstream PO screens needed **no change** —
`poagent_require_generator()` returns the phone number, so `POStore::createPO()` stamps
`generator_id` = phone and `core_name` = `972…_<supplier>_<ts>_PO#####` exactly like a desktop PO.

**Verified:** `php -l` clean on all 6 touched/added files. Unit test — token round-trip incl.
Hebrew name, tamper/malformed/expired all reject, link URL shape + embedded token verifies,
`.link_base_url` file override wins, bot handler sends a link and writes no session, `bot.php` has
no `require` of `po_flow.php`. Live HTTP (Apache running) — bad `?t=` → 200 + the invalid-link
page; good `?t=` → 302 to `../main_menu.php` with the 24 h `SameSite=Lax` cookie; following it,
`main_menu.php` renders the 3-item mobile menu (no DN, no "switch user"); `po_supplier.php` /
`po_list.php?mine=1` load under that session; a `po_create.php` POST wrote
`972546997729_Osem_…_PO00019_open.json` with `generator_id=972546997729` — then deleted (counter
left advanced).

**Still not done:** one-time-use tokens; a Firewall rule / documented public URL is a deploy step,
not code; `index.php` (desktop user picker) is still open on the public host and lets anyone
become user1/2/3 — lock it down before real exposure; PHP session GC (`gc_maxlifetime` default
1440 s on the non-`m/` pages) could still reap a mobile session earlier than 24 h under load.

### Feature — mobile-friendly responsive UI pass (Sept 12, 2026)
**Why:** the mobile web login link (dated entry above) worked functionally, but the user reported
the screens "look the same as on the computer" and feel less friendly on a phone.
**Root cause found first:** `poagent_render_head()` never emitted a `<meta name="viewport">` tag —
with none present, mobile browsers render the page assuming a ~980px desktop layout and shrink it
to fit, so every screen was effectively a zoomed-out desktop page rather than a real phone layout.
One-line fix, outsized effect.
**What else changed, all in the shared shell so every screen picks it up at once:**
- `lib/ui_common.php` — added the viewport meta tag; added a `@media (max-width: 640px)` block:
  tighter card padding, smaller headings, larger-relative form/button sizing for touch.
- New `.responsive-table` mechanism (same media query) — a `<table class="responsive-table">` with
  `data-label="..."` on each `<td>` becomes a stack of bordered cards (one per row, label above
  value) below the breakpoint, instead of a cramped multi-column table or sideways scrolling.
  Applied to all 4 shared table renderers in `ui_common.php` (`poagent_render_po_detail()`,
  `poagent_render_dn_detail()`, `poagent_render_vs_detail()`'s two tables,
  `poagent_render_total_check()`), plus `po_confirm.php`'s order-summary table and
  `po_list.php`'s history table.
- `po_list.php` — the "משתמש" column is now hidden entirely when `$_SESSION['poagent_mobile']` is
  set, since mobile always browses with `?mine=1` already (every row is the same user there).
- `po_items.php` — the JS-built "picked items" table (`renderPicked()`) now stamps
  `dataset.label` on each created `<td>` so it gets the same card-stack treatment on phone width.
- `po_supplier.php` and `main_menu.php` needed no changes (already just a `<select>` / full-width
  buttons). `po_view.php`'s multi-panel flex layout was left as-is — its existing `flex-wrap`
  already stacks reasonably at phone width; revisit if it still feels off there too.
**Verified:** `php -l` clean on all 4 touched files (`lib/ui_common.php`, `po_list.php`,
`po_items.php`, `po_confirm.php`). User tested live on their own phone after the change and
confirmed it now looks right.

### Fix — po_view.php: sticky PO panel visually overlapping DN/VS content on narrow screens (Sept 13, 2026)
**Symptom:** on a PO with at least one DN, scrolling down `po_view.php` on a phone made the PO
panel "stay" while the DN/VS content appeared to scroll in the background underneath it — looking
like the three panels weren't hooked together. Never showed on a PO with no DN (nothing tall
enough below to reveal the overlap).
**Root cause:** the PO panel used `position: sticky`, while the PO/DN/VS layout only stays
side-by-side above ~1290px of combined width (`flex-basis: 360px` + `900px` + `28px` gap) — below
that, `flex-wrap` stacks everything into one column. A sticky element always creates its own
stacking context and paints ABOVE normal in-flow content, so once stacked on a phone, the pinned
PO panel visually sat on top of whatever DN/VS content scrolled underneath it.
**Fix:** moved the layout from inline styles into shared classes (`po-view-layout`,
`po-view-po-panel`, `po-view-deliveries`) in `lib/ui_common.php`, with a `@media (max-width: 1320px)`
rule that forces a single column AND switches the PO panel to `position: static` — sticky is now
only ever active when the columns are genuinely side by side.
**Verified:** `php -l` clean on `lib/ui_common.php` and `po_view.php`.

### Fix — DN/VS tables forcing horizontal scroll + DN photo blocking page scroll on mobile (Sept 13, 2026)
Two more bugs surfaced retesting the fix above, both traced back to the same earlier responsive-UI
pass (Sept 12 entry):
1. **DN/VS panels misaligned, draggable left/right** — the header row in these tables
   (`poagent_render_po_detail()`, `poagent_render_dn_detail()`, `poagent_render_vs_detail()`'s two
   tables, `poagent_render_total_check()`, plus `po_confirm.php`/`po_list.php`) was a plain
   `<tr><th>...</th></tr>` with no `<thead>` wrapper. The Sept 12 CSS hides `thead` and turns `td`
   into blocks for the phone-width card-stack effect — but with no `<thead>` present, the header
   row stayed table-shaped and its `<th>` cells were never touched by that CSS at all. A `<table>`
   still holding table layout for even one row resists shrinking below its content's natural
   width (wider than a phone screen), dragging the whole column — and the page — wide with it.
   `po_items.php`'s table already had a real `<thead>`, which is why that one screen wasn't hit.
   **Fix:** wrapped every affected header row in a real `<thead>`.
2. **DN photo not scrollable/tappable** — `.poagent-zoom-panel-viewport` had `touch-action: none`,
   which blocks every native touch gesture. The pan/zoom JS only ever wired up mouse events, never
   touch, so that whole image area (up to 65vh) was a dead zone on a phone: no custom pan (nothing
   listening for touch) and no native scroll either (blocked by `touch-action: none`). **Fix:**
   changed to `touch-action: pan-y` so a touch there falls through to normal page scrolling.
**Verified:** `php -l` clean on `lib/ui_common.php`, `po_confirm.php`, `po_list.php`.

### Feature — touch pinch-zoom and drag-to-pan on the DN photo (Sept 13, 2026)
**Why:** after the fix above, zooming in via the ＋/－ buttons worked on mobile, but there was no
way to reach the now-hidden edges of the photo with a finger — user expected to pinch/drag the
image within its frame, same as any phone photo viewer, without losing the scroll fix just made.
**What:** added touch handling to the shared zoom panel (`lib/ui_common.php`, one implementation —
covers `dn_result.php`, `po_view.php`, `dn_review.php`): two-finger pinch zooms and pans together,
anchored to the midpoint between the fingers; one-finger drag pans the photo, but only once zoomed
past 1× — at the default fit a finger still scrolls the page normally. `touch-action` now toggles
dynamically (`pan-y` at scale 1 → page scrolls; `none` past scale 1 → finger pans the photo
instead), flipping back on reset/zoom-out however that happens (pinch, buttons, or "🔄 איפוס").
Lifting one finger mid-pinch hands off smoothly to single-finger panning. Desktop mouse
drag/scroll-wheel zoom untouched — this only adds a parallel touch code path.
**Verified:** `php -l` clean on `lib/ui_common.php`.

### Feature — WhatsApp login link sent as a hidden CTA button, not a raw exposed URL (Sept 13, 2026)
**Why:** a screenshot showed the tokenized login link fully exposed as plain text, wrapped across
many lines in the WhatsApp chat bubble — not the look expected of a real business's messages, and
WhatsApp text messages have no markdown-style way to show custom text over a hidden link.
**What:** new `WaClient::ctaUrl()` (`whatsapp_app/lib/WaClient.php`) — Meta's interactive "CTA URL"
message type: a plain-text body plus one tappable button (custom label, ≤20 chars, Meta's limit)
that opens the URL on tap; the URL itself never appears in the chat bubble. `POAgent/whatsapp/bot.php`
now sends the mobile login link this way (button label "כניסה למערכת") instead of
`WaClient::text()` with the raw link in the body.
**Verified:** `php -l` clean on both files; ran `poagent_whatsapp_handle_event()` directly against a
synthetic inbound event. **Caveat surfaced by that test:** this environment turned out to have a
live Meta token configured, so the test actually sent a real WhatsApp message with the new button
to the seeded tester number (972546997729) — not a dry run as intended. Worth using a disposable
test number for any future offline-style check here, since this handler always has a live token
available.

### Feature — PO records show the mobile user's display name, not the raw phone number (Sept 13, 2026)
**Why:** the WhatsApp bot already greets a mobile user by name ("שלום שמרי"), but PO screens kept
showing the raw phone number as the creator, since `generator_id` (deliberately the phone number —
the actual identity key, per the design note above) was also being used as the DISPLAY value.
**What:** `generator_id` is untouched (still the sole identity for matching/filtering POs). Added a
new `generator_name` field, stored once at PO creation time as a snapshot (so a later rename in
`apps.json` doesn't rewrite history) — `POStore::createPO()` takes an optional `$generatorName`,
falling back to `generator_id` itself when none is given (desktop, or a PO record from before this
change). `po_create.php` passes `$_SESSION['poagent_display_name']` through (the same nickname
already used for the greeting). New shared helper `poagent_generator_display()` in
`lib/ui_common.php` (name if present, else id) wired into the PO detail view
(`po_success.php`/`po_view.php`), `po_list.php`'s history table, and `dn_select_po.php`'s picker.
**Length cap:** 40 characters, `mb_substr` at write time. WhatsApp's own profile-name limit (25
chars) is the closest real "industry standard" reference, since the name usually originates as a
WhatsApp contact name or an `apps.json` nickname — but this renders on our own screens rather than
inside WhatsApp's own tighter UI, so more room was given.
**Verified:** `php -l` clean on all 5 touched files; a throwaway `POStore::createPO()` test —
a 44-char name truncated to exactly 40, a no-name (desktop-style) call correctly fell back to
`generator_id`. Test PO records deleted afterward (counter left advanced — harmless gap, same
convention as the rest of this project's testing).

### Feature — DN ingestion opened up to mobile: camera/gallery capture (Sept 13, 2026)
**What:** "📷 העלה תעודת משלוח" now shows on mobile too. `dn_select_po.php` branches per session:
desktop still goes to `dn_browse.php` (local folder browser); mobile goes to new **`dn_capture.php`**
— two buttons over one hidden `<input type=file>`, toggling `capture="environment"` right before
`.click()` to steer the native camera vs. photo-library picker (two separate inputs sharing one
name would both submit, one empty, and PHP keeps only the last — silently dropping the real one).
`lib/DNStore.php` gained `importUploadedImage()` (from `$_FILES`, sniffs the image type from bytes
if the reported filename has no usable extension — a phone capture sometimes doesn't) alongside the
existing `importImage()` (local path); both funnel into a new shared `allocateDestPath()` for the
spec §6.3 naming. `dn_import.php` now accepts either an upload or a desktop `source_path` and runs
the same OCR/sanity/session tail either way — desktop's path is otherwise untouched.
**Verified:** `php -l` clean on all files; real HTTP multipart upload via curl (throwaway PO/photo,
real OCR call) through to `dn_review.php` rendering actual OCR'd barcodes. Test artifacts deleted.

### Fix — sticky-photo-panel-overlaps-scrolling-content bug, generalized + swept (Sept 13, 2026)
**Symptom (3 separate reports, same bug):** on a phone, a photo panel using `position: sticky`
next to taller content stayed pinned while the content scrolled *underneath* it — first found on
`po_view.php` (PO panel over DN/VS), then `dn_review.php` (DN photo over the OCR review form —
directly blocking the very comparison that screen exists for), then `dn_result.php` (same, after
confirming a delivery). Root cause each time: sticky only makes sense while two flex columns are
genuinely side by side; below the width where they wrap into one column, a sticky element still
creates its own stacking context and paints ABOVE normal in-flow content, so the wrapped photo
visually covers whatever scrolls underneath it.
**Fix:** generalized the first (`po_view.php`-only) fix into a shared pattern in `lib/ui_common.php`
— `.poagent-sticky-layout` / `.poagent-sticky-panel` / `.poagent-sticky-fill` (renamed from the
original `po-view-*` classes) — with one `@media (max-width: 1320px)` rule forcing a single column
and `position: static`. Applied to `po_view.php`, `dn_review.php`, and `dn_result.php`. Swept the
whole `POAgent/` tree for any other raw `position: sticky` afterward — none left; everything now
goes through the one shared class, so this shouldn't resurface on some other screen unnoticed.
While touching `dn_review.php`, also fixed its editable items table missing a `<thead>` wrapper —
the same root cause as the earlier table-overflow bug (see the Sept 12 entry above), now hit here
too since DN review became mobile-reachable this session.
**Verified:** `php -l` clean on all touched files; `grep` confirmed no remaining raw
`position: sticky` outside the shared class.

### Feature — two-stage upload/OCR with live progress + per-stage retry (Sept 13, 2026)
**Why:** a mobile DN upload combines a file transfer and an OCR call into one request — with a
plain form submit, the page goes blank for the whole duration (the OCR call in particular commonly
takes 5–20+ seconds), which reads as "stuck," and a slow connection made this materially worse
(one real test: 154.9s upload / 74.6s OCR — see the LAN-mode entry below for why those split the
way they did).
**What:** `dn_capture.php` no longer does a plain form submit — picking/capturing a photo now drives
two sequential `fetch()` calls with a status line updated between them ("⏳ מעלה תמונה…" then
"⏳ שולח ל-OCR…"). New **`dn_upload_photo.php`** (stage 1 — just saves the file, fast) and
**`dn_ocr_process.php`** (stage 2 — runs OCR against the already-saved photo) split what
`dn_import.php` used to do in one shot; desktop's `dn_import.php` is untouched. Each stage times
itself and both numbers are displayed and kept on screen (not auto-cleared) behind a manual
"המשך לבדיקת הנתונים ←" button, instead of auto-navigating past them. Failure in either stage offers
a targeted retry: stage 1 retries the same still-selected file; stage 2 retries just the OCR call
(the photo is already safely saved either way, so nothing is re-uploaded).
**Verified:** `php -l` clean; real end-to-end curl test (throwaway PO, real upload + real OCR)
confirming both stages' JSON responses and `dn_review.php` rendering correctly after. Test
artifacts deleted.

### Feature — LAN mode: bypass ngrok's relay when phone + laptop share a network, + a timing/diagnostics tool (Sept 13, 2026)
**The investigation (explicit request to document, since it took real back-and-forth to pin down):**
user reported the mobile upload was very slow. Established the mobile link always routes through
**ngrok's relay** (phone → ngrok → tunnel → laptop), never phone→laptop directly. Split
upload/OCR timing (previous entry) showed both stages abnormally slow (154.9s / 74.6s) — telling,
since the OCR leg is purely laptop→OpenAI and never touches the phone's connection at all, so both
being bad pointed at *two* independent problems, not one. Phone-side `speedtest` showed a genuinely
poor 0.75 Mbps upload — fully explains the upload number by itself, given a realistic phone-photo
size. The OCR number stayed slow (69.8s) even after fixing the upload path (below), confirming it's
unrelated to the phone entirely — still unexplained by anything phone-side, most likely the laptop's
own dongle-connection quality to OpenAI, or the OpenAI call itself.
**LAN-mode mechanism:** turned out to already exist — `whatsapp/mobile_link.php`'s
`poagent_wa_link_base_url()` already fell back to a `POAgent/POcounter/.link_base_url` file before
deriving the base URL from the live (ngrok) request host. Setting that file to the laptop's own LAN
IP makes every subsequently-issued mobile link (login, PO screens, DN upload — the *whole* session)
go straight to the laptop, skipping ngrok's relay entirely. Refactored that file-read into shared
`lib/NetworkMode.php` (`poagent_network_mode_get/set_lan/clear()`, plus
`poagent_network_mode_local_ip_candidates()` — parses `ipconfig`, no admin rights needed) so both
`mobile_link.php` and the new tool below use one implementation.
**Real network hiccup found along the way:** first LAN attempt used the laptop's USB-tethered IP to
the mobile dongle (`192.168.42.x`) — phone (on the dongle's own WiFi hotspot, a *different* subnet)
couldn't reach it at all; requests just hung until the phone's own ~60s connection timeout ("server
stopped responding" in Safari). Root cause: this dongle doesn't bridge its USB-tethering mode and
WiFi-hotspot mode onto one routable network — two separate subnets, sharing only the dongle's own
cellular uplink. Fixed by disabling the USB network adapter in Windows (`Disable-NetAdapter` —
needed to be done via the Settings/Control-Panel GUI, not this session's shell, which lacks admin
rights) while leaving the USB cable physically connected (power-only now — that's independent of
Windows' network-adapter state), so the laptop falls back to joining the dongle's WiFi directly,
same subnet as the phone. Confirmed working: **upload dropped to 2.9s** (from 154.9s) — the LAN-mode
theory holds. OCR stayed at 69.8s on the same test, cleanly isolating it as not a phone/LAN issue.
**New tool — `POAgent/tools/network_mode.php`:** browser page (no auth — matches this project's
existing no-hardening-yet stance for dev tools), two parts: (1) the LAN/ngrok switch itself —
current mode as a badge, one-click buttons for auto-detected local IPs, manual IP field, a "back to
ngrok" button; (2) a table of the last 30 deliveries' timing — photo size, upload time (both what
the phone measured and the server's own near-instant processing time), a computed effective upload
Mbps, OCR time, item count, and which network mode was active for that delivery — so this
comparison no longer has to happen by hand, turn by turn, in a chat. Required threading a few more
fields through the pipeline: `dn_upload_photo.php` now stores byte size + its own processing time in
the session; `dn_capture.php`'s JS forwards its own measured upload duration into the stage-2
request; `dn_ocr_process.php` combines all of it plus the active network mode into one
`POAgent/logs/dn_timing_*.log` line per delivery.
**Not done / known limitations:** switching modes only affects links issued *after* the switch —
any link already in WhatsApp keeps its old base URL. The chosen LAN IP can go stale if the network
changes (dongle reconnect, different adapter). LAN mode only works when the phone can actually reach
the laptop's IP (same network, no client isolation) — verified true for this specific dongle only
after disabling its USB-tethering mode.
**Verified:** `php -l` clean on all touched/added files; `poagent_network_mode_get()`/
`local_ip_candidates()` tested directly against the real machine state; `set_lan`/`clear` actions
tested via curl (file written/removed correctly), restored to the real working LAN IP afterward;
full pipeline re-tested end-to-end with the enriched log fields populating correctly and rendering
correctly in the tool's table (computed Mbps included). Test log line removed after, real historical
entries (including the actual 69.8s/154.9s runs from this investigation) left intact.

### Feature — field users vs. backoffice users; OCR review reserved for the office (Sept 13, 2026)
**Why:** explicit request — the likely real-world uploader (a hotel supply manager or similar field
role) can't be trusted to do a careful OCR review the way an office process would; a bad self-review
would defeat the whole point of the Diff Engine/VS. Standard "maker-checker" split: the person who
captures the data isn't the one who signs off on it.
**What:**
- **`lib/UserRoles.php` + `user_roles.json`** — flat `{generator_id: "fu"|"bou"}` config. Seeded per
  explicit test request: `user1`/`user2` = BOU, `user3` = FU, שמרי (`972546997729`) = FU. **Anyone not
  listed defaults to FU** (explicit choice — an unconfigured/new user gets the MORE restricted role,
  never silently inherits BOU powers by omission).
- **New PO status `preocr`** — a photo has been uploaded but OCR hasn't run yet. New badge color.
  `DNStore::findPendingImage()` finds it with no new state file needed: a DN image with no matching
  finalized `<dn_core_name>.json` alongside it in `DNdir/` IS the "pending" marker, same
  filename-glob-as-index convention as everywhere else in this codebase.
- **FU's upload stops right after the photo is saved** — both `dn_import.php` (desktop) and
  `dn_upload_photo.php` (mobile stage 1) branch on role: FU sets the PO to `preocr` and stops there
  (no OCR call at all); BOU is completely unchanged, full pipeline runs immediately exactly as
  before. New shared **`dn_upload_pending.php`** is the plain confirmation screen either path lands
  on ("intentionally no data shown — an FU never sees the OCR draft, only a confirmation the photo
  is saved and the office will take it from here). `dn_capture.php`'s JS skips stage 2 (OCR)
  entirely for FU, based on a new `done: true` flag in stage 1's response.
- **New `dn_process_ocr.php`, BOU-only** (an FU hitting it directly bounces to `po_list.php`,
  verified) — finds the PO's pending photo, runs OCR **for the first time** (it never ran for an FU
  upload), and hands off into the **unchanged** `dn_review.php` → `dn_confirm.php` pipeline. Neither
  of those files needed to change at all — they only ever assumed "whoever is running through this
  screen right now signs off on it," never *when* or *who uploaded the original photo*, so a BOU
  processing a photo an FU uploaded earlier (possibly a different day) just works.
- **`po_list.php`** — a `preocr` row shows a "🔄 עבד OCR" link, BOU-only.
- **`dn_select_po.php`** — already excluded `preocr` from the eligible-POs list for free (its filter
  only allows `open`/`prcv`), so a PO with one pending delivery can't take a second one until the
  first is processed. Comment updated to say so explicitly; no behavior change needed.
- **Bug fix required by this feature, in `DNPipeline.php`:** the existing "no PO progress happened,
  leave status unchanged" fallback would have left a PO stuck in `preocr` forever if the processed
  delivery matched nothing on the PO — `preocr` was never a real fulfillment status to fall back to.
  Now explicitly resolves to `open` in that case instead. Confirmed for real: a test delivery whose
  OCR'd item didn't match the PO's own item correctly ended at `open`, not stuck at `preocr`.
**Verified:** `php -l` clean on all touched/added files. Real end-to-end HTTP tests: (1) FU (user3)
creates a PO, uploads a DN via the desktop path (`source_path`) → PO correctly flips to `preocr`,
redirected to the confirmation screen; (2) same FU hitting `dn_process_ocr.php` directly → bounced
to `po_list.php`, nothing processed; (3) BOU (user1) hits the same URL → real OCR runs, redirected
to `dn_review.php` with real OCR'd data; (4) submitted through `dn_confirm.php` → DN JSON + VS
written, PO correctly resolved `preocr` → `open` (the no-match case above); (5) mobile stage-1
upload (`dn_upload_photo.php`) as FU → `{ok:true, done:true}`, PO flipped to `preocr`, confirmed
separately from the desktop path since it's different code; (6) `po_list.php` shows "🔄 עבד OCR" for
BOU on a `preocr` row and not at all for FU on the same row. All test POs/photos/DN/VS records
deleted afterward (counters left advanced — harmless gaps, same convention as the rest of this
project's testing).
**Known issue — NOT YET DEBUGGED, real user report (Sept 13, 2026):** clicking "🔄 עבד OCR" made the
page appear to stop responding entirely. User's own hypothesis: possibly the wrong user context
being used for the OCR call. **Not confirmed** — the curl-based tests above did complete successfully
end-to-end for this exact action, so it isn't unconditionally broken. Leading alternative hypothesis,
not yet checked against the real failure: `dn_process_ocr.php` is a plain synchronous page with ZERO
loading/progress feedback — unlike `dn_capture.php`, which got the full two-stage AJAX + visible
timing treatment specifically because a silent multi-second-to-70+-second OCR wait reads as "stuck"
(see the LAN-mode entry above). `dn_process_ocr.php` is the one new OCR-triggering page from today
that never got that treatment. Worth checking this first before chasing a user/session theory —
**flagged explicitly by the user to debug seriously tomorrow, not attempted live tonight.**

### Fix — "🔄 עבד OCR" page appearing to hang, resolved (Sept 15, 2026)
**Diagnosis:** the "wrong user" theory from the report above did NOT hold up — a clean re-test
(FU uploads, BOU triggers processing) completed correctly and quickly (5.3s), proving the
role/session logic itself was fine. The actual cause was the alternative hypothesis already written
down yesterday: `dn_process_ocr.php` was a plain synchronous page with zero loading feedback, and
the Apache error log had direct proof this matters — two real
**"Maximum execution time of 120 seconds exceeded in DNOcr.php"** fatal crashes logged from Sept 13
(during the earlier mobile/LAN-mode testing, a bad-connection moment). So depending on conditions,
clicking "🔄 עבד OCR" was either a long silent wait that looked stuck, or in the worst case a hard
PHP fatal crash producing a blank page that never recovers — both read as "stopped responding."
**Fix:** split it the same way `dn_capture.php`'s upload already was. `dn_process_ocr.php` is now a
thin waiting page (role/PO-state checks up front, loads in ~70ms) whose JS immediately calls new
**`dn_process_ocr_run.php`** (the actual OCR call, BOU-gated again independently since it's a
separate reachable endpoint) and shows "⏳ מריץ OCR... בבקשה המתן" while waiting, with a retry button
on failure (safe to repeat — the photo never moves/changes). Also bumped that endpoint's own
`set_time_limit(240)` for extra headroom over the default 120s, given the confirmed real crash — a
mitigation, not a fix for a slow connection itself.
**Verified:** `php -l` clean on both files. Real end-to-end re-test: FU blocked at both the waiting
page (redirected to `po_list.php`) and the run endpoint (403 JSON) independently; BOU's waiting page
now returns in 0.07s instead of blocking on the OCR call; the actual OCR run (now a separate request)
completed in 4.3s with correct JSON, `dn_review.php` rendering correctly afterward. Test PO/photo
records deleted afterward (counters left advanced — harmless gaps, same convention as the rest of
this project's testing).

### Fix — po_view.php had no idea a "preocr" pending photo existed at all (Sept 15, 2026)
**Symptom (real user report, שמרי/FU):** after an FU uploads a DN (PO correctly flips to `preocr`),
opening that PO from mobile ("צפייה") showed "טרם התקבלו תעודות משלוח עבור הזמנה זו" (no delivery
received yet) and still offered the normal "📷 העלה תעודת משלוח" upload button — as if nothing had
been uploaded at all, when in fact a photo was sitting in `DNdir/` waiting on a BOU.
**Root cause:** `po_view.php` only ever asked `DNStore::listForPo()`, which finds FINALIZED DN
records (`<dn_core_name>.json`) — an FU's pending photo has no JSON yet (that's the entire point of
`DNStore::findPendingImage()`, added with the FU/BOU feature above), so it was structurally
invisible to this screen. Nothing had wired the two together.
**What the user actually asked for:** a `preocr` PO should show the pending photo, and should offer
either processing it or deleting-and-replacing it — never a second upload on top of an unprocessed
one.
**Fix:**
- `po_view.php` now also calls `DNStore::findPendingImage()` and renders an extra delivery-row block
  for it (photo + zoom panel, a `preocr` badge, "טרם עובדה") whenever one exists — in addition to any
  already-finalized deliveries, not just when there are none (a PO already `prcv` from a finalized
  delivery can still pick up a new pending one). The normal upload button is now gated on
  `$pending === null` too, so it disappears the moment a delivery is pending, matching
  `dn_select_po.php`'s existing exclusion (spec consistency across both entry points).
- For BOU, the pending block also shows a direct "🔄 עבד OCR עכשיו" shortcut straight into
  `dn_process_ocr.php`, so processing doesn't require a detour through `po_list.php`.
- New **`dn_delete_pending.php`** (available to both FU and BOU — deleting an unprocessed photo
  touches no OCR'd/finalized data, so it doesn't need the office-only gate) — removes the pending
  image and reverts the PO's status. Getting the revert target right needed care: a blind reset to
  `open` would have silently erased a PRIOR finalized delivery's progress if this was a *second*
  pending delivery on an already-`prcv` PO. Factored the shared computation out of
  `DNPipeline::finalizeDelivery()` into new **`DiffEngine::statusFromHistory()`** (status implied
  purely by a PO's finalized VS history, ignoring the transient `preocr` wrapper) so both call sites
  — the normal finalize path and this delete path — use the exact same logic. `DNPipeline.php` itself
  now just calls it too, replacing its own inline copy (one implementation, not two).
**Verified:** `php -l` clean on all 4 touched/added files. Real end-to-end tests: (1) pending photo
correctly renders (`src="DNdir/..."` pointed at the real saved file) for both FU and BOU, with "🔄 עבד
OCR עכשיו" shown only for BOU and the old "no DN yet" prompt/upload-button gone for both; (2) delete
→ photo removed from `DNdir/`, PO correctly reverted to `open` (nothing had ever been received),
`po_view.php` back to the normal "no DN yet" prompt, and `dn_select_po.php` listing it as eligible
again; (3) **the important case** — a PO already `prcv` from a real finalized delivery (qty 1 of 2
received) picks up a second pending delivery (→ `preocr`), deleting THAT correctly reverted to
`prcv`, not `open` — delivery #1's progress was not lost. All test POs/photos/DN/VS records deleted
afterward (counters left advanced — harmless gaps, same convention as the rest of this project's
testing).

### Fix — "🔄 עבד OCR עכשיו" bounced to po_list.php on a real PO with a genuinely pending photo (Sept 16, 2026)
**Symptom (real user report, PO00039):** `po_view.php` correctly showed a pending, unprocessed DN
photo (per `DNStore::findPendingImage()`) with the usual BOU actions — but clicking "🔄 עבד OCR עכשיו"
just bounced straight to `po_list.php`, doing nothing.
**Root cause — two different opinions about the same thing:** `po_view.php` (and
`DNStore::findPendingImage()`, the real source of truth) decide "is there a pending delivery" purely
from whether an image exists in `DNdir/` with no matching finalized JSON. But `dn_process_ocr.php`,
`dn_process_ocr_run.php`, and `po_list.php`'s "🔄 עבד OCR" link all instead required the PO's status
field to literally equal `'preocr'`. PO00039's actual status had drifted to `open` while its photo
was still genuinely unprocessed — confirmed directly on disk: the PO's `_open.json` predates the
still-present, still-unmatched photo file. Only one code path ever sets `preocr`
(`dn_import.php`/`dn_upload_photo.php`'s FU branch) — an incomplete/abandoned BOU-originated upload
(imported, OCR'd, never confirmed) leaves an identical-looking orphaned photo on disk without ever
touching status at all, since BOU's own flow doesn't set `preocr` in the first place. Two different
correctness criteria for the same real-world situation, and the stricter one (three places) silently
lost to the looser one (`po_view.php`) — the UI promised an action the gate then refused.
**Fix:** all three gates now use the exact same criterion as `po_view.php` — a pending photo's
existence, not the status string. This isn't just a bugfix but a real robustness improvement: any
orphaned pending photo (FU-originated or an abandoned BOU upload) is now recoverable by a BOU
regardless of how the status field ended up out of sync, instead of getting permanently stuck
invisible to the one mechanism meant to process it.
**Verified:** `php -l` clean on all 3 touched files. Confirmed directly against the real PO00039 (not
a throwaway test PO — deliberately stopped at loading the waiting page, GET-only/no side effects by
design, without triggering the actual OCR run, so as not to interfere with the user's own live
session) — now returns the waiting page (200) instead of bouncing (302 to `po_list.php`).

### Change — supplier name = catalog file name; real Priority price lists supported (Oct 29, 2026)
**Request:** stop using the `supplier_<ID>.xlsx` convention. The whole file name is the supplier
name, and that name is what POAgent shows everywhere (screens, PO records, reports). Example:
`פנזה שש שיווק בע״מ.xlsx` → supplier `פנזה שש שיווק בע״מ`.
**What changed (only `lib/SupplierStore.php`; no caller changed, since everything already went
through it):**
- **Name from file:** every `*.xlsx` in `SuppliersDB/` is a supplier; name = file name without
  `.xlsx`. A leading `מחירון ` is dropped, because the real Priority export (`מחירונים לפי ספק.zip`,
  94 files) names them `מחירון <supplier>.xlsx`. Legacy `supplier_<ID>.xlsx` still maps to `<ID>`, so
  Osem/Dansell/Tnuva and existing POs keep resolving. Skipped: Excel lock files (`~$…`) and
  `POAGENT_SUPPLIER_IGNORE` = `דוח ספקים` (summary report) and `ללא ספק מועדף` (4,253 items with no
  supplier).
- **Columns by header, not position.** The Priority export's columns are `ברקוד | שם מוצר | ספק
  מועדף | מספר ספק מועדף | מחיר מחירון`. The old reader took price from column C, which here is the
  supplier's *name*, so every price would have been 0. Now barcode/name/price are located by
  header text (`ברקוד`/`Barcode`, `שם מוצר`/`שם פריט`/`ItemName`, `מחיר מחירון`/`מחיר`/`Price`, with
  `מחיר מחירון` preferred), falling back to A/B/C.
- **Safety:** `exists()` / `pathFor()` accept only names that came from the actual file listing, so
  a posted `supplier_id` can't become an arbitrary path (it used to be concatenated into one).
- PO filenames are unchanged in shape: `poagent_sanitize_segment()` strips non-ASCII, so a Hebrew
  supplier becomes the segment `x` (or e.g. `.1997` for `ט. א שיווק חשמל 1997 בע״מ`). The real name
  is stored in the PO JSON's `supplier_id`, which is what every screen displays.
**Verified:** against all 94 real price lists + the 3 demo files: 97 suppliers, names correct (no
`מחירון` left), ignored files skipped, all 4,263 items load, prices from `מחיר מחירון` (e.g.
דליטקס בע״מ 277.12), legacy Osem prices unchanged, `../…` / prefixed / unknown names rejected. Live
HTTP with one real file copied in temporarily: supplier dropdown shows `פנזה שש שיווק בע״מ`, items
page and order-confirm page render under that name (stopped before `po_create.php`, so no PO was
written); test file removed afterwards.
**Note for the user:** 1,640 of the 4,263 items have price 0 in the Priority export, so orders
for them show ₪0.00 until the price lists are filled in.

### Change — pure supplier names; SuppliersDB gitignored (Oct 29, 2026, same day)
**Request:** (1) `SuppliersDB/` under gitignore; (2) the catalog files named with the pure supplier
name, without `מחירון` and without `בע"מ`; (3) the system working with that convention.
**What changed:**
- **Files renamed once** (all 94 real price lists in `SuppliersDB/`): leading `מחירון ` and the word
  בע״מ (also spelled `בע"מ` / `בעמ`, e.g. `קרביץ (1974) בעמ`) removed as a whole word, spacing
  tidied, original dash spacing kept. E.g. `מחירון פנזה שש שיווק בע״מ.xlsx` → `פנזה שש שיווק.xlsx`,
  `מחירון רדיוס - אגודה שיתופית חקלאית בע״מ.xlsx` → `רדיוס - אגודה שיתופית חקלאית.xlsx`. Dry run
  first: 0 name collisions. New Priority exports must be renamed the same way before being dropped in.
- **`SupplierStore`** simplified to the convention: name = file name without `.xlsx`, nothing
  stripped (the `מחירון` / `supplier_` special cases from the entry above are gone). Only files
  directly in `SuppliersDB/` count; sub-folders (the user's `Temp/`, which now holds the old demo
  files, `דוח ספקים.xlsx` and `מחירון ללא ספק מועדף.xlsx`) are ignored. `POAGENT_SUPPLIER_IGNORE` kept
  as a safety net if those are ever dropped in next to the catalogs. Column-by-header reading,
  file-listing-only `exists()`, and everything else unchanged.
- **Gitignore:** `POAgent/SuppliersDB/.gitignore` (`*` / `!.gitignore`, same pattern as `POdir/` /
  `DNdir/`): real supplier data stays local. The 3 demo catalogs (`supplier_Osem/Dansell/Tnuva`)
  were untracked (`git rm --cached`, staged, not committed). Existing POs for those demo suppliers
  still display fine (the name comes from the PO JSON), but new orders can't be placed with them.
  `tools/seed_demo_suppliers.php` still writes `supplier_<ID>.xlsx`; those would now show up as
  suppliers literally named `supplier_Osem` etc.
**Verified:** 94 suppliers, none containing `מחירון`/`בע״מ`, all 4,239 items load, prices from
`מחיר מחירון` (קרביץ (1974) 475, דליטקס 277.12); `Osem`, the old prefixed name, a `Temp/…` path and
`../…` all rejected. Live HTTP: dropdown lists the 94 names, items page and order-confirm page render
for `קרביץ (1974)` with the correct total (2 × 475 = 950.00); stopped before `po_create.php`.
`git check-ignore` confirms both top-level and `Temp/` files are ignored.

## 10. Priority connection (started Nov 2, 2026)

**Goal:** a POAgent PO is also created in Priority. Built **step by step** by explicit request, so
each step can be debugged before the next. Step 1 (instruction files for Claude in Chrome) was
dropped after its first try; **step 2 (Playwright, Nov 3, 2026) is the current mechanism** — see
below. Later: create automatically when the PO is approved and move the Priority status from טיוטא
to נשלחה. Step 3 (Nov 4–5, 2026): goods receipt per delivery note.

### Step 2 — Playwright, manual button "צור הזמנת רכש בפריוריטי" (Nov 3, 2026) — CURRENT
**Debugging period:** sending is a manual button per PO, desktop only.

**How it works:**
- `priority_create.php?core_name=…` (linked from `po_view.php`, `po_success.php` and the new
  "פריוריטי" column of `po_list.php`): shows the PO, the prerequisites, and the button. POST runs
  `PriorityTasks::createPo()` synchronously (~2 s per line, ~20–40 s per order).
- `lib/PriorityTasks.php` (rewritten): `buildOrder()` → `PriorityOutbox/<core>_<time>_input.json`,
  then `proc_open` of `node C:\RetailAgents\Priority\create-po.js <order> --result … --shot …`
  (cwd `C:\RetailAgents\Priority`, 240 s timeout, one run at a time via `PriorityOutbox/.run.lock`).
  Every run leaves `_input.json`, `_result.json`, `_shot.png`, `_log.txt` in `PriorityOutbox/`
  (gitignored) for debugging; the page also shows the screenshot + log on failure.
- `create-po.js` (RetailAgents repo) attaches over CDP to the user's Chrome on port 9223 (was 9222 until Dec 3, 2026 — moved because the Comax Chrome, start_comax.bat, holds 9222)
  (`start-chrome-priority.bat`, profile `C:\RetailAgents\ChromeProfile`, gitignored). **The user logs
  into Priority by hand — the script never types credentials.**
- **Data mapping:** the price list's `ברקוד` column **is Priority's מק"ט**; the Priority supplier
  number comes from `מספר ספק מועדף` (`SupplierStore::getPrioritySupplierNumber()`); the supplier name
  shown by Priority is checked against POAgent's (ignoring בע"מ / quotes).
- **Result in the PO JSON** (`POStore::setPriorityInfo()`), key `priority`: `po_number` (PO26…, which
  is NOT the POAgent PO#####), `complete`, `status`, supplier, `total_before_vat`,
  `price_differences`, `skipped_lines`, `error`, `run`, `earlier_attempts`, and `manual` (see below).
  **A PO with a `po_number` is never sent again** (retry only for a partial one, which opens a new
  Priority order — the partial one stays and must be handled by hand).

**What the script does in Priority** (learned from the user's benchmark, PO26000070):
- From any screen: closes screens with the X (answering "סגירת מסך": אישור, or ביטול when already on
  the PO screen), leaves a full-screen order view with "חזרה לרשימה", recognizes the home screen
  (greeting, no X), opens הזמנות רכש (PORDERS link / tile / top menu רכש), clicks חדש, and checks the
  new order is empty — **it never types into an existing order.**
- Header: מס' ספק + Enter → Priority fills שם ספק, תאריך, the order number and טיוטא.
- Lines: click the row's מק"ט cell, מק"ט + Enter, Enter to כמות, quantity + Enter, delivery date as 6
  digits (ddmmyy) + Enter. **Down Arrow** moves to the next row: leaving a row is what saves it, and
  it scrolls the grid (clicking a row below the visible ~10 rows hits the scroll bar).
- **Prices are never typed** (a changed line price changes the item's price everywhere): Priority
  fills them; differences from POAgent are reported (yellow table), nothing is changed.
- Finish: Down Arrow off the last row, wait for the total to match and "כל השינויים נשמרו".
- Popups: answered with אישור automatically — "כבר התחברת למערכת כמשתמש" (same user logged in
  elsewhere) and "פריט זה אינו רשום לספק" (user's decision: preferred items are registered to the
  supplier). **"…לא קיים בעמודה 'מק"ט'"** (מק"ט not in Priority): the line is skipped (אישור, cell
  cleared, next line goes into the same row) and reported — user's choice, option B: skip and go
  on rather than stop the whole order. Any other popup stops the run, with a screenshot.
- Errors with instructions on the page: CHROME_NOT_RUNNING, PRIORITY_NOT_OPEN,
  PRIORITY_NOT_LOGGED_IN, PRIORITY_MANY_TABS, BUSY, ALREADY_CREATED, NO_DELIVERY_DATE,
  NO_SUPPLIER_NUMBER, TIMEOUT, STOPPED (stopped mid-way — partial order recorded).

**Delivery date (תאריך אספקה)** — Priority requires one per line, so POAgent now asks for it:
required date field on `po_confirm.php` (today … +1 year, `poagent_valid_delivery_date()`), stored as
`delivery_date` (Y-m-d) by `POStore::createPO()`, shown in the PO details. POs without one (WhatsApp
flow — it doesn't ask yet — and older POs) get a date field on the Priority page before the run.

**Priority states** (`poagent_priority_state()` in `ui_common.php`) and the `po_list.php` column:
🟢 `sent` (PO26… number; also "הושלמה ידנית"), 🟠 `missing` ("PO26… · חסרים N" — lines skipped),
🔴 `partial` ("חלקית PO26…"), 🟠 `pending` ("לא נשלחה" → link to send it), or "—" (not tracked).
Above the table: "X הזמנות ממתינות לשליחה לפריוריטי" (+ partial / missing counts) and a
"הצג רק ממתינות" filter — the queue is sent one by one (no "send all", by request). Only POs from
the cutoff `POAGENT_PRIORITY_CUTOFF` = 2026-11-03 are tracked; older ones show "—" and wait for the
cleanup before commercial operation (they can still be sent by hand from the PO page).

**"סמן כהושלמה ידנית בפריוריטי"** (partial / missing orders): records `priority.manual` = who, when,
an optional note of what was changed in Priority; the order counts as sent. **Implication:** from
then on the Priority order may differ from the POAgent PO, so (a) a VS gap may exist only in POAgent,
not in Priority, and (b) future automation (status נשלחה, goods reception) must go by the Priority
order, not POAgent's copy. Not used by the VS yet — the flag is there for it.

**Also in this step:** `po_items.php` — the item search list now also opens on a click in the search
box (after picking an item the box kept the focus, so it reopened only after clicking elsewhere,
e.g. the qty "1").

**Tested against the real Priority** (company א.י.א.ק מלונאות, user miryam): orders PO00053–PO00057 →
PO26000072–PO26000076, 2–15 lines, starting from the home screen, an order's lines screen, a "סגירת
מסך" popup, and a full-screen order view. PO26000070/71 are the benchmark/test orders. Each failure
along the way (titles, popups, home screen, overlay, grid scrolling) was fixed and re-tested with
`create-po.js --navigate-only` (types nothing). **Not yet seen for real:** the skip of a missing מק"ט
(written before the popup could be observed), the logged-out screen, the "כבר התחברת" and "אינו
רשום לספק" popups.

### Step 3 — goods receipt, manual button "קבלת סחורה מספק בפריוריטי" (Nov 4–5, 2026) — CURRENT
**Debugging period:** a manual button per delivery note, desktop only, after the DN's OCR review and
variance report. The receipt is left as **טיוטא** — the user checks it and makes it **סופית** in
Priority (that updates stock).

**How it works:**
- `poagent_render_priority_receive_link($po, $dn)` (under each delivery's VS in `po_view.php` and
  `dn_result.php`) → `priority_receive.php?dn=<dn_core_name>`: the DN lines, the supplier DN number
  and date (prefilled from the OCR, editable; date within the last year and **not in the future** —
  Priority asks about a future date and creates the receipt anyway), the prerequisites, the button.
- `PriorityTasks::receiveGoods()` → `buildReceipt()` (needs the PO complete in Priority: its
  `priority.po_number` + `supplier_number`; lines = the reviewed DN items: barcode = מק"ט, qty,
  unit_price) → `receive-goods.js`. `createPo()` and `receiveGoods()` share one runner
  (`runScript()`, `<core>_<time>_input.json/_result.json/_shot.png/_log.txt`) and the run lock.
- **Result in the DN JSON** (`DNStore::setPriorityInfo()`), key `priority`: `gr_number` (GR26…),
  `complete`, `status`, `po_number`, `dn_number`, `date`, `total_before_vat`, `lines` (per line:
  `action` approved / changed / not_delivered / extra, open, qty, prices, `priceChanged`,
  `overReceived`), `skipped_lines`, `error`, `earlier_attempts`, `manual`. Recorded as soon as
  Priority gives a GR number (the date alone creates the receipt), so a stopped run is known.
- States (`poagent_priority_receipt_state()`): sent / missing / partial / pending / no_po (the PO is
  not fully in Priority yet). History (`po_list.php`): "📥 N לקבלה" badge, count above the table,
  included in "הצג רק ממתינות". "סמן כהושלמה ידנית בפריוריטי" exists for receipts too (a retry would
  create a second receipt, and Priority refuses the same supplier DN number twice).
- Order page: "📷 העלה תעודת משלוח נוספת" for an open / partly received PO (before, the upload
  button showed only while a PO had no DN at all).

**What the script does in Priority** (learned from the user's walkthrough, GR26000708 / PO26000080):
- קבלות סחורה מספק (`DOCUMENTS_P`) → empty new receipt (חדש if needed; never types into an existing
  one). Header: תאריך as 6 digits + Enter → Priority creates the receipt (GR26…, טיוטא); מס. ספק
  (the PO's Priority supplier number) + Enter → שם ספק, checked; תעודת הספק = the DN number.
- Tab "הזמנות רכש לתעודה": the cursor is in the first row; PO26… + Enter fills its date/supplier.
- Tab "קבלות סחורה מספק - פירוט": Priority pulls the order's open lines with כמות 0 and the open
  quantity in יתרה לקבלה. Per line (the user's rules): DN qty = open → ✔ אישור (Priority fills
  כמות when the line is saved), a different price is typed first; other qty → כמות typed (Enter
  jumps to מחיר ליחידה), price if different, no אישור — the order stays open for the rest; not on
  the DN → left at 0; DN products not on the order → new lines (מק"ט, כמות, מחיר).
- Popups: "הזמנת רכש … נמצאת בסטטוס טיוטא" → stop, PO_NOT_SENT (the order must be נשלחה first —
  POAgent creates orders as טיוטא for now); "מספר זה כבר רשום לתעודה GR…" → ביטול, stop,
  DN_NUMBER_USED; "כמות הקבלה גדולה מיתרת האספקה…" → אישור, reported (user's choice: accept, it can
  be fixed in Priority while טיוטא); "הינך מוסיף לתעודה שורה שלא נלקחה מהזמנה" → אישור (extra lines
  only).
- Finish: the total before discount must match; when Priority doesn't refresh the totals area (seen
  after an extra line) the lines' סה"כ מחיר on screen are added up instead.

**Lessons from testing (fixed in `priority-common.js`, used by both scripts):** the screen can open
already as an empty new record and still be loading (wait, then verify every header field before
Enter); End in a header field jumps to the last field (fields are cleared by selecting their text);
a click can be swallowed by an open list (שם ספק, סטטוס) or by a cell being edited (retried; on a
receipt line the מק"ט cell is clicked first — the כמות cell entered by Down Arrow shows empty and
blocks clicks on the line); "כל השינויים נשמרו" shows only briefly (saved = no "שומר שינויים…");
the receipts tab bar names are exact ("קבלות סחורה מספק - פירוט") and the lines have a second tab bar
below; on a 1280-point-wide (150% scaled) screen the receipt grid's יתרה לקבלה / אישור columns aren't
rendered at all, so the receipt run lays the page out 1700 wide (CDP device metrics) and restores it.

**Tested against the real Priority:** changed quantity (GR26000730), exact quantity in a second DN
closing the PO (GR26000733), not delivered, several lines, an extra product (GR26000738), changed
price; duplicate supplier DN number. Draft receipts from failed attempts were cancelled (מבוטלת) in
Priority — they can't always be deleted. Not done from the phone: the receipt button is desktop only.

### Step 1 — instruction file per PO (Nov 2, 2026) — SUPERSEDED by step 2
Dropped: the user stopped the first Claude-in-Chrome run (the instructions didn't match how a PO is
opened in Priority). `buildCreatePo()`/`writeCreatePo()`, `priority_task.php` and the 🤖 links were
removed in step 2; kept below as history.
- **`lib/PriorityTasks.php`** (new): `writeCreatePo($po)` writes
  `PriorityOutbox/<core_name>_create_po.md`, built by `buildCreatePo()`: the PO's data (POAgent
  number, supplier name, **Priority supplier number**, order date, reference `POAgent PO#####`, items
  with barcode/name/qty/POAgent price, total), the steps in Priority, the safety rules and an exact
  report-back format. Temp + rename write, like everything else.
- **Safety rules in the file:** draft (טיוטא) only, never change status; **never change a price**
  (the office's Priority notes say changing a price on an order line changes the item's price
  everywhere); change nothing but the new order; never log in or type credentials (stop and ask the
  user); one order only; stop on anything unexpected, with a screenshot. Duplicate check first:
  search Priority for the PO number before creating. Items found **by barcode only**, never picked
  by name; unfound items are left out and reported. Read-back comparison at the end. The report asks
  for "what the screens actually looked like", to correct the instructions from real runs (this
  replaces a separate discovery session for now).
- **`SupplierStore::getPrioritySupplierNumber()`** (new): reads the `מספר ספק מועדף` column of the
  supplier's catalog (the Priority export has it on every row), e.g. פנזה שש שיווק → 5516396884.
  Null if missing; the file then says to search the supplier by name and stop unless there's exactly
  one match.
- **`po_create.php`**: writes the file right after `POStore::createPO()`, in a try/catch: a failure is
  only logged and never blocks or undoes the PO.
- **`priority_task.php`** (new): shows a PO's instruction file as plain UTF-8 text (generates it on
  demand if missing, e.g. for POs created before this step). Same core_name whitelist as `po_view.php`.
- **Links** "🤖 הוראות ל-Priority (Claude בכרום)" on `po_success.php` and `po_view.php` (desktop
  sessions only; phone users don't drive Priority). They open in a new tab.
- **`PriorityOutbox/`**: gitignored (`*` / `!.gitignore`), like `POdir/`.
- **How to use:** create the PO in POAgent → click the 🤖 link → in that Chrome tab, open Claude in
  Chrome and say "follow the instructions on this page" (Priority must already be open and logged
  in) → Claude reports back in the chat in the given format → bring that report back here to fix
  the instructions.
**Not done yet (next steps):** no record of the result inside POAgent (the Priority order number
lives only in the Claude chat for now); no item mapping (items are searched by barcode in Priority,
which may not be how Priority identifies them); goods receipt and send-PO not started.
**Verified:** `php -l` clean on all touched/added files. The file generated for the real PO00052
(אחים כהן ד.א. יבוא ושווק מזון, supplier no. 512404104, 3 lines, 415.20 ₪) through `priority_task.php`
(200, text/plain UTF-8); unknown/`../` core_name → 404; `git status` shows only
`PriorityOutbox/.gitignore`. Not yet run against Priority itself.

### Fix — PO core_names with punctuation were unopenable (Nov 2, 2026)
After the switch to Hebrew supplier names, `poagent_sanitize_segment()` (strip non-ASCII, `_`,
spaces) left punctuation behind: `א.עקנין` → `..`, `טומהוק (י.ד) מזון` → `(.)`. Every page checks
core_names against `/^[A-Za-z0-9_-]+$/`, so such a PO couldn't be opened, take a DN or get a VS.
It happened for real: PO00052 (`user1_.._291026-222413_PO00052`). Fix: the sanitizer now keeps only
`[A-Za-z0-9-]` (Hebrew suppliers → `x`, `ט. א שיווק חשמל 1997` → `1997`). PO00052 was repaired:
file renamed to `user1_x_291026-222413_PO00052_open.json` and its `core_name` field updated (no
DN/VS existed for it). Verified it opens in `po_view.php`; 0 unsafe names left in `POdir/`.

## 11. WhatsApp ordering benchmark (started Nov 11, 2026)

Spec: `POAgent — אפיון בנצ'מרק הזמנת רכש בוואטסאפ (3 שיטות).md` — three ways to create a PO inside
WhatsApp (A chat search + reorder, B WhatsApp Flows, C WhatsApp catalog & cart), built side by side
on the same number and data, to demo and measure against each other.

**Who gets which method:** not chosen on the phone. `users.php` has a "וואטסאפ" column per phone:
קישור לאתר (default — the login link, as before) / שיטה A / B / C, saved in `user_access.json`
(`wa_mode`). Changing it closes that phone's open WhatsApp conversation, so the next message (even
"היי") starts in the new method — e.g. switch צור's phone between demos. Field users stay on the link.
In every method: `אתר` sends the login link, `תרחיש S1` tags the demo scenario in the measurements.
While a method waits for typed input (a search, a quantity), a bare 6-digit message is input, not a
desktop login code; `כניסה 123456` (what the QR code types) always is.

### Phase 0 — testing without WhatsApp
- `WaClient::$captured`: set to `[]` and every message is recorded instead of sent (null = real).
- The storage constants (POdir, POcounter, wa_sessions, user_access.json, logs, apps.json for the
  router) can be defined before the libraries load — `if (!defined(...))`.
- `tests/wa_harness.php` + `tests/wa_tests.php` (`php POAgent/tests/wa_tests.php`): Meta-shaped
  webhook payloads through `WaRouter::handle()`, from test number 972500000901 (allowed only in the
  harness's copy of apps.json); everything written goes to a temp folder that's deleted; the PO
  counter there starts at 90000. Checks every reply against WhatsApp's limits. Exit code 1 on failure.

### Phase 1 — shared infrastructure
- **Webhook signature** (`whatsapp_app/lib/WaSignature.php`, `webhook.php`): `X-Hub-Signature-256`
  checked against `app_secret` in `whatsapp_app/config.json` (a string, or a list if the numbers sit in
  more than one Meta app). Wrong / missing signature → 403. **No `app_secret` yet → let through and
  logged as `unverified_no_app_secret`** in `whatsapp_app/logs/webhook_*.log` — add it before the
  methods create real POs.
- **`lib/CatalogIndex.php`**: all price lists in `cache/catalog_index.json` (gitignored), re-read per
  supplier when its file's size/mtime changes (94 suppliers, 4,148 items: 3.5 s to build, then
  instant; `tools/build_catalog_index.php [--all]`). `searchSuppliers()`, `searchItems()`, `item()`:
  normalized Hebrew (quotes, geresh, dots, dashes, final letters), every word must appear, rank exact
  > start of name > word starts > anywhere; a full barcode matches directly. < 1 ms per search.
- **`POStore`**: `lastPoFor()`, `recentSuppliersFor()`; `createPO()` takes `$extra` (→ `source`).
- **`whatsapp/bench_common.php`**: `poagent_bench_handle()` (dispatch by method; a method not built yet
  says so), `poagent_wa_commit_cart()` (the one PO path: names/prices from the price list by barcode,
  unknown barcodes skipped and reported, delivery date default = next business day, Saturday → Sunday,
  `source` = `wa_a/b/c`), the measurement log `whatsapp/logs/bench_*.log`.
- **`bot.php`**: phones with a method go to `poagent_bench_handle()`; `order` messages accepted; the
  idle sweep (session_sweeper.php) gives benchmark conversations 10 min to the reminder + 5 to close
  and logs a closed one as `abandoned`.
- **`tools/bench_report.php`**: every attempt + averages per method × scenario (local only).
- Correction to an early worry: `WaRouter` already passes the whole message as `raw_message`, so Flow
  replies (`nfm_reply`) and catalog orders reach the bot; only `order` had to be allowed.

**Verified:** `tests/wa_tests.php` 51/51 (today's behaviour unchanged, signature, search, PO path,
method switching, log, idle close); no real data touched (counter, sessions, access file, logs);
`users.php` and `bench_report.php` render; webhook answers 200 (unverified) through Apache.
**Then:** the App Secret was added (Nov 11) — forged / unsigned webhook requests now get 403; a real
message from the phone was verified and answered.

### Phase 2 — method A: chat search + "order again" (Nov 11, 2026)
`whatsapp/bench_a_chat.php` (new; `po_flow.php` left as it was). States `a_supplier` → `a_start`
(previous PO: [הזמן שוב] / [הזמנה חדשה]) → `a_build` (type a name or barcode → list of up to 10 to
tap; one result → straight to quantity; `3*2` = result 3 × 2) → `a_qty` ([1][2][5] or typed, up to
9999) → `a_cart` / `a_line` ([שנה כמות] replaces, 0 removes; [הסר]) → `a_confirm` (summary as text +
[אשר][ערוך][בטל]; a typed date such as `161126` changes the delivery date) → PO via
`poagent_wa_commit_cart()` (source `wa_a`). `ביטול`/`תפריט` with something chosen asks first
(`a_cancel`). After a PO or a cancel the conversation is parked (`idle`: only the scenario kept, 12 h,
the idle sweep skips it); the next message — whatever it says — opens a new order with "which
supplier?" (recent suppliers as a list). Row ids `sup:<i>` / `item:<barcode>` / `cart:<barcode>`.
- **Found by the tests:** treating the first message as a supplier search made "היי" pick a supplier
  whose name contains "הייב" — dropped. `POStore::listPOs()` now breaks a same-second tie by PO number
  (two POs in one second made "last PO" random).
- In every `a_*` state a bare 6-digit message is input (a barcode, a date), not a desktop login code.

**Verified:** `tests/wa_tests.php` 85/85 — supplier search 0 / 1 / many (41 → first 10), a name longer
than 24, barcode → quantity, `2*3`, cart edit and remove, delivery date change, PO contents and
source, the measurement line (scenario, edits, searches, zero results), order again, cancel and
continue, cancel with nothing chosen, quantity 0, empty cart; all 46 replies within WhatsApp's
limits; no real data touched. **Not yet tried on a real phone.**

**After the first phone test (Nov 11):** works. Two changes asked for: finishing is always a button,
never a word to type — `[סיום והזמנה] [הצג עגלה]` on the product prompt once the cart has something
and after each add. Quantities are typed only — the [1][2][5] buttons are gone. The cart: its lines
as a list (11+: numbered text), then a separate message with the [סיום והזמנה] button — a list
message can carry no other button, and a "finish" row inside the list was hidden behind opening it.
Tests 88/88.

### Method C — set aside (Nov 11, 2026)
Looked into WhatsApp's catalog + cart before building: up to 99 units per item, 30 products per
message, every product must be uploaded to Meta's catalog (prices synced there, an image required,
Meta's review and commerce policy), the cart lives on one device, no edit after sending. Built for
retail, not purchase orders. Decision: build B first; C at the end only as a small demo to see it.

### Phase 4 — method B: a WhatsApp Flow (Nov 11, 2026)
- **`whatsapp/bench_b_flow.php`**: a message from a method-B phone → a Flow message ("פתח הזמנה",
  `flow_action` data_exchange, `mode` from config). A message while one is open → the same form again.
  Screens (`whatsapp/flows/po_order.flow.json`, Flow JSON 7.3, data API 3.0):
  `SUPPLIER` (dropdown of all suppliers, recent first; "start from my previous order") →
  `PRODUCTS` (cart summary; search box; dropdown of results — or of the cart's lines; quantity;
  "חפש / הוסף" sets a line, 0 removes; "לסיכום ואישור"; refreshed on BACK) → `CONFIRM` (summary,
  DatePicker, "שלח הזמנה" = complete). **Meta allows forward routes only**, so the spec's separate CART
  screen became part of PRODUCTS. No 99-unit limit.
- The cart is kept in the session; the PO is made from it when the completion (nfm_reply) arrives —
  never from what the form sent. A second completion of the same order, or an old form's button, does
  nothing (the token carries the order's ref).
- **flow_token**: `b.` + base64url({phone, ref, exp 48 h}) + HMAC with mobile_link.php's secret.
- **`whatsapp_app/flow_endpoint.php`** (public — added to the site .htaccess): Meta's signature (else
  432), decrypt (else 421), ping → active, error notifications acknowledged, else
  `poagent_bench_b_endpoint()`; a refused token → 427. Logs `whatsapp_app/logs/flow_*.log` (action,
  screen, ms). **Apache turns a bare `http_response_code(432)` into 500** — sent with a reason phrase
  (`wa_flow_status()`) it passes.
- **`whatsapp_app/lib/FlowCrypto.php`**: RSA-OAEP SHA-256 through phpseclib 3 (already in vendor/ via
  google/apiclient — not a direct composer requirement), AES-128-GCM, IV flipped in the reply. Keys in
  `whatsapp_app/keys/` (gitignored). `WaClient::flow()` sends the message.
- **`tools/flow_setup.php`** `keys | status | register | ping`.
- Config (`whatsapp_app/config.json`): `flow_id_po_order`, `flow_mode` (draft / published).

**Verified:** tests 119/119 (encryption round trip like Meta's, a wrong key refused, every screen and
action, quantity 120, replace / remove, zero results, BACK, CONFIRM, the PO from the completion, no
duplicate, old token refused, the Flow JSON against Meta's limits and routing rules); the real
endpoint answers ping through Apache (~0.3 s) and through ngrok (~1.1 s); unsigned → 432, undecryptable
→ 421. **Not yet:** public key registered at Meta, the Flow created in WhatsApp Manager, a phone test.

**Setup at Meta (Nov 11):** public key registered (`flow_setup.php register`, status VALID). Flow
"POAgent purchase order" created in WhatsApp Manager (Account tools → Flows → Create flow → With
Endpoint, template JSON replaced by ours: 0 errors), endpoint URI set, Meta app connected, health check
passed (seen in flow_*.log: ping answered in 320 ms). Flow id 1567680725138201 in config.json
(`flow_mode` draft — not published).
**First phone test: Meta refused to send the Flow message** — `(#139000) Blocked by Integrity:
Integrity requirements not met` (send_*.log). Not our code: Flows need the business to meet Meta's
integrity requirements — most likely business verification (WhatsApp Manager showed "Verify your
business" and the unverified 250 business-initiated limit) and a complete business profile. Method A
(plain messages) is unaffected. The bot now answers a refused Flow with a short text instead of
silence (and leaves no order open). Tests 120/120.

### Delivery notes from WhatsApp, several pages (Nov 12, 2026)
Asked for: on the same number, as simple as possible, photo from WhatsApp or the gallery, a DN may have
several pages, a "סיום" button. Method B waits for Meta's business verification, so this is on method A.
- **First question** (method A, nothing in progress): "מה תרצו לעשות?" [📦 הזמנה חדשה] [📄 תעודת משלוח]
  (`a_menu`, parked). The order's clock (measurement) starts at [הזמנה חדשה].
- **`whatsapp/dn_chat.php`**: `d_po` — the open POs (open / prcv) to tap, the phone's own first, then
  everyone's (as dn_select_po.php); more than 10: type a PO number or part of the supplier. `d_pages` —
  a photo per page (image, or a JPEG/PNG document; a PDF is refused with a message), after each
  "✓ עמוד N התקבל" [✅ סיום] [ביטול], up to 10 pages. A photo sent with nothing in progress is kept and
  the PO asked for. During an order a photo is refused ("finish or cancel first"). Phones on the login
  link: photos ignored, as before.
- Pages wait in `DNdir/_incoming/` until סיום → `DNStore::importPages()`: one ordinary pending DN
  (page 1 `<dn_core_name>.<ext>` as always, then `<dn_core_name>_p2.<ext>`…) and the PO → `preocr`; the
  office runs OCR as for any upload. ביטול, or the idle sweep closing it (10 + 5 min), deletes them.
- **Multi-page through the pipeline:** `DNStore::pagePaths()` / `pageFilenames()`; `findPendingImage()`
  skips `_pN` files; `DNOcr::extract()` takes all pages in one vision call ("pages of ONE delivery note…
  all rows in one items list"); dn_import / dn_ocr_process / dn_process_ocr_run pass them all;
  `poagent_render_dn_pages()` (ui_common) shows a zoom panel per page with "עמוד N מתוך M" — used by
  po_view, dn_review, dn_result; dn_delete_pending deletes every page. A single-page DN is unchanged.
- `WaClient::downloadMedia()` (media id → URL → bytes). Messages of one phone are handled one at a
  time (a lock in `poagent_bench_handle`): several photos picked together arrive as near-simultaneous
  webhooks and would otherwise overwrite each other's page.
**Verified:** tests 138/138 (menu, PO list own-first, pages, PNG document, PDF refused, nothing before
סיום, page 2 not a DN of its own, preocr, incoming cleared, two panels on the site, photo-first, PO
number search, a PO waiting for OCR not offered, cancel, photo during an order, link users unchanged);
a real single-page DN renders as before. **Not yet tried on a real phone.**

**Search by the end of a barcode (Nov 12):** `CatalogIndex::searchItems()` — digits match the full
barcode (leading zeros ignored) first, then barcodes **ending** with them when 6 digits or more (typed
from a label), then names. Fewer than 6, or digits from the middle, don't match a barcode. Measured on
the price lists: 2,535 of 4,148 items have codes of 6 digits or fewer (matched whole anyway); 75 share
their last 6 digits with another item of the same supplier (→ a short list to tap). Prompts say "שם
מוצר, ברקוד מלא, או לפחות 6 הספרות האחרונות". The "3*2" shortcut is no longer advertised (unclear);
it still works. Tests 144/144.

### Method D — the order typed as a free list (Nov 15, 2026)

A fourth choice in users.php ("שיטה D – רשימה חופשית"), added by request — not in the benchmark spec.
`whatsapp/bench_d_list.php`; it is method A's conversation (`poagent_bench_a_handle($event, $name, "d")`:
first question, supplier, "order again", cart, summary, PO) with a different way to fill the cart.
`data.bench.mode` = `d` marks the order (measurement log, PO `source` = `wa_d`).

- After the supplier: "write the order — a product per line, the quantity at the end of the line".
- `poagent_bench_d_parse`: the quantity is a whole number 1–9999 at the end of the line
  (`בצל 5`, `בצל - 5`, `בצל x5`, with or without "יח"); `קולה 1.5` has no quantity. Bullets / "1." dropped.
- Each line → `CatalogIndex::searchItems` (`poagent_bench_d_match`; a name written exactly or a full
  barcode is that product alone):
  one product → the cart · 2 to 5 (`POAGENT_BENCH_D_MAX_OPTIONS`) → a conflict · more → "לא ברור איזה מוצר
  נדרש — אנא רשמו פרטים נוספים" · none → "אין מוצר ברשימה שעונה על התיאור הזה" · no quantity → "חסרה כמות".
- Conflicts (state `a_resolve`): all sent together, a message each (8 at a time) — what was written, the
  options under it, and the products to tap: 2–3 options = reply buttons on screen (with 2, a [דלג] button
  too), 4–5 = a list to open (WhatsApp allows 3 buttons) with a "דלג" row. Ids `pick:<k>:<barcode>` /
  `skip:<k>`; tapped in any order, a second tap on a settled line says so. Typing the options' numbers
  ("2 4") or "דלג" still works. (First version: one numbered text message — replaced, taps are simpler.)
- Lines that did not go in are written again; a list is read in `a_build`, `a_resolve`, `a_confirm`.
  One line without a quantity in `a_build` is method A's search.
- Nothing open → method A's summary; [ערוך] → the cart (quantity / remove), typing adds.
- Forgiving match (`CatalogIndex::searchItemsLoose`, used by method D only): after the plain search results,
  products matched by stem at a word start — plural / singular (`stem()` drops ים, ות, ה, ת when 3+ letters
  are left); and only when nothing was found at all, a one-letter slip (missing / extra / wrong) in a word
  of 4+ letters. Digits alone get the plain search. Methods A and B still use the plain `searchItems`.
  A voice message is planned as another way to give the same list.
- Tests: `tests/wa_tests.php` section "Method D" (177 checks in all).

### Method E — the order dictated in a voice message (Nov 15, 2026)

A fifth choice in users.php ("שיטה E – הקלטה קולית"). `whatsapp/bench_e_voice.php` + `lib/VoiceOrder.php`.
It is method D with one more way to give the list (`data.bench.mode` = `e`, PO `source` = `wa_e`).

- After the supplier: "record a voice message with the order — a product and then its quantity".
- `VoiceOrder::fromAudio`: two OpenAI calls with the key DNOcr uses (AIocr/config.json) — speech to
  Hebrew text (`gpt-4o-transcribe`), then the text to `{product, qty}` lines (`gpt-4.1-mini`, JSON):
  number words to digits, corrections applied ("לא, ארבע"), a size left in the name ("קולה 1.5").
  Nothing is matched to the price list there — the lines go into `poagent_bench_d_list(…, $lines)`,
  so the matching, conflicts, "no such product", "quantity missing" and the summary are method D's.
- The bot first writes back what it understood ("🎙️ הבנתי: …"). The recording is not kept; the
  transcript is in the WhatsApp log (`bench_e_voice`).
- A recording is read once a supplier is chosen, at any point of the order (also among open
  conflicts); typing a list works too. bot.php passes `audio` only for a phone on method E.
- About 6 seconds for a 10-second recording (measured with a synthetic voice, Nov 15) — inside the
  webhook request.
- Tests: section "Method E" with `VoiceOrder::$fake` (191 checks in all); the OpenAI calls themselves
  were tried once by hand with synthetic speech, not with a real WhatsApp recording.
- Nov 16: the supplier can be recorded too. At "איזה ספק?" (method E) a voice message is transcribed
  (`VoiceOrder::transcribe`), "הספק" / "אני רוצה להזמין מ…" around the name dropped, and the name searched
  with `CatalogIndex::searchSuppliersLoose` — the plain search, else the suppliers matching the most words,
  a word one letter off counting. One → chosen, several → the list to tap. The bot writes "🎙️ שמעתי: …" first.
- Nov 16: "ביטול" always asks "לבטל את ההזמנה?" (also before a supplier is chosen); after [כן, לבטל] the
  conversation is parked — the next message gets the first question (order / delivery note). Methods A, D, E.

## 12. Purchasing manager, approvals, alternatives, notifications (started Nov 30, 2026)

The customer's next requirements, built **in stages** by explicit request (each one debugged before the next):

| # | Stage | Status |
|---|---|---|
| 0א | "מנהל רכש" permission (BOU only), e-mail per user, distribution lists, one notification component (kept in an outbox until mail is connected) | ✅ Nov 30 |
| 0ב | Sending for real: Gmail SMTP with an app password (`notify_config.json`) — later WhatsApp, same component | waiting for the app password |
| 1 | Price 0 = "מיטבי" everywhere (catalog, order screens, totals) | — |
| 2 | Linking between price lists (a feature of its own): a snapshot of the price lists + what changed → "קישור מחדש"; automatic by Priority מק"ט, suggestions by name, manual; groups; re-linking keeps earlier decisions; `alternatives(line)` | ✅ Dec 2 (catalogs from the Priority export; suggestions / groups / rejected / same מק"ט; update delta) |
| 3 | Purchasing-manager approval: an order (not a PM's own) → "ממתינה לאישור" + mail to all PMs; PM sees per line "cheaper elsewhere"; approve / edit (no price change); PDF after approval; Priority only after approval | 3א ✅ Dec 2 (pending, approvals.php approve / reject, alternatives per line, blocking); 3ב ✅ Dec 3 (edit; approve / reject in the chat); PDF ✅ Dec 5 (`lib/POPdf.php`) |
| 4 | Duplicate an order to other suppliers (partial orders by the linked items) | ✅ Dec 3 ("שכפל לספק אחר": per line, any supplier, drafts) |
| 5 | DN with a quantity / price different from the order or the agreed price list → mail to "פערים בתעודות" | ✅ Dec 3 (`lib/DNGaps.php`, from `DNPipeline::finalizeDelivery`) |
| 6 | PM decisions: close a partly received order ("סגורה בהחלטה") | ✅ Dec 3 — close / reopen on po_view (`lib/Closure.php`); no complementary order (user: the DN already records what came) |
| 7 | Order status report A–E (revised Dec 5) + price-gap flag (yes + how much / no), by dates or open only | ✅ Dec 3 — "📊 דוחות" (`reports.php`, `lib/StatusReport.php`), mail instead of Excel (user) |

**Decisions (Nov 30, 2026):**
- Only a **מנהל רכש** links price lists (the user is one, to test; an "admin" role will come later).
- Every order needs a PM's approval **except** orders made by a PM. Orders already open when approval starts are approved automatically.
- **"הרכב הזמנה חדשה" can split across several suppliers (user, Dec 2, 2026):** when several other suppliers each share at least part of the order's items, the PM picks per line which supplier (by default the cheapest that has it) → one new draft order per chosen supplier, in one action.
- Duplicating an order does **not** take items off the original: each copy is a separate order the PM edits, sends or cancels; the PM may take items off the original by hand or cancel it. The same item may end up in more than one order.
- "Cheaper" = by price-list price; a supplier at "מיטבי" (price 0) counts as an alternative.
- Products in a different size / pack are **not** the same product (never linked).
- An order line priced 0 / "מיטבי" that arrives with a price is not a price gap.
- Notifications: e-mail for now (WhatsApp needs Meta's approval). Mail: the Retailomatics Gmail with an app password (simplest; Zoho would need DNS work for a channel that will be replaced). Test recipient: the user.
- Price lists: still the `SuppliersDB` folder (unpacked by hand from Priority's Excel). **Found:** the "ברקוד" column is Priority's מק"ט, and the files are by *preferred supplier* — 4,051 items, only 70 under more than one supplier — so alternatives would be found almost only by manual links. **Recommended:** one export of Priority's *supplier price lists* (item × supplier × price) instead of a folder; `SupplierStore` would read it, the rest unchanged. The user is checking what Priority exports.

### Stage 0א — purchasing manager, e-mails, distribution lists, Notifier (Nov 30, 2026)
- **`lib/UserProfiles.php` + `user_profiles.json`** (git-ignored: e-mail addresses): `{id: {pm, email, lists}}`. `poagent_is_purchasing_manager()` = pm **and** BOU (a pm flag on an FU is ignored; the save message says so). Lists (`POAGENT_NOTIFY_LISTS`): `purchasing_managers` (= every PM, not chosen per user) and `dn_variance` ("פערים בתעודות", ticked per user). `poagent_list_members()`.
- **`users.php`**: three columns per phone / desktop user — מנהל רכש (checkbox), מייל, נוטיפיקציות (list checkboxes) — saved with the row's existing שמור; removing a user removes the profile.
- **`lib/Notifier.php`**: `poagent_notify($listOrUserIds, $subject, $text, $link, $meta)` — every notification is kept in `NotifyOutbox/<time>_<id>.json` (git-ignored) with recipients and result (`kept` / `sent` / `failed` / `no_recipients`); never throws for a delivery problem. Channel: `email` when `notify_config.json` (git-ignored; `notify_config.example.json` shows the shape) is complete and enabled, else `outbox`. `poagent_smtp_send()`: a small SMTP client (implicit TLS 465, AUTH LOGIN, UTF-8 subject/body, base64) — no library.
- **`notifications.php`** (this computer only, menu "🔔 נוטיפיקציות"): channel state, each list's members and e-mails, "שלח הודעת בדיקה" per list, the latest 40 notifications (subject, text, recipients, result).
- **Verified:** headless — the user (שמרי, BOU) set as מנהל רכש + shimri.lotan@gmail.com + פערים בתעודות from users.php (apps.json / user_roles.json unchanged); a test to each list → kept in the outbox with the right recipient. SMTP client against smtp.gmail.com:465 with a fake login: TLS + greeting + AUTH reached, refused with 535 BadCredentials (as expected). **Not yet sent for real** (needs the app password).

### Priority's item export, and a demo supplier for alternatives (Nov 30, 2026)
- **Priority export checked** (`יצוא מפריוריטי של מוצרים פעילים.xlsx`, the user's desktop): the *items* table — 8,506 active items, one row each, 101 columns; the supplier fields are only "ספק מועדף" (number) + "שם ספק" (4,264 items, the same 94 suppliers). SuppliersDB's price = its "מחיר מחירון בסיס" (3,717 of the 3,768 shared items); "מחיר קניה" differs on ~1,200 items. Its "ברקוד" equals the מק"ט on 8,021 items and is noise where repeated (`014` = a waffle and a ladle) — not usable for automatic links. In the item card, "פריט במחירוני ספק" is empty and "מחירי קניה אפשריים למוצר" shows one supplier, from the item's "מחיר קניה" (item 100005). **So Priority holds one supplier per item today** — the customer intends to maintain supplier price lists but doesn't yet. Open question to the user: which price is the agreed one (recommended "מחיר קניה" — what Priority puts in a PO).
- **Demo supplier "האחים לוי"** (user's decision, for demos of the ordering features only): `SuppliersDB/האחים לוי.xlsx`, made from `אחים כהן ד.א. יבוא ושווק מזון.xlsx` (the most up-to-date list) — the same 153 items and barcodes, the price +5% on 71 items and −5% on 82 (fixed by crc32 of the barcode), column C "האחים לוי (ספק הדגמה)", **no Priority supplier number** (column D empty), so `priority_create.php` stops with NO_SUPPLIER_NUMBER — a demo order can never reach Priority. SuppliersDB is git-ignored, so the file is local.

### The agreed price = Priority's "מחיר קניה" (Dec 2, 2026)
**User's decision.** A Priority item card has several price fields; the SuppliersDB catalogs carry "מחיר מחירון בסיס", but Priority puts **"מחיר קניה"** in a purchase order ("מחירי קניה אפשריים למוצר" shows that source). Of 4,264 items with a preferred supplier 1,603 differ, and 1,595 have an empty base price but a purchase price — the "~1,640 items at ₪0" noted in October were mostly that.
- The items export is kept at `SuppliersDB/Priority/items.xlsx` (git-ignored with SuppliersDB; a sub-folder, so not listed as a supplier). `SupplierStore::priorityPrices()` reads it once per file time (cached in the temp folder): מק"ט → purchase price + normalized "שם ספק".
- `getCatalog()` still reads the supplier's catalog file (the supplier list, items, names, Priority supplier number unchanged) and replaces each item's price with the export's "מחיר קניה" **when the export's supplier of that מק"ט is this supplier** — so the demo supplier האחים לוי (Cohen's items) keeps its own ±5% prices.
- `normSupplier()`: no בע״מ (also stuck to a hyphen: "בע"מ- רנטוקיל"), " → ״, " - " spacing — all 94 export suppliers match a catalog.
- Result: 4,392 catalog items, 1,333 got a new price, items at ₪0: 1,660 → 349 (mostly items no longer in the export of active items; 38 have purchase price 0 in Priority — truly "מיטבי"). האחים לוי vs אחים כהן: 71 dearer, 82 cheaper.
- To refresh: export the active items from Priority again and replace `SuppliersDB/Priority/items.xlsx`.

### Catalogs from Priority's items export; "קישור מחירונים" (Dec 2, 2026)
- **The export is the catalog now** (`SupplierStore`): every item under the supplier it belongs to in Priority today, name = "תאור", price = "מחיר קניה", the Priority supplier number = "ספק מועדף". The per-supplier files in SuppliersDB were older — נע-לי's still had 100005 (פנזה's today) and lacked its own 330589. A supplier keeps the name of its catalog file when there is one (the name existing POs carry; `normSupplier()` matches "X- Y" / בע״מ / quotes — a hyphen inside a word, "נע-לי", stays). Files are read only for suppliers not in the export: the demo supplier האחים לוי. Result: 95 suppliers (94 + demo), 4,417 items, 46 at ₪0; the Priority supplier number is identical to the files' for every supplier; every supplier on existing POs still exists (Osem / Dansell / Tnuva were already gone since October). `pathFor()` of an export supplier is the export (CatalogIndex's freshness stamp).
- **Why linking is needed:** a מק"ט is unique and has one supplier, so a product bought from two suppliers is two מק"טים — 59 identical names at 2+ suppliers, e.g. "סטרוגנוף עגל חלק" פנזה 100005 32.90 / נע-לי 330589 19.30, "סוכר לבן" 4.50 / 3.20.
- **`lib/PriceLinks.php`:** an item = `<supplier>|<מק"ט>`; links are groups in `SuppliersDB/Priority/links.json` (git-ignored) with rejected pairs kept. Suggestions (never automatic — another size / pack is another product): the same normalized name, or the same first word + the same numbers and sizes (incl. S/M/L/XL) + ≥ 60% shared words; ranked identical name → price gap within 2x → biggest saving. `poagent_links_alternatives($supplier, $sku)`: the same מק"ט at another supplier (no link needed — the demo supplier) + the linked items, cheapest first — for "יש זול יותר" and duplicating orders.
- **`links.php`** ("🔗 קישור מחירונים" on the desktop menu; a purchasing manager, or a desktop BOU to show it): stats (items, suppliers, suggestions, linked products, items with a cheaper alternative); tabs — suggestions (both items with supplier / מק"ט / price, "שם זהה" / "שם דומה N%", the saving, "פי N — אולי אריזה אחרת" over 2x, "✔ אותו מוצר" / "✘ לא"), linked groups (cheapest marked "הזול", "הוצא"), manual link (two searches by name or מק"ט). Verified headless as user1: 486 suggestions; פנזה 100005 ↔ נע-לי 330589 linked → group with נע-לי 19.30 "הזול", alternatives of פנזה 100005 = נע-לי 330589 (link); the test link removed afterwards (decisions left to the user).
- **Later additions (Dec 2, 2026):** tab "נדחו" (rejected pairs, "↩ החזר להצעות" → `poagent_links_unreject`); tab "אותו מק"ט אצל כמה ספקים" (`poagent_links_same_sku`); suggestions sort — likeliest / gap % ascending / descending (₪0 last; all suggestions, display 150), kept across link / reject. **Price-list updates = delta only:** decisions are keyed `<supplier>|<מק"ט>`, prices are never stored with them, so a new export needs no re-linking. `poagent_links_delta()` keeps `SuppliersDB/Priority/links_versions.json` (git-ignored): the items as last seen ({key: [agorot, name]}, by a stamp of the catalogs' mtimes); on a change it stores the delta (added / removed / price old→new, since when) — a re-save without a real change keeps the previous delta; the first run is the baseline (created Dec 2, 2026). links.php shows a collapsible "עדכון המחירונים האחרון" summary (three lists, price changes ▲▼ %), "N חדשות" on the suggestions tab, a "חדש" badge + highlighted rows, and sort "חדשות קודם". Verified headless with a simulated previous state (3 added, 1 removed, 2 prices → 11 new suggestions), then the file reset to the real baseline. Watch: a supplier renamed in Priority loses its links (keys by name).
- **האחים לוי rebuilt (Dec 2):** it was made from Cohen's old catalog file (153 items; 4 no longer Cohen's, 16 of Cohen's today missing). Rebuilt from Cohen's catalog as read now (the Priority export: 165 items, purchase price): the same 165 מק"טים, +5% on 75 / −5% on 90 (crc32 of the מק"ט), still no Priority supplier number. Every Cohen item has the demo alternative by the same מק"ט — no linking needed.
- **Same מק"ט tab + link through twins (Dec 2):** `links.php` tab "אותו מק"ט אצל כמה ספקים" (`poagent_links_same_sku()`: 165 — the demo supplier's twins of אחים כהן; per מק"ט the suppliers and prices, cheapest first, the gap); these count in "פריטים שיש להם חלופה זולה יותר" (165). Suggestions are shown once per pair of מק"טים (the demo supplier's twin of a pair was a second copy: 486 → 457), and a pair whose מק"טים are already in one group through a twin is gone. `poagent_links_alternatives()` reaches through twins: linking תבליני כהן 321328 with אחים כהן 13129 gives 321328 both אחים כהן and האחים לוי (tested, link removed).

### Stage 3א — "ממתינה לאישור" and the purchasing manager's approval page (Dec 2, 2026)
- **`lib/Approvals.php`:** `poagent_create_po()` — every place that creates an order calls it (po_create.php, whatsapp/bench_common.php, whatsapp/po_flow.php) instead of `POStore::createPO()`. An order by someone who is not a purchasing manager → status **`pending`** (`POdir/<core>_pending.json`) + `"approval": {"state": "pending"}` + a notification to the "purchasing_managers" list (link to approvals.php). A PM's own order → `open` with `approval.state = self`. **No PM defined → no approval** (all `open`, as before). Orders already open stay open (approved by default).
- `poagent_approval_decide($core, approve|reject, $pm, $pmName, $note)`: only a PM, only a `pending` order (a second PM deciding later gets "כבר לא ממתינה"); reject needs a reason. approve → `open`, reject → `cancelled`; `approval = {state: approved|rejected, by, by_name, at, note}`; the creator is notified. `poagent_approval_label()` — the Hebrew line on po_view / po_success / the decisions list.
- `POStore::createPO()` got `$status` ('open' | 'pending' only) and `POStore::setApproval()`.
- **Blocked while pending:** `poagent_priority_state()` = null (no Priority badge / button; po_list shows "—"), `poagent_render_priority_link()` says "תיפתח בפריוריטי אחרי אישור מנהל רכש", priority_create.php refuses, po_view shows no DN upload (dn_select_po / WhatsApp DN already take open / prcv only). WhatsApp "created" messages add "⏳ ממתינה לאישור מנהל רכש"; `poagent_wa_status_he('pending')` = "ממתינה לאישור". Badge `.badge.pending` (purple).
- **`approvals.php`** ("✅ אישור הזמנות — N ממתינות" at the top of the main menu, PMs only; phone or desktop): pending orders oldest first (`?core_name=` from the notification first, framed); per line the cheaper suppliers (`poagent_links_alternatives`, up to 3, saving per line; the linked item's name when it came by a link) and suppliers at "מיטבי"; "הספק הזה הכי זול" / "—"; per order "💡 N שורות זולות יותר — חיסכון אפשרי ₪X (by supplier)"; ✔ אשר / ✖ דחה (reason required); "החלטות אחרונות". Cards turn into stacked rows under 700px.
- Tests: `tests/wa_harness.php` defines `POAGENT_USER_PROFILES_FILE` and `POAGENT_NOTIFY_OUTBOX` in its temp dir (no PM → no approval in the bot tests); both constants are now overridable. 197/197 pass.
- **Verified headless (Dec 2, 2026)** with two test orders by user1 to פנזה (then deleted, counter restored to 94, outbox records removed): pending label, no Priority button, no DN upload, priority_create refused, user1 has no approvals menu and is sent back from approvals.php; the PM (phone, 390px, no horizontal scroll) saw "2 ממתינות", alternatives (נע-לי ₪82.50 vs ₪82.90; דגי כנרת ₪39.00 vs ₪39.20), the saving line; reject without a reason refused, with one → cancelled; approve → open with the Priority button back.
- **Found, not fixed:** PHP's timezone here is +01:00 (`date_generated` …+01:00), so times on the pages are an hour behind Israel (Notifier uses Asia/Jerusalem explicitly).
- **Next (3ב / 4):** edit the order (quantities / remove lines, no price change); "הרכב הזמנה חדשה" from the approval page — per line the supplier (default the cheapest), one new draft order per chosen supplier, the original unchanged; the PM reaches the page from the WhatsApp conversation.

### Stage 3א+ — "אישורים" in the bot; every other supplier shown (Dec 2, 2026)
- **Bot command "אישורים" / "אישור הזמנות"** (whatsapp/bot.php, before the method dispatch — any method, also "קישור לאתר"): a purchasing manager gets the pending orders (up to 6: PO, supplier, total, who, lines, "💡 חיסכון אפשרי") in a `cta_url` message with "פתח לאישור" — a login link that lands on approvals.php (on the order itself when only one waits). Anyone else: "the command is for purchasing managers". The PM writes first, so the reply is inside the 24-hour window — no template. The proactive message to the PM on a new order waits for the business number's verification (a template).
- **Login link landing:** `poagent_wa_mobile_link($phone, $name, $go)` adds `&go=`; m/index.php accepts only `approvals` / `approvals:<core_name>` (not signed — a whitelist; approvals.php checks the PM itself), kept through the auto-POST and the "already logged in" reopen.
- **approvals.php shows every other supplier of a line** (user, Dec 2): cheaper (green, saving), the same price, dearer (brown, "יקר ב-₪X") and "מיטבי" — the PM may move a line to another supplier for reasons other than price. Under each order: "ספקים אחרים שמחזיקים מוצרים מההזמנה: X (n/N)". `poagent_approval_alternatives($po)` (lib/Approvals.php) — rows, saving, by supplier, carriers — shared by the page and the bot.
- Tests: the harness has a test PM (`WA_TEST_PM`, BOU in a test copy of user_roles.json — `POAGENT_USER_ROLES_FILE` is overridable now); 14 new checks (not-PM reply, no-PM = no approval, pending + notification, the button and its `go=`, alternatives, approve, a second decision refused, reject needs a reason, the PM's own order open). 211/211.
- Verified headless: a real login link for the PM's phone with `go=approvals:<PO00096>` landed on the approval of that order (user2's test order to אחים כהן — left pending for the user); both lines show האחים לוי dearer ("יקר ב-₪3.60 / ₪2.46"), "האחים לוי (2/2)".

### Stage 3ב + 4 — edit, duplicate to another supplier, approve / reject in the chat (Dec 3, 2026)
- **"🔁 שכפל לספק אחר"** (approvals.php, `poagent_approval_duplicate()`): per line a select of every other supplier that carries it (cheaper / same / dearer, with the saving or "יקר ב-"; default the cheapest cheaper one), "כל השורות אל" fills all. One new order per chosen supplier at that supplier's מק"ט / name / price, same quantities and delivery date, owned by the original creator, **pending (a draft)** — it waits on the approval page to be edited and approved (decision Nov 30); `duplicated_from` on the copy, `duplicates` on the original. The original stays pending, or "דחה את המקורית" rejects it ("שוכפלה לספק אחר: …"). The creator is told. No notification to the PMs (the PM made them).
- **"✏ ערוך הזמנה"** (`poagent_approval_edit()`): quantities (0 = remove), add items from the same supplier's price list (a datalist: type a name or מק"ט; an item already in the order adds to its quantity). **Prices are never typed** — a new line takes the price-list price. Removing every line is refused (reject instead). Kept in the PO's `edits` [{at, by, by_name, changes}], shown on the card; the creator is told with the old → new total. Only while pending, only a PM. `POStore::setItems()` / `setEdits()` / `setDuplicates()`.
- **WhatsApp "אישורים"** now sends each pending order (up to 5; more → a button to the page) as a card — the lines, total, the possible saving, "שוכפלה מ…", "נערכה ע"י …" — with reply buttons **[✔ אשר] [✖ דחה] [✏ ערוך / ספקים]** (ids `appr:ok|no|ed:<core_name>`, handled in bot.php before any method). אשר → approved in the chat; דחה → the bot asks for the reason, the next text is it ("ביטול" drops it; kept 15 minutes in `wa_sessions/poagent_reject_<phone>.json`, git-ignored); ערוך → a login link to that order on approvals.php (edit, duplicate, alternatives). A tap on an order that is no longer pending says so.
- Tests: `POAGENT_NOTIFY_CONFIG` is now overridable and the harness points it at nothing — a test can never send real mail. 229/229.
- **Mail is live since Dec 3:** `notify_config.json` = the Zoho account of InvoiceSplit (shimri@retailomatics.com), from-name "POAgent – ריטיילומטיקס".
- **Priority's Chrome moved to port 9223 (Dec 3):** the Comax Chrome (`start_comax.bat`, `C:\ChromeDebugProfile`) holds 9222, so with both open the PO script reached the Comax Chrome ("No Priority tab is open"). `start-chrome-priority.bat`, `priority-common.js` and the helper scripts use 9223; desktop shortcut "Priority Chrome".
- **Edit in the chat (Dec 3, same day — the user: "let the PM edit like the orderer writes"):** [✏ ערוך] no longer sends a link — it puts the order in **edit mode** (`wa_sessions/poagent_edit_<phone>.json`, 30 minutes from the last change, git-ignored) and explains how to write. Each text then is changes, read like method D's list (`poagent_whatsapp_edit_parse()` = `poagent_bench_d_parse()` + removal: "בלי / הסר / הורד / מחק / בטל X", "X 0"): a line that matches **an order line** (by the price-list search, else a word of the line's name) sets its quantity / removes it; otherwise one product of the supplier's price list is **added**; several → "write the full name" with the options; none → "not in the price list". Saved through `poagent_approval_edit()` (same rules: no price typed, not all lines). The reply: what changed / what wasn't understood, then the updated card with [✔ אשר] [סיום עריכה] [🌐 ספקים / שכפול] (the last = the login link to the page, for the alternatives and duplicating). אשר / דחה / "אישורים" / "סיום" end the edit mode. 233/233.
- **Duplicate in the chat (Dec 3, the user: "no need to go out to the page"):** the card's third button is **[🔁 שכפל / ערוך]** → a WhatsApp list (≤ 10 rows): "✏ ערוך את ההזמנה", up to 8 suppliers that carry the order's products (`poagent_approval_supplier_options()`: n/N lines, their total there, חיסכון / יקר ב- / מיטבי; most lines first, then cheapest), "🌐 פתח בדף" (a supplier per line, all alternatives). A supplier → "what about the original?" **[🔁 העבר לספק]** (`original = 'move'`: the lines it carries are taken off the original — all of them → the original is rejected "הועברה לספק אחר") / **[➕ שכפל, השאר מקור]** (`'keep'`) / [ביטול]. The copy (a draft, pending) is made at once and **opened for editing in the chat** — the next texts change the copy; the card's buttons in edit mode: [✔ אשר] [✖ דחה] [🔁 שכפל / עוד]. Reply ids `appr:menu|dup|dupk|dupm|dupx:<core_name>[|<supplier>]`. The page got the same third option ("העבר — הסר מההזמנה המקורית את השורות ששוכפלו"). 240/240 (the partial move uses a made-up exclusive line: in the real price lists every shared item is אחים כהן ↔ the demo supplier).

### Stage 5 — gaps in delivery notes → "פערים בתעודות" (Dec 3, 2026)
- **`lib/DNGaps.php`**, called from `DNPipeline::finalizeDelivery()` (the one place every confirmed note passes; `dn_confirm.php` passes the user). Never blocks the delivery — a failure is only recorded.
- Gaps per line, from that delivery's VS: **חוסר** (less than still owed, or an owed item missing from the note), **עודף**, **לא הוזמן**, **מחיר** (unit price ≠ the order's; today's price list quoted when it differs). Second deliveries count against what is still owed. An order line at 0 / "מיטבי" arriving with a price is not a gap. Totals are added to the mail only when it goes anyway (OCR totals alone never send one).
- Mail to the `dn_variance` list: subject "פערים בתעודה: ספק · הזמנה · kinds", each gap in words with its value, total price over/under-charge, note number/date, who took it in, a link to po_view. `dn_result.php` shows whether it was sent / kept / no recipients.
- Tests: `php POAgent/tests/dn_gaps_tests.php` (temp folders, never real mail) — 9 checks.

### Stage 6 — closing an order on purpose (Dec 3, 2026)
- **Decisions (user, Dec 3):** no complementary order for over-delivery / items not ordered — the delivery note already records what came; "ordered A, got B, fine" = the PM closes the order. An order whose every line arrived (plus extras / other prices) keeps closing by itself, gaps only mailed (stage 5) — revisit if the customer asks; stage 7's report will show the price gaps.
- **`lib/Closure.php`:** `poagent_po_close(core, pm, name, reason, note)` — PM only; open / prcv only (preocr → process or delete the pending photo first); reasons `POAGENT_CLOSE_REASONS` (enough / no_supply / elsewhere / other — other needs a note). Status → `closed` + `"closure": {by, by_name, at, reason, note, from_status, outstanding: [lines not delivered]}`; the creator is told (not a PM closing their own). `poagent_po_reopen()` → back to what the deliveries say (open / prcv), the closure moved to `closure_history`. A closed order takes no more delivery notes (intake lists open / prcv only).
- **Priority:** never closed automatically (we never change an existing Priority document). A manual close of an order opened in Priority with lines not delivered sets `closure.priority_open` → po_view shows "⚠ ההזמנה עדיין פתוחה בפריוריטי (PO26…) — יתרה …" + [✔ סגרתי בפריוריטי] (`priority_closed_at/by`), po_list shows "⏳ לסגור בפריוריטי". Not in the mail (user, Dec 3).
- **UI:** po_view — "🔒 סגור הזמנה (החלטת מנהל רכש)" under the order (what was not delivered, reason, note) / "🔓 פתח מחדש"; the order panel shows "🔒 נסגרה בהחלטה ע"י …"; po_list shows 🔒 next to the status. POST → `po_close.php`.
- **Note:** the PM check is per user id: on the office computer the user logs in as `user1` (BOU, not PM) — the close box shows only for a PM (mark user1 as מנהל רכש in users.php, or come in through the WhatsApp link as the phone id).
- Tests: `tests/dn_gaps_tests.php` stage 6 section (9 checks) + the pending-photo replacement (3).
- **Dec 3, later — close vs cancel, "sent", Priority status (user):** "close" only when part came (prcv); an order nothing came for (open) gets **"✖ בטל הזמנה"** instead (reasons `POAGENT_CANCEL_REASONS`; status `cancelled`, `closure.kind = cancel`; never deleted — the number may be at the supplier / in Priority; reopen → open). In Priority → reminder "בטל אותה גם בפריוריטי" + [✔ ביטלתי בפריוריטי]. **"📤 סמן: נשלחה לספק"** by hand (`sent: {at, by, by_name}`, unmark possible); cancelling a sent order warns to tell the supplier. po_list: 🔒 / ✖ / 📤 + "⏳ לסגור / לבטל בפריוריטי".
- **Priority as the source of truth for sent / cancelled / closed (user, Dec 3):** users mark by hand now; **next: a sync that reads Priority's screen now and then** (read only — the Priority Chrome on 9223) and fixes what was not marked, clears reminders done in Priority; **with Priority's REST API (coming) the sync becomes continuous.**
- **The screen sync is a compliance check, not a sync (user, Dec 3):** it reads Priority (read only) and lists where POAgent and Priority disagree — the user did not do what was asked (not marked sent / closed / cancelled here, or not closed / cancelled there) — each with a button to mark it here accordingly. It does nothing on its own. With the API, the sync will carry the actions out.
- **Reading Priority's status — `C:\RetailAgents\Priority\read-status.js` (Dec 3, explored with the user's OK):** read only. Per document: opens הזמנות רכש / קבלות סחורה מספק, searches with the screen's own **"חיפוש מתקדם"** side panel (field הזמנה = PO…, a choose-from-list field: type, tick "חיפוש '<n>'", אישור; field תעודה = GR…, a plain "מכיל" field: type, הוספה), then reads the header (סטטוס etc.). Verified 3/3: PO26000110 = סגורה, GR26000785 = סופית (תעודת הספק 48216). ~17 s per document.
  - **What did not work:** the top global search (purchase orders are not indexed — 0 results); typing into the empty screen (that is a NEW record — never).
  - **Safety:** every element the search types into / clicks is looked up inside the side panel (`.drawer-content`) only — a first version that checked by screen position picked a read-only form field (the click was blocked, nothing typed) → fixed at the root. The panel is in the page even when closed (x = −620) → "open" = on the screen.
  - PO statuses (user): טיוטא, מחכה לאישור, אושרה, פתיחה חוזרת (not sent) · נשלחה, באוניה, אישור משלוח, פרופורמה (sent) · סגורה · מבוטלת, נדחתה (cancelled). Receipts: סופית seen; the full list still to read.
  - **Next:** POAgent page "🔍 בדיקת תאימות מול פריוריטי" → runs read-status.js on the open orders that are in Priority (+ their receipts) → a list of mismatches with a button each to mark POAgent accordingly.
- **Compliance page built (Dec 3):** `lib/Compliance.php` + `compliance.php` (menu: PM / BOU, desktop only). Targets: orders in Priority that are active here, ended here but not confirmed done there, or from the last 7 days, + their receipts; orders a check found ended in both with receipts final are "settled" (`compliance_last.json` → `settled`) and not read again. Runs `read-status.js` via `PriorityTasks::readStatus` (same lock / outbox; timeout 90 + 30 s per doc). Buttons: sent / close / cancel (closure reason `priority`, nobody notified) / done. First real run: 15 docs in 185 s (~11 s each) — 5 orders sent there and not marked here, 3 closed + 1 cancelled there still open here, all receipts סופית.

### Stage 7 — the status report "📊 דוחות" (Dec 3, 2026)
- **User:** no Excel — a "דוחות" page: from / to dates (default the 1st of this month → today), "רק פתוחות", "רק עם הפרשי מחיר"; send it by mail (to me / the purchasing managers); **later an automatic mail**.
- **`lib/StatusReport.php`** `poagent_report_row()` → **letters revised by the user Dec 5 2026 to follow the flow** (replacing the Nov 30 A–G): **A** open — pending approval, or approved and not marked "נשלחה לספק" (a sub-line says which) · **B** approved + sent, no goods · **C** received as ordered (every line, exact qty, no extras) · **D** received differently (short / over / not ordered) and still open · **E** received differently and closed — by a decision, or closed by itself with extras (my call: over-delivery ≠ "as ordered"); closed with nothing taken in (e.g. per Priority) → E too · **X** cancelled. "רק פתוחות" = A, B, D. Extras / complementary handling = a new order. The Priority side (sent / closed / receipt סופית) is what the user marks here; the compliance check catches mismatches. `POAGENT_REPORT_HELP` = the explanation per letter, shown in the page legend (with a count per letter, 0 too) and in the mail. Price gap = Σ (DN price − order price) × qty over delivered lines, lines ordered at 0 / "מיטבי" never count; extras are not a gap.
- **`lib/FlowDiagram.php`** `poagent_flow_svg()` — the order flow A→B→C / D→E + X as an inline SVG (who decides, cancel = nothing came, close = part came, reopen, Priority reminder, compliance, extras = a new order). Shown in reports.php under "🗺 עץ הזרימה" (Dec 5).
- **Decisions Dec 5 2026 (with the diagram):** (1) an order closes by itself only when every line came in exactly the quantity ordered and nothing not ordered came (`DiffEngine::statusFromHistory`); over-delivery / extras stay prcv (D) until a PM closes (E). (2) **No reopening** — C / E / X are final; `poagent_po_reopen()` only throws, the button is gone from po_view; to go on → a new order / duplicate (the dashed line in the diagram is a principle, not a button). (3) Compliance: ended in Priority → "close" here if goods were taken in, else "cancel".
- **The approved order as a PDF (Dec 5 2026, `lib/POPdf.php`):** when an order becomes approved (a PM approves it, or a PM makes it) the PDF (mpdf, Hebrew RTL, dejavusans) goes to that PM — by mail as an attachment with a neutral text to forward to the supplier, and as a WhatsApp document when the PM's id is a phone (outside the 24-hour window Meta refuses it until templates are verified → only the mail). What the supplier sees: supplier (+ Priority supplier number), dates, who ordered, Priority PO number if any, lines (0 = "מיטבי"), total; no internal details. Optional `company_name` in notify_config.json heads the page. Outcome in the PO's `pdf_sent`; po_view has "📄 הזמנה ב-PDF" (po_pdf.php) + "שלח אליי". Files in POAgent/POpdf/ (git-ignored). Notifier: `poagent_notify(..., $html, $attachments)` (multipart/mixed); WaClient: `document()` + `uploadMedia()`.
- **"מיטבי" (Dec 5 2026):** a line ordered at price 0 = "מיטבי" (the supplier gives the best price). Shown as "מיטבי" to the supplier (PDF, WhatsApp summaries, po_confirm, the order detail). When it comes back its price is never a gap: `DiffEngine::compare()` sets `price_flagged` only when the order price > 0 (+ `po_price_best`), so the variance table says "מיטבי — לא פער", the summary has no price mismatch, the gaps mail and the report skip it. The price-gap notes say `POStore::bestPriceNote()` — "מחיר מיטבי לכל השורות" / "מחיר מיטבי לחלק מהשורות": report column (page + mail + text), gaps mail ("הערת מחיר"), the delivery summary on po_view / dn_result.
- **Deleting a processed delivery note uploaded by mistake (Dec 5 2026, `lib/DNDelete.php`, dn_delete.php):** po_view "🗑 מחק תעודה זו (הועלתה בטעות)" under the LAST delivery only; office users (BOU / PM); not once received in Priority (GR exists — cancel there first); not on an order closed / cancelled by decision. The DN JSON, its photo pages and its VS move to DNdir/_deleted/ (nothing erased); the delivery counter steps back (the right note takes the same #); status recomputed; PO keeps `deleted_deliveries` [{dn_core_name, delivery_index, dn_number, by, by_name, at, reason}]. A gaps mail already sent is not taken back.
- `reports.php` (menu: PM / BOU): summary chips per letter + the gap total, the table (letter, order + Priority no., date, supplier, by, total, gap, deliveries / missing / extras / closure / ⏳), legend. Mail = `poagent_report_text()` through `poagent_notify` (plain text + a link to the same filter).
- Tests: `dn_gaps_tests.php` stage 7 (10 checks); two older checks that took "the newest notification" by file name (same-second ties) now look it up by order.
