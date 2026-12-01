# OCR Subproject Documentation

**Project Location:** `C:\xampp\htdocs\website`
**Last Updated:** November 18, 2026
**Status:** Phase 1 Complete - Ready for Commercial Layer

---

## Recent Updates (November 18, 2026)

### NP per-shop options: "ללא סיווג למחלקות" and "שם מוצר לפי העדפת משתמש" (series module, step 1)

First step of the user's spec (series pricing + two options); built in steps so each is tested on its own.
- **Start screen** (`NPharmonized/index.php`): once a shop is picked, two checkboxes with that shop's last state; each change is saved at once (`shop_settings_api.php`) to `configDir/np_shop_settings.json` (`shop_settings.php`: `npShopSettings($shop)`). The stages read it by shop — nothing new travels through the forms or WaFetch.
- **"שם מוצר לפי העדפת משתמש"** (stage 2, `stage_chpf.php`): after the CPD names, `name_style.php` `npStyleNames()` sends them (gpt-4.1, 40 per call) with the shop's `namePrompt` from the same JSON file — the AI only re-formats. Guard: a styled name must keep the same numbers as the original, else the usual name stays (counted on screen). The results table shows the usual name on hover. YBC's rule: no commas, brand after " - " ("פסטה ספגטי, 500 גרם, אסם" → "פסטה ספגטי 500 גרם - אסם"); YBC is set on. A shop without a `namePrompt` gets a warning and the usual names.
- **"ללא סיווג למחלקות"** (stage 3, `stage_dcl.php`): no AI call, departments empty; the final screen has "סווג מחלקות עכשיו (AI)" (`dcl_classify.php`), which classifies the names as edited on the screen and fills the numbers for review. The button is also there when the shop is classified (re-classify after editing names). The AI call moved to `dcl_classify_lib.php` (same prompt/model).
- **Verified:** YBC styling on 6 names (incl. multipack, no brand, NA); settings API (save, bad key refused); classification by function and over HTTP; the final screen on a copy of YBC's 17/11 file — skipped (0.2 s, 7 rows, empty departments) and normal (7/7 classified). Not yet run inside a full NP run.

### Series module, step 2 (engine only): `Series/series_lib.php`

Splits a Comax items export (columns פריט / שם פריט / ברקוד / מחיר מחירון 1; the "ספק" column is a distributor code, not the maker — unused) into series: same brand + same first word of the name + same unit and pack + size within ±5% of the series' first. Brand = the name's "-<brand>" ending (YBC: 71% of items); else CPD's manufacturer for the barcode, mapped to a name brand learned from items that have both (only a clear ≥60% / ≥2 mapping). No size in the name, or alone → not in a series. Series price = the most common price; more than one price = conflict. `seriesExportXlsx()` writes the check file (sheet סדרות, conflicts in red; sheet ללא סדרה with the reason).
- **YBC 18/11 export (7,557 items):** 858 series holding 3,010 items, 422 with conflicts (mostly real differences, e.g. קולה זירו 6.90 / קלאסי 9.90 at 1 ליטר); 2,213 items have no size in the name, 2,330 have no similar item. 0.2 s.
- **Tried and left off:** two-word lines when the first word is used under many brands (`SERIES_GENERIC_BRANDS`): conflicts 422→349 but it splits the user's own examples (פסטה אסם, ברילה, שמפו פינוק).
- **Candidates for a new product** (`seriesCandidates()`, for the NP final screen): every series of the same brand + line whose sizes fit ±5% (a product without a size: every such series), plus every single item of the same brand + line whose size fits or that has no size — the user's rule: a single item is an option too (join a series / open a new series with it / own price). Several candidates are normal (sub-series after a split, single items); the user picks, ranked by size fit then name similarity. Tested by holding out YBC items (פינוק שמפו → פינוק 700 מ"ל 24.90; מעדן מילקי without a size → three מעדן series + single מילקי items) and on made-up new products.
- Size parsing also reads `מ''ל` (two apostrophes): +58 items with a size (866 series, 3,058 items, 425 conflicts).
- **Screen** http://localhost/website/Series/ (local only, like WaFetch): shops with their last split date or "ללא חלוקה לסדרות", the newest Gateway download (and "הורדה חדשה שעוד לא חולקה"), "חלק לסדרות" / "עדכן חלוקה", "פתח", "ייצוא לאקסל". `view.php`: tabs קונפליקטים / נפתרו-נערכו / כל הסדרות / שינויים מהחלוקה הקודמת; a card per series: per item "הסדרה" / A–J / "לא מסדרה" and a price-fix field, saved per card (`save.php`); the card head shows each sub-series' price or its conflict.
- **Storage** (agreed with the Gateway session): `{shop}\ProductsList\Series\` — `series.json` (the split + decisions per barcode, so a re-split keeps them; a price fix Comax already shows is dropped), `History\` (the previous series.json on each re-split), `series_<date>.xlsx` (exports), `price_fixes.json` for the Gateway: `{"shop","updated","fixes":[{"barcode","code","name","oldPrice","newPrice","created"}]}`, rewritten after every save. Nothing is written into ProductsList itself (the Gateway moves "רשימת מוצרים ומחירים*.xlsx" there to Old). Times in Asia/Jerusalem (PHP's default here is Berlin).
- **Verified on YBC (the Gateway's 18/11 download):** split over HTTP (~12 s with CPD), 866 series / 425 conflicts, view 0.1 s; save of the Barilla 500 g card (14.90s → A, 17.90 fixed to 14.90 → price_fixes.json), a non-price refused with a message, export with decisions, restore; re-split kept the decision and wrote History. Left clean (no decisions).
- Not built yet: the conflict screen (A–J / לא מסדרה / price fix), re-split diffs, the NP final-screen pricing.

### InvoiceSplit — "חלוקת חשבוניות": the draft check and the real run's split (December 1)

http://localhost/website/InvoiceSplit/ (portal: רכש וכספים → חלוקת חשבוניות; this computer only — reads/writes Z:). Replaces the manual steps of `Operation\הפקת חשבוניות אמת וחלוקה לתיקיות.docx`: the AI split (prompt + ZIP) and the page counting.
- **No AI:** every page is read as text (`pdftotext`, Git's mingw64; a Hebrew path is read from an ASCII-named temp copy) and carries what is needed: "חשבונית מס <no> מקור" (real; the number may be a few lines below on later pages) or "מהלך סרק" (draft), "תאריך", "דף N", "לכבוד" + "<name> (<no>)" (in the text "<name> )(<no>"; pdftotext drops the space after a hyphen — "X -Y" is written back as "X - Y"), and on the last page "סה''כ" (part VAT-exempt) else "סה''כ כולל מע''מ".
- **Folders:** `<shop>\Collection\<year>\<MM>_<Month>\Invoices_*` (found by glob — October's is spelled `Invoices_Ocober`) holds the draft + real PDFs; files go to `InvoicePull\` named `חשבונית <חודש> <שנה> - <name from the invoice> <no>.pdf`, a customer with several invoices ` (<from>-<to>)` by invoice date (1-15, 16-31). Checked on October: **all 50 names identical** to the manual ones.
- **1 · draft check:** per customer pages + total, over 5,000 (user's rule: halves 1–15 / 16–end if both fit, over 10,000 → 1–10 / 11–20 / 21–end, else split where it fits), 147 (סופר ברקת — the shop owner issues it) never gets a real invoice, and the ranges for the real run as typed in Comax (spans between the excluded numbers: November → 100–126 · 128–140 · 142–146 · 148–248 · 250).
- **2 · real split:** invoices by invoice number across all real PDFs; checks — pages 1..n in a row, one customer, a total; source pages = invoice pages; the same invoice in two PDFs; no invoice over 5,000; none for an excluded customer; unique names; against the draft: every customer billed and the same total per customer (sum of parts); info: new customers (no folder in ShopCustomersCollection), names changed since the folder was made. "צור את קובצי החשבוניות ב-InvoicePull" (disabled on page/duplicate problems; confirm on any ✘) → `C:\RetailAgents\PdfTools\split.js` (pdf-lib 1.17.1 — mPDF/free FPDI can't read Comax's compressed PDFs) cuts the pages, **never overwrites** a file; each written file is read back (pages, invoice no., total) and `סיכום חשבוניות <חודש> <שנה>.xlsx` is written next to the PDFs.
- **Verified:** October (draft 184 pages / 50 customers, 5 real PDFs, 166 pages): every check matches (127 over 5,000 at 16,045.43 — true, it wasn't split), 50 files cut into a test folder in 3 s, each verified, a second run refuses to overwrite. November (live, Dec 1): draft 203 pages / 49 customers / 114,003.03; the first two real files (100–126, 128–140: 17 invoices) pass, the missing customers are listed until the rest is issued. Nothing written to November's InvoicePull yet.
- **5,000 = before VAT (Dec 1, the user — the law counts the amount before VAT):** every invoice reads "סה''כ לפני מע''מ" (a small invoice has none → "סה''כ חייב מע''מ" + "סה''כ פטור מע''מ"); the over-limit check, the draft's list and both tables use it (both amounts shown; also a column in the summary xlsx). **Bug fixed with it:** the total was the *first* bare "סה''כ <amount>", but a label can lose its words in the text (130: "סה''כ175.20" = before VAT, then "סה''כ201.76") — now the last one; November's draft total 114,003.03 → 114,163.41. October still: 50/50 names, totals equal the draft.
- **Split plan per customer (replaces the general rule):** `is_daily()` reads the draft invoice's lines in `pdftotext -table` mode (one row per line: amount … item code, line, note, date) and sums them per day, incl. and before VAT; VAT-exempt lines = items of a department whose name has "פטור" in the shop's price list (`is_exempt_items()`, BernardYahud dept 3 "פירות וירקות פטור מע"מ", cached per file) — **exact to the agora** against the footer's "סה''כ פטור מע''מ" for 127 / 141 / 249 (produce codes 30xxx/31xxx alone missed packaged produce like "תותים מארז"); when the lines don't add up to the footer, before VAT per day is proportional and the page says so. `is_split_plan()`: halves 1–15 / 16–end if both ≤ 5,000 before VAT, else thirds 1–10 / 11–20 / 21–end, else the fewest parts cut between purchase days; an empty part is folded into its neighbour; one day over 5,000 → "split by delivery notes". November: 127 → thirds (2,084.65 / 3,532.93 / 4,786.76), 141 → halves (3,128.07 / 3,391.41), 249 (bought on 19, 23, 25, 29 only; every two neighbouring days > 5,000) → four: 1–22 / 23–24 / 25–28 / 29–30 (2,428.55 / 2,690.02 / 3,110.24 / 2,880.42).
- **"העתק נאמן למקור" (Dec 1):** a real invoice may be printed as a copy (249 1–22, November — the original wasn't saved): "חשבונית מס <no> העתק נאמן למקור" is accepted as real, flagged per invoice (`copy`), listed as ℹ and shown as a pill in the table. **November 2026 split done (Dec 1, through the page):** 15 PDFs (draft + 5 ranges + 9 split invoices) → 54 invoices, every check green (48 customers billed = the draft without 147, totals equal, none over 5,000 before VAT: 81,729.86 before VAT / 94,013.87 incl.), 54 files in InvoicePull each verified, `סיכום חשבוניות נובמבר 2026.xlsx`. The split parts came out as planned (127 thirds, 141 halves, 249 four parts). New customers without a folder for the distribution: 231–250 (15).
- **Steps guide + month folder (Dec 1):** five steps at the top, the current one highlighted from what is in the folder — 1 צור תיקיית חודש (button: `<MM>_<Month>\Invoices_<Month>`, only when no `Invoices_*` exists; the year folder must exist), 2 שמור את מהלך הסרק, 3 הרץ אמת בקומקס (until no draft customer is missing), 4 צור את החשבוניות (until every file is in InvoicePull), 5 חלוקה ושליחה (manual for now). Tested on December 2026 (folder made by the button, then removed — still empty) and November (step 3).
- **3 · distribution (Dec 1)** — replaces `Distribute collection invoices.ps1` (which copies with -Force and skips customers without a folder) and the counting script: per InvoicePull file the customer number from its name (`… <no>.pdf` / `… <no> (1-15).pdf`), the folder `ShopCustomersCollection\<no> - <name>` by number; actions copy / new (a new customer: folder `<no> - <name from the invoice>` made first) / same (identical file there) / conflict (a different file of that name — never overwritten) / nocustomer / duplicate (two folders with one number). "חלק לתיקיות הלקוחות" (confirm) copies, then counts all PDFs and the month's (`חשבונית <חודש> <שנה>*`) in every customer folder before and after: after − before must equal the files copied, and the month's count must equal InvoicePull's. Steps guide: 6 steps (5 = this, 6 = sending). Tested on a scratch folder (copy, new folder, conflict kept, second run = all same). November (view only): 36 to copy + 18 into 15 new folders (231–250), 488 PDFs before, 0 of November — the user presses the button.
- **Customer folders renamed to "<no> - <name>" (Dec 1, by the user's request — so Explorer sorts them by number):** the folders from 230 on were "<name> - <no>" (sorted by name). Renamed 19 in `ShopCustomersCollection` (old → new = the same words, number moved to the front): 230 גן צבעוני · 231 חטיבת הראשונים גני תקווה - חשבון חטיבה · 232 … - חשבון מורים · 233 חטיבת ראשונים גני תקווה - חשבון הורים · 234 שחפים יזמות עסקיות בעמ · 235 מסלולים  עמותה לקידום ילדים בישראל · 236 הילית סוכנות לביטוח בעמ · 237 ליבי רן אליאנה תדהר · 238 לקסיטיצ · 239 הפועל גודו · 240 גן גפן · 241 גן דקל · 242 גן לימון · 243 גן אשכולית · 244 גן יקינטון יהוד · 245 גן עירית · 246 גן רקפת · 247 גיטי אליאס · 248 גן שיקמה יהוד. The page reads both forms anyway (`is_folder_parts()`; the first version read only "<no> - …" and would have opened 13 duplicate folders for 231–247 — caught by the user before the button was pressed). New customer folders are made "<no> - <name>". November after the rename: 49 to copy + 5 into 2 new folders (249, 250).
- **The month log (Dec 1):** `Invoices_<Month>\יומן חשבוניות <חודש> <שנה>.xlsx` — sheet "יומן" (a row per action: when, action, what happened, the checks with ✔/✘) and "פירוט" (a row per file: file, customer, target, result). The record is `.יומן חשבוניות <חודש> <שנה>.json` next to it (append only, always written); the xlsx is rebuilt from it after every action — when it is open in Excel the page warns and the next action rebuilds it. Events: יצירת תיקיית חודש; בדיקת סרק (once per draft file + its time: customers, before / incl. VAT, the ranges, the split plans with each part before VAT, the excluded); יצירת חשבוניות (files made and verified, totals, all checks, per file); חלוקה לתיקיות הלקוחות (files copied, counts before → after, new folders, the two count checks, per file); a month done before the log existed gets one "מצב לפני היומן" line (InvoicePull count, summary file). The page shows the log (newest first). November: started Dec 1 17:51 with "בדיקת סרק" + "מצב לפני היומן" (54 files); the distribution will be the first logged action.
- **4 · sending (Dec 1)** — `send_lib.php`. **The send list** is managed in the app (`recipients.php`, linked from section 4): per customer number name (as in the mail subject), contact, phone (05X-XXXXXXX), e-mail, channel מייל / וואטסאפ / לא לשלוח; add / save / remove; stored in `configDir/<shop>_invoice_recipients.json` (git-ignored). Filled once from the user's Excel (`Customers\BernardYahud\רשימת לקוחות לשליחת חשבוניות מרכזות.xlsx`, 17 customers: 4 e-mail, 13 WhatsApp; channel = e-mail when there is an address; 235 renamed "מסלולים עמותה לקידום ילדים בישראל" by the user). **The month's sends:** e-mail one per customer; WhatsApp one per phone with all its customers' invoices (116+126, 231+232, 131+186); customers on the list with no invoice that month are listed; who was sent is read back from the log. **Mail:** subject "חשבונית סופר ברנרד - <name> <no> - <חודש> <שנה>" (`IS_SHOPS[..][mailName]`), body = the user's October mail ("חשבונית/חשבוניות <חודש> מצ"ב … שמרי / ריטיילומטיקס"), the PDFs attached; sent from shimri@retailomatics.com through smtp.zoho.com:465 with a Zoho app password in `InvoiceSplit/mail_config.json` (git-ignored; `mail_config.example.json`), BCC to the sender; checkboxes (unsent ticked) + confirm; each send logged ("שליחה במייל", a row per mail). Probe: Zoho answered, TLS + AUTH reached, 535 with a fake password. November: 3 mails (234, 238, 242) + 9 WhatsApp chats waiting.
- **WhatsApp (Dec 1, run live):** Gateway action `whatsappPrepare` (C:\RetailAgents\Playwright\PlaywrightDemo\actions\whatsappPrepare.js; params phone / pdfList — PDFs under `<drive>:\RetailomaticsCloud\RetailomaticsArchive\` only, ≤ 10 / text ≤ 2,000, validated in server.js): in the debug Chrome finds the one WhatsApp Web tab (opens it if none; more than one → refuse), checks it is logged in (else a screenshot + "scan the QR"), opens `web.whatsapp.com/send?phone=972…` (an invalid number → the dialog text), refuses when the chat already has unsent text, clicks Attach and sets the PDFs on the document file input, types the text as the caption line by line (Shift+Enter), screenshots and **stops before send** — the user presses send. Selectors with fallbacks (WhatsApp Web changes); they still need checking on the live page. Website: `InvoiceSplit/wa.php` (PHP → Gateway: status — Gateway up, knows the action, Chrome connected; prepare by the plan key `whatsapp:<phone>`; job polling) and in section 4 a "הכן בוואטסאפ" button per chat (one at a time, the job's last log line shown); a finished job is logged once as "הכנה בוואטסאפ" (a row per customer, result "הוכן") and counts as done in the table.
- **WhatsApp live (Dec 1):** the user logged WhatsApp Web into the debug Chrome. Two fixes on the live page: (1) while a chat opens WhatsApp shows a "מתחיל צ'אט" popup — only a popup saying the number is invalid ("אינו חוקי" / invalid) is an error now; (2) the file input exists only after the "+" menu → "מסמך" is clicked — the PDFs go to the file chooser that click opens (`page.waitForEvent('filechooser')`). Test to the user's own number (054-6997729) with 234's invoice: chat opened, the PDF attached (2 pages), the caption typed, stopped before send — screenshot `runs�61201-190547-whatsappPrepare\whatsapp_ready.png`. **Gateway:** an action's file is now re-read on every run (`freshAction()` in server.js), so fixing an action needs no restart (the actions list is still read at start).
- **Next:** the user sends November's 3 mails and 9 WhatsApp chats from section 4.

### Series: "שינוי מחיר סדרה" — web page + Gateway action (November 25)

http://localhost/website/Series/price_series.php (also a button per shop on the Series index; shops with a series.json only).
- **Web** (`price_series.php`): shop + barcode → the barcode's series as the user cut it (`seriesApply`: sub-series A–J, "לא מסדרה" items are loose), each item's Comax price and pending fix; a checkbox per item (all ticked; "בחר את כולם" / "נקה הכל"), a new price → live preview of the ticked items (▲/▼, "ללא שינוי", "לא נבחר", how many change) → "אשר שינוי מחיר" (`price_series_save.php`, only the ticked barcodes, each checked to be in the series): the changed items get `fixPrice` in series.json (and price_fixes.json, like a card fix — it leaves when a new download shows Comax has it), items already at that price are left out, and `Series\PriceChanges\<yymmdd_His>_s<id>.json` is written: `{shop, created, series:{id,title}, newPrice, barcode, rows:[{barcode, code, name, oldPrice, newPrice}]}`. A loose item / unknown barcode → a message. **בטל** (on the change and in the recent list, only while not loaded; `price_series_cancel.php`): removes the fixes it made (only where fixPrice = its price and fixAt = its created time, so a later fix stays), rewrites price_fixes.json, deletes the file; a loaded change is refused. Verified: save + cancel on YBC #6 left series.json decisions and price_fixes.json as before. The Gateway check also asks `/api/actions` for uploadSeriesPrices — a Gateway started before it was added gets ✘ "גרסה ישנה … הפעל שוב את start_gateway.bat" (25/11: the user hit "פעולה לא מוכרת" from such a Gateway). The list on the page ("שינויי מחיר סדרה", up to 40): a checkbox per loaded change + "בחר את כל שנטענו" + "הסר את המסומנים מהתיעוד" (`price_series_remove.php`: only loaded ones; the files move to `PriceChangesRemoved`, kept, not shown — a not-loaded change is cancelled instead). Shop names on the Series pages and in the checks are the Hebrew ones (`seriesShopLabel()` in store.php: ShopHebrewName, else ShopName) — not the long Comax company name; comax_shops.json is read only to know the shop is set up in the Gateway.
- **Gateway from the web** (`Series/gateway.php`, PHP → http://127.0.0.1:3210 — server side, since the Gateway refuses POSTs from other origins): checks shown with ✔/✘ before the button is enabled — the Gateway answers, the shop is in comax_shops.json, not busy, debug Chrome connected, exactly one Comax tab of the shop and identified (`/api/status` tabs: Lk / title / green header); otherwise what to do (start_gateway.bat, start_chrome_debug.bat, log into the shop, close extra tabs) and "בדוק שוב". "טען לקומקס" → `POST /api/jobs {action: uploadSeriesPrices, params: {shop, file}}`, then the job's log is polled every 2 s; done = "המסך בקומקס מוכן — אשר בעצמך ב-V".
- **Gateway** (C:\RetailAgents\Playwright\PlaywrightDemo): `lib/priceImport.js` `importSalePrices()` = the Comax part of uploadPriceChanges moved out unchanged (sale list row → יבוא מאקסל → settings check → file A list code / B barcode / C price → date → green V → stop). `actions/uploadPriceChanges.js` calls it (its row reading unchanged); new `actions/uploadSeriesPrices.js` (params shop + file, type `seriesFile` = `^[A-Za-z0-9_-]+\.json$` in server.js validateParams) reads the PriceChanges file, refuses another shop's file or one already loaded, date = today, and writes `loaded: {at, job}` into the file after the V. **The Gateway must be restarted to know the new action.**
- Verified headless on YBC (series #6 אדג 200 מ"ל, 19.90 → 21.90, 2 items): preview, save, the file; checks with Bernard's tab open: ✔ Gateway, ✔ Chrome, ✘ no YBC tab (open: סופר ברנהרד) → button disabled; loose item and unknown barcode messages. YBC's series.json / price_fixes.json restored after the test. Not yet run in Comax (needs a YBC tab, and the refactored uploadPriceChanges hasn't been run since the move).

### PriceCompare — "השוואת מחירים ממוקדת" (November 25)

http://localhost/website/PriceCompare/ — a shop's top sellers against **one branch of one chain**, by barcode; a report like `Z:\...\BernardYahud\Profitability\10_October\השוואת מחירים ברנרד מול שופרסל שלי אוקטובר 2026.xlsx`.
- **Shops' Hebrew names**: `ShopHebrewName` in `configDir/shops_V2.json` (25/11/2026: סופר ברנהרד, יוסי בן כהן, קאנטרי מבשרת, מזוז חולון, מיי שופ) — the one place for a shop's name for people. `pc_shop_labels()`: ShopHebrewName, else the Gateway's Comax company name (`comax_shops.json` `name`, the legal name Comax shows — only BernardYahud / YBC, and the Gateway matches the Comax tab by it, so it is not edited) without בע"מ / ח.פ, else ShopName.
- **Page** (`index.php`): shop (shown "סופר ברנהרד (BernardYahud)"), "שם החנות בדוח" (filled from the Hebrew name, can be changed), the sales file (Comax "דוח מכירות" xlsx/xls, uploaded), how many top products (default 300), chain → branch (`api.php`: `catalog_stores` in cpd.sqlite — every store in the country; the chain's `excludeStores` left out) → "חשב" (`run.php`, progress streamed, then the summary + "הורד את הדוח").
- **The branch's prices are downloaded ad hoc, only that branch**: `C:\RetailAgents\PriceTransparency\store_prices.js <chain> <store>` — the store's latest PriceFull via `portals.js` → `data/store_prices/<chain>-<store>.json`, reused the same day; nothing goes into cpd.sqlite. 3–10 s a store (tested: Shufersal 93, Rami Levy 11, Victory 25, Yohananof 23, Carrefour 126).
- **Sales file .xls**: a real Excel 97 xls is read as is. An ".xls" that is a web page (Comax / Excel HTML export, UTF-16) is converted to UTF-8 and read as HTML (`pc_html_table`; numbers with thousands commas parsed by `pc_num`; ~25 s for 8 MB). Excel's "web page" save (the .xls is a 20 KB frame and the data is in the "<name>_files" folder, like `10_October\דוח מכירות אוקטובר 2026.xls`) cannot be read from the upload alone → a message: open in Excel and save as xlsx. Verified: the October sheet001.htm as .xls = the xlsx (3,423 items, 85,044 units).
- **Shop price** = SalesPrice from the shop's price list (`clFindPriceList`); a shop without one is compared at its average price (a note says so). Average price = net sales / qty.
- **Products**: top N by net sales, departments קצביה / פירות וירקות and codes 999/888 left out; same barcode rows added up; leading zeros ignored.
- **Report** (`lib.php` `pc_write_report`, PriceCompare/output/<run>/, git-ignored): סיכום (formulas), השוואת מחירים (A–P, formulas J/K/L/N/O/P), הפסד פדיון (the branch dearer: (their − own) × qty, biggest first). Same price = within 5 agorot, the difference rounded to 2 decimals in both PHP and the formulas (so the page and the file agree). Unlike the October report: one branch, no fallback branches.
- **Summary wording (25/11):** the two % lines say "+ = <shop> יקר יותר, − = <shop> זול יותר" and, beside the number (page; column C in the file, a formula), in words: "סופר ברנהרד יקר ב-0.5%". "סה"כ מוצרים בניתוח (ללא פירות, ירקות ובשר)" and the page's line under the title say what was left out. New line after the two baskets: **"הפסד פדיון חודשי"** = Σ (branch price − shop price) × quantity sold, over the products the shop sells cheaper (= the total of the הפסד פדיון sheet; in the file `=SUM('הפסד פדיון'!K…)`), highlighted on the page, explained in a note.
- Verified: Bernard October 2026 vs שלי יהוד-סביונים, top 300 → 181 found (the October report: 182 in Yehud), page and recalculated file give the same 14 numbers; headless end to end with the download.

### WaFetch: wait for the messages sent while offline (November 25)

YBC run 25/11 16:32 (window until 16:31) saved nothing after 13:08 — the photos at 15:03/15:07 and their replies (15:03, 16:04) were missing. Measured: at "ready" the chat ended at 13:10; the messages sent while the session was offline arrived ~30 s later, in batches — the run had already read the chat. WhatsApp's own flag (`OfflineMessageHandler.isResumeComplete()`) is already true at ready, so it can't be used. `index.js` `waitForOfflineMessages()` (after ready, before the client is handed over): waits until the number of messages stops changing for 12 s, at least 35 s after ready, at most 90 s; the WaFetch page shows "מחובר — ממתין להודעות שהגיעו בזמן הניתוק… (N שנ')". A run is ~35–60 s longer. Verified: connecting took 58 s and the chat ended at 16:04.

### WaFetch on a slow connection: retry "reading 'Socket'" (November 19)

User's run on a weak line (BernardYahud, 19/11 15:26): 4 images saved, 6 "image download failed", 1 without a price. The next three starts failed within ~6 s with `Cannot read properties of null (reading 'Socket')` in whatsapp-web.js `Client.inject` — the page answered but WhatsApp's modules (`WAWebSocketModel`) hadn't loaded yet. `index.js`: that error (also `Store` / `default`) is now a transient start error; 4 attempts, waiting 10 / 20 / 30 s between them. `web-run.js`: when the start still fails, the page says WhatsApp didn't come up after several attempts — probably a slow or broken connection. Not reproduced live.

### WaFetch: WhatsApp logged out → "חבר את WhatsApp מחדש" (November 21)

The real cause of the 19–21/11 failures ('Socket', 'Page.navigate timed out'): the fetcher's
session was logged out, and WhatsApp Web now sends a logged-out browser to
`web.whatsapp.com/login/`, which whatsapp-web.js (1.34.7; 1.34.8 too, tried and reverted) doesn't
know — it fails and never emits a QR. Fixed by linking by hand: `relink.js` opens a visible
Chrome with the session profile; scan the QR; it closes itself once the chats load (10 min max).
- `index.js`: when `initialize()` fails on a `/login` page → an error with `userMessage` /
  `loggedOut` (no retries): "WhatsApp מנותק — צריך לסרוק QR מחדש…"; `web-run.js` passes `loggedOut`.
- WaFetch: a "חבר את WhatsApp מחדש (QR)" button on that error, and a permanent link under the
  download button → `api.php?action=relink` (refused while a download runs) → `relink.js`
  (log: `output/web/relink.log`). The refusal was seen working; the button's window and the
  logged-out message were not run end to end (the session was linked by then).
- After relinking, the first run (YBC, 21/11) got only the last day: the phone did not answer the
  older-history request within 30 s (a newly linked device — the phone is still sending its
  initial history). `loadMessagesBack` now asks the phone up to 3 times (`PHONE_REQUESTS`, 30 s
  each) before stopping. (Also retried now: "Runtime.callFunctionOn timed out" / "Page.navigate timed out" — a
  start that hung ~3 min on 21/11 11:45, demo group; WhatsApp itself was fine right after.) The next run still got only the last day — the phone answered none of
  the 3 requests (the request was sent without error).
- Manual way round it: `node relink.js --open` / WaFetch link "פתח את ה-WhatsApp של ההורדות"
  (`relink` action with `open=1`): the fetcher's WhatsApp Web in a visible window, left open until
  the user closes it — open the group, scroll up, "get older messages from your phone" until the
  start of the window, close, run again (the messages are then in the session's local store).
  Opened through the action on 21/11; whether the next run then reads the older messages is untested.

### Comax Gateway (RetailAgents/Playwright/PlaywrightDemo): the dashboard lists the last 10 runs

`MAX_JOBS_LISTED` in `gateway/server.js` 50 → 10 — only the list; older runs stay in `runs\` (log and files). A running or queued job is always among the newest, so the dashboard's activity refresh is unaffected. Takes effect when the Gateway is restarted (`start_gateway.bat`).

### New products screen: suggested departments, price by department margin for all rows (November 21)

`commercialLayer/verify_new_products.php`, two header buttons next to "Calculate Margins":
- "🏷 המלץ מחלקות" — rows without a department → `suggest_departments.php` (POST JSON {shop, names})
  → `npClassifyDepartments()` (NPharmonized/dcl_classify_lib.php, gpt-4.1-mini, the shop's
  `<shop>_Departments.json`; only the shop's departments are accepted). The name: ItemERPName, else
  ItemName. Filled through the table (source 'suggest' → DepartmentMargin follows, the row is dirty),
  shown blue + italic (`htSuggestCell`) until accepted: "✔ אשר מחלקות מומלצות (N)" (shown while
  there are suggestions) accepts all, a double-click on a blue cell accepts it, a hand change too.
  (`cells()` returns `className: ''` for an accepted cell — Handsontable keeps a cell's last
  className otherwise; that bug made the first version look as if nothing was accepted.)
  The blue is only a mark — a suggested department is saved like any other.
- "💲 חשב מחיר לפי מרווח מחלקה" — every row with a department margin and a purchase price gets the
  per-row button's price (`priceByDepartment`: cost / (1 − margin) × 1.18, to the nearest whole shekel from 100 ₪, else to the nearest 10 agorot — the user rounds further if they want; was up to a whole shekel, which on a 2 ₪ product made a 25% margin 46%);
  rows that already have a sale price only after a confirm.
Checked: the endpoint (4 names → dairy / alcoholic drinks / toiletries / produce) and both buttons
headless on the 21/11 Tnuva new-products file (שמנת סנטור → מצרי חלב ומצוננים 25% → 3), not saved.

### CPD search by the end of a barcode (November 21)

Invoices (e.g. Tnuva) print only the last digits ("14761049"); CHP found the product by them.
`CPDClient::card($barcode, &$suffixMatches)`: not found as is, 6–11 digits → `products.barcode LIKE
'%<digits>'` (leading zeros dropped; ~30–45 ms on ~158k products): one product → its card (with
`suffix_of`); several → null and `$suffixMatches` ([{barcode, name}], max 20). `searchPrices()` returns
`suffixOf` (found by the end) or `suffixMatches` (several). The CPD panels in
`verify_new_products.php` / `verify_price_changes.php`: "נמצא לפי סיומת: X ← ברקוד מלא Y", or "הסיומת X
מתאימה ל-N מוצרים — בחר את המוצר:" with the barcodes and names — a click searches that full barcode.
CPDNamer and NP stage 2 get the single-match case through card(). Checked: 14761049 → 7290014761049
תנובה שמנת חמוצה 15%; 100007 → 5 products listed. Shared suffixes are not rare: 6 digits often,
8 digits — 238 cases in CPD. The panels themselves not yet clicked through.

### Commercial layer: price list made from the Comax items file, by a button (November 21)

The base of the invoice-scan upgrade's commercial part. Updating a shop's prices is two user steps:
1. Comax Gateway "ייצוא פריטים מורחב" → `Z:\RetailomaticsCloud\RetailomaticsArchive\<shop>\ProductsList\רשימת מוצרים ומחירים ddmmyy hhmmss.xlsx`;
2. Invoice Scan start screen, after choosing the shop: "עדכן רשימת מחירים מקובץ פריטים" →
   `commercialLayer/update_price_list.php` → `clMakePriceList()` makes
   `commercialLayer/price_list_files/<shop> ddmmyy_hhmmss.xlsx` (the time = the items file's download
   time) in the manual files' 7 columns: פריט | שם פריט | ברקוד | מחלקה | שם מחלקה | מחיר מחירון 1 |
   מחירון קניה אחרונה (codes as text). The card shows the price list in use and the newest items
   file, and warns when the items file is newer. Pressing again for the same items file says it is
   already up to date. All shops' price lists stay in price_list_files.
- `commercialLayer/price_list_source.php`: `clFindPriceList($shop)` — the shop's newest price list in
  price_list_files: a made one by the time in its name, a manual one (`<shop>*.xlsx`) by file time.
  `clPriceListColumns()` — columns by the header row (שם פריט / ברקוד / מחלקה / מחיר מחירון 1 / מחירון
  קניה אחרונה); without headers → the shop's `PriceListColumns`; only some → a clear error (the Gateway
  export's columns differ: name 3, barcode 4, dept 5, price 12, cost 13 — never read by number).
- Used by `harmonizedFlow/step5_commercial_layer.php` (normal mode; demo unchanged),
  `process_commercial_layer.php`, `retrieve_commercial_layer.php`; the verification screens show
  "מחירון: <file> — לפי קובץ הפריטים מקומקס מ-<date time>".
- Gateway: BernardYahud's `exportPriceList` = "1 - מכירה ראשי" (comax_shops.json) — the export
  refused without it.
- Verified over HTTP: Bernard's price list made from the 21/11 16:59 items file (8,164 items, ~10 s),
  a second press says up to date, a shop without an items file gets the message; the commercial
  layer then takes `BernardYahud 211126_165906.xlsx` (columns 2/3/4/6/7). Compared with the April
  manual file: of 7,213 barcodes in both, names / prices agree except what changed in Comax since.
  Not yet run on a real invoice.

### Demo mode: WhatsApp download → NP → Comax Gateway in a separate folder (November 21)

For showing the system to prospective customers on a demo WhatsApp group without touching a
shop's real folders. One folder for everything: `Z:\RetailomaticsCloud\RetailomaticsDemo\`, the
same structure as `RetailomaticsArchive`.
- NP start screen: checkbox "הדגמה" (per run, `demo=1`), carried index → WaFetch → confirm →
  process_whatsapp (`wa_source.php`: `npIsDemo()`, `npWaShop()`).
- WaFetch: a demo is the WaFetch shop "<shop> - הדגמה" (`waf_demo_shop`, `WAF_DEMO_SUFFIX`) — its
  images folder `RetailomaticsDemo\<shop>\WhatsAppImages` (`waf_images_dir`), its own "taken by NP"
  record, queue slot and archive (`web-run.js` now names the archive folder by shop). The NP bar
  shows "הדגמה — תיקייה נפרדת". A demo run never moves a group's "last run" (`lastEnd`) and never
  links a group to a shop (`api.php`) — so a demo on a real group doesn't change the next real run.
- confirm.php: `np_dir` under RetailomaticsDemo; the later stages follow np_dir.
  stage_dcl_save.php: a demo doesn't add to the shop's real waiting-for-price list.
- Gateway (RetailAgents/Playwright/PlaywrightDemo): checkbox "הדגמה" next to the date in the import
  section (kept in localStorage) → `/api/dcl?demo=1` and `uploadNewProducts` param `demo` →
  `npFiles` `shopDir/npDirForDate/listDcl/findDclForDate(..., demo)`. The real shop's Comax tab is
  used; the user doesn't click the green V. Other actions (giyul, products export) unchanged.
- Verified: paths, NP start (checkbox), WaFetch in NP mode (demo shop, badge, demo carried),
  confirm.php (NP folder created under RetailomaticsDemo, images read from the demo folder); the
  Gateway's paths by a node call and its page script parses — the Gateway must be restarted to load
  the server change. A full demo run (download → NP → Gateway import screen) was done by the user on
  21/11/2026 and worked.

### Invoice Scan: barcodes checked on the confirm screen (November 24)

A misread barcode used to show up only on the new-products screen. Now confirm.php checks every
barcode as the screen opens and as it is edited (InvoiceScan/barcode_check.php). The NUMBER decides
(the user: "the text can be very wrong"); in this order:
0. the shop's code table for the chosen supplier (code_map.php) → no colour, tooltip = the Comax code;
   a supplier with "internalCodes" (Globrands): its codes of up to 6 digits are its own, no colour.
1. the shop's price list (DemoPriceList in a demo): as is → no colour; as the END of a barcode
   (5–11 digits; Tnuva prints 5) → purple, double-click puts the full barcode (undoable). Several
   candidates and exactly one within ±35% of the invoice price → that one; else orange, the tooltip
   lists them (ordered by the row text — the text only orders, never decides).
2. CPD: as is (8+ digits; a shorter code there is a chain's own) or as the end of a full barcode
   → light blue: not in the shop, known (a new product to the shop). Several → orange list.
3. found nowhere, 12–14 digits, wrong check digit → red (misread). (8 digits is not checked: it is
   usually the end of a barcode.)
4. found nowhere otherwise → orange: check against the photo.
The price: the row's net unit price (line total / qty) against the price list's cost — under half or
over twice → an orange frame, "the price doesn't fit this product" (a number that fell on another
existing product). Needs a cost in the price list. The names (price list / CPD) are only the tooltip.
The line above the rows is the legend: each kind with its colour and count. A supplier change checks
all again; a price change checks that row again. The price list is cached per file
(work/plcache2_<md5>.json: barcode → [name, cost]; first check after a new list ~2 s, then ~0.1 s).

### Demo mode in Invoice Scan (November 23)

Checkbox "הדגמה" on the start screen (InvoiceScan/index.php) → batch `demo` → each work file `demo`
(common.php `scan_batch_build_docs`) → approve.php sets harmonizedFlow `demoMode` (the old flow's
flag) → everything after it follows. Badge "הדגמה" (`scan_demo_badge`) on the reading, the list, the
document and the open-batches table. The same preProcessDir. In a demo:
- Prices: the newest `commercialLayer/price_list_files/DemoPriceList ddmmyy_hhmmss.xlsx`
  (`clFindDemoPriceList`, any shop, the same format as a shop's price list) — step5 and the verify
  screen's Retrieve; the screens show "מחירון הדגמה: …". None: an InvoiceScan demo stops with a
  message; the old harmonizedFlow Demo card still falls back to preProcessDir/Demo.
- The code table (code_map.php) is read, never written (`cmUpdate` dry, already so for demoMode).
- The archive: `invDemo(true)` (invoice_archive.php) → `Z:\RetailomaticsCloud\RetailomaticsDemo\<shop>\Invoices\YYYY\MM_Month\dd-mm-yy IN\`
  (`invRoot`), never ZpendingDir — Z down → an error, the files stay in place. approve.php's letter
  also skips a real document's letter of that day; discard.php → the demo's Discard folder.
- Everything else is as a real run, on purpose: the work copies stay in commercial_invoice_files,
  BOpack packs them into toBackOffice and the Gateway prepares them in Comax up to the final V
  (the user's choice: before a demo the user empties the work folders by hand, and after it cleans
  them again by hand).
- suppliers.json still learns a supplier's ע.מ. on approval (as a real run).

### Series module, step 3: "תן מחיר לפי סדרה" on NP's final screen (November 21)

The user reached YBC's final screen expecting it (21/11) — it wasn't built yet; the X rows showed
0.00 there (the file itself kept "X"). Built:
- `stage_dcl.php`: a row whose price (F) isn't a number is status `x` ("X — מחיר לפי סדרה", not
  FTP, not "below the minimum"); its price cell is a checkbox + price field (`price[row]`) +
  hidden `noprice[row]`. A box above the table: "N מוצרים במחיר X" · כולם · "תן מחיר לפי סדרה".
- `series_price.js` (shared): asks `series_price_api.php` (→ `Series/store.php`
  `seriesPriceOptions()` → `seriesCandidates()`) and opens under each row its options — series /
  single items with price, size, conflict prices, examples — "עדכן מחיר לפי סדרה" puts the price
  in the row; or type a price; or "ללא מחיר — יחכה למחיר". Saving with X rows still open asks,
  then marks them "ללא מחיר".
- `stage_dcl_save.php`: a typed / chosen price goes to F; "ללא מחיר" rows are removed from the
  final file, added to `{shop}\ProductsList\Series\waiting_price.json` (`seriesWaitingAdd`), and
  listed with "📋 העתק להודעת WhatsApp": "למוצר <ברקוד> <שם> אין סדרה מתאימה ולכן לא נקבע לו מחיר".
- `Series/waiting.php?shop=` — the waiting list (remove when priced); linked from NP's start
  screen (per shop, with the count) and from the series screen.
- `NPharmonized/series_fix.php?shop=&date=[&root=]` — the same pricing for an NP file already
  saved (`_DCL.xlsx` with X rows), then saves it again. For YBC 21/11 (7 X rows).
- The product name is editable on both screens (series_fix.php writes it to B); changing it (e.g.
  adding the weight read on the photo) searches that row again — "דוריטוס שום עם טוויסט" + "55 גרם"
  moved the 55 g Doritos series (6.90) from 3rd to first (checked headless).
- **Renaming a price-list item** (`Series/rename.php?shop=&q=<barcode / name>`, linked as "שנה שם / צרף
  לסדרה" from every single-item option and from the series screen): an item the chain named a
  little differently ("דוריטוס חמוץ חריף 55 ג׳") gets the shop's name; the decision `rename` (per
  barcode) makes `seriesSplit($shop, $drive, true)` rebuild the split from the same download
  with the new name (~6 s; no History, the previous changes kept), so the item joins its series.
  `Series
ame_fixes.json` for the Gateway: `{"shop","updated","fixes":[{"barcode","code",
  "oldName","newName","created"}]}`; a rename is dropped once a download shows Comax has the name.
  A series card save keeps a rename. Tested on YBC (into series 478, 7 items; NP option 1 became
  that series) and cancelled.
- **Message to the shop owner** (`NPharmonized/series_summary.php`): after saving (final screen and
  series_fix.php) a box "הודעה לבעל החנות" + "📋 העתק להודעת WhatsApp": each product priced on
  the screen — price — "כמו <the series product most like it, not itself> (סדרה של N מוצרים)" or
  "מחיר שנקבע ידנית"; then the products left without a price. The chosen option is kept per row
  in `source[row]` (series_price.js; typing a price clears it; options carry `like`). Checked
  headless (source set / cleared) and the text by a unit call; not yet after a real save.
- **Notes in the final file, column H** (the Comax import reads A–G only — ArrChoose in the Gateway):
  a row priced by a series option (source set) gets "שונה על פי מחיר סדרה"; below the last product,
  "מוצרים שירדו בגלל חוסר מחיר : <name> <barcode>" then one dropped product per row (`npWriteDroppedFooter`,
  `series_summary.php`; a later save keeps the earlier list). Both save screens. Tested on a copy of
  the YBC 21/11 file. That file itself was saved before this (no notes); its 3 dropped products are in
  the waiting list. Open question: whether Comax's import shows the footer rows (A–G empty) as rows.
- `seriesCandidates()` fallback: when nothing has the same brand + first word, series / single
  items whose names contain the product's first word with a fitting size, marked `loose` ("התאמה
  חלשה"). Needed because NP names carry CPD's brand (דוריטוס) while YBC's list says "-עלית" and
  "חטיף דוריטוס". YBC 21/11: 5 of 7 X products got options (2 have nothing alike in the list).
- Verified: the API (0.4 s), the final screen on a copy of the 21/11 stage-2 file (7 X rows, the
  box, no PHP errors), series_fix.php clicked through headless (options shown, a price set,
  "ללא מחיר" set) — not saved; the save paths (final file, waiting list) not run yet.

### CPD: three more chains (fewer products CPD misses)

**Why:** products that CPD lacked but CHP showed at Netiv HaHesed and Wolt Market.

**What** (`C:\RetailAgents\PriceTransparency`): `chains.json` + a `wolt` adapter in `portals.js`
(public site, no login: `wm-gateway.wolt.com/isr-prices/public/v1`, a page per day; a store missing
from the newest day is looked up up to a week back).
- **וולט מרקט** — 8 stores (6 Tel Aviv, 2 Jerusalem; the test venue / CLOSED excluded).
- **דור אלון (AM:PM, אלונית)** — 32 stores (31 Tel Aviv), Cerberus user `doralon`.
- **מחסני השוק** — 12 stores (Jerusalem), Laib catalog.
- Distinct barcodes with a price: 77,077 → 85,301 (+8.2k: Wolt 1.9k, Dor Alon 1.5k, Mahsanei HaShuk
  5.0k not in any other chain); products 121k → 128k. Real DB updated 18/11 (`node update.js wolt
  doralon mshuk`, 70 s); the daily update / weekly catalog include them from now on.
- `cpd_client.php`: a store name that starts with its chain's name ("וולט מרקט | פלורנטין") is
  shown without repeating it.
- **The national catalog** (`catalog.js`, barcodes + names for NP, all stores in the country) reads
  every chain in `chains.json` — 11 until 18/11, now 18. New `catalogOnly: true` (update.js skips
  it): chains with no store in Tel Aviv / Jerusalem, read only for barcodes and names — **פוליצר,
  סטופ מרקט, סאלח דבאח**. Also added **סיטי מרקט** (binaprojects; its "ראשל"צ ירושלים 120" store is
  excluded from the regions — Rishon LeZion, the name put it in Jerusalem). Catalog run for the 7
  new chains: 315 stores, 24.7k barcodes new to CPD; products 128,567 → 148,400.
- **Added later on 18/11 with the gov.il details the user gave:** **פז / יילו** (Cerberus `Paz_bo`,
  public password from gov.il) — 242 stores nationwide, 34 in the regions (14 TLV, 20 JLM); **נתיב
  החסד** (new `netiv` adapter: app.netiv-hesed.com, public, one day's files per page `?Date=`,
  downloads `/Prices/Download?fileName=`; Shemi group — נתיב החסד, ברכלטוב, שירה מרקט, one chain id)
  — 91 stores nationwide, 6 in Jerusalem. Catalog: 3.5k barcodes new to CPD (Netiv 3.2k);
  products → 153,344. 20 chains in all.
- **חצי חינם** (new `hazi` adapter: shop.hazi-hinam.co.il/Prices, public; `?t=3` the store list
  "StoresFull…", `?t=1&d=<day>&p=<page>` the day's price files a page at a time; the earlier probe
  missed it because the default page lists only the newest 50 price files) — 13 stores, none in the
  regions → `catalogOnly`. Catalog: 6.4k barcodes new to CPD; products → 158,212. 21 chains.
- **Stores late by a day or two are not mentioned** (user, 18/11: only from 3 days). `update.js`: a
  store with no price file this run is skipped quietly (keeps its last prices), no longer an
  "Errors" line; `Prices/index.php`: the "מפגרים ביום-יומיים" line is gone, "no PriceFull file"
  entries of older runs are filtered from the failures list. The warning stays at CPD_WARN_DAYS = 3
  (Prices page and NP's stage 2); hidden after 14 days as before.

### NP for several shops at once (WhatsApp group mode)

**Why:** NP runs of two shops collided in three places: the one image folder of the group
download (a second download archived the first shop's images, or NP took the other shop's), the
single WhatsApp connection (a second run refused), and the barcode stage's results kept in the PHP
session (shared by all tabs: one shop's reading could be saved into the other's folder, and the
session lock made other tabs wait during a reading).

**What:**
- **A folder per shop:** group downloads go to the fetcher's `output\images\<shop>` (NP's shop, else
  the shop the group is linked to, else `ללא חנות`). `WaFetch/config.php`: `waf_shop_key()`,
  `waf_images_dir()`, `waf_inbox_files($shop)`, `waf_inbox_shops()`; "taken by NP" is per shop
  (`output\web\consumed\<shop>.json`); the archive is `output\archive\<shop>\<time>`.
  `NPharmonized/wa_source.php` `npWaImagesDir($source, $shop)`. Kept in the fetcher's folder, not
  on Z: it is a temporary staging folder (NP copies the images to the NP folder on Z); a partial
  or cleared download should not sync to the cloud.
- **A queue for WhatsApp** (one linked device = one run at a time): `web-run.js` waits as
  `queued` until `output\web\whatsapp.lock` is free and it is the oldest waiting run, then takes
  it. The page shows "WhatsApp בשימוש: מוריד עכשיו ל-<shop> (…). ההורדה שלך תתחיל אוטומטית"
  and continues by itself. A lock whose process died, or whose run ended, is taken over. One
  active run per shop (a second one for the same shop is refused). The WaFetch page lists the
  active downloads. `npm start` (the CLI) does not use the queue — don't run it during web runs.
- **Clearing a shop's folder from the page:** "🗑 נקה את התיקייה" moves the images to
  `output\archive\<shop>\<time>-cleared`; "המשך ל-NP עם התמונות האלו, בלי הורדה" replaces "דלג".
- **Barcode stage without the session:** `stage_br.php` saves its results to
  `%TEMP%\np_br\<id>.json` (`NPharmonized/br_run.php`, id in a hidden field `br_run`);
  `stage_br_save.php` reads that run's file and deletes it. Files older than 2 days are removed.
- **First real queue test (18/11):** YBC ran, BernardYahud waited and started 13 s after YBC
  ended, then failed while WhatsApp Web was starting: `Protocol error (Runtime.callFunctionOn):
  Execution context was destroyed` in `Client.inject` (the page reloaded during the library's
  setup; once in 27 runs, the only one right after another session closed). Fix: `connectWhatsApp`
  retries such start errors (and the stuck-login case) up to 3 attempts on a fresh browser, 5 s
  apart, with "מנסה שוב (ניסיון 2 מתוך 3)" on the page (`hooks.onRetry`); a run that waited in the
  queue pauses 5 s after taking the lock so the previous browser has fully closed.
- **Images from before the window** (fetcher `associatePrices`): an image sent before the start
  whose price reply ("השב") is inside the window is now downloaded too, with the reply's serial (so
  it sits in NP's order where the price was given) and its own time in the file name. If its
  download fails: `unmatched` reason `early image download failed` with the reply's time/text, the
  price and the file name to save it under — a red box at the top of WaFetch's result ("צריך לחפש
  ולהוריד ידנית") and a 🚨 block in `npm start`'s summary. Tested with fake messages (stubbed
  download): in-window reply, caption, early image saved, early image failed, two replies to one
  image (first wins). Not covered: a reply whose quoted message can't be resolved at all (only
  logged, as before).
- OpenAI calls are not queued (decision): each shop's reading sends one request at a time, so two
  or three shops are far below the rate limits.
- **Verified:** PHP lint; WaFetch page in standalone and NP mode; `image.php` refuses paths out of
  the folder; the queue code from `web-run.js` in a scratch harness — 4 runs ran one at a time in
  arrival order, the waiting message names the shop holding WhatsApp, a stale lock is taken over.
  That test found Windows refusing the status file's rename while another process reads it
  (EPERM) → `save()` retries and finally writes in place. Not run: a real download, and two NP
  runs end to end.

## Recent Updates (November 8, 2026)

### NP stage 2 reads prices from CPD instead of chp.co.il

chp.co.il stopped answering headless requests (ERR_EMPTY_RESPONSE), so `chp_scraper.js` returned nothing and every barcode came out NA. NP's stage 2 (`NPharmonized/stage_chpf.php`) now reads **CPD — Chain Price Database**: the chains' official price-transparency files, downloaded by `C:\RetailAgents\PriceTransparency\update.js` (11 chains, the Tel Aviv stores, ~10 min) into `data\cpd.sqlite`. Manual check page: `Prices/index.php` (http://localhost/website/Prices/).

- **Same contract as CHP.** `commercialLayer/cpd_client.php` (`CPDClient`) has the same `searchPrices($barcode, $city)` as `CHPHeadlessClient` and returns the scraper's shape (`productInfo` "name (יצרן/מותג: X, ברקוד: N)", `productName`, `prices[{store,address,price}]`), so `parseCHP()` and stages 3/4 are unchanged: B = name, C = CPD's barcode, D/E = max/min, `"NA"` when not found. `$city` is ignored (CPD = Tel Aviv only). A barcode with its leading zeros dropped by the chains is still found.
- **How many stores (November 25, 2026):** an out-of-range warning ("גבוה ממקסימום / נמוך ממינימום … ב CPD") ends with **"(X)"** — the number of stores the min / max come from (the region's price rows; for a national range, the catalog's store count), so one store's price is not read like a whole market's. `parseCHP()` returns `stores`; stage_chpf writes it to column **L** (working data, like K), stage_dcl and stage_dcl_save read it there (warnings, FTP reasons, the WhatsApp copy), and the final save clears L.
- **Switch back:** `const NP_PRICE_SOURCE = 'cpd'` at the top of `stage_chpf.php`; `'chp'` restores the old scraper call (left in place).
- **Product name (column B) by AI**, CHP style "product, size, brand": `commercialLayer/cpd_namer.php` (`CPDNamer`) sends all the chains' names for a barcode (chains cut names at ~20 chars; their "manufacturer" field is mostly the legal supplier/importer, not the brand) to OpenAI (`gpt-4.1`, key from `AIocr/config.json`), 25 barcodes a call. Each barcode is named **once** and kept, as its parts (product, size, brand), in `C:\RetailAgents\PriceTransparency\data\cpd_names.sqlite` — the base for other naming styles per customer later. On an AI failure the stage shows a warning and uses the longest chain name + size. October 2026 (Bernard, 167 products found): ~$0.10, ~35 s for all; later runs read the cache.
- **Stale data warning** in stage 2 when CPD wasn't updated today (the run continues).
- **File names and columns unchanged** (`_BR_CHPF.xlsx`, `_DCL.xlsx`); only the on-screen labels say CPD instead of CHP (stages 2–4 and the stage-1 button).
- **Coverage check** (Bernard, October 2026, 187 barcodes): 167 found (89%); the misses are imports/niche/pet food no Tel Aviv chain sells. CHP had a few of those (its own catalog), CPD has some CHP lacked.
- **Not switched yet:** the CHP panels in `commercialLayer/verify_new_products.php` / `verify_price_changes.php` (invoice scanning) and the standalone `CHPfetch/` and `commercialLayer/chp_search.php` — next step, same one-line swap to `CPDClient`.

## Recent Updates (November 5, 2026)

### `WaFetch/` — web page for the WhatsApp group image download, step 1 of NP's WhatsApp mode

**Why:** the image download from a WhatsApp group was `npm start` in
`C:\RetailAgents\WhatsAppMessageFetcher`: typing the group name, the start and end times and the
"messages for me" names in a CMD each time, unclear results, and then copying the images by hand
from the fetcher's `output\images` to `whatsapp_app\whatsapp_images` for NP.

**What:**
- **`WaFetch/index.php`** (http://localhost/website/WaFetch/) — saved groups (added by typing the name
  as it appears in WhatsApp; no WhatsApp search), time window with date/time pickers (default: from
  the group's last run until now; a new group asks for the start, with quick picks), editable
  "messages for me" names (default שמרי, שימרי). Live progress (connecting → QR in the page if
  WhatsApp asks → loading messages → downloading), then: counts, the messages for you, thumbnails of
  the saved images with their price, the images not saved and why. Opens `output\images` in Explorer
  with large icons.
- **`WaFetch/api.php`** (status / add_group / remove_group / fetch / open_folder), **`lib.php`**
  (settings, background start of `web-run.js` via `start /B`, one run at a time), **`image.php`**
  (thumbnails from outside the web root), **`config.php`** (paths + "taken by NP" tracking, shared
  with NP). Settings and run folders: the fetcher's `output\web\` (gitignored there).
- **Access:** WaFetch starts programs and opens windows on this computer — refused unless the request
  comes from the computer itself and not through the ngrok tunnel (X-Forwarded-For).
- **Fetcher side (RetailAgents repo):** `index.js` is also a module (hooks for QR/progress/images,
  configurable names); `web-run.js` is the page's runner: finds the chat by name (exact name wins,
  otherwise the only chat containing it; otherwise stops and lists the candidates), loads history
  back to the start (asking the phone when needed), saves priced images to `output\images` after
  moving the previous run's to `output\archive\<time>`, writes `output\results.json`.

**NP harmonized:** "אופן איסוף תמונות" now has three options — ידני / **WhatsApp — הורדה מקבוצה**
(default) / WhatsApp Business (the webhook, unchanged). New `wa_source` field (`group` | `webhook`,
missing = `webhook`) next to `harvest_mode=whatsapp`; `NPharmonized/wa_source.php` maps it to the
folder: the fetcher's `output\images` or `whatsapp_app\whatsapp_images`. One source per run (each
numbers its images from 1). "הורדה מקבוצה" goes through WaFetch first (NP bar with shop/date,
"המשך ל-NP" after the download, "דלג" when the images are already there), then `confirm.php` /
`process_whatsapp.php` read the chosen folder. A group is linked to the shop on its first NP run;
that shop's groups come first. `process_whatsapp.php` records the images NP took
(`output\web\consumed.json`); a new download warns before archiving images NP never took.

**Verified:** chat lookup and the not-found message through the API; headless click-through of NP →
WaFetch → "דלג" → confirm.php (source + folder + 6 valid images) and of the webhook option (root
letter Q, so no NP folder was created). A full real run (download → המשך ל-NP → processing) was done
by the user on the standalone page; the NP processing step itself is unchanged apart from the folder.

## Recent Updates (September 26, 2026)

### `whatsapp_app/MessageFetching.php` — batch-order price matching + "series" placeholder

Two additions to how a captionless image's price gets resolved (builds on the two-pass
forward/backward caption borrowing from Aug 10 — see §4 below), driven by the same customer
sending images and prices as **separate batches** rather than one image+text pair at a time:

- **Pass 3 — positional/order matching.** When all images arrive uncaptioned and all prices
  arrive as separate number-only texts (in either order — a batch of texts can land entirely
  before or entirely after the batch of images, since large photos take longer to upload), forward
  and backward adjacency find nothing. New third pass: whatever's left uncaptioned after passes 1–2
  is paired purely by **arrival order** — 1st leftover text ↔ 1st leftover image, 2nd ↔ 2nd, etc.
  Adjacency (passes 1–2) still always wins first, so a normal image-then-its-price pair is
  untouched by this. Verified with the user's own worked example (texts arriving as 3rd/7th/8th
  message paired correctly with images arriving as 10th/11th/13th) plus a mixed adjacency+batch
  case.
- **"Series" placeholder ("X").** Some store owners don't know an item's price at send time and
  write **`סדרה`** or **`סידרה`** (Hebrew: "product line/series" — price to be set later by hand
  based on similar items already in that line) instead of a number. That word is now recognized
  anywhere a number would be accepted (own caption, or a text in passes 1–3) — but only when the
  text has **no number** in it; a real number always wins if both are present. Produces the literal
  price-slot value **`X`** (plain ASCII, not the Hebrew word — kept out of filenames/code to avoid
  Hebrew-encoding issues on Windows and downstream tools), e.g. `200926-065512 12 X.jpeg`.
  - Confirmed against `NPharmonized`'s filename-validation regexes (`process_whatsapp.php`,
    `confirm.php`, `stage_br.php` — all capture the price segment as `(.+)`, any non-empty text) —
    `X` passes cleanly and reaches the manual BR-review stage as visible text.
  - **Caveat:** `stage_dcl.php` / `stage_dcl_save.php` later `(float)`-cast that column for the CHP
    price check. An unresolved `X` silently becomes `0.00` there with no error — so placeholders
    must be replaced with a real number by the BR-review stage, before advancing further.
- Refactor: both features share one choke point, `resolveCaptionValue()` (number →
  `SERIES_PLACEHOLDER` → `''`), used by all three passes; `isSeriesPlaceholder()` matches both
  spellings via `ס(י)?דרה`. `buildImageFilename()` now takes the already-resolved value directly
  instead of re-extracting digits from raw text (which would have wiped out a placeholder).
- All verified with ad-hoc PHP test harnesses (function-only extraction, no log/network side
  effects) — not yet committed to git as of this writing.

### `whatsapp_app/MessageFetching.php` — two selectable modes: Classic vs. Advanced (reply-based)

Same file, same day — a second, larger change layered on top of the above. The script now
**requires an explicit mode choice before it processes anything**: web run shows a chooser screen
(two buttons, `?mode=classic` / `?mode=advanced`); CLI run requires `php MessageFetching.php
<classic|advanced>` as the first argument (no argument/invalid value → usage printed to stderr,
exit 1, nothing processed).

- **Classic** = everything above (unchanged): every image gets saved; price comes from its own
  caption or is borrowed from a nearby text via the three passes (forward/backward/positional).
- **Advanced** (new) = built for a different customer workflow — WhatsApp **replies**, not nearby
  texts. An image is only saved if it resolves to a price/placeholder from exactly one of:
  1. its own caption (identical rule to Classic — same `resolveCaptionValue()`), or
  2. a WhatsApp reply: a text message whose `context.id` (the Cloud API's quoted-message
     reference) points at that specific image's own message `id`.
  No forward/backward/positional borrowing in this mode — a text that is neither a caption nor a
  reply targeting one specific image is **ignored entirely**, even sitting right next to an
  uncaptioned image. An image with neither is **skipped — not downloaded at all** (not just left
  with a blank price, unlike Classic) and counted separately in the final report line ("N with a
  price or X ... , M without a reply — skipped").
  - Worked example from the user, verified directly: images A/B/C uncaptioned, reply "24.9" → A,
    reply "סדרה" → B, no reply → C. Result: A saved as `... 24.9.jpeg`, B saved as `... X.jpeg`, C
    skipped entirely and counted in the "without a reply" total.
  - סדרה/סידרה placeholder detection and own-caption handling are the exact same code path as
    Classic (shared `resolveCaptionValue()`) — no divergence between modes there, per explicit
    requirement.
  - Edge case handled: if more than one reply targets the same image, the first one found (arrival
    order) wins; later duplicate replies to that image are ignored.
- Implementation: `resolveCaptionSources()` renamed to `resolveCaptionSourcesClassic()`; new
  `resolveCaptionSourcesAdvanced()` builds a message-`id` → image-index map, then a reply map keyed
  by `context.id`, and only returns entries for images that actually resolved (missing index =
  caller must skip). New `renderModeChooser()` renders the CLI usage text or the web chooser page.
- No real WhatsApp reply payloads exist yet in `webhook_log.txt` to test against — the reply
  mechanism (`context.id` matching the replied-to message's own `id`) is per Meta's documented
  Cloud API webhook format, not yet confirmed against a live captured payload. Worth a quick sanity
  check the first time a real reply comes through.
- Verified with an extended ad-hoc test harness (Classic regression unchanged; Advanced: the A/B/C
  example, own-caption parity, orphan-text-ignored, no-number-no-placeholder-reply skipped,
  duplicate-reply-first-wins) — not yet committed to git as of this writing.

---

## Recent Updates (September 6, 2026)

### `whatsapp_app/` — named+enforced allowlist, `WaClient::list()`; POAgent PO session over WhatsApp

- **`apps.json`** `allowed_senders` entries may now be `{ "number", "name" }` objects (bare
  strings still work). `poagent` is now `allowlist_mode: "enforced"` — an unlisted number gets no
  reply. `WaRouter` gained `allowedNumbers()` / `senderNameFor()`; the normalized event carries
  `allowlist_name` (its `normalizeEvent()` first arg changed `string $appId` → `array $app`).
- **`WaClient::list()`** — interactive list message (up to 10 rows) for menus with more than 3
  options, alongside the existing `text()` / `buttons()`. (Added for the in-chat menu; currently
  unused after the pivot to a web link, kept as generic client capability.)
- **POAgent WhatsApp bot** is now a **mobile web launcher**: any inbound message → a greeting +
  a short-lived signed link into the real PO web pages (`POAgent/m/?t=<token>`), authenticated as
  the sender's phone number (= the PO's `generator_id`). No PO flow in chat. `main_menu.php` is
  now audience-aware (mobile = create-PO / history / logout only). An earlier in-chat
  conversational flow was built then parked (`POAgent/whatsapp/po_flow.php`, unwired). Full detail
  in `POAgent/POAgentNotes.md` §9. NP is untouched.

---

## Recent Updates (September 2, 2026)

### `whatsapp_app/` — multi-app router in front of the single Meta webhook

Meta allows exactly one webhook callback URL per app/WABA and fans every event for every business
number to it. `whatsapp_app/webhook.php` is that URL. It still appends every raw payload to
`whatsapp_images/webhook_log.txt` unchanged (NP's `MessageFetching.php` depends on that), then —
after ack'ing Meta — hands the body to a new **`WaRouter`** (`whatsapp_app/lib/WaRouter.php`).

`WaRouter` matches each event's **business number** (`phone_number_id`, or `display_phone_number`
as a fallback) against **`whatsapp_app/apps.json`** and calls the one matching app's handler with a
normalized event. Registry today: `poagent` (052-2649555 → `POAgent/whatsapp/bot.php`) and `np`
(+1 555 173 2464 → no live handler; the raw log is all NP uses). Adding a WhatsApp app = a new
`apps.json` entry + a handler file; no change to `webhook.php` or `WaRouter`.

New shared infra under `whatsapp_app/lib/`: `WaClient` (outbound Graph API send, token still from
`config.json` → `meta_key`), `WaSessionStore` (`wa_id`→state files under `wa_sessions/`, wired but
not consumed yet). Router/send logs under `whatsapp_app/logs/`. All new dirs git-ignored.

NP is untouched: its data path is the raw-log append in `webhook.php`, which runs before the router;
its `apps.json` entry has no handler. See `POAgent/POAgentNotes.md` §9 for the full picture.

---

## Recent Updates (August 10, 2026)

### 1. Barcode Checksum Verification (BR stage + final review)

`NPharmonized/barcode_validate.php` (new, shared) — `validateBarcode($code)`: standard mod-10 checksum for **EAN-13** (13 digits, odd position ×1 / even ×3), **UPC-A** (12 digits, odd ×3 / even ×1), **EAN-8** (8 digits, odd ×3 / even ×1). Check digit = `(10 - sum%10) % 10`, compared to the barcode's last digit. Returns `false` for any length other than 8/12/13, non-digit input, or a failed check digit. Verified against 12 test cases including 3 real-world known-valid barcodes (EAN-13/UPC-A/EAN-8) plus corrupted/wrong-length/non-numeric variants — all passed.

- **`stage_br.php`**: a second, non-blocking advisory warning under each barcode field ("⚠ ברקוד לא תקין (אורך או ביקורת ספרה)") — distinct from, and independent of, the existing hard block on >13-digit barcodes (which still disables the submit button as before). **Checksum failure never blocks moving to the next stage** — purely advisory, per explicit requirement. Live-updates via JS (a hand-mirrored copy of the same algorithm) as the AI-read value is edited.
- **`stage_dcl.php` / `stage_dcl_save.php`**: new **"ביקורת ספרה"** column showing ✔ (green) / ✘ (red) per row. Live-updates on `stage_dcl.php` as the barcode is corrected there too.

### 2. Enhanced Final Check — "FTP" (Failed To Pass) Section

`stage_dcl.php` computes, per row:
```
isFtp = !checksumOk || status !== 'ok'
```
— covering all three required conditions: checksum failed, CHPF returned no data at all (`status === 'na'`, confirmed this also correctly catches the "no product description AND no min/max price" case — CHPF writes the literal string `"NA"` rather than leaving cells blank, so the row survives the collection loop and is correctly flagged), or the sale price is outside the CHP min/max range.

A new section renders below the main table (only when ≥1 row is FTP): lists the barcode as read, the specific failure reason(s) (a row can show more than one), and **the source photo again with the same zoom in/out (＋/－) controls as `stage_br.php`**, served via the existing `serve_image.php`.

To make the photo re-lookup possible without re-deriving harvest-mode/sort order, **`stage_br_save.php` now also writes the source image filename into column K** per row. **`stage_dcl_save.php` clears column K** (alongside D/E/H) before the final `_DCL.xlsx` save — it's working data for the review screen, not meant for the deliverable file.

#### Small related correction — barcode columns A/C
A full A=C mirroring attempt (BR stage + final stage both forcing the columns identical, and stopping `stage_chpf.php` from writing CHP's own returned barcode into C) was implemented and then **rolled back** at the user's request ("caused a problem"). A narrower, explicitly-requested version was then added instead: **only at the final save (`stage_dcl_save.php`, on the "אישור – שמור וסיים תהליך" click)**, the barcode is copied **A → C** (A, the user-verified/corrected value, is authoritative; C is overwritten to match, discarding whatever CHP's lookup had put there). BR stage and CHPF stage are untouched — confirmed via diff that only `stage_dcl_save.php` changed.

### 3. Flow Mode

**`index.php`**: new switch — "מצב תהליך": **Flow (default)** / Steps.

- **Flow**: auto-advances through every stage from `confirm.php` through `stage_chpf.php` → `stage_dcl.php`, without requiring the user to click each stage's own אישור button — **except `stage_dcl.php` (final review), which always requires the manual "אישור – שמור וסיים תהליך" click, in every mode.** Confirmed via grep: zero auto-advance calls exist in `stage_dcl.php`.
- **Steps**: the original click-through behavior, a complete fallback — zero JS auto-submit anywhere. Use if Flow misbehaves.
- **Auto-advance never bypasses real validation** — it only fires when the stage's own success condition already holds, mirroring whatever already gated that stage's submit button (or an equivalent new safety gate added where none existed):

| Stage | Auto-advance gate |
|---|---|
| `confirm.php` | `$allOk` (same as the existing disabled-button condition) |
| `process.php` | `empty($errors)` (new safety gate — button wasn't previously conditional) |
| `process_whatsapp.php` | `$skipped === 0` (new safety gate) |
| `stage_br.php` → `stage_br_save.php` | `!$anyLong` — new server-side mirror of the pre-existing client-side >13-digit block |
| `stage_br_save.php` → `stage_chpf.php` | unconditional (no failure path reaches this output — a `die()` upstream already stops it) |
| `stage_chpf.php` → `stage_dcl.php` | `$saveOk` (same as the existing disabled-button condition) |

Mechanism — `NPharmonized/flow_mode.php` (new, shared):
- `npFlowMode()` — reads `mode` from POST/GET, defaults to `flow`, anything but `'steps'` falls back to `flow`.
- `renderFlowAutoAdvance($mode, $formId, $delaySeconds = 3)` — renders a countdown banner + delayed `form.submit()` of the named form id, flow-mode only.
- `renderFlowStopNotice($mode)` — small explanatory banner shown on `stage_dcl.php` in flow mode ("this is the final checkpoint").

**Cross-stage filesystem race protection** — this is the retry-with-backoff mechanism that was drafted earlier and deliberately deferred ("hold it for that future flow-mode work"); this is that moment. `NPharmonized/xlsx_retry.php` (new, shared) — `loadSpreadsheetWithRetry()`: up to 4 attempts (1 + 3 retries), **3 seconds** apart, before throwing a clear "נכשל בטעינת הקובץ אחרי N ניסיונות (כנראה בעיית סנכרון עם מערכת הקבצים)" error instead of PhpSpreadsheet's raw "Unable to identify a reader" message. Applied in `stage_br_save.php`, `stage_chpf.php`, `stage_dcl.php`, `stage_dcl_save.php` — **regardless of Flow/Steps mode** (pure robustness, fast path adds zero delay; verified: valid file loads in ~0.05s, a genuinely missing file correctly retries the configured number of times before throwing with the augmented message).

**Special case — 6 second wait for the BR verification step:** after Flow mode landed, the user found the default 3-second countdown on `stage_br.php` (AI-read barcode verification — "the most sensitive part of the flow") too fast to intervene manually when needed. That one transition (`stage_br.php` → `stage_br_save.php`) now uses `renderFlowAutoAdvance($mode, 'advanceForm', 6)`. Every other transition stays at the default 3 seconds.

### 4. MessageFetching — Numeric Price Extraction & Caption Borrowing

`whatsapp_app/MessageFetching.php` — two fixes to how an image's price (the "Y" in `ddmmyy-hhmmss X Y.ext`) is derived from the WhatsApp caption:

- **Numeric-only extraction** (`extractNumericCaption()`): captions sometimes carry extra text alongside the price (e.g. `"13.9 מבצע"`, `"מחיר 24.9 כולל מעמ"`) — only the first number (digits + optional decimal point) is kept, the rest discarded. Verified with 8 cases.
- **Caption borrowing when the image itself has no caption** (`resolveCaptionSources()`, two passes over the whole message list):
  1. **Forward** — borrow the *next* message's number if it's a text-only message (no image) containing one. (Original ask: caption sent as a separate follow-up text.)
  2. **Backward** (fallback only) — borrow the *preceding* message's number instead, but only if pass 1 didn't already claim it for a different, earlier image. Added after a real log showed the *opposite* order happening in practice: a photo's own message timestamp landed **after** a text sent moments later, because large media takes longer to upload than text — so the caption text can reach the webhook before its own image does, even though it was sent second.
  - Forward always resolves before backward runs, so a number-text sitting between two textless images is claimed exactly once (by the image before it), never both — verified with 10 checks including that exact ambiguous case.
  - User-side mitigation adopted alongside this: send an image+price pair back-to-back, not interleaved with other photos, to keep them adjacent in the log.

#### Files Created/Modified (this round)
| File | Change |
|---|---|
| `whatsapp_app/MessageFetching.php` | Numeric-only caption extraction; two-pass forward/backward caption borrowing for captionless images |
| `NPharmonized/barcode_validate.php` | NEW — `validateBarcode()`, mod-10 checksum for EAN-13/UPC-A/EAN-8 |
| `NPharmonized/xlsx_retry.php` | NEW — `loadSpreadsheetWithRetry()`, 4 attempts / 3s apart |
| `NPharmonized/flow_mode.php` | NEW — `npFlowMode()`, `renderFlowAutoAdvance()`, `renderFlowStopNotice()` |
| `NPharmonized/index.php` | Flow/Steps switch (Flow default) |
| `NPharmonized/confirm.php` | mode threading + auto-advance on `$allOk` |
| `NPharmonized/process.php` | mode threading + auto-advance on `empty($errors)` |
| `NPharmonized/process_whatsapp.php` | mode threading + auto-advance on `$skipped === 0` |
| `NPharmonized/stage_br.php` | checksum advisory warning, `!$anyLong` auto-advance gate, 6s delay to `stage_br_save.php` |
| `NPharmonized/stage_br_save.php` | retry-load, mode threading, unconditional auto-advance, writes col K (image filename) |
| `NPharmonized/stage_chpf.php` | retry-load, mode threading, auto-advance on `$saveOk` |
| `NPharmonized/stage_dcl.php` | retry-load, checksum column, FTP section (photo + zoom re-check), flow-stop notice, **no auto-advance** |
| `NPharmonized/stage_dcl_save.php` | retry-load, clears col K, A→C barcode copy on final save |

---

## Recent Updates (August 5–9, 2026)

### WhatsApp Picture-Load Pipeline for the NP Process

#### Overview
New capability letting the New Product (NP) process pull product photos + prices from a WhatsApp bot conversation instead of manual file placement. Two parts: (1) a standalone WhatsApp receiver/fetcher under `whatsapp_app/`, and (2) a "WhatsApp" harvest mode woven into the existing `NPharmonized/` flow, which rejoins the original ("Manual") flow at the barcode-reading stage.

#### Part 1 — `whatsapp_app/` (Meta WhatsApp Cloud API receiver)

| File | Purpose |
|---|---|
| `webhook.php` | Meta webhook endpoint. GET = verification handshake (`hub_verify_token` check). POST = **only** appends the raw JSON payload to `whatsapp_images/webhook_log.txt` (timestamped). Does **not** download images or write any per-message file itself — that's `MessageFetching.php`'s job. |
| `MessageFetching.php` | Run manually (browser or CLI) after sending WhatsApp photos to the bot. Parses `webhook_log.txt` top to bottom, flattens every `entry[].changes[].value.messages[]` across *all* logged payloads into one arrival-ordered list, and assigns each message a **serial number** (1, 2, 3, … — counts every message, not just images). For `image` messages, downloads via the message's `url` (falling back to the media-lookup Graph API endpoint + `meta_key` from `config.json`) and saves as `ddmmyy-hhmmss X Y.ext` where X = serial number, Y = sanitized caption, ext = from the mime type (e.g. `image/jpeg` → `jpeg`). Skips re-downloading if the target filename already exists (idempotent — safe to re-run). Browser output is wrapped in `<pre style="font-size:2em">` so each log line renders on its own row at 2× size (plain `echo "...\n"` doesn't produce line breaks in an HTML response, and text renders at normal size without this). |
| `messages.php` | **Removed** — was a browser viewer for `messages.jsonl`, which is no longer produced. |
| `whatsapp_images/` | Drop zone: `webhook_log.txt` (arrival log, permanent), downloaded images, `.gitignore`. Images are the staging area consumed by `NPharmonized/process_whatsapp.php` — see below. Originals are **copied**, not moved, into the NP directory, so this folder keeps accumulating history for debugging (not auto-cleared). |
| `config.json` | Holds `meta_key` (WhatsApp Cloud API access token) used for media downloads. |

**Key fact used for the naming convention:** message `timestamp` is a unix epoch from Meta. Filenames use **Israel time** (`Asia/Jerusalem`, DST-aware), set explicitly in `buildImageFilename()` since php.ini's `date.timezone` is Europe/Berlin — e.g. `1785917371` → `050826-110931` (was `050826-080931` UTC until 2026-09-27). Downstream (`confirm.php`, `stage_br.php`, `process_whatsapp.php`) only pattern-matches `\d{6}-\d{6}`, so the change is format-compatible. The Node fetcher at `C:\RetailAgents\WhatsAppMessageFetcher` uses the same convention.

#### Part 2 — `NPharmonized/` WhatsApp harvest mode

**Start screen (`index.php`):** added a switch — "אופן איסוף תמונות": ידני (Manual) / WhatsApp. **WhatsApp is the default** (as of Aug 9; originally Manual was default when the switch was first added).

**`confirm.php`** branches on `harvest_mode`:
- **Manual** — unchanged from the original flow (npDir + xlsx + jpeg-count pre-flight checks).
- **WhatsApp** — creates the NP directory if it doesn't exist (`mkdir` recursive), then validates every image in `whatsapp_app/whatsapp_images` against the `ddmmyy-hhmmss n y.jpe?g` convention: proper naming, `n` must be a pure integer, and all `n` must be unique. Any violation is listed inline (bad filenames / duplicate serials) and the אישור button stays disabled — this is the "prompt and stop" behavior. Only `.jpg/.jpeg` is accepted (matches a system-wide assumption elsewhere — see Known Limitations below).

**`process_whatsapp.php`** (new — runs after אישור, mirrors `process.php`'s role for Manual mode):
1. Re-validates the staged images (defensive re-check).
2. Sorts by **serial number**, not filename timestamp.
3. **Copies** (not moves) each image into the NP directory — originals stay in `whatsapp_images` for debugging.
4. Generates a fresh NPL workbook with headers `A1:G1` = מס פריט / שם פריט / ברקוד / מחיר קניה / ספק / מחיר מכירה / מחלקה (bold).
5. Writes each image's caption into column F at row `(index-in-sorted-order + 2)` — this is a **compacted** write, so a serial gap (e.g. images numbered 1, 3, 4) never produces a blank row; no separate "delete empty rows" pass is needed.
6. Hands off to `stage_br.php` with `harvest_mode=whatsapp` in the form.

**`stage_br.php`** is now mode-aware: for `harvest_mode=whatsapp` it matches the `ddmmyy-hhmmss n y` filename and **sorts by the serial number `n`**, never by the embedded timestamp — two messages can land in the same second, so serial order is the only reliable source of truth. Manual mode's original date-string sort is untouched. `process.php` (Manual path) now explicitly passes `harvest_mode=manual` for clarity.

From `stage_br.php` onward (CHPF, DCL) the two modes are fully unified — no further mode branching anywhere downstream.

#### Part 3 — DCL final screen: editable review before the file is finalized

Split the old single-pass "`stage_dcl.php`: classify + auto-save + show results" into an edit-then-confirm flow, mirroring the existing BR-stage pattern (`stage_br.php` compute → `stage_br_save.php` save):

- **`stage_dcl.php`** — now compute-only (calls OpenAI for dept classification, builds the review data) and **saves nothing**. Renders an editable table: `#, ברקוד, שם מוצר, מחיר מכירה, מחיר מול CHP (בטווח/מעל המקסימום/מתחת למינימום), מספר מחלקה, שם מחלקה, הערת AI`. **Barcode, product name, and department number are editable `<input>` fields** (pre-filled or blank), so missing data can be filled in. Editing department number live-updates the (read-only) department name next to it via a client-side lookup — no way to end up with a mismatched pair. A sticky side panel lists every department name+number for the shop, for reference while editing.
- **`stage_dcl_save.php`** (new) — runs on the אישור click. Re-loads the pristine `_BR_CHPF.xlsx`, writes the edited barcode/name into A/B, department number into G, recomputes the price-vs-CHP status from D/E/F (unaffected by edits), and saves the definitive `_DCL.xlsx`. This is the actual end of the process now. Shows the completion banner + price-warning summary (moved here from the old `stage_dcl.php`).
- **Final-file cleanup**: `stage_dcl_save.php` explicitly clears columns **D and E** (CHP min/max — only needed transiently to compute the status) and **H** (department name) before saving, and no longer writes the old I/J full-department-reference-list at all. The final `_DCL.xlsx` therefore carries only the department **number** (G), not the name — the name is shown on screen for reference only. This was a deliberate, explicit user request (avoid cluttering the final NP file with working/lookup data now that the app shows it interactively).
- **Column width fix**: the editable table uses `table-layout: fixed` with `calc()`-based widths that account for the input's padding/border overhead (`box-sizing: border-box` eats padding out of a plain `ch` width, which is why a first attempt at `3ch` for department-number rendered as an invisible sliver). Current widths: barcode `calc(13ch + 30px)`, product name `calc(13ch * 2.5)`, department number `calc(3ch + 40px)`, AI-note column narrowed and wrapping enabled.

#### Barcode columns A vs C — attempted unification, reverted
Columns A and C both end up holding a barcode-like value for historical reasons: **A** = the barcode the user verified/edited in the BR stage (`stage_br_save.php`) and can further edit in the DCL stage (`stage_dcl_save.php`); **C** = the barcode *CHP's own database* returns for the matched product (written in `stage_chpf.php`), which can legitimately differ from A. A change was made to force C to always mirror A (stop `stage_chpf.php` writing CHP's returned barcode into C, write the same value to A+C in both save stages) — the user reported this **caused a problem** and asked for a full rollback, which was done. **Current state is back to the original: A and C can differ, and that's expected.** Do not re-attempt without first understanding what broke.

#### Known issue — cross-stage filesystem race on save→load handoff
**Symptom:** `שגיאה בטעינת Excel: Unable to identify a reader for this file` when a stage (e.g. `stage_chpf.php`) loads an xlsx that the *immediately preceding* stage had just saved a moment earlier, on the `Z:\...` (RetailomaticsCloud) network/cloud-synced drive.

**Diagnosis:** Not file corruption — the file in question was verified as a structurally valid xlsx (`unzip -l` showed a complete ZIP) and loaded successfully via PhpSpreadsheet moments after the error. Most likely a transient lock/scan (antivirus real-time scanning, or the cloud-sync agent) on a freshly-written file on the network drive, in the brief window right after the previous stage's `save()` call returns. **User confirmed waiting ~3 seconds between stages avoids it** — this is a click-pace issue, not a data-integrity issue.

**Same race for images — fixed 2026-09-28:** in WhatsApp harvest mode, `stage_br.php` sometimes showed "לא נמצאו קבצי JPEG תואמים בתיקייה" with 0 images right after `process_whatsapp.php` copied them into the NP directory; going back and continuing worked. Cause: Windows caches directory listings on network drives (SMB directory cache, ~10 s by default), so `glob()` can see the folder as empty for a few seconds. A fixed extra delay isn't reliable, so `process_whatsapp.php` now passes `expected_images` (the number of images it put there), and `stage_br.php` re-scans once a second (`collectJpegItems()`), up to 20 s, until that many are visible. Manual mode (no `expected_images`) waits until at least one image is visible. There is no delay when the files are already visible.

**Planned fix (not yet implemented):** when an automatic/continuous flow mode is built (stages advancing on their own without the user manually clicking through each one), add a retry-with-backoff around `IOFactory::load()` for xlsx files that were just written by the previous stage, so it waits briefly for the filesystem to settle instead of failing immediately. A first draft of this (`xlsx_retry.php`, `loadSpreadsheetWithRetry()`) was written and then intentionally **not** adopted yet — hold it for that future flow-mode work rather than adding it to the current manual-click flow.

#### Known Limitations
- Barcode-reading (`stage_br.php`'s `askBarcode()`) hardcodes `data:image/jpeg;base64,...` regardless of actual file type — the whole pipeline assumes JPEG end-to-end. WhatsApp-mode image validation in `confirm.php`/`process_whatsapp.php` only accepts `.jpg/.jpeg` for this reason; a PNG/WEBP caption photo is correctly flagged as invalid naming rather than silently mishandled.
- `whatsapp_app/whatsapp_images` is a single shared staging folder, not scoped per NP session — every image currently sitting there when `process_whatsapp.php` runs is treated as belonging to that session.

#### Files Created/Modified
| File | Change |
|---|---|
| `whatsapp_app/webhook.php` | Simplified to raw-log-only (no image download / no jsonl) |
| `whatsapp_app/MessageFetching.php` | NEW — parses log, serial-numbers messages, downloads images, HTML report |
| `whatsapp_app/messages.php` | Removed |
| `NPharmonized/index.php` | Harvest-mode switch (WhatsApp default) |
| `NPharmonized/confirm.php` | Branches Manual/WhatsApp; WhatsApp dir creation + image validation |
| `NPharmonized/process_whatsapp.php` | NEW — copies images (serial order), generates NPL, gap-compacted F column |
| `NPharmonized/process.php` | Passes `harvest_mode=manual` explicitly |
| `NPharmonized/stage_br.php` | Mode-aware image ordering (serial vs. date) |
| `NPharmonized/stage_dcl.php` | Rewritten: compute + editable review only, no save |
| `NPharmonized/stage_dcl_save.php` | NEW — applies edits, saves final `_DCL.xlsx`, clears D/E/H, drops I/J ref list |
| `NPharmonized/stage_chpf.php` | Unchanged from original (A/C unification reverted here) |
| `NPharmonized/stage_br_save.php` | Unchanged from original (A/C unification reverted here) |

---

## Recent Updates (June 25, 2026)

### NP Harmonized Module — Core Stages Complete

#### Overview
New module `NPharmonized/` integrates three previously standalone NP tools (NPbarcode, CHPfetch, NPclassify) into a single sequential flow. The user runs one process end-to-end; intermediate Excel files are saved at each stage for debugging.

#### Full Flow

```
index.php         → Input: date, shop, root drive letter
confirm.php       → Verify paths & file counts (✅/❌ per check); אישור button gated on all-pass
process.php       → Rename WhatsApp JPEGs: "WhatsApp Image yyyy-mm-dd at hh.mm.ss.jpeg"
                     → "yyyy-mm-dd at hh.mm.ss {price}.jpeg" (chronological match to col F prices)
stage_br.php      → Stream GPT-4.1-mini barcode reading per JPEG; verification table with images
stage_br_save.php → Write barcode→col A (TYPE_STRING), price→col B; save _BR.xlsx; auto-advance
stage_chpf.php    → Stream CHP fetch per barcode; write name→B, barcode→C, max→D, min→E;
                     auto-size B–G; save _CHPF.xlsx; price-range check shown; אישור button
stage_dcl.php     → GPT-4.1-mini dept classification (batch); write dept#→G, dept name→H;
                     save _DCL.xlsx (final); price-range summary + WhatsApp copy button
serve_image.php   → Serves JPEG from np_dir safely (path-traversal guard) for verification table
```

#### Intermediate Excel Files Saved in NP Directory
| File suffix | Content added |
|---|---|
| `_BR.xlsx` | Col A = barcode (string), Col B = sale price |
| `_BR_CHPF.xlsx` | Col B = Hebrew name, C = CHP barcode, D = max price, E = min price |
| `_BR_CHPF_DCL.xlsx` | Col G = dept number, Col H = dept name (final output) |

#### NP Working Directory Path
`{root}:/RetailomaticsCloud/RetailomaticsArchive/{shop}/NewProducts/{YYYY}/{MM_Mmm}/{dd-mm-yy} NP`

#### Price Range Warning Feature
After CHPF fetch, the sale price (col F of original NPL, never overwritten) is compared against CHP min/max (cols E/D). Rows where sale > max or sale < min are flagged:
- In the CHPF stage results table (per-row status column + summary box)
- On the final DCL screen (summary box + **"📋 העתק להודעת WhatsApp" button** that copies the warning text to clipboard)
- Rows where CHP returned no prices (NA) are counted separately; no comparison is made for them

#### Key Technical Decisions
- All pages rendered at 150% scale (font-size, padding) — consistent with user preference
- UI language: Hebrew RTL (`dir="rtl"`, `lang="he"`)
- `session_start()` used in stage_br.php / stage_br_save.php to pass large result arrays across the streaming → save boundary (same pattern as original NPbarcode)
- JPEG rename pattern guard: only files matching `/^WhatsApp Image \d{4}-\d{2}-\d{2} at \d{2}\.\d{2}\.\d{2}\.jpeg$/i` are renamed
- `serve_image.php` uses `realpath()` + prefix check to prevent path traversal when serving from Z:\ drive

#### Files Created
| File | Purpose |
|---|---|
| `NPharmonized/index.php` | Input form |
| `NPharmonized/confirm.php` | Pre-flight checks |
| `NPharmonized/process.php` | JPEG rename |
| `NPharmonized/stage_br.php` | Barcode reading (streaming) |
| `NPharmonized/stage_br_save.php` | Save _BR.xlsx |
| `NPharmonized/stage_chpf.php` | CHP fetch (streaming) + price check |
| `NPharmonized/stage_dcl.php` | Dept classification + final summary |
| `NPharmonized/serve_image.php` | Image server for Z:\ drive |

#### Bug Fixes Applied to Standalone Modules (pre-harmonization)
- **CHPfetch/process.php**: Column C (returned barcode) now saved as `TYPE_STRING` to prevent Excel scientific-notation conversion of long barcode numbers
- **CHPfetch/process.php**: Auto-size added for columns B–G before save

---

## Recent Updates (May 9, 2026)

### Verify Price Changes Screen — Handsontable Rewrite & Bidirectional Editing

#### Overview
The PC verification screen (`commercialLayer/verify_price_changes.php`) was fully rewritten from an HTML form/table to a **Handsontable 12.3.1** Excel-like grid, with bidirectional price↔margin editing, auto-save on Continue, and MyShop department/supplier config files added.

#### Handsontable Grid (replaced HTML table)

- **Columns A-B hidden** from view (InvoiceNo + OriginalIndex) — data preserved in Excel on save
- **`direction: ltr`** on container + `layoutDirection: 'ltr'` in Handsontable config — prevents RTL page inheritance which caused browser-level horizontal scrollbar at normal zoom
- **Dynamic height** via `getBoundingClientRect().top` — `Math.floor(window.innerHeight - top - 12)` ensures scrollbars appear at any browser zoom level
- **Barcode column**: click-to-copy → populates CHP search barcode field
- **"Not Found" barcodes**: bold border on cell (`notFoundRowSet`)
- **Recommend column**: green text for YES, red for NO

#### Editable Columns & Yellow Headers

Three columns are editable; all three have **bright yellow (`#FFFF00`) column headers** to signal editability:

| Column | Editable | Behaviour |
|---|---|---|
| **Rec Price** | Yes | Editing recalculates Rec Mrgn; output cell turns gold |
| **Rec Mrgn** | Yes | Editing recalculates Rec Price; output cell turns gold |
| **Recommend** | Yes | Free-text; tracked as dirty, saved as-is |

#### Bidirectional Price ↔ Margin Calculation

Both fields editable; the **output** cell (the one the system calculated) is highlighted **gold (`#FFD700`)**, the input cell stays normal.

- **User edits Rec Price** → `Rec Mrgn = (RecPrice/1.18 − ActualUnitPrice) / (RecPrice/1.18) × 100` → Rec Mrgn cell turns gold
- **User edits Rec Mrgn** → `Rec Price = ActualUnitPrice / (1 − RecMrgn%) × 1.18` → Rec Price cell turns gold
- **Recommend** updates automatically in both directions (YES. increase / YES. decrease / NO based on SalesPrice comparison)

Gold highlight is tracked in a client-side `highlightedCells` Map and applied via Handsontable's `cells()` callback. On page load, rows with gold Rec Mrgn in the Excel file are pre-populated into `highlightedCells`.

#### Save Logic (`doSave()`)

All edits are tracked in a `dirtyRows` Set. Source filtering in `afterChange`:
- `source === 'calculated'` — our own bidirectional update → skip (prevents infinite loop)
- `source === 'external'` — server response applied back to table → skip (prevents floating-point drift re-triggering a recalculation)

`doSave()` is a reusable Promise-based function used by both the Re-calculate button and the Continue button:

```javascript
// For each dirty row, sends:
{ rowNum, recPrice (or null if only Recommend changed), recommend }
```

PHP endpoint (`action: recalculate`):
- If `recPrice` provided → saves Rec Price, recalculates Rec Mrgn (with gold fill in Excel), saves both
- Always saves `recommend` as-is from the table (preserves manual edits, not re-derived from formula)

#### Auto-Save on "Continue to New Product Process"

Previously, clicking Continue without first clicking Re-calculate would discard all edits. Now:
1. `continueToNP()` is called on button click
2. If `dirtyRows.size > 0` → `doSave(silent=true)` runs first
3. Only after a successful save does the form submit (POST `finalize=1`)
4. If save fails → button re-enables, user is alerted

#### MyShop Config Files Added

`configDir/MyShop_Departments.json` and `configDir/MyShop_suppliers.json` created (copied from BernardYahud) so that PC files generated for the MyShop customer resolve department margin targets (LMB/HMB) correctly instead of showing "Department not found".

#### Files Modified

| File | Change |
|---|---|
| `commercialLayer/verify_price_changes.php` | Full rewrite of display section to Handsontable; bidirectional editing; gold cell highlight; yellow headers; doSave(); auto-save on Continue; Recommend editable |
| `configDir/MyShop_Departments.json` | NEW — 14 departments with margin targets |
| `configDir/MyShop_suppliers.json` | NEW — 26 suppliers |

---

## Recent Updates (May 7, 2026)

### Demo Mode in Harmonized Flow

#### Overview
Added a **Demo** processing mode to the harmonized flow start screen, allowing a full end-to-end demonstration of the system without running a real crop/OCR pipeline. Demo mode uses pre-prepared files stored in `preProcessDir/Demo/`.

#### How It Works

1. **Start Screen** (`harmonizedFlow/start_harmonized_flow.php`): A third mode card "🎯 Demo" is shown alongside "New Invoice Processing" and "Resume from OCR Sanity File". Description: "Demonstrate the system capabilities". PDF files listed are sourced from `preProcessDir/Demo/` instead of `preProcessDir/`.

2. **Step 2 / OCR Imitation** (`harmonizedFlow/step2_crop_launcher.php`): In demo mode the crop/OCR pipeline is skipped entirely. Instead:
   - The matching OCRsanity file is located in `preProcessDir/Demo/` by matching supplier name + process date (newest picked if multiple).
   - Both the OCRsanity file and the PDF are copied to `OCRsanity/sanity_files/` so the downstream screen can read them.
   - A fake "Crop Regions Saved Successfully / Processing OCR with OpenAI…" screen is shown for **4 seconds** to imitate the real OCR step, then the browser auto-redirects to `verify_ocrsanity.php`.
   - `demoMode: true` is stored in `$_SESSION['harmonizedFlow']`.

3. **Commercial Layer – initial processing** (`harmonizedFlow/step5_commercial_layer.php`): When `demoMode` is set in session, the price list is taken from `preProcessDir/Demo/` (file whose name **starts with** the shop name, newest if multiple) instead of `commercialLayer/price_list_files/`.

4. **Commercial Layer – Retrieve Again** (`commercialLayer/retrieve_commercial_layer.php`): The `verify_commercial_layer.php` page reads `demoMode` from session, injects it as a JS constant, and passes it in the AJAX body. `retrieve_commercial_layer.php` reads `demoMode` from the JSON payload and applies the same Demo price-list lookup when true.

#### Demo Directory Structure (`preProcessDir/Demo/`)

| File pattern | Purpose |
|---|---|
| `SupplierName dd-mm-yy.pdf` | Demo invoice PDF |
| `OCRsanity_Supplier_dd-mm-yyyy_Z_timestamp[_CL_timestamp].xlsx` | Pre-prepared OCRsanity (or CL) file matched to the PDF |
| `ShopName *.xlsx` | Price list for the shop (must start with shop name) |

#### Files Modified

| File | Change |
|---|---|
| `harmonizedFlow/start_harmonized_flow.php` | Added Demo mode card; server-side demo PDF list; updated `selectMode()` JS and form validation |
| `harmonizedFlow/step2_crop_launcher.php` | Reads `processMode`; uses `preProcessDir/Demo` for PDF path; stores `demoMode` in session; finds + copies OCRsanity file; renders 4-second fake OCR screen then redirects |
| `harmonizedFlow/step5_commercial_layer.php` | In demo mode uses `preProcessDir/Demo` for price list lookup (file starts with shop name) |
| `commercialLayer/verify_commercial_layer.php` | Adds `session_start()`; injects `isDemoMode` JS constant; passes it in retrieve AJAX body |
| `commercialLayer/retrieve_commercial_layer.php` | Reads `demoMode` from JSON body; in demo mode uses `preProcessDir/Demo` for price list |

#### OCRsanity File Matching Logic
- Glob `preProcessDir/Demo/OCRsanity_*.xlsx`
- Regex: `OCRsanity_{supplier}_{dd-mm-yyyy}_` — match supplier (case-insensitive) and process date
- If multiple matches → pick the file with the latest `filemtime`

#### Notes
- The OCRsanity file from Demo is only used for the **first upload** (copied to `sanity_files/`). For the commercial layer step, `step5_commercial_layer.php` picks the latest file from `sanity_files/` as usual.
- Only the price list source changes for demo mode; all other processing (OCRsanity verification UI, CL processing logic, etc.) is identical to the normal harmonized flow.

---

## Recent Updates (December 24, 2025)

### Discount2 Verification Method Implementation

#### Overview
Implemented a new verification method **Discount2** for suppliers that use two sequential discount percentages (like Osem). This method verifies that the LineTotal matches the calculation: `Qty × UnitPrice / (1 - Discount1/100) / (1 - Discount2/100)`.

#### Key Implementation Details

**Formula**: `Qty × UnitPrice / (1 - Discount1/100) / (1 - Discount2/100) = LineTotal`
- Division formula (not multiplication) - discounts reduce the base price
- ActualUnitPrice for Discount2: Direct copy of UnitPrice (no discount applied to column K)
- Total Equality Indicator: Works same as other methods (sum of LineTotal vs Invoice Total)

#### Files Modified

1. **process_ocrsanity.php** (`OCRsanity/`)
   - Added `applyDiscount2CalcVerification()` function (lines 245-306)
   - Updated validation to include 'Discount2' in `$validMethods` array (line 452)
   - Added Discount2 case in required fields validation (lines 473-476)
   - Added Discount2 case in main switch statement (lines 44-49)
   - Added total indicator condition for Discount2

2. **reverify_ocrsanity.php** (`OCRsanity/`)
   - Added 'Discount2' to `$validMethods` array (line 90)
   - Updated ActualUnitPrice calculation: Discount2 uses direct UnitPrice copy (lines 135-140)
   - Added Discount2 case in `applySanityVerification()` switch (lines 275-280)
   - Added `applyDiscount2CalcVerification()` function (lines 450-504)

3. **verify_ocrsanity.php** (`OCRsanity/`)
   - **LDC Screen Updates**: Added Discount1 and Discount2 columns (4th and 5th columns)
   - Changed formula column header from "Qty*Cost" to "Qty×Price/(1-D1%/100)/(1-D2%/100)"
   - Updated column structure: Index, Qty, UnitPrice, Discount1, Discount2, Formula, LineTotal, Diff (8 columns)
   - Updated Diff calculation: `Formula - LineTotal` (previously `LineTotal - Qty*Cost`)
   - Modified read-only columns to 0, 5, 7 (Index, Formula, Diff)
   - Updated Re-calculate button to use Discount2 formula
   - Fixed Total Equality Indicator initialization for Discount2 (line 553)
   - Fixed Total Equality Indicator update after re-verify for Discount2 (line 1420)

4. **positive_discount_values.php** (`OCRsanity/`) - NEW FILE
   - Created backend processor to convert negative discount values to positive
   - Removes minus (-) signs from Discount1 (column I) and Discount2 (column J)
   - Returns count of converted values
   - Used for Osem invoices where discounts come with minus signs

5. **step2_crop_launcher.php** (`harmonizedFlow/`)
   - Added 'Discount2' to validation array (line 101)
   - Updated error page to mention Discount2 as valid method (line 254)

#### UI Changes

**Positive Discount Values Button**:
- Location: OCR Sanity verification screen
- Purpose: Remove minus signs from Discount1 and Discount2 columns
- Workflow: Save → Convert → Reload (with skipPdfDelete flag)
- Hebrew message: "המרה הושלמה בהצלחה! X ערכי הנחה הומרו לחיוביים."

**LDC Screen Enhancements**:
- Now shows Discount1 and Discount2 values for analysis
- Formula column displays calculated result based on Discount2 formula
- Diff shows difference between formula and LineTotal
- All discount-related columns are editable for testing scenarios

#### Configuration Example

```json
{
    "supplierName": "Osem",
    "OCRsanityMethod": "Discount2",
    "hebrewName": "אסם",
    "jsonToOcrSanity": {
        "Barcode": 9,
        "ItemName": 8,
        "Qty": 5,
        "UnitPrice": 4,
        "LineTotal": 1,
        "Discount1": 3,
        "Discount2": 2
    }
}
```

---

### Checklist for Adding New Sanity Methods

When implementing a new verification method (e.g., "Discount3", "TaxBased", etc.), update the following files and locations:

#### 1. Backend Verification Logic

**File: `OCRsanity/process_ocrsanity.php`**
- [ ] Line ~452: Add method to `$validMethods` array
- [ ] Lines ~462-476: Add method case in required fields validation switch
- [ ] Lines ~40-50: Add method case in main verification switch statement
- [ ] Create new verification function (e.g., `applyDiscount3CalcVerification()`)
- [ ] Line ~440: Update total indicator display condition if needed

**File: `OCRsanity/reverify_ocrsanity.php`**
- [ ] Line ~90: Add method to `$validMethods` array
- [ ] Lines ~134-164: Add method case in ActualUnitPrice calculation switch
- [ ] Lines ~265-291: Add method case in `applySanityVerification()` switch
- [ ] Create corresponding verification function matching process_ocrsanity.php

#### 2. Frontend UI Updates

**File: `OCRsanity/verify_ocrsanity.php`**
- [ ] Line ~440: Update total indicator condition if method uses LineTotal verification
- [ ] Line ~553: Add method to indicator initialization condition
- [ ] Line ~1420: Add method to indicator update condition after re-verify
- [ ] Update LDC screen if formula changes:
  - [ ] Lines ~963: Update header row with new column names
  - [ ] Lines ~966-1009: Extract required columns and calculate formula
  - [ ] Lines ~1135-1141: Update read-only columns
  - [ ] Lines ~1195-1219: Update Re-calculate button logic

#### 3. Harmonized Flow Validation

**File: `harmonizedFlow/step2_crop_launcher.php`**
- [ ] Line ~101: Add method to validation array
- [ ] Line ~254: Update error message to include new method

#### 4. Configuration Tool

**File: `configTools/suppliers_config_setup.php`**
- No changes needed - automatically supports any method name

#### 5. Additional Files (if needed)

- [ ] Create helper processor if method requires special data transformation (like `positive_discount_values.php`)
- [ ] Add method-specific button to `verify_ocrsanity.php` if needed
- [ ] Update suppliers.json with example configuration

#### 6. Testing Checklist

- [ ] Test initial OCR sanity file creation with new method
- [ ] Test Re-verify button functionality
- [ ] Test Total Equality Indicator (if applicable)
- [ ] Test LDC screen with new formula
- [ ] Test ActualUnitPrice calculation in column K
- [ ] Test validation error messages
- [ ] Test with supplier that has jsonToOcrSanity mapping
- [ ] Test with supplier without jsonToOcrSanity mapping
- [ ] Test early validation in harmonized flow step 2

#### 7. Documentation

- [ ] Add implementation details to NOTES.md
- [ ] Document formula and special behavior
- [ ] Provide configuration example
- [ ] Note any UI additions (buttons, indicators, etc.)

---

## Recent Updates (December 23, 2025 - Session 2)

### OCR Sanity Verification Enhancements
- **Undo/Redo Functionality**: Added undo/redo buttons and keyboard shortcuts (Ctrl+Z, Ctrl+Y) to Handsontable for easy reversal of editing mistakes.
- **Excel-like Delete Operations**: Implemented delete menu (Ctrl+-) with 4 options: shift cells left/up, delete entire row/column, matching Microsoft Excel behavior.
- **File Modified**: `OCRsanity/verify_ocrsanity.php`

### Harmonized Flow Improvements
- **Early Supplier Validation**: Moved supplier configuration validation from step 4 (after cropping) to step 2 (after upload), preventing users from wasting time cropping PDFs for unconfigured suppliers.
- **Back Button Fix**: Fixed non-functional "Back to Upload" buttons in error pages to correctly redirect to `start_harmonized_flow.php`.
- **Files Modified**: `harmonizedFlow/step2_crop_launcher.php`, `OCRsanity/process_ocrsanity.php`

### Minor Improvements
- **Remove Success Alert**: Removed unnecessary "Margins calculated successfully!" popup from Calculate Margins button in Verify New Products screen.
- **File Modified**: `commercialLayer/verify_new_products.php`

## Recent Updates (December 23, 2025 - Session 1)

### Clean Numeric Fields Feature (New)
- **Manual Cleaning Button**: Added "Clean non-numeric" button to OCR sanity verification screen
- **Purpose**: Remove non-numeric characters from columns D, F, G, H, I, J (keeps only digits, dot, minus)
- **Workflow**: Saves current edits → cleans numeric fields → reloads with cleaned data
- **Files**: `OCRsanity/clean_numeric_fields.php` (new), `OCRsanity/verify_ocrsanity.php`, `OCRsanity/save_ocrsanity.php`
- **ItemName Truncation**: Increased from 15 to 60 characters in `OCRsanity/process_ocrsanity.php`

## Recent Updates (December 18, 2025)

### Suppliers Configuration Tool (New)
- **Location**: `configTools/suppliers_config_setup.php`
- **Purpose**: Web-based GUI for managing supplier configurations in `suppliers.json`
- **Features**:
  - Searchable dropdown with live filtering (Hebrew/English)
  - Add new suppliers or edit existing ones
  - Configure: supplierName, OCRsanityMethod, hebrewName
  - Optional JSON column mapping (Barcode, ItemName, Qty, UnitPrice, LineTotal, Discount1, Discount2)
  - Field validation with error messages
  - LTR interface

### OCR Sanity Enhancements
- **LDC Feature Updates**: Added Qty and UnitPrice columns, made editable with change tracking and re-calculate button
- **Color-Coded Borders**: Orange borders for diffs ≤0.1 ILS, red for >0.1 ILS (applied to LineTotal column)
- **UI Improvements**: Removed row headers from LDC and main table displays
- **Files Modified**: `OCRsanity/verify_ocrsanity.php`, `OCRsanity/process_ocrsanity.php`, `OCRsanity/reverify_ocrsanity.php`, `commercialLayer/get_cell_styles.php`

### Harmonized Flow Fix
- **PDF Selection**: Fixed file count mismatch by disabling recursive directory search (depth 2→1)
- **File Modified**: `harmonizedFlow/select_pdf_for_sanity.php`

---

## Table of Contents

1. [Project Overview](#project-overview)
2. [Architecture & Data Flow](#architecture--data-flow)
3. [Directory Structure](#directory-structure)
4. [Key Components](#key-components)
5. [Configuration Files](#configuration-files)
6. [Verification Components](#verification-components)
7. [Code Flow Diagrams](#code-flow-diagrams)
8. [Important Notes](#important-notes)
9. [Next Steps](#next-steps)

---

## Project Overview

The OCR subproject is a comprehensive invoice processing system that extracts, validates, and verifies invoice data from PDF files using AI-powered OCR technology. The system handles the complete workflow from PDF upload to verified Excel output.

### Main Goals

1. **Extract** invoice data from PDF files using AI/OCR
2. **Transform** extracted data into structured Excel files
3. **Validate** data integrity using configurable verification methods
4. **Verify** invoice accuracy with side-by-side PDF/Excel comparison
5. **Save** verified data for downstream processing

### Technologies Used

- **Backend:** PHP 8.x with PhpSpreadsheet library
- **Frontend:** HTML5, JavaScript, Handsontable (Excel-like editing)
- **PDF Processing:** PDF.js (multi-page rendering with text overlay)
- **AI/OCR:** Anthropic Claude API (vision and text processing)
- **Data Storage:** Excel (.xlsx) files, JSON configuration files

---

## Architecture & Data Flow

### Three Main Stages

```
┌─────────────────────────────────────────────────────────────┐
│                     STAGE 1: AI/OCR                         │
│                  (AIocr Directory)                           │
└─────────────────────────────────────────────────────────────┘
                              │
                    PDF Invoice Upload
                              ↓
        ┌─────────────────────────────────────┐
        │  1. PDF → Images (page by page)     │
        │  2. Rectangle Crop Selection        │
        │  3. AI Vision Analysis              │
        │  4. Prompt-based Extraction         │
        │  5. Output: OCRjson_*.json          │
        └─────────────────────────────────────┘
                              │
                              ↓
┌─────────────────────────────────────────────────────────────┐
│                STAGE 2: OCR SANITY                          │
│                (OCRsanity Directory)                         │
└─────────────────────────────────────────────────────────────┘
                              │
            JSON + PDF Files (with specific naming)
                              ↓
        ┌─────────────────────────────────────┐
        │  1. Supplier Name Extraction        │
        │  2. Configuration Validation        │
        │  3. JSON → Excel Conversion         │
        │  4. Data Type Verification          │
        │  5. Barcode Sanity Check            │
        │  6. Line Calculation Verification   │
        │  7. Total Sum Verification          │
        │  8. Output: OCRsanity_*.xlsx        │
        └─────────────────────────────────────┘
                              │
                              ↓
┌─────────────────────────────────────────────────────────────┐
│             STAGE 3: VERIFICATION                            │
│       (OCRsanity Directory - verify_ocrsanity.php)          │
└─────────────────────────────────────────────────────────────┘
                              │
                  Excel + PDF Side-by-Side
                              ↓
        ┌─────────────────────────────────────┐
        │  1. Side-by-side PDF/Excel View     │
        │  2. Editable Handsontable           │
        │  3. PDF Text Overlay (click-to-copy)│
        │  4. Total Equality Indicator        │
        │  5. Re-verify Functionality         │
        │  6. Save Verified Excel             │
        └─────────────────────────────────────┘
```

---

## Directory Structure

### `/AIocr` - Stage 1: AI-Powered OCR Extraction

```
AIocr/
├── multi_rectangle_crop_viewer.html    # UI for selecting invoice areas
├── process_ocr_ai.php                  # Main OCR processing logic
├── invoice_image_reader.php            # PDF to image conversion
├── save_crops.php                      # Save selected crop coordinates
├── config.json                         # OCR configuration
├── crops/                              # Saved crop coordinate definitions
├── ocr_extracted/                      # Output JSON files (OCRjson_*.json)
└── prompts/                            # AI prompt templates per supplier
```

**Key Files:**

- **`multi_rectangle_crop_viewer.html`**: Interactive tool to define rectangular regions on PDF pages for data extraction. Users select areas (invoice number, date, total, table, etc.) and save coordinates.

- **`process_ocr_ai.php`**: Core OCR processing engine. Reads PDF, applies crops, sends images to Claude AI with supplier-specific prompts, extracts structured data, outputs JSON.

- **`prompts/[SupplierName]_prompt.txt`**: Custom AI prompts per supplier to guide data extraction (e.g., "Extract invoice number from top-right", "Parse table with columns: Barcode, Name, Qty, Price").

### `/OCRsanity` - Stage 2 & 3: Validation & Verification

```
OCRsanity/
├── process_ocrsanity.php               # JSON → Excel conversion + validation
├── verify_ocrsanity.php                # Side-by-side verification UI
├── save_ocrsanity.php                  # Save edited Excel data
├── reverify_ocrsanity.php              # Re-run verification after edits
└── sanity_files/                       # Excel and temp PDF files
    ├── OCRsanity_*.xlsx                # Generated Excel files
    └── temp_*.pdf                      # Temporary PDF copies for verification
```

**Key Files:**

- **`process_ocrsanity.php`**:
  - Validates supplier configuration (suppliers.json)
  - Converts JSON to Excel with proper formatting
  - Applies verification methods (DataType, BarcodeSanity, LineSum, etc.)
  - Calculates Total Equality Indicator
  - Creates metadata sheet for tracking

- **`verify_ocrsanity.php`**:
  - Split-screen UI: Editable Excel (Handsontable) + PDF viewer
  - PDF text overlay for click-to-copy functionality
  - Multi-page PDF rendering with scroll
  - Total Equality Indicator (color-coded: green/orange/red)
  - Re-verify button to revalidate after edits

- **`save_ocrsanity.php`**: Saves Handsontable edits back to Excel file, preserving number formats and text types (especially barcodes).

- **`reverify_ocrsanity.php`**: Clears previous verification styling, re-applies validation rules, recalculates Total Equality Indicator, returns updated styles to frontend.

### `/PDFverification` - Legacy/Reference Implementation

```
PDFverification/
├── verify_invoice_ocrsanity.html       # Original verification UI
├── load_ocrsanity.php                  # Load Excel data as JSON
├── save_ocrsanity.php                  # Save Excel edits
└── uploads/                            # Uploaded files
```

**Note:** This directory contains the original/reference implementation. The current active system uses `/OCRsanity/verify_ocrsanity.php`.

### Root Configuration Files

```
website/
├── suppliers.json                      # Supplier configurations
├── shops.json                          # Shop/branch data
├── composer.json                       # PHP dependencies
└── vendor/                             # PhpSpreadsheet library
```

---

## Key Components

### 1. Supplier Configuration (`suppliers.json`)

Central configuration file defining how each supplier's invoices should be processed.

**Structure:**

```json
{
  "supplierName": "Tayari",
  "OCRsanityMethod": "Discount1",
  "jsonToOcrSanity": {
    "Barcode": 1,
    "ItemName": 2,
    "Qty": 3,
    "UnitPrice": 4,
    "LineTotal": 5,
    "Discount1": 6
  }
}
```

**Fields:**

- **`supplierName`** (string, required): Unique identifier, must match PDF filename prefix
- **`OCRsanityMethod`** (string, required): Validation method to use
  - `"Simple"`: DataType + BarcodeSanity
  - `"LineTotal"`: Simple + LineSum + TotalSum
  - `"Discount1"`: Simple + Discount1Calc + TotalSum
- **`jsonToOcrSanity`** (object, required): Maps JSON property numbers to Excel columns
  - Keys: Column names (Barcode, ItemName, Qty, UnitPrice, LineTotal, Discount1, Discount2)
  - Values: Property index in JSON table array (0-based)

### 2. PDF Filename Convention

**Format:** `SupplierName dd-mm-yy X.pdf`

**Examples:**
- `Tayari 26-03-25 A.pdf` → Supplier: Tayari, Date: 26-03-2025
- `FarmaDeal 20-10-25 B.pdf` → Supplier: FarmaDeal, Date: 20-10-2025

**Parsing Logic:**
1. Extract supplier name (everything before first space)
2. Extract date (8 characters after first space: dd-mm-yy)
3. Convert yy to yyyy (e.g., 25 → 2025)

### 3. OCR JSON Output Format

**Filename:** `OCRjson_[SupplierName]_[DateTime]_[RandomID].json`

**Structure:**

```json
{
  "invoice_number": "216235",
  "invoice_date": "25-03-2025",
  "invoice_total": "3172.04",
  "table": [
    {
      "index": 1,
      "0": "5000382114727",  // Property mapping defined in suppliers.json
      "1": "גולני גדול יבש",
      "2": "24",
      "3": "4.50",
      "4": "108.00",
      "5": "0"
    },
    // ... more rows
  ]
}
```

**Note:** Table rows use numeric keys (0, 1, 2...) which map to Excel columns via `jsonToOcrSanity` configuration.

### 4. Excel File Structure

**Filename:** `OCRsanity_[SupplierName]_[Date]_[Timestamp].xlsx`

**Sheets:**
1. **Main Sheet** (visible):
   - **Column A**: Labels (InvoiceNo, supplierName, InvoiceDate, InvoiceTotal, Remark)
   - **Column B**: Values
   - **Column C**: Index (row numbers)
   - **Columns D-J**: Table data (Barcode, ItemName, Qty, UnitPrice, LineTotal, Discount1, Discount2)
   - **Rows 1**: Headers (bold)
   - **Rows 2+**: Data with verification styling (backgrounds, borders)

2. **_Metadata Sheet** (hidden):
   - **A1**: "TotalDifference", **B1**: Calculated difference (B4 - sum(H))
   - **A2**: "SanityMethod", **B2**: Method name (Simple/LineTotal/Discount1)

**Cell Styling:**
- **Light Purple Background**: DataType verification failed (non-numeric value)
- **Light Yellow Background**: BarcodeSanity verification failed (invalid barcode)
- **Bold Black Border**: LineSum/Discount1Calc verification failed (calculation mismatch)

### 5. Verification Components

Modular validation units that check data integrity.

#### DataType Verification

**Purpose:** Ensure numeric columns contain valid numbers

**Columns Checked:** F, G, H, I, J (Qty, UnitPrice, LineTotal, Discount1, Discount2)

**Failure Action:** Apply light purple background (ARGB: FFE6CCE6)

**Code Location:**
- `process_ocrsanity.php`: Lines 51-79
- `reverify_ocrsanity.php`: Lines 191-210

#### BarcodeSanity Verification

**Purpose:** Validate barcode format and length

**Rules:**
- Must not be empty
- Must contain only digits (0-9)
- Must not exceed 13 digits

**Failure Action:** Apply light yellow background (ARGB: FFFFFFCC)

**Code Location:**
- `process_ocrsanity.php`: Lines 81-118
- `reverify_ocrsanity.php`: Lines 215-242

#### LineSum Verification

**Purpose:** Verify line total calculation: `Qty × UnitPrice = LineTotal`

**Formula:** `F × G = H`

**Tolerance:** ±0.01 (for floating-point precision)

**Failure Action:** Apply bold border (Border::BORDER_THICK) to cell H

**Code Location:**
- `process_ocrsanity.php`: Lines 120-158
- `reverify_ocrsanity.php`: Lines 247-273

#### Discount1Calc Verification

**Purpose:** Verify line total with discount: `Qty × UnitPrice × (1 - Discount1/100) = LineTotal`

**Formula:** `F × G × (1 - I/100) = H`

**Tolerance:** ±0.01

**Failure Action:** Apply bold border to cell H (columns F, G, H explicitly set)

**Special Feature:** Auto-fills column I with 0 if Discount1 not in jsonToOcrSanity

**Code Location:**
- `process_ocrsanity.php`: Lines 162-207
- `reverify_ocrsanity.php`: Lines 282-327

**Important Fix Applied:** Lines 187-190 & 201-204 use explicit cell reference `$sheet->getCell("H{$row}")` instead of `$lineTotalCell->getStyle()->getBorders()->getOutline()` to avoid border placement issues.

#### TotalSum Verification

**Purpose:** Calculate difference between invoice total (B4) and sum of all line totals (column H)

**Formula:** `B4 - sum(H2:H[lastRow]) = difference`

**Output:** Signed difference (can be negative or positive)

**Display:** Total Equality Indicator (only for LineTotal and Discount1 methods)

**Color Coding:**
- **Green**: difference = 0 (perfect match)
- **Orange**: -3 ≤ difference ≤ 3 (acceptable tolerance)
- **Red**: difference < -3 OR difference > 3 (requires attention)

**Code Location:**
- `process_ocrsanity.php`: Lines 209-237
- `reverify_ocrsanity.php`: Lines 329-357
- `verify_ocrsanity.php`: Lines 393-411 (indicator update logic)

**Important Fix Applied:** Changed from `abs($columnHSum - $invoiceTotal)` to `$invoiceTotal - $columnHSum` to show signed difference.

### 6. Sanity Methods

Combinations of verification components applied based on supplier configuration.

| Method | Components | Use Case |
|--------|-----------|----------|
| **Simple** | DataType + BarcodeSanity | Basic validation, no calculations |
| **LineTotal** | DataType + BarcodeSanity + LineSum + TotalSum | Standard invoices with Qty × Price |
| **Discount1** | DataType + BarcodeSanity + Discount1Calc + TotalSum | Invoices with discount column |

**Code Location:** `process_ocrsanity.php` Lines 16-50 (applySanityVerification function)

---

## Configuration Files

### suppliers.json Validation

**Early Validation** (before Excel creation) - Lines 323-459:

1. ✅ Check if suppliers.json file exists
2. ✅ Check if supplier (from PDF filename) exists in config
3. ✅ Check if supplier has `jsonToOcrSanity` array
4. ✅ Check if `OCRsanityMethod` is valid/implemented (Simple, LineTotal, Discount1)
5. ✅ Check if required fields exist in `jsonToOcrSanity` for selected method

**Required Fields per Method:**

- **Simple**: `Barcode`, `ItemName`
- **LineTotal**: `Barcode`, `ItemName`, `Qty`, `UnitPrice`, `LineTotal`
- **Discount1**: `Barcode`, `ItemName`, `Qty`, `UnitPrice`, `LineTotal` (Discount1 optional - auto-filled with 0)

**Error Handling:** If validation fails, user sees detailed error page with:
- Error message
- Supplier name extracted from PDF
- Instructions to fix configuration
- "Back to Upload" button

**No Excel file created on validation failure** - process stops immediately.

---

## Code Flow Diagrams

### Process OCR Sanity Flow

```
┌─────────────────────────────────────────────────────────────┐
│  process_ocrsanity.php                                      │
└─────────────────────────────────────────────────────────────┘

1. User uploads JSON + PDF files via HTML form
   ↓
2. Validate file types (JSON, PDF)
   ↓
3. Parse JSON content (invoice_number, invoice_date, invoice_total, table)
   ↓
4. Extract supplier name from PDF filename
   └─> Format: "SupplierName dd-mm-yy X.pdf"
   ↓
5. ⚠️ EARLY VALIDATION (Lines 323-459)
   ├─> suppliers.json exists?
   ├─> Supplier exists in config?
   ├─> jsonToOcrSanity array exists?
   ├─> OCRsanityMethod valid? (Simple/LineTotal/Discount1)
   └─> Required fields present in jsonToOcrSanity?
   │
   └─> ❌ IF VALIDATION FAILS:
       ├─> Show error page (Lines 392-458)
       └─> exit (NO Excel file created)
   │
   └─> ✅ IF VALIDATION PASSES: Continue...
   ↓
6. Create Excel file (Spreadsheet object)
   ↓
7. Write metadata (columns A-B, rows 1-5)
   ├─> InvoiceNo, supplierName, InvoiceDate, InvoiceTotal, Remark
   └─> Headers in row 1: Index, Barcode, ItemName, Qty, UnitPrice, LineTotal, Discount1, Discount2
   ↓
8. Map JSON table data to Excel columns (Lines 423-655)
   └─> Use jsonToOcrSanity to map property numbers to columns
   └─> Special handling:
       ├─> Column D (Barcode): setCellValueExplicit(..., TYPE_STRING) to prevent scientific notation
       ├─> Column E (ItemName): Truncate to 15 characters
       ├─> Columns F-J: Convert to float with formatting (#,##0.00)
   ↓
9. Auto-size columns A-J
   ↓
10. Auto-fill Discount1 column with 0 if needed (Lines 674-690)
    └─> If method = 'Discount1' AND 'Discount1' not in jsonToOcrSanity
        └─> Fill column I with 0 for all data rows
   ↓
11. Apply verification based on sanity method (Lines 692-693)
    ├─> Call applySanityVerification($sheet, $sanityMethod)
    └─> Returns $totalDifference for indicator
   ↓
12. Create hidden _Metadata sheet (Lines 697-703)
    ├─> Store TotalDifference (B1)
    └─> Store SanityMethod (B2)
   ↓
13. Save Excel file to sanity_files/ (Lines 718-719)
    └─> Filename: OCRsanity_{SupplierName}_{Date}_{Timestamp}.xlsx
   ↓
14. Save temporary PDF copy (Lines 721-724)
    └─> Filename: temp_{ExcelFileName}.pdf
   ↓
15. Redirect to verify_ocrsanity.php (Line 727)
    └─> Pass Excel and PDF filenames as URL parameters
```

### Verify OCR Sanity Flow

```
┌─────────────────────────────────────────────────────────────┐
│  verify_ocrsanity.php                                       │
└─────────────────────────────────────────────────────────────┘

1. Receive Excel and PDF filenames from URL parameters
   ↓
2. Load Excel file using PhpSpreadsheet (Lines 23-30)
   ├─> Read main sheet data as 2D array
   ├─> Read _Metadata sheet (TotalDifference, SanityMethod)
   └─> Extract cell styles (background colors, borders)
   ↓
3. Build styleMap for Handsontable (Lines 48-94)
   ├─> For each cell with background or border:
   │   ├─> backgroundColor: Extract ARGB, convert to hex
   │   └─> boldBorder: Check if any border is BORDER_THICK
   └─> Store as [{row, col, backgroundColor?, boldBorder?}, ...]
   ↓
4. Convert Excel data to JSON (Line 99)
   └─> JavaScript-readable array
   ↓
5. Render HTML page with split layout
   ├─────────────────────────┬─────────────────────────┐
   │   Left: Handsontable    │   Right: PDF Viewer     │
   │   (Editable Excel)      │   (Multi-page)          │
   ├─────────────────────────┴─────────────────────────┤
   │   Top: Header with buttons and indicator          │
   │   - Total Equality Indicator (if LineTotal/Discount1)
   │   - Save OCR Sanity button                        │
   │   - Re-verify button                              │
   └───────────────────────────────────────────────────┘
   ↓
6. Initialize Handsontable (Lines 420-464)
   ├─> Set data from Excel
   ├─> Enable editing (all cells editable)
   ├─> Apply custom renderer for cell styles (Lines 435-458)
   │   └─> Check styleMap, apply backgroundColor and/or boldBorder
   ├─> Set height: calc(100vh - 200px) for proper scrolling
   └─> Enable scrollbars (overflow: auto)
   ↓
7. Initialize PDF.js multi-page viewer (Lines 510-602)
   ├─> Load all pages sequentially
   ├─> Render pages one below the other (continuous scroll)
   ├─> Create text overlay for each page (Lines 557-602)
   │   └─> Extract text items from PDF
   │   └─> Position absolutely over rendered canvas
   │   └─> Enable click-to-copy to selected Handsontable cell
   └─> Container height: calc(100vh - 200px) for proper scrolling
   ↓
8. Initialize Total Equality Indicator (Lines 413-416)
   └─> If sanityMethod = 'LineTotal' OR 'Discount1':
       └─> Call updateTotalIndicator(totalDifference)
       └─> Set color: green (=0), orange (≤3), red (>3)
   ↓
9. User Actions:
   │
   ├─> Edit Cell:
   │   └─> Handsontable tracks changes in memory
   │
   ├─> Click "Save OCR Sanity" (Lines 608-662)
   │   ├─> Get updated data: hot.getData()
   │   ├─> Send to save_ocrsanity.php via fetch POST
   │   └─> Receive success message
   │
   └─> Click "Re-verify" (Lines 667-720)
       ├─> Get updated data: hot.getData()
       ├─> Send to reverify_ocrsanity.php via fetch POST
       ├─> Receive: {cellStyles[], totalDifference}
       ├─> Clear styleMap
       ├─> Populate styleMap with new styles
       ├─> Update Total Equality Indicator (Lines 697-700)
       └─> Re-render Handsontable: hot.render()
```

### Reverify OCR Sanity Flow

```
┌─────────────────────────────────────────────────────────────┐
│  reverify_ocrsanity.php                                     │
└─────────────────────────────────────────────────────────────┘

1. Receive POST data: {filename, data}
   ├─> filename: Excel file to update
   └─> data: 2D array from Handsontable (edited values)
   ↓
2. Load Excel file from sanity_files/
   ↓
3. Clear all previous verification styling (Lines 41-50)
   ├─> For rows 2 to end, columns A-J:
   │   ├─> Clear background: setFillType(FILL_NONE)
   │   └─> Clear borders: setBorderStyle(BORDER_NONE)
   └─> This ensures re-verification starts clean
   ↓
4. Update cells with new data from Handsontable (Lines 52-83)
   ├─> Map Handsontable indices to Excel rows/columns
   ├─> Skip empty values
   ├─> Special handling:
   │   ├─> Column D (Barcode): setCellValueExplicit(..., TYPE_STRING)
   │   └─> Columns B, F, G, H, I, J: Remove thousand separators, convert to float
   └─> ⚠️ CRITICAL FIX (Line 70-77): Remove commas from formatted numbers
       └─> Example: "3,172.04" → 3172.04 (prevents B4 value corruption)
   ↓
5. Get sanity method from _Metadata sheet (Lines 85-93)
   └─> Default to 'Simple' if not found
   ↓
6. Apply sanity verification (Line 96)
   ├─> Call applySanityVerification($sheet, $sanityMethod)
   └─> Returns $totalDifference
   ↓
7. Update _Metadata sheet (Lines 99-101)
   └─> Write new totalDifference to B1
   ↓
8. Save Excel file (Lines 104-105)
   ↓
9. Read back cell styles for frontend (Lines 107-150)
   ├─> For each cell:
   │   ├─> Check background color (FILL_NONE?)
   │   ├─> Check borders (BORDER_THICK?)
   │   └─> If either exists, add to cellStyles array
   └─> Return: [{row, col, backgroundColor?, boldBorder?}, ...]
   ↓
10. Send JSON response (Lines 152-157)
    └─> {success: true, cellStyles: [...], totalDifference: X.XX}
```

---

## Important Notes

### Critical Bug Fixes Applied

#### 1. Bold Border Placement Issue (Discount1Calc)

**Problem:** Borders appeared on column I (Discount1) instead of column H (LineTotal)

**Root Cause:** `getOutline()->setBorderStyle()` method had unexpected behavior

**Solution:** Use explicit cell references with individual border sides:
```php
$sheet->getCell("H{$row}")->getStyle()->getBorders()->getTop()->setBorderStyle(Border::BORDER_THICK);
$sheet->getCell("H{$row}")->getStyle()->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THICK);
$sheet->getCell("H{$row}")->getStyle()->getBorders()->getLeft()->setBorderStyle(Border::BORDER_THICK);
$sheet->getCell("H{$row}")->getStyle()->getBorders()->getRight()->setBorderStyle(Border::BORDER_THICK);
```

**Files Modified:**
- `process_ocrsanity.php`: Lines 187-190, 201-204
- `reverify_ocrsanity.php`: Lines 307-310, 321-324

#### 2. TotalSum Calculation (Signed vs Absolute)

**Problem:** Total Equality Indicator always showed positive values

**Root Cause:** Using `abs($columnHSum - $invoiceTotal)` removed the sign

**Solution:** Changed to `$invoiceTotal - $columnHSum` to preserve sign

**Color Logic Fix:** Changed from `difference <= 3` to `Math.abs(difference) <= 3`

**Files Modified:**
- `process_ocrsanity.php`: Line 233
- `reverify_ocrsanity.php`: Line 347
- `verify_ocrsanity.php`: Line 406

#### 3. B4 Value Corruption During Re-verify

**Problem:** After re-verify, B4 value became 0 or incorrect, breaking TotalSum calculation

**Root Cause:** Handsontable sent formatted strings with thousand separators (e.g., "3,172.04"), which were written back as strings. When converted to float, commas caused parsing errors.

**Solution:** Strip commas before saving numeric columns:
```php
if (in_array($excelCol, [2, 6, 7, 8, 9, 10])) { // B, F, G, H, I, J
    $numericValue = str_replace(',', '', $value);
    if (is_numeric($numericValue)) {
        $sheet->setCellValueByColumnAndRow($excelCol, $excelRow, (float)$numericValue);
    }
}
```

**Files Modified:**
- `reverify_ocrsanity.php`: Lines 70-77

#### 4. Validation Happens Too Late

**Problem:** Excel file created even when supplier doesn't exist in suppliers.json

**Root Cause:** Validation occurred after Excel file creation and data mapping

**Solution:** Moved validation to lines 323-459 (immediately after supplier name extraction, before Excel creation)

**Validation Order:**
1. Extract supplier name from PDF filename
2. **Validate configuration (EARLY - before Excel creation)**
3. If validation fails → Show error page, exit
4. If validation passes → Create Excel file, continue processing

**Files Modified:**
- `process_ocrsanity.php`: Lines 323-459 (early validation), removed duplicate validation at lines 669+

#### 5. Barcode Scientific Notation

**Problem:** Long barcodes (13 digits) saved as scientific notation (e.g., 5.00038E+12)

**Solution:** Use `setCellValueExplicit()` with `TYPE_STRING` for column D:
```php
$sheet->setCellValueExplicit("{$columnLetter}{$excelRow}", $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
```

**Files Modified:**
- `process_ocrsanity.php`: Lines 457-460
- `save_ocrsanity.php`: Lines 47-53
- `reverify_ocrsanity.php`: Lines 64-67

#### 6. Total Equality Indicator Not Showing for Discount1

**Problem:** Indicator only displayed for LineTotal method, not Discount1

**Solution:** Updated all conditionals to include both methods:
```php
// Before: if ($sanityMethod === 'LineTotal')
// After:  if ($sanityMethod === 'LineTotal' || $sanityMethod === 'Discount1')
```

**Files Modified:**
- `verify_ocrsanity.php`: Lines 330, 414, 697

### PhpSpreadsheet Deprecation Warnings

**Functions marked deprecated (but still functional):**
- `setCellValueByColumnAndRow()`
- `getCellByColumnAndRow()`

**Action:** Ignore warnings for now. Functions work correctly. Can be replaced in future with:
- `setCellValue()` with column letter conversion
- `getCell()` with column letter conversion

**Not critical** - no impact on functionality.

### Auto-fill Discount1 with Zeros

**Feature:** If supplier uses "Discount1" sanity method but jsonToOcrSanity doesn't have "Discount1" field:
- Column I (Discount1) automatically filled with 0 for all data rows
- Allows formula `Qty × UnitPrice × (1 - 0/100)` to work correctly (equivalent to no discount)

**Code Location:** `process_ocrsanity.php` Lines 674-690

---

## Recent Enhancements (Phase 2)

### 1. ActualUnitPrice Column (Column K)

**Added:** October 29, 2025

**Purpose:** Calculate the actual price paid per unit after applying discounts.

**Implementation:**

When saving OCR Sanity, a new column K is added with header "ActualUnitPrice" (bold).

**Calculation Logic by Sanity Method:**

| Sanity Method | Formula | Description |
|---------------|---------|-------------|
| **Simple** | `K = G` | Copies UnitPrice (no discount) |
| **LineTotal** | `K = G` | Copies UnitPrice (no discount) |
| **Discount1** | `K = G × (1 - I/100)` | Applies Discount1 percentage |

**Example (Discount1 method):**
- UnitPrice (G) = 100
- Discount1 (I) = 5
- ActualUnitPrice (K) = 100 × (1 - 5/100) = 100 × 0.95 = **95.00**

**Code Locations:**
- Initial calculation: `process_ocrsanity.php` Lines 703-747
- Re-verify calculation: `reverify_ocrsanity.php` Lines 118-162
- Number formatting: `#,##0.00` (two decimal places with thousand separators)

**Re-verify Behavior:**
- ActualUnitPrice is **always recalculated** when re-verify is clicked
- Updates dynamically if user edits UnitPrice (G) or Discount1 (I)
- Calculation uses the sanity method from cell B6 (not suppliers.json)

---

### 2. Sanity Method Display in Cell B6

**Added:** October 29, 2025

**Purpose:** Show which sanity method is being used and allow dynamic switching.

**Implementation:**

- **Cell A6:** Label "Sanity Method" (bold)
- **Cell B6:** Value showing the method (e.g., "Simple", "LineTotal", "Discount1")

**Initial Value:** Comes from `suppliers.json` → `OCRsanityMethod` field

**Dynamic Switching:**
- User can **edit B6** to change the sanity method
- On re-verify, system reads B6 (not suppliers.json)
- Allows testing different verification methods without re-uploading

**Code Locations:**
- A6/B6 creation: `process_ocrsanity.php` Lines 474, 698
- B6 validation: `reverify_ocrsanity.php` Lines 85-105
- Invalid method popup: `verify_ocrsanity.php` Lines 714-722

---

### 3. Dynamic Sanity Method for Re-verify

**Added:** October 29, 2025

**Purpose:** All re-verify operations use B6 value instead of original suppliers.json configuration.

**Breaking Change from Phase 1:**
- **Before:** Re-verify always used method from suppliers.json
- **After:** Re-verify uses method from cell B6 (user-editable)

**Workflow:**

1. **Initial Upload:**
   - Supplier "Tayari" has `OCRsanityMethod: "Discount1"` in suppliers.json
   - Excel created with B6 = "Discount1"
   - Verification applied using "Discount1" method

2. **User Changes Method:**
   - User edits B6 from "Discount1" to "LineTotal"
   - User clicks "Re-verify"
   - System validates B6 value
   - Verification applied using "LineTotal" method (from B6)
   - ActualUnitPrice recalculated using "LineTotal" formula

3. **Invalid Method Error:**
   - User edits B6 to "MyCustomMethod"
   - User clicks "Re-verify"
   - Popup appears:
   ```
   ❌ Invalid Sanity Method in cell B6!

   Current value: "MyCustomMethod"

   Please change cell B6 to one of these valid methods:
   Simple, LineTotal, Discount1

   Then click Re-verify again.
   ```

**Validation:**
- Valid methods: `['Simple', 'LineTotal', 'Discount1']`
- Empty B6: Defaults to "Simple"
- Invalid method: Shows error popup with valid options

**What Re-verify Does Based on B6:**

| Operation | Behavior |
|-----------|----------|
| **Verification Components** | Applies DataType, BarcodeSanity, LinSum/Discount1Calc based on B6 |
| **Bold Frames on Column H** | Applied based on B6 method logic |
| **ActualUnitPrice Calculation** | Uses formula matching B6 method |
| **Total Equality Indicator** | Shows/hides based on B6 method (LineTotal or Discount1) |
| **Metadata Sync** | Updates hidden _Metadata sheet with B6 value |

**Code Locations:**
- Read B6: `reverify_ocrsanity.php` Line 86
- Validate B6: `reverify_ocrsanity.php` Lines 88-105
- Apply verification: `reverify_ocrsanity.php` Line 110
- Update metadata: `reverify_ocrsanity.php` Lines 112-116

---

### 4. Column H (LineTotal) Behavior Clarification

**Important:** Column H is **NEVER recalculated** by the system.

**Sources of Column H Values:**
1. **OCR Extraction:** Initial value from AI/OCR JSON
2. **Manual Edit:** User types directly into cell H
3. **PDF Click-to-Copy:** User clicks highlighted text in PDF overlay

**Re-verify Does NOT Recalculate H:**
- Column H keeps its current value (from OCR or user edits)
- **Only verification is applied** (bold frames if mismatch detected)

**Verification Logic (Bold Frames on H):**

| Sanity Method | Verification Rule |
|---------------|-------------------|
| **Simple** | No verification on H (no bold frames) |
| **LineTotal** | Bold frame if `F × G ≠ H` |
| **Discount1** | Bold frame if `F × G × (1 - I/100) ≠ H` |

**Why H is Never Recalculated:**
- OCR-extracted LineTotal might be correct even if calculation differs slightly
- Users may need to manually correct OCR errors
- PDF values override calculated values (user knows the invoice better than formula)

**Code Locations:**
- LineSum verification: `reverify_ocrsanity.php` Function `applyLineSumVerification()`
- Discount1Calc verification: `reverify_ocrsanity.php` Function `applyDiscount1CalcVerification()`

---

### 5. Re-verify Data Synchronization Fix

**Fixed:** October 29, 2025

**Bug:** When user edited cells and clicked re-verify, ActualUnitPrice calculations were correct in Excel file but not displayed in Handsontable.

**Root Cause:** Server was recalculating ActualUnitPrice and saving to Excel, but only returning cell styles (colors/borders) to client, not the updated cell values.

**Solution:**
- Server now returns both `cellStyles` AND `cellData` in re-verify response
- Client reloads all cell values using `hot.loadData(data.cellData)`
- Handsontable display stays synchronized with Excel file

**Code Locations:**
- Server adds cellData: `reverify_ocrsanity.php` Lines 153-210
- Client reloads data: `verify_ocrsanity.php` Lines 702-705

**Before Fix:**
```
User changes G6 from 5 to 11
↓
Re-verify clicked
↓
Server calculates K6 = 11
↓
Server saves Excel ✓
↓
Server returns only styles ✗
↓
Handsontable still shows K6 = 5 ✗
```

**After Fix:**
```
User changes G6 from 5 to 11
↓
Re-verify clicked
↓
Server calculates K6 = 11
↓
Server saves Excel ✓
↓
Server returns styles + data ✓
↓
Handsontable reloads K6 = 11 ✓
```

---

### 6. Commercial Layer Configuration Setup

**Added:** October 29, 2025

**Purpose:** Prepare for multi-shop commercial layer development.

**New Files Created:**

1. **`configDir/shops_V2.json`**
   - Stores shop-specific configurations
   - Named "V2" to avoid confusion with legacy `shops.json`
   - Initial shop: "CountryMZ" with BackOfficeType "comax"

**Structure:**
```json
[
  {
    "shopName": "CountryMZ",
    "BackOfficeType": "comax"
  }
]
```

**Future Parameters (planned):**
- Shop address, contact info
- Tax rates, currency settings
- Default markup percentages
- Inventory thresholds
- Supplier relationships

**Code Location:** `C:\xampp\htdocs\website\configDir\shops_V2.json`

---

### Summary of Phase 2 Changes

| Feature | Files Modified | Lines Changed |
|---------|---------------|---------------|
| ActualUnitPrice Column | process_ocrsanity.php, reverify_ocrsanity.php | ~100 lines |
| Sanity Method in B6 | process_ocrsanity.php | ~5 lines |
| Dynamic B6 Re-verify | reverify_ocrsanity.php, verify_ocrsanity.php | ~50 lines |
| Re-verify Data Sync | reverify_ocrsanity.php, verify_ocrsanity.php | ~20 lines |
| Commercial Config | shops_V2.json (new file) | New file |

**Total Impact:** ~175 lines of code across 3 PHP files + 1 new config file

**Testing Status:** Ready for user testing with all three sanity methods

---

## Next Steps

### Immediate Tasks

1. **Test all sanity methods** with real supplier data:
   - Simple method (basic suppliers)
   - LineTotal method (standard invoices)
   - Discount1 method (invoices with discounts)

2. **Add more suppliers** to suppliers.json with correct configurations

3. **Create AI prompts** for each supplier in `AIocr/prompts/`

### Future Enhancements (Commercial Layer)

1. **Multi-shop support**: Process invoices for different branches/shops
   - Integration with shops.json
   - Shop-specific pricing verification
   - Inventory linkage

2. **Database integration**: Store verified invoices in MySQL/PostgreSQL
   - Invoice header table (invoice_id, supplier, date, total, status)
   - Invoice lines table (invoice_id, line_num, barcode, qty, price, etc.)
   - Verification audit trail

3. **Discount2 sanity method**: Implement second discount column verification
   - Formula: `Qty × UnitPrice × (1 - Discount1/100) × (1 - Discount2/100) = LineTotal`

4. **NoLineTotal sanity method**: For invoices without line-by-line totals
   - Skip LineSum/Discount1Calc verification
   - Only verify overall TotalSum

5. **Batch processing**: Process multiple invoices in one session
   - Queue system
   - Progress tracking
   - Error handling for partial failures

6. **Reporting dashboard**:
   - Daily/weekly/monthly invoice counts
   - Verification success rates
   - Common error patterns
   - Supplier performance metrics

7. **API endpoints**: Expose OCR functionality as REST API
   - POST /ocr/extract (PDF → JSON)
   - POST /ocr/validate (JSON → Excel + verification)
   - GET /ocr/status/{id} (Check processing status)

8. **Email notifications**: Alert users on completion/errors

9. **Advanced verification**:
   - Price history validation (flag unusual price changes)
   - Duplicate invoice detection
   - Cross-supplier barcode consistency checks

### Technical Debt

1. Replace deprecated PhpSpreadsheet methods (low priority)
2. Add unit tests for verification components
3. Refactor large functions into smaller, testable units
4. Add logging/debugging infrastructure
5. Implement proper error handling (try-catch blocks)
6. Add CSRF protection to forms
7. Sanitize all user inputs (especially file uploads)

---

## Developer Handoff Checklist

### For New Developers / Claude Sessions

**To Continue This Project:**

1. ✅ Read this NOTES.md file completely
2. ✅ Review `suppliers.json` structure - this is the core configuration
3. ✅ Understand the three-stage flow: AIocr → OCRsanity → Verification
4. ✅ Test the system end-to-end with a sample invoice:
   - Upload PDF to AIocr (multi_rectangle_crop_viewer.html)
   - Process with AI (process_ocr_ai.php) → generates JSON
   - Convert to Excel (process_ocrsanity.php) → generates OCRsanity_*.xlsx
   - Verify side-by-side (verify_ocrsanity.php) → edit and save

5. ✅ Check recent bug fixes (see "Critical Bug Fixes Applied" section)
6. ✅ Review verification components and their purposes
7. ✅ Understand sanity methods (Simple, LineTotal, Discount1)

**To Add a New Supplier:**

1. Add supplier entry to `suppliers.json`:
   ```json
   {
     "supplierName": "NewSupplier",
     "OCRsanityMethod": "LineTotal",
     "jsonToOcrSanity": {
       "Barcode": 1,
       "ItemName": 2,
       "Qty": 3,
       "UnitPrice": 4,
       "LineTotal": 5
     }
   }
   ```

2. Create AI prompt file: `AIocr/prompts/NewSupplier_prompt.txt`

3. Use crop viewer to define invoice layout: `AIocr/multi_rectangle_crop_viewer.html`

4. Save crop coordinates: `AIocr/crops/NewSupplier_crops.json`

5. Test with real invoice PDF

**To Add a New Verification Component:**

1. Create function in `process_ocrsanity.php` (e.g., `applyCustomVerification()`)
2. Duplicate function in `reverify_ocrsanity.php`
3. Add to sanity method in `applySanityVerification()` switch statement
4. Update required fields validation in early validation section
5. Test with sample data

**To Debug Issues:**

1. Check PHP error log: `C:\xampp\apache\logs\error.log`
2. Check browser console (F12) for JavaScript errors
3. Use `error_log()` statements in PHP for debugging
4. Check `sanity_files/` directory for generated files
5. Verify suppliers.json is valid JSON (use JSONLint)

---

## Contact & Support

**Project Files:** `C:\xampp\htdocs\website`

**Key Directories:**
- `/AIocr` - Stage 1 (OCR extraction)
- `/OCRsanity` - Stage 2 & 3 (validation & verification)
- `/PDFverification` - Legacy reference
- `/vendor` - Dependencies (PhpSpreadsheet)

**Configuration Files:**
- `suppliers.json` - Supplier configurations
- `shops.json` - Shop/branch data
- `composer.json` - PHP dependencies

**For Questions:**
- Review this NOTES.md file
- Check inline code comments
- Review git commit history for change context

---

## Commercial Layer Process (Stage 4)

**Added:** November 23, 2025
**Status:** ✅ Complete - Price Change & New Products Workflow Implemented

The Commercial Layer is the final stage of invoice processing. It takes verified OCR Sanity files and performs commercial analysis by comparing invoice prices against current market prices, identifying price changes, and detecting new products that need to be added to the inventory system.

### Commercial Layer Architecture

```
┌─────────────────────────────────────────────────────────────┐
│             STAGE 4: COMMERCIAL LAYER                        │
│          (commercialLayer Directory)                         │
└─────────────────────────────────────────────────────────────┘

Input: OCRsanity_*.xlsx + shop selection
                              ↓
        ┌─────────────────────────────────────┐
        │  1. Commercial Layer File Creation  │
        │     - Copy OCRsanity to CL file     │
        │     - Add ActualUnitPrice column    │
        │     - Add CHPprice column           │
        │     - Add PriceDiff column          │
        │  2. CHP Price Search (Puppeteer)    │
        │     - For each barcode, search CHP  │
        │     - Extract market price          │
        │     - Calculate price difference    │
        │  3. CL Verification Screen          │
        │     - Side-by-side view             │
        │     - Editable spreadsheet          │
        │     - Auto-save changes             │
        │  4. Save CL File                    │
        └─────────────────────────────────────┘
                              ↓
        ┌─────────────────────────────────────┐
        │  5. Generate PC and NP Files        │
        │     - Check PriceDiff column        │
        │     - Generate PC file if changes   │
        │     - Generate NP file if new items │
        │  6. Verify Price Changes            │
        │     - Split-screen interface        │
        │     - CHP search panel              │
        │     - Approve/reject changes        │
        │  7. Verify New Products             │
        │     - Department assignment         │
        │     - Margin calculation            │
        │     - Sale price determination      │
        └─────────────────────────────────────┘
                              ↓
        ┌─────────────────────────────────────┐
        │  8. Completion                      │
        │     - CL file saved                 │
        │     - PC file saved (if applicable) │
        │     - NP file saved (if applicable) │
        │     - Temp PDF deleted              │
        └─────────────────────────────────────┘
```

---

### Directory Structure

```
commercialLayer/
├── commercial_layer.html               # Shop selection interface
├── process_commercial_layer.php        # Main CL processing logic
├── verify_commercial_layer.php         # CL verification screen
├── save_commercial_layer.php           # Save CL file edits
├── generate_pc_np_files.php            # Generate PC and NP files
├── verify_price_changes.php            # PC verification screen
├── save_price_changes.php              # Save PC file edits
├── price_changes_complete.php          # PC completion screen
├── generate_np_file.php                # Generate NP file
├── verify_new_products.php             # NP verification screen
├── calculate_margins.php               # Margin calculation endpoint
├── save_new_products.php               # Save NP file edits
├── new_products_complete.php           # NP completion screen
├── getShopCHPprice.js                  # Puppeteer CHP price search
├── commercial_invoice_files/           # CL, PC, NP files directory
└── README.md                           # Commercial Layer documentation
```

---

### File Naming Conventions

**Commercial Layer (CL) File:**
- Format: `OCRsanity_[SupplierName]_[Date]_[Timestamp]_CL_[Timestamp].xlsx`
- Example: `OCRsanity_Gad_10-11-2025_10112025_110745_CL_23112025_085147.xlsx`
- Created from OCRsanity file with `_CL_[Timestamp]` suffix

**Price Change (PC) File:**
- Format: `OCRsanity_[SupplierName]_[Date]_[Timestamp]_CL_[Timestamp]_PRICE-CHANGE_[Timestamp].xlsx`
- Example: `OCRsanity_Gad_10-11-2025_10112025_110745_CL_23112025_085147_PRICE-CHANGE_231125_120000.xlsx`
- Created from CL file with `_PRICE-CHANGE_[Timestamp]` suffix

**New Products (NP) File:**
- Format: `OCRsanity_[SupplierName]_[Date]_[Timestamp]_CL_[Timestamp]_NEW-PRODUCTS_[Timestamp].xlsx`
- Example: `OCRsanity_Gad_10-11-2025_10112025_110745_CL_23112025_085147_NEW-PRODUCTS_231125_120000.xlsx`
- Created from CL file with `_NEW-PRODUCTS_[Timestamp]` suffix

**Timestamp Format:** `ddmmyy_hhmmss` (e.g., `231125_120000` = November 23, 2025 12:00:00)

---

### Commercial Layer File Structure (CL)

**Created from OCRsanity file with additional columns:**

| Column | Header | Source | Type | Description |
|--------|--------|--------|------|-------------|
| A-B | Metadata | OCRsanity | Various | InvoiceNo, SupplierName, InvoiceDate, InvoiceTotal, Remark, Sanity Method |
| C | Index | OCRsanity | Number | Row number |
| D | Barcode | OCRsanity | Text | Product barcode (13 digits max) |
| E | ItemName | OCRsanity | Text | Product name (truncated to 15 chars) |
| F | Qty | OCRsanity | Number | Quantity ordered |
| G | UnitPrice | OCRsanity | Number | Price per unit from invoice |
| H | LineTotal | OCRsanity | Number | Total for line item |
| I | Discount1 | OCRsanity | Number | Discount percentage (0-100) |
| J | Discount2 | OCRsanity | Number | Second discount percentage |
| K | ActualUnitPrice | OCRsanity | Number | Calculated actual unit price after discount |
| **L** | **CHPprice** | **CL Process** | **Number** | **Market price from CHP website** |
| **M** | **MinimalQty** | **CL Process** | **Number** | **Minimum order quantity (from CHP)** |
| **N** | **Origin** | **CL Process** | **Text** | **Product origin/manufacturer (from CHP)** |
| **O** | **PromoPrice** | **CL Process** | **Number** | **Promotional price if available (from CHP)** |
| **P** | **PriceDiff** | **CL Process** | **Text/Number** | **Price difference % or "Not Found"** |

**PriceDiff Calculation:**
- If product found in CHP: `((ActualUnitPrice - CHPprice) / CHPprice) × 100`
- If product not found in CHP: `"Not Found"`
- Formatted as percentage with 2 decimals (e.g., `5.25%`, `-3.10%`)

**Special Handling:**
- Columns L-P use ShopDefaultCity from shop configuration for CHP search
- CHP search powered by Puppeteer headless browser (getShopCHPprice.js)
- Temp PDF file created for verification (naming: `temp_[CLFileName].pdf`)

---

### Price Change File Structure (PC)

**Created from CL file, containing only rows with price differences:**

| Column | Header | Description |
|--------|--------|-------------|
| A-B | Metadata | Copied from CL (all rows, columns A-B only) |
| C | Original Index | Index from CL file (to track original position) |
| D | Barcode | Product barcode |
| E | ItemName | Product name |
| F | ItemERPName | ERP system name (editable by user) |
| G | ActualUnitPrice | Current invoice price |
| H | CHPprice | Market price from CHP |
| I | PriceDiff | Price difference percentage |
| J | ApprovedNewPrice | User-approved new price (editable) |
| K | InvoiceIdentifier | Invoice reference (without timestamp) |

**Row Population Logic:**
1. Copy columns A-B from CL file (ALL rows)
2. Populate columns C-K ONLY for rows where:
   - PriceDiff is numeric (not "Not Found")
   - PriceDiff ≠ 0
3. Rows are populated sequentially from row 2 onwards

**InvoiceIdentifier Extraction:**
- From CL filename: `OCRsanity_[SupplierName]_[Date]_[Timestamp]_CL_[Timestamp]`
- Extract: `[SupplierName]_[Date]` (remove both timestamps)
- Example: `Gad_10-11-2025` or `Gad_10-11-2025 A` (with letter suffix)

---

### New Products File Structure (NP)

**Created from CL file, containing only rows with "Not Found" in PriceDiff:**

| Column | Header | Description |
|--------|--------|-------------|
| A-B | Metadata | Copied from CL (all rows, columns A-B only) |
| C | Original Index | Index from CL file |
| D | Barcode | Product barcode (editable) |
| E | ItemName | Product name |
| F | ItemERPName | ERP system name (editable) |
| G | ActualUnitPrice | Current invoice price |
| H | Supplier | Supplier Hebrew name (from suppliers.json) |
| I | DepartmentName | Department (searchable dropdown - editable) |
| J | DepartmentMargin | Expected margin % (calculated, placeholder initially) |
| K | SalePrice | Sale price (editable) |
| L | ActualMargin | Actual margin % (calculated, placeholder initially) |
| M | InvoiceIdentifier | Invoice reference (without timestamp) |

**Row Population Logic:**
1. Copy columns A-B from CL file (ALL rows)
2. Populate columns C-M ONLY for rows where:
   - PriceDiff = "Not Found"
3. Rows are populated sequentially from row 2 onwards

**Margin Placeholders:**
- Initially set to "To be calculated"
- Orange border applied to cells J and L
- Calculated when user clicks "Calculate Margins" button

**Margin Calculation Formulas:**

**DepartmentMargin (Column J):**
- If DepartmentName is empty/null: `"Department Name is missing"`
- If DepartmentName is valid: Get `ExpectedMarginPercentage` from department config
- Convert to percentage format: `0.35 → 35%`
- Example: Department "Dairy" has ExpectedMarginPercentage = 0.40 → `40%`

**ActualMargin (Column L):**
- If SalePrice is empty/null/zero/negative: `"Sale Price is incorrect"`
- If SalePrice is valid: `((SalePrice/1.18) - ActualUnitPrice) / (SalePrice/1.18)`
- Convert to percentage format with 2 decimals: `0.3542 → 35.42%`
- Example: SalePrice = 100, ActualUnitPrice = 70 → `((100/1.18) - 70) / (100/1.18) → 17.52%`

**Supplier Hebrew Name Lookup:**
- Extract SupplierName from InvoiceIdentifier (first part before underscore)
- Example: `Gad_10-11-2025` → SupplierName = `Gad`
- Lookup in suppliers.json: `supplier.hebrewName`
- Fallback to English name if Hebrew name not found

---

### Configuration Files

**shops_V2.json Structure:**
```json
[
  {
    "shopName": "CountryMZ",
    "BackOfficeType": "comax",
    "shopDefaultCity": "Beer Sheva",
    "Departments": [
      {
        "DepartmentName": "Dairy",
        "ExpectedMarginPercentage": 0.35
      },
      {
        "DepartmentName": "Meat",
        "ExpectedMarginPercentage": 0.40
      }
    ]
  }
]
```

**Department Configuration Files:**
- Named: `[ShopName]_Departments.json`
- Example: `CountryMZ_Departments.json`
- Contains array of department names (for dropdown population)

**Shop Configuration Parameters:**
- `shopName`: Unique shop identifier
- `BackOfficeType`: Back-office system type ("comax", "priority", etc.)
- `shopDefaultCity`: City for CHP price search (e.g., "Beer Sheva", "Tel Aviv")
- `Departments`: Array of department objects with margin expectations
- `Invoice_to_upload_HeadersMapping_Comax`: Mapping configuration for generating ERP-compatible invoice files from CL files

---

### Invoice to Upload Headers Mapping

**Purpose:** Configurable mapping system to transform Commercial Layer (CL) files into ERP-specific invoice upload formats.

**Location:** `shops_V2.json` → `Invoice_to_upload_HeadersMapping_Comax`

**Structure:**
```json
"Invoice_to_upload_HeadersMapping_Comax": {
  "DestinationColumn": ["Header", "OriginColumn", "DataType"],
  ...
}
```

**Parameters:**

| Parameter | Type | Description | Example |
|-----------|------|-------------|---------|
| **DestinationColumn** | String | Column letter in the Invoice_to_upload file | "A", "B", "C" |
| **Header** | String | Column header text (row 1) in destination file | "שורה", "פריט", "כמות" |
| **OriginColumn** | String/Number | Source column in CL file, or `0` if no origin | "D", "F", "K", 0 |
| **DataType** | String | Data type for Excel formatting: "T" (text), "D" (double), "I" (integer), or `0` (no formatting) | "T", "D", "I", 0 |

**Example Configuration (CountryMZ - Comax):**
```json
"Invoice_to_upload_HeadersMapping_Comax": {
  "A": ["שורה", 0, 0],
  "B": ["פריט", "D", "T"],
  "C": ["שם פריט", 0, 0],
  "D": ["כמות", "F", "D"],
  "E": ["מחיר מכירה", 0, 0],
  "F": ["הנחה", 0, 0],
  "G": ["מחיר", "K", "D"]
}
```

**Mapping Breakdown:**

| Destination | Header (Hebrew) | Origin (CL Column) | Data Type | Description |
|-------------|-----------------|-------------------|-----------|-------------|
| A | שורה | 0 | 0 | Row number (auto-generated sequential) |
| B | פריט | D | T | Barcode (from CL column D, as text to prevent scientific notation) |
| C | שם פריט | 0 | 0 | Item name (no origin, left empty or manually filled) |
| D | כמות | F | D | Quantity (from CL column F, as double) |
| E | מחיר מכירה | 0 | 0 | Sale price (no origin, left empty or manually filled) |
| F | הנחה | 0 | 0 | Discount (no origin, left empty or manually filled) |
| G | מחיר | K | D | Cost price (from CL column K - ActualUnitPrice, as double) |

**Data Type Codes:**

- **`"T"`** - Text: Uses `setCellValueExplicit(..., DataType::TYPE_STRING)` to preserve formatting (prevents Excel from converting long numbers to scientific notation)
- **`"D"`** - Double: Numeric value with decimals, formatted as `#,##0.00`
- **`"I"`** - Integer: Whole number, formatted as `#,##0`
- **`0`** - No formatting: No specific data type enforcement, Excel auto-detects

**Processing Logic:**

1. **Load CL File:** Read Commercial Layer Excel file (columns A-P)
2. **Load Mapping:** Get `Invoice_to_upload_HeadersMapping_Comax` from shop config
3. **Create Destination File:** New Excel spreadsheet for ERP upload
4. **Set Headers:** Write header text to row 1 based on mapping
5. **Process Data Rows:**
   - For each row in CL file (starting from row 2):
     - For each destination column in mapping:
       - If `OriginColumn = 0`: Skip or auto-generate (e.g., row number)
       - If `OriginColumn = letter`: Copy value from CL file column
       - Apply `DataType` formatting if specified
6. **Save File:** Output as XLSX or CSV based on `BackOfficeType`

**Origin Column = 0 Special Cases:**

| Column | Header | Behavior |
|--------|--------|----------|
| A | שורה | Auto-generate sequential row numbers (1, 2, 3...) |
| C | שם פריט | Leave empty (to be filled manually or from price list) |
| E | מחיר מכירה | Leave empty (to be filled manually or from price list) |
| F | הנחה | Leave empty or default to 0 |

**CL File Column Reference:**

From Commercial Layer file structure:
- **Column D:** Barcode
- **Column E:** ItemName
- **Column F:** Qty
- **Column G:** UnitPrice
- **Column H:** LineTotal
- **Column I:** Discount1
- **Column K:** ActualUnitPrice (calculated after discounts)
- **Column L:** CHPprice
- **Column P:** PriceDiff

**Shop-Specific Customization:**

Different shops may have different ERP requirements:

**Comax Format:**
- XLSX file format
- Hebrew headers
- Specific column order (Row, Barcode, Name, Qty, Sale Price, Discount, Cost Price)
- Barcode as text to prevent scientific notation

**All4Shops Format (Future):**
- CSV file format
- Different column order
- Different headers
- Additional mapping required

**Priority Format (Future):**
- Different structure entirely
- May require additional columns

**Benefits:**

1. **Flexibility:** Each shop can have custom ERP upload format
2. **Maintainability:** Change mapping without code changes
3. **Scalability:** Easy to add new shops with different ERP systems
4. **Clarity:** Clear documentation of column sources and types
5. **Validation:** Data types ensure proper Excel formatting

**Code Location (Future):**
- Implementation: `BOpack/generateInvoiceToUpload.php`
- Reads mapping from `shops_V2.json`
- Processes CL files from `commercialLayer/commercial_invoice_files/`
- Outputs to `BOpack/output/` directory

---

### CHP Price Search Integration

**Technology:** Puppeteer (headless Chrome browser)

**Implementation:** [getShopCHPprice.js](commercialLayer/getShopCHPprice.js:1)

**Search Process:**
1. Launch headless browser
2. Navigate to CHP website
3. Select city from shop configuration (`shopDefaultCity`)
4. Enter barcode in search field
5. Extract product data:
   - Market price (CHPprice)
   - Minimal quantity (MinimalQty)
   - Origin/manufacturer (Origin)
   - Promotional price (PromoPrice)
6. Return data or "Not Found" if product doesn't exist

**Search Endpoint:** Called by [process_commercial_layer.php](commercialLayer/process_commercial_layer.php)

**Error Handling:**
- Network timeout: Return "Search Error"
- Product not found: Return "Not Found"
- Invalid barcode: Return "Invalid Barcode"

**Performance:**
- Processes one barcode at a time
- Average search time: 2-3 seconds per barcode
- Progress indicator shown during batch processing

---

### Verification Screens

#### 1. CL Verification Screen

**File:** [verify_commercial_layer.php](commercialLayer/verify_commercial_layer.php)

**Features:**
- **Auto-save:** Changes saved automatically on cell blur (no manual save button)
- **Editable columns:** All columns editable (especially L-P for manual corrections)
- **PDF viewer:** Temp PDF displayed for reference
- **Real-time updates:** Cell edits immediately persisted to Excel file

**Layout:**
```
┌────────────────────────────────────────────────────────┐
│  Header: Commercial Layer Verification                │
│  File: [filename] | Shop: [shopname]                  │
│  [Conclude CL - no PC/NP] [Generate PC & NP Files]   │
└────────────────────────────────────────────────────────┘
┌─────────────────────┬──────────────────────────────────┐
│                     │                                  │
│  Excel Spreadsheet  │       PDF Viewer                 │
│  (Handsontable)     │       (PDF.js)                   │
│  Auto-save on blur  │       Multi-page scrollable      │
│                     │                                  │
└─────────────────────┴──────────────────────────────────┘
```

**Button Actions:**
- **"Conclude CL - no PC/NP"**: Save CL file, delete temp PDF, show completion message
- **"Generate PC & NP Files"**: Save CL file, delete temp PDF, generate PC and NP files

#### 2. PC Verification Screen

**File:** [verify_price_changes.php](commercialLayer/verify_price_changes.php)

**Features:**
- **Split-screen layout:** PC data (right, Handsontable grid) + CHP search panel (left)
- **CHP search panel:** Live price search by barcode (click-to-copy from table)
- **Editable columns:** Rec Price, Rec Mrgn, Recommend — all three have bright yellow headers
- **Bidirectional editing:** Edit Rec Price → Rec Mrgn auto-updates (gold); edit Rec Mrgn → Rec Price auto-updates (gold)
- **Auto-save on Continue:** Dirty rows saved to Excel before navigating to NP process
- **Final action:** "Re-calculate Recommended Margin" (saves) + "Continue to New Product Process"

**Layout:**
```
┌────────────────────────────────────────────────────────┐
│  Header: Verify Price Changes                         │
│  [🔄 Re-calculate] [➡️ Continue to NP]  - Right side  │
└────────────────────────────────────────────────────────┘
┌─────────────────────┬──────────────────────────────────┐
│                     │                                  │
│  CHP Search Panel   │    Handsontable Grid             │
│  - City input       │    Columns A-B hidden            │
│  - Barcode input    │    Editable: Rec Price,          │
│  - Search button    │             Rec Mrgn,            │
│  - Results table    │             Recommend            │
│                     │    Yellow headers on editable    │
│                     │    Gold cell = calculated output │
│                     │                                  │
└─────────────────────┴──────────────────────────────────┘
```

**CHP Panel Features:**
- City input (pre-filled from shop config default city)
- Barcode input field (populated by clicking barcode in table)
- Search button (triggers Puppeteer/CHP search via AJAX)
- Results display: min/avg/max price stats + per-store price table
- Loading indicator during search

#### 3. NP Verification Screen

**File:** [verify_new_products.php](commercialLayer/verify_new_products.php)

**Features:**
- **Split-screen layout:** NP data (right) + CHP search panel (left)
- **Searchable dropdown:** Department selection using Select2 library
- **Editable columns:** D (Barcode), F (ItemERPName), I (DepartmentName), K (SalePrice)
- **Margin calculation:** "Calculate Margins" button fills columns J and L
- **Final action:** "Save New Products File" button

**Layout:**
```
┌────────────────────────────────────────────────────────┐
│  Header: Verify New Products                          │
│  [Calculate Margins] [Save New Products File]         │
│  - Right side                                         │
└────────────────────────────────────────────────────────┘
┌─────────────────────┬──────────────────────────────────┐
│                     │                                  │
│  CHP Search Panel   │    NP Data Table                 │
│  (Same as PC)       │    (Columns C-M visible)         │
│                     │    Columns A-B hidden            │
│                     │    Editable: D, F, I, K          │
│                     │    Searchable dropdown: I        │
│                     │    Orange placeholders: J, L     │
│                     │                                  │
└─────────────────────┴──────────────────────────────────┘
```

**Margin Calculation Workflow:**
1. User fills in DepartmentName (column I) using searchable dropdown
2. User fills in SalePrice (column K)
3. User clicks "Calculate Margins"
4. System calculates:
   - DepartmentMargin (column J) from department config
   - ActualMargin (column L) from formula
5. Orange borders removed from calculated cells
6. Page reloads to show calculated values
7. User reviews and clicks "Save New Products File"

---

### Complete Workflow Example

**Scenario:** Processing Gad supplier invoice for CountryMZ shop

**Step 1: Upload OCR Sanity File**
- User uploads: `OCRsanity_Gad_10-11-2025_10112025_110745.xlsx`
- User selects shop: "CountryMZ"
- System creates: `OCRsanity_Gad_10-11-2025_10112025_110745_CL_23112025_085147.xlsx`

**Step 2: CL Processing**
- System copies all data from OCRsanity file
- System searches CHP for each barcode (using "Beer Sheva" city)
- System populates columns L-P with CHP data and price differences
- System creates temp PDF: `temp_OCRsanity_Gad_10-11-2025_10112025_110745_CL_23112025_085147.xlsx.pdf`
- System redirects to CL verification screen

**Step 3: CL Verification**
- User reviews CL file with PDF side-by-side
- User makes corrections if needed (auto-saved)
- User clicks "Generate PC & NP Files"
- System saves CL file
- System deletes temp PDF (CL stage concluded)

**Step 4: PC/NP Generation**
- System scans PriceDiff column (P)
- Finds 5 rows with numeric price differences (price changes)
- Finds 2 rows with "Not Found" (new products)
- System generates PC file with 5 rows of data
- System generates NP file with 2 rows of data
- System redirects to PC verification screen

**Step 5: PC Verification**
- User reviews 5 price changes
- User uses CHP panel to verify prices
- User approves new prices in column J
- User fills in ItemERPName in column F
- User clicks "Save Price Changes File"
- System saves PC file
- System redirects to PC completion screen
- User clicks "Continue to New Product Process"

**Step 6: NP Verification**
- User reviews 2 new products
- User uses CHP panel to search for market prices
- User fills in ItemERPName (column F)
- User selects Department from searchable dropdown (column I)
- User enters SalePrice (column K)
- User clicks "Calculate Margins"
- System calculates DepartmentMargin (40%) and ActualMargin (35.42%)
- User reviews calculations
- User clicks "Save New Products File"
- System saves NP file
- System redirects to NP completion screen

**Final Result:**
- CL file saved: ✅
- PC file saved: ✅ (5 price changes documented)
- NP file saved: ✅ (2 new products ready for inventory)
- Temp PDF deleted: ✅
- Commercial Layer process complete

---

### Key Features

**1. Auto-Save in CL Verification**
- Eliminates need for manual save button
- Cell changes persisted immediately on blur
- Reduces risk of data loss
- Improves user experience

**2. Searchable Department Dropdown**
- Uses Select2 jQuery plugin
- RTL (right-to-left) support for Hebrew
- Type-to-search functionality
- Clear selection option

**3. Click-to-Copy Barcodes**
- Barcodes in PC/NP tables are clickable
- Clicking copies barcode to CHP search panel
- Barcode field is also editable (dual functionality)
- Streamlines price verification workflow

**4. Dynamic Margin Calculation**
- Margins calculated on-demand (not automatic)
- User controls when to calculate
- Validates required fields (DepartmentName, SalePrice)
- Shows error messages in cells if validation fails

**5. Sequential Row Population**
- PC/NP files always start from row 2
- Rows populated consecutively (no gaps)
- Columns A-B preserved from CL file (all rows)
- Columns C onwards populated only for relevant rows

**6. Session State Management**
- CL filename stored in session
- Shop name preserved across screens
- NP filename stored for continuation
- Enables smooth multi-screen workflow

---

### File Lifecycle

**CL File:**
1. Created in [process_commercial_layer.php](commercialLayer/process_commercial_layer.php)
2. Edited in [verify_commercial_layer.php](commercialLayer/verify_commercial_layer.php) (auto-save)
3. **Saved and concluded** in [generate_pc_np_files.php](commercialLayer/generate_pc_np_files.php:53-55)
4. Remains in `commercial_invoice_files/` directory (permanent)

**Temp PDF:**
1. Created in [process_commercial_layer.php](commercialLayer/process_commercial_layer.php)
2. Displayed in [verify_commercial_layer.php](commercialLayer/verify_commercial_layer.php)
3. **Deleted** in [generate_pc_np_files.php](commercialLayer/generate_pc_np_files.php:57-62)
4. Purpose: Temporary reference for CL verification only

**PC File:**
1. Created in [generate_pc_np_files.php](commercialLayer/generate_pc_np_files.php)
2. Edited in [verify_price_changes.php](commercialLayer/verify_price_changes.php)
3. Saved in [save_price_changes.php](commercialLayer/save_price_changes.php)
4. Remains in `commercial_invoice_files/` directory (permanent)

**NP File:**
1. Created in [generate_np_file.php](commercialLayer/generate_np_file.php)
2. Edited in [verify_new_products.php](commercialLayer/verify_new_products.php)
3. Margin calculation in [calculate_margins.php](commercialLayer/calculate_margins.php)
4. Saved in [save_new_products.php](commercialLayer/save_new_products.php)
5. Remains in `commercial_invoice_files/` directory (permanent)

---

### Important Implementation Details

**1. InvoiceIdentifier Extraction**

InvoiceIdentifier is extracted from CL filename by removing both timestamps:

```php
// CL filename: OCRsanity_Gad_10-11-2025_10112025_110745_CL_23112025_085147.xlsx
// Extract: Gad_10-11-2025_10112025_110745
// Remove timestamp: _10112025_110745
// Result: Gad_10-11-2025
```

Regex pattern: `/_\d{8}_\d{6}$/` (removes `_ddmmyyyy_hhmmss` from end)

**2. Column A-B Preservation**

All generated files (PC, NP) copy columns A-B from CL file for ALL rows:
- Preserves metadata alignment
- Enables Excel formula references
- Maintains file structure consistency
- Columns A-B hidden in UI (not shown to user)

**3. Sequential Row Population (PC/NP)**

Critical rule: When populating columns C onwards in PC/NP files:
- First qualifying row from CL → Row 2 in PC/NP
- Second qualifying row from CL → Row 3 in PC/NP
- Third qualifying row from CL → Row 4 in PC/NP
- etc.

**Example:**
```
CL File:
Row 5: PriceDiff = 5.25%     → PC Row 2
Row 12: PriceDiff = -3.10%   → PC Row 3
Row 23: PriceDiff = 0.75%    → PC Row 4

NP File:
Row 8: PriceDiff = "Not Found"  → NP Row 2
Row 18: PriceDiff = "Not Found" → NP Row 3
```

**4. No Price Changes or New Products**

If CL file has:
- No price changes (all PriceDiff = 0 or "Not Found" only)
- No new products (no "Not Found" entries)

User clicks "Conclude CL - no PC/NP" button:
- CL file saved
- Temp PDF deleted
- Completion message shown
- No PC or NP files generated

---

### Technologies Used

**Backend:**
- PHP 8.x with PhpSpreadsheet library
- Puppeteer (Node.js) for CHP price scraping
- Session management for workflow state

**Frontend:**
- HTML5, CSS3, JavaScript
- Handsontable (Excel-like editing)
- PDF.js (PDF rendering)
- jQuery + Select2 (searchable dropdowns)

**External Integration:**
- CHP website (market price source)
- Headless Chrome (Puppeteer automation)

---

### Future Enhancements

**1. Bulk Price Approval**
- Select multiple price changes
- Approve all in one action
- Reject with reason codes

**2. Price History Tracking**
- Store historical price changes
- Show price trends over time
- Flag unusual price spikes

**3. Auto-Department Assignment**
- AI-based department suggestion from product name
- Historical department mapping
- Supplier-specific department rules

**4. Margin Optimization Suggestions**
- Recommend sale prices based on desired margin
- Compare margins across similar products
- Alert on below-minimum margin thresholds

**5. Multi-Supplier Batch Processing**
- Process multiple invoices in sequence
- Consolidated PC/NP reports
- Batch approval workflows

**6. ERP Integration**
- Direct export to back-office system (Comax, Priority)
- Automatic product creation
- Price update synchronization

---

### Troubleshooting

**Issue:** CHP search times out
- **Cause:** Network latency, website down, or city not available
- **Solution:** Check getShopCHPprice.js timeout settings, verify city name in shop config

**Issue:** NP file shows wrong margins
- **Cause:** Department config missing or incorrect ExpectedMarginPercentage
- **Solution:** Check [ShopName]_Departments.json file structure

**Issue:** PC file is empty even with price changes
- **Cause:** PriceDiff column has "Not Found" or zero values
- **Solution:** Verify CHP search completed successfully in CL stage

**Issue:** Columns A-B showing in PC/NP screens
- **Cause:** Display logic issue in verify_price_changes.php or verify_new_products.php
- **Solution:** Check `if ($colIdx < 2) continue;` condition in table rendering

**Issue:** Sequential row population broken
- **Cause:** Using CL row indices instead of sequential counter
- **Solution:** Verify `$pcRowNum++` or `$npRowNum++` incrementation logic

---

**Last Updated:** November 23, 2025
**Status:** ✅ Commercial Layer Complete - Full PC & NP Workflow Implemented
**Next Phase:** ERP integration, price history tracking, bulk approval workflows

---

## Stage 5: Back Office Pack (BOpack) Process

**Location:** `C:\xampp\htdocs\website\BOpackR\`
**Version:** BOpackR (Rewritten)
**Created:** December 15, 2025
**Status:** ✅ Complete - Ready for Testing

### Overview

The Back Office Pack (BOpack) process is the **final stage** in the Retailomatics Beta pipeline. It consolidates all processed invoices and price/product data for a specific shop and date, generating ERP-ready files for upload to the back-office system.

**Purpose:**
- Aggregate all Commercial Layer (CL) files for a shop/date
- Generate consolidated invoice list and individual upload files
- Create aggregated price change and new product lists
- Prepare data in ERP-specific format using configurable mappings

**Input:**
- Commercial Layer files (`*_CL_*.xlsx`)
- Price Change files (`*_PRICE-CHANGE_*.xlsx`)
- New Products files (`*_NEW-PRODUCTS_*.xlsx`)

**Output:**
- `invoice_list_ddmmyy.xlsx` - Master invoice list
- `invoice_to_upload_X.xlsx` - Individual invoice upload files (one per CL file)
- `price_change_list_ddmmyy.xlsx` - Consolidated price changes
- `new_products_list_ddmmyy.xlsx` - Consolidated new products

---

### BOpack Architecture

**Entry Point:** [bopack_start.php](BOpackR/bopack_start.php)
- Shop selection (dropdown with Select2)
- Process date selection (date picker)
- Submits to main processing script

**Main Processor:** [process_bopack_r.php](BOpackR/process_bopack_r.php)
- File discovery and grouping
- Invoice list generation
- Invoice upload files generation
- Price change list generation
- New products list generation

---

### File Discovery Algorithm

**Process:**
1. Scan `commercialLayer/commercial_invoice_files/` directory
2. Filter files by shop name and process date
3. Categorize files into three groups:
   - **CL files:** Match pattern `*_CL_ddmmyyyy_hhmmss.xlsx`
   - **PC files:** Match pattern `*_PRICE-CHANGE_ddmmyy_hhmmss.xlsx`
   - **NP files:** Match pattern `*_NEW-PRODUCTS_ddmmyy_hhmmss.xlsx`

**Important Notes:**
- PC and NP files contain `_CL_` in their names, so they must be checked FIRST
- Date format in CL files: `ddmmyyyy` (8 digits)
- Date format in PC/NP files: `ddmmyy` (6 digits)
- Files are grouped by timestamp to match related CL, PC, and NP files

**Code Location:** [process_bopack_r.php:132-158](BOpackR/process_bopack_r.php#L132-L158)

```php
// Check PC and NP first since they contain _CL_ in their names
if (preg_match('/_PRICE-CHANGE_\d{6}_\d{6}\.xlsx$/', $file)) {
    $pcFiles[] = [...];
} elseif (preg_match('/_NEW-PRODUCTS_\d{6}_\d{6}\.xlsx$/', $file)) {
    $npFiles[] = [...];
} elseif (preg_match('/_CL_\d{8}_\d{6}\.xlsx$/', $file)) {
    $clFiles[] = [...];
}
```

---

### Step 1: Invoice List Generation

**Purpose:** Create a master list of all invoices processed for the shop/date

**File Name:** `invoice_list_ddmmyy.xlsx`

**Structure:**
| Column | Header | Source | Format |
|--------|--------|--------|--------|
| A | Invoice Number | CL Cell A3 | Text |
| B | Invoice Date | CL Cell B3 | dd.mm.yyyy |
| C | Invoice File Name | CL filename | Text |

**Date Formatting Logic:**
- Handles multiple input formats: `dd-mm-yyyy`, `dd.mm.yyyy`, `dd-mm-yy`, `dd.mm.yy`
- Converts 2-digit years: 00-50 → 2000-2050, 51-99 → 1951-1999
- Output format: Always `dd.mm.yyyy`

**Code Location:** [process_bopack_r.php:178-210](BOpackR/process_bopack_r.php#L178-L210)

---

### Step 2: Invoice Upload Files Generation

**Purpose:** Create individual upload files for each invoice, formatted for ERP system

**File Name:** `invoice_to_upload_X.xlsx` (X = sequential counter starting at 1)

**Configuration:** Uses `Invoice_to_upload_HeadersMapping_Comax` from `shops_V2.json`

**Mapping Structure:**
```json
"Invoice_to_upload_HeadersMapping_Comax": {
  "A": ["שורה", 0, 0],           // Row index (origin=0 means auto-generated)
  "B": ["ברקוד", "D", "T"],      // Barcode from CL column D, Text type
  "C": ["כמות", "F", "I"],       // Quantity from CL column F, Integer type
  "D": ["מחיר יחידה", "K", "D"]  // Unit price from CL column K, Double type
}
```

**Mapping Parameters:**
- **[0]** - Header name (Hebrew/ERP-specific)
- **[1]** - Source column from CL file (or 0 for auto-generated)
- **[2]** - Data type: "T" (Text), "D" (Double), "I" (Integer), or 0 for row index

**Row Indexing:**
- Starts at 1 for first data row (row 2 in Excel)
- Sequential numbering independent of source row numbers
- Handles empty rows by skipping them

**File Deletion:**
- Deletes existing file before creation to avoid conflicts

**Code Location:** [process_bopack_r.php:218-350](BOpackR/process_bopack_r.php#L218-L350)

---

### Step 3: Price Change List Generation

**Purpose:** Consolidate all price changes from PC files into one master list

**File Name:** `price_change_list_ddmmyy.xlsx`

**Configuration:** Uses `Price_change_list_HeadersMapping_Comax` from `shops_V2.json`

**Mapping Structure:**
```json
"Price_change_list_HeadersMapping_Comax": {
  "A": ["שורה", 0, 0],
  "B": ["ברקוד", "D", "T"],
  "C": ["מחיר ישן", "I", "D"],
  "F": ["שינוי עלות", "J", "P"],    // P = Percentage type
  "G": ["מרווח נוכחי", "K", "P"],
  "H": ["מרווח מומלץ", "P", "P"]
}
```

**Data Types:**
- **T** (Text): Stored as string
- **D** (Double): Formatted with comma separator (e.g., 1,234.56)
- **I** (Integer): Formatted as whole number
- **P** (Percentage): Special handling for percentage values

**Percentage Formatting:**
```php
// Remove % sign, convert to decimal
$percentValue = str_replace('%', '', $value);
$percentDecimal = floatval($percentValue) / 100;

// Store as decimal and format as percentage
$sheet->setCellValue($cell, $percentDecimal);
$sheet->getStyle($cell)->getNumberFormat()->setFormatCode('0.00%');
```

**Empty Row Detection:**
- Checks key columns (D, I, J, K, P) for data
- Skips rows where all key columns are empty or zero

**Code Location:** [process_bopack_r.php:385-497](BOpackR/process_bopack_r.php#L385-L497)

---

### Step 4: New Products List Generation

**Purpose:** Consolidate all new products from NP files into one master list

**File Name:** `new_products_list_ddmmyy.xlsx`

**Configuration:** Uses `New_products_list_HeadersMapping_Comax` from `shops_V2.json`

**Mapping Structure:**
```json
"New_products_list_HeadersMapping_Comax": {
  "A": ["מס פריט", "D", "T"],      // Item number from column D
  "B": ["שם פריט", "F", "T"],      // Item name from column F
  "C": ["ברקוד", "D", "T"],        // Barcode from column D
  "D": ["מחיר קניה", "G", "D"],    // Purchase price from column G
  "E": ["ספק", 0, "I"],            // Supplier code (special handling)
  "F": ["מחיר מכירה", "K", "D"],   // Sale price from column K
  "G": ["מחלקה", 0, "I"],          // Department code (special handling)
  "H": ["שורה מקורית", "C", "I"],  // Original row from column C
  "I": ["מזהה חשבונית", "M", "T"], // Invoice ID from column M
  "J": ["שם מחלקה", "H", "T"]      // Department name from column H
}
```

**Special Handling for Origin=0:**
When mapping has `origin=0`, the column requires special handling:

- **Column E (ספק - Supplier):** Populated from NP file column N (SupplierCode)
- **Column G (מחלקה - Department):** Populated from NP file column O (DepartmentCode)

```php
if ($originCol === 0) {
    // Column E: SupplierCode from NP column N
    if ($destCol === 'E') {
        $supplierCodeValue = $npSheet->getCell('N' . $sourceRow)->getValue();
        $newProductsSheet->setCellValue($destCol . $destRow, (int)$supplierCodeValue);
    }
    // Column G: DepartmentCode from NP column O
    elseif ($destCol === 'G') {
        $deptCodeValue = $npSheet->getCell('O' . $sourceRow)->getValue();
        $newProductsSheet->setCellValue($destCol . $destRow, (int)$deptCodeValue);
    }
}
```

**Empty Row Detection:**
- Checks key source columns: D, F, G, K (not A-D)
- Column D: Item Number/Barcode
- Column F: Item Name
- Column G: Purchase Price
- Column K: Sale Price
- Skips rows where all key columns are empty or contain only zeros

**Code Location:** [process_bopack_r.php:501-599](BOpackR/process_bopack_r.php#L501-L599)

---

### Configuration System

**File:** [shops_V2.json](configDir/shops_V2.json)

**Three Mapping Types:**

**1. Invoice_to_upload_HeadersMapping_Comax**
- Maps CL file columns to ERP upload format
- Row index auto-generated (origin=0)

**2. Price_change_list_HeadersMapping_Comax**
- Maps PC file columns to consolidated format
- Supports percentage data type ("P")
- Row index auto-generated (origin=0)

**3. New_products_list_HeadersMapping_Comax**
- Maps NP file columns to consolidated format
- Special handling for Supplier/Department codes (origin=0)
- Row index NOT auto-generated (uses source data)

**Example Shop Configuration:**
```json
{
  "ShopName": "CountryMZ",
  "Invoice_to_upload_HeadersMapping_Comax": {
    "A": ["שורה", 0, 0],
    "B": ["ברקוד", "D", "T"],
    "C": ["כמות", "F", "I"],
    "D": ["מחיר יחידה", "K", "D"]
  },
  "Price_change_list_HeadersMapping_Comax": {
    "A": ["שורה", 0, 0],
    "B": ["ברקוד", "D", "T"],
    "F": ["שינוי עלות", "J", "P"]
  },
  "New_products_list_HeadersMapping_Comax": {
    "A": ["מס פריט", "D", "T"],
    "E": ["ספק", 0, "I"],
    "G": ["מחלקה", 0, "I"]
  }
}
```

---

### Output Files Location

**Directory:** `BOpackR/output/{ShopName}_{ProcessDate}/`

**Example:** `BOpackR/output/CountryMZ_26-11-2025/`

**Files Generated:**
```
invoice_list_261125.xlsx
invoice_to_upload_1.xlsx
invoice_to_upload_2.xlsx
invoice_to_upload_3.xlsx
price_change_list_261125.xlsx
new_products_list_261125.xlsx
```

---

### Complete BOpack Workflow

**Step 1: User Input**
1. Navigate to [bopack_start.php](BOpackR/bopack_start.php)
2. Select shop from dropdown (populated from `shops_V2.json`)
3. Select process date (default: today)
4. Click "התחל עיבוד" (Start Processing)

**Step 2: File Discovery**
1. Scan `commercialLayer/commercial_invoice_files/` for matching files
2. Filter by shop name and date
3. Categorize into CL, PC, and NP groups
4. Display counts: X CL files, Y PC files, Z NP files found

**Step 3: Invoice Processing**
1. Generate `invoice_list_ddmmyy.xlsx` from all CL files
2. Generate `invoice_to_upload_X.xlsx` for each CL file
3. Apply Invoice_to_upload_HeadersMapping_Comax
4. Auto-number rows starting at 1

**Step 4: Price Change Processing**
1. Load all PC files for the date
2. Apply Price_change_list_HeadersMapping_Comax
3. Handle percentage formatting
4. Generate consolidated `price_change_list_ddmmyy.xlsx`
5. Skip empty rows

**Step 5: New Products Processing**
1. Load all NP files for the date
2. Apply New_products_list_HeadersMapping_Comax
3. Handle special origin=0 columns (Supplier, Department codes)
4. Generate consolidated `new_products_list_ddmmyy.xlsx`
5. Skip empty rows

**Step 6: Completion**
- Display success message with counts
- Show output directory path
- Provide "חזור למסך הפתיחה" (Return to start) link

---

### Key Features

**1. Configurable Column Mapping**
- No code changes needed for different ERP systems
- Shop-specific mappings in JSON config
- Support for multiple data types

**2. Intelligent File Discovery**
- Handles complex filename patterns
- Groups related files by timestamp
- Validates date formats

**3. Data Type Handling**
- Text (T): String formatting
- Double (D): Number with comma separator
- Integer (I): Whole numbers
- Percentage (P): Decimal stored as percentage

**4. Row Management**
- Auto-generated sequential row numbers
- Empty row detection and skipping
- Proper Excel formatting

**5. File Cleanup**
- Deletes existing files before creation
- Prevents duplicate/conflicting files

---

### Error Handling

**No Files Found:**
```
Error: No CL files found for shop 'ShopName' and date 'dd-mm-yyyy'
```
- Check shop name spelling
- Verify date format
- Confirm files exist in commercialLayer/commercial_invoice_files/

**Missing Mapping Configuration:**
```
Warning: Invoice_to_upload_HeadersMapping_Comax not found in shop config.
Skipping invoice upload file generation.
```
- Check shops_V2.json for shop configuration
- Verify mapping name spelling
- Ensure mapping structure is correct

**Empty Result Files:**
- Check source files have data in expected columns
- Verify empty row detection logic
- Review column mapping source columns

---

### Known Issues & Future Improvements

**Current Limitations:**
1. Products without original cost (OriginalUnitPrice) in price list:
   - Currently marked as "Not Found" in PriceDiff column
   - Excluded from PC files (floatval("Not Found") = 0)
   - Treated as New Products
   - **Note:** This mechanism may need adjustment based on testing

**Future Enhancements:**
1. Batch processing for multiple shops/dates
2. Progress indicators for large file sets
3. Validation reports (data quality checks)
4. Direct ERP system integration
5. Historical tracking and comparison
6. Error recovery mechanisms

---

### Troubleshooting

**Issue:** Files found but categorized incorrectly
- **Cause:** PC/NP files contain "_CL_" in names and matched CL pattern first
- **Solution:** Check PC and NP patterns BEFORE CL pattern in regex matching

**Issue:** Date format mismatch in file discovery
- **Cause:** CL files use ddmmyyyy (8 digits), PC/NP use ddmmyy (6 digits)
- **Solution:** Use correct regex patterns: `\d{8}` for CL, `\d{6}` for PC/NP

**Issue:** New products list showing empty rows with zeros
- **Cause:** Empty row detection checking wrong columns (A-D instead of D,F,G,K)
- **Solution:** Check key source columns that actually contain product data

**Issue:** Supplier/Department codes missing in new products list
- **Cause:** origin=0 columns were being skipped entirely
- **Solution:** Special handling to populate from NP columns N and O

**Issue:** Row indexing starting at 2 instead of 1
- **Cause:** Using Excel row number directly instead of separate counter
- **Solution:** Use dedicated $rowIndex counter starting at 1

---

**Last Updated:** December 15, 2025
**Status:** ✅ BOpack Process Complete - Ready for Testing
**Next Phase:** Testing with real data, potential adjustments to price change mechanism

---

## Stage 1: Invoice Pre-Process (PP) - PreProcess2 System

**Location:** `C:\xampp\htdocs\website\PreProcess2\`
**Version:** 2.0 (Beta Stage - Retailomatics System)
**Created:** November 23, 2025
**Status:** ✅ Complete

### Overview

PreProcess2 is a redesigned invoice pre-processing system that combines multi-page PDF invoices into single files with proper naming conventions. This system is the **first stage** in the Retailomatics Beta pipeline and prepares invoices for OCR analysis.

**Key Innovation:** Unlike the legacy PreProcess system, PreProcess2 **does not send emails**. All processed files remain in `preProcessDir` for the next stage (OA - OCR and Analysis).

### System Architecture

```
┌─────────────────────────────────────────────────────────────┐
│           RETAILOMATICS BETA SYSTEM - STAGE 1                │
└─────────────────────────────────────────────────────────────┘

Input: Raw PDF scans in preProcessDir
    ↓
ProcessInvoices.php
- Display all PDFs with embedded preview
- User inputs: Supplier, Letter, Page Number, Date
- User can discard unwanted pages
    ↓
AppendAndRename.php
- Groups PDFs by Supplier + Letter + Date
- Merges pages using three-tier fallback (FPDI → PDFtk → Ghostscript)
- Renames: "{Supplier} {dd-mm-yy} {Letter}.pdf"
- Moves original pages to TempPP
- Keeps merged PDFs in preProcessDir
    ↓
Output: Properly named merged PDFs ready for Stage 2 (OA)
```

### Files

**[ProcessInvoices.php](PreProcess2/ProcessInvoices.php)**
- Entry point for the pre-processing workflow
- Displays all PDF files from `../preProcessDir`
- Visual PDF preview with embedded viewer
- Form inputs: Supplier (Hebrew autocomplete), Letter (A-J), Page Number (1-20), Date, Discard toggle

**[AppendAndRename.php](PreProcess2/AppendAndRename.php)**
- Processes submitted form data
- Groups PDFs by Supplier + Letter + Date
- Merges multi-page invoices using three fallback methods:
  1. **FPDI** (primary - PHP library, fast)
  2. **PDFtk** (fallback - handles compressed PDFs)
  3. **Ghostscript** (second fallback - handles complex operations)
- Outputs merged PDFs to `preProcessDir` with naming: `{Supplier} {dd-mm-yy} {Letter}.pdf`
- Moves original page files to `TempPP` directory
- Displays comprehensive results page

**[README.md](PreProcess2/README.md)**
- Complete system documentation
- Usage instructions
- Error handling guide
- Integration notes for Retailomatics Beta System

### File Naming Convention

**Input:** Any PDF filename (e.g., `scan001.pdf`, `IMG_2023.pdf`)

**Output:** `{SupplierEnglish} {dd-mm-yy} {Letter}.pdf`
- Example: `Tayari 15-11-25 A.pdf`
- Example: `FarmaDeal 23-11-25 B.pdf`

**Extraction Logic:**
1. User selects Supplier (Hebrew name from autocomplete)
2. System maps Hebrew name → English name using `suppliers.json`
3. User selects Letter (A-J) to distinguish multiple invoices on same date
4. User selects Date (defaults to today)
5. System formats date as dd-mm-yy

### Directory Structure

```
PreProcess2/
├── ProcessInvoices.php          # Entry point - display PDFs
├── AppendAndRename.php           # Processing logic - merge PDFs
└── README.md                     # Complete documentation

../preProcessDir/                 # Source and destination directory
├── [input PDFs]                  # Unprocessed PDF pages
├── [merged PDFs]                 # Output: "Supplier dd-mm-yy L.pdf"
└── TempPP/                       # Archived original page files
```

### PDF Merging Methods (Three-Tier Fallback)

**1. FPDI (Primary)**
- PHP library (setasign/fpdi)
- Fast, no external dependencies
- Cannot handle compressed PDFs

**2. PDFtk (Fallback)**
- Command-line tool
- Handles all PDF types including compressed
- Requires installation

**3. Ghostscript (Second Fallback)**
- Command-line tool
- Industry standard, very robust
- Requires installation

**Automatic Fallback Chain:**
- Try FPDI → If fails (compressed PDF) → Try PDFtk → If fails → Try Ghostscript → If all fail → Show error with installation links

### Results Reporting

After processing, the system displays:
- **Success items:** Document name, page count, page numbers used, method used (FPDI/PDFtk/Ghostscript)
- **Error items:** Document name, all error messages (FPDI/PDFtk/Ghostscript), installation links
- **Discarded files:** List of files moved to TempPP
- Link to process more invoices

### Example Workflow

**Scenario:** Processing 3 pages of a Tayari invoice from November 15, 2025

**Input Files:**
- `scan001.pdf`
- `scan002.pdf`
- `scan003.pdf`

**User Actions:**
| File | Supplier | Letter | Page | Date | Discard |
|------|----------|--------|------|------|---------|
| scan001.pdf | טיארי | A | 1 | 2025-11-15 | No |
| scan002.pdf | טיארי | A | 2 | 2025-11-15 | No |
| scan003.pdf | טיארי | A | 3 | 2025-11-15 | No |

**Processing:**
1. System groups all 3 files (same Supplier + Letter + Date)
2. Sorts by Page Number (1, 2, 3)
3. Merges using FPDI
4. Outputs: `Tayari 15-11-25 A.pdf` (3 pages)
5. Moves originals to `TempPP/`

**Result:**
- `preProcessDir/Tayari 15-11-25 A.pdf` ✅ (ready for OCR stage)
- `preProcessDir/TempPP/scan001.pdf` (archived)
- `preProcessDir/TempPP/scan002.pdf` (archived)
- `preProcessDir/TempPP/scan003.pdf` (archived)

### Key Differences from Legacy PreProcess

| Feature | Legacy (preProcess) | New (PreProcess2) |
|---------|---------------------|-------------------|
| **Email Sending** | Yes (via sendToOCR.php) | No - files stay in preProcessDir |
| **Session Variables** | Sets OCR email variables | No session variables |
| **Redirect** | Opens sendToOCR.php in new tab | Shows results page, link to process more |
| **Dependencies** | Gmail API, email templates | None - standalone system |
| **File Destination** | Emailed to OCR service | Remains in preProcessDir |
| **Complexity** | High (email integration) | Low (simple file processing) |

### Integration with Retailomatics Beta System

**Current Stage: Invoice Pre-Process (PP)** ✅
- Purpose: Combine and rename PDF invoices
- Input: Raw PDF scans from preProcessDir
- Output: Properly named merged PDFs in preProcessDir
- Status: Complete

**Next Stage: Invoice OCR and Analysis (OA)** 🔄
- Purpose: Extract invoice data using AI/OCR
- Input: Merged PDFs from preProcessDir
- Output: Structured JSON/Excel files
- Status: To be implemented

**Future Stage: Invoice ERP Packing (EP)** 📅
- Purpose: Package invoice data for ERP upload
- Input: Verified invoice data (JSON/Excel)
- Output: ERP-compatible files (Comax, Priority, etc.)
- Status: To be implemented

---

## Future Enhancements for PreProcess2

### 1. PDF Splitting Functionality

**Purpose:** Split large multi-page PDFs into individual pages for easier pre-processing

**Use Case:**
- User has a 20-page PDF containing multiple invoices
- Need to split it into individual pages before grouping and merging
- Each page can then be assigned to different suppliers/dates

**Planned Implementation:**
- New file: `SplitPDF.php`
- Allow user to upload large PDF
- Automatically split into individual pages
- Save pages to preProcessDir with sequential names
- User can then process pages through normal workflow

**Technical Approach:**
- Use FPDI to extract individual pages
- Alternative: PDFtk command `pdftk input.pdf burst output page_%02d.pdf`
- Alternative: Ghostscript extraction

### 2. JPG to PDF Conversion

**Purpose:** Convert scanned JPG images into PDF format before processing

**Use Case:**
- User has invoice scans as JPG files
- Need to convert to PDF before pre-processing
- Support batch conversion of multiple JPG files

**Planned Implementation:**
- New file: `ConvertJPGtoPDF.php`
- Allow user to upload JPG files (single or batch)
- Convert each JPG to individual PDF page
- Save converted PDFs to preProcessDir
- User can then process through normal workflow

**Technical Approach:**
- Use FPDF/FPDI to create PDF with embedded image
- Alternative: ImageMagick `convert image.jpg output.pdf`
- Alternative: Ghostscript conversion
- Maintain image quality and aspect ratio

**Additional Features:**
- Image rotation (90°, 180°, 270°)
- Image cropping/trimming
- Quality adjustment
- Batch processing with preview

---

## Harmonized Invoice Processing Flow

**Status:** ✅ Complete - End-to-end automated workflow

### Overview

The harmonized flow integrates all invoice processing stages into a single seamless workflow that maintains context throughout the entire process using PHP session management.

```
PDF Selection → Crop Marking → AI OCR → Sanity Verification → Commercial Layer → PC/NP Generation → Results
```

### Key Features

- **Automatic file detection**: System automatically finds and loads latest files at each stage
- **Session persistence**: All data maintained across steps without manual file selection
- **Sequence identifiers**: Support for multiple invoices per supplier/date (A-Z)
- **Smart price list selection**: Automatically finds matching price list by shop name
- **Completion scenarios**: Handles all flow outcomes (PC+NP, PC only, NP only, neither)

### File Naming Convention

**Input PDF:** `XXXX dd-mm-yy Z.pdf` (e.g., `Tnuva 23-11-25 A.pdf`)

**Generated Files:**
- OCRjson: `OCRjson_XXXX_dd-mm-yyyy_Z_ddmmyy_hhmmss.json`
- OCRsanity: `OCRsanity_XXXX_dd-mm-yyyy_Z_ddmmyy_hhmmss.xlsx`
- Commercial Layer: `OCRsanity_XXXX_dd-mm-yyyy_Z_ddmmyy_hhmmss_CL_ddmmyy_hhmmss.xlsx`
- Price Changes: `..._CL_ddmmyy_hhmmss_PRICE-CHANGE_ddmmyy_hhmmss.xlsx`
- New Products: `..._CL_ddmmyy_hhmmss_NEW-PRODUCTS_ddmmyy_hhmmss.xlsx`

### Processing Steps

1. **Step 1**: Start flow - PDF & shop selection with validation
2. **Step 2**: Parse metadata & launch crop tool (PDF auto-loaded)
3. **Step 3**: OCR processing with OpenAI (auto-detect latest crops)
4. **Step 4**: Create OCRsanity file & verify
5. **Step 5**: Commercial Layer processing (auto-select price list)
6. **Step 6**: Generate PC/NP files (if applicable)
7. **Completion**: Show results and "Continue to next invoice" button

### Session Data Structure

```php
$_SESSION['harmonizedFlow'] = [
    'pdfFile', 'pdfPath', 'shopName', 'supplierName',
    'processDate', 'processDateFull', 'sequenceIdentifier',
    'step', 'startTime', 'shopConfig',
    'ocrJsonFile', 'ocrJsonPath',
    'ocrSanityFile', 'ocrSanityPath',
    'clFile', 'clPath',
    'pcFile', 'npFile' // if applicable
];
```

### Entry Point

Navigate to: `http://localhost/website/harmonizedFlow/start_harmonized_flow.php`

### Completion Screens

All completion screens now have a single "Continue to next invoice" button that redirects to the harmonized flow start page:

- `cl_complete.php` - CL stage complete without PC/NP
- `price_change_complete.php` - PC file generated
- `new_products_complete.php` - NP file generated (or no PC/NP)

### OCRjson Viewer Feature

**Location:** OCR Sanity verification screen (`OCRsanity/verify_ocrsanity.php`)

**Purpose:** Provides access to raw OCR data when supplier mapping doesn't match OpenAI response

**How it works:**
- "Check OCRjson file" button opens popup (75% screen size) with editable Handsontable
- Shows original OCRjson data structure: invoice metadata + table rows
- Backend: `get_ocrjson_data.php` loads from session (harmonized/original flow)
- Users can copy values manually when jsonToOcrSanity mapping is incorrect

### Cleanup Feature

**Location:** All completion screens (`commercialLayer/*_complete.php`)

**Purpose:** Organizes files after harmonized flow completion

**How it works:**
- Button: "Cleanup and continue to next invoice" (replaces old "Continue" button)
- Backend: `harmonizedFlow/cleanup_process.php` (updated 22/11/2026) **archives the document per shop on Z**
  (`harmonizedFlow/invoice_archive.php`):
  `Z:\RetailomaticsCloud\RetailomaticsArchive\<shop>\Invoices\<YYYY>\<MM_Month>\<dd-mm-yy> IN\` — by the **processing day**
  ("יום עיבוד" — the day the documents go into Comax, not the invoices' dates; e.g. a week's invoices processed on Sunday).
  Chosen on `InvoiceScan/index.php` (default today, remembered in the session) → the batch's `day` → each document's
  work file `day` → editable per document on `confirm.php` → `approve.php` puts it in session `harmonizedFlow.workDay`
  → `cleanup_process.php`. The old flow without Invoice Scan: today. Timezone Asia/Jerusalem (PHP's default here is Berlin).
  Per document, named by the PDF (`<Supplier> dd-mm-yy <Letter>`):
  - `<base>.pdf` — moved from `preProcessDir/` (or the resume copy in `sanity_files/`); copy + size check + delete
  - `<base> - OCRsanity.xlsx` — copy of the corrected data
  - `<base> - שינויי מחיר.xlsx` / `<base> - מוצרים חדשים.xlsx` — copies of PRICE-CHANGE / NEW-PRODUCTS as approved
  - `<base> - OCRjson.json` — the AI's raw reading (moved)
  - a name taken that day gets ` (2)`…; the same content already there is reused (a document resumed the same day)
  - Not archived: source photos (they are inside the PDF), CL (an intermediate).
  - The work copies stay in `OCRsanity/sanity_files/` and `commercialLayer/commercial_invoice_files/`.
  - Files are found from whichever name the finishing screen passes (clFile / pcFile / npFile): PC / NP are
    `<CL base>_PRICE-CHANGE_…` / `_NEW-PRODUCTS_…` (the newest), sanity from the session or the CL name.
  - **Z unreachable → `ZpendingDir/<shop>/<YYYY-MM-DD>/<archive name>`** (the path says where each file goes).
    `ZpendingDir` should be empty. It replaced `uploads/` (22/11/2026); the 19 files that were in `uploads/`
    (no shop known) are in `ZpendingDir/old/`, untouched and not listed.
    - `harmonizedFlow/z_pending.php`: GET the list / POST moves everything to Z (`invPendingFlush`) to the day it was processed.
    - The red bar on `InvoiceScan/index.php` ("N קבצים… מחכים ל-Z" + "העבר ל-Z"), and the orange section on the results screen.
  - `InvoiceScan/approve.php` skips a letter already used today in the archive folder or in ZpendingDir.
  - "המשך מקובץ OCRsanity" — `select_pdf_for_sanity.php` opens in the shop's `Invoices` folder on Z and may browse
    the website or the archive (it was limited to the website, so archived PDFs couldn't be picked).
- Results screen: `cleanup_results.php` shows the archive folder and files, files waiting for Z, problems, staying files;
  4-second countdown to the next document — **stopped when there's a problem or files wait for Z** (a "המשך למסמך הבא" link instead).

### Resume from OCR Sanity File Feature

**Added:** December 16, 2025
**Status:** ✅ Complete - Resume Workflow Operational

This feature allows users to restart the harmonized flow from an existing OCR Sanity file, enabling testing, corrections, and data validation outside of Retailomatics.

**Use Cases:**
- Testing commercial layer with existing sanity files
- Correcting sanity data externally and re-processing
- Skipping OCR stage when sanity file already exists
- Debugging commercial layer without re-running OCR

**Workflow:**

1. **Selection Screen** (`start_harmonized_flow.php`)
   - Radio button: "New Invoice" or "Resume from Existing Sanity File"
   - When "Resume" selected:
     - Shop selection dropdown (required)
     - Sanity file list from `OCRsanity/sanity_files/`
     - Files sorted by modification time (newest first)
     - Format validation with ✅/⚠️ indicators

2. **File Format Validation**
   - Expected: `OCRsanity_XXXX_dd-mm-yyyy_Z_ddmmyyyy_hhmmss.xlsx`
   - Where:
     - `XXXX` = Supplier name (any letters/numbers)
     - `dd-mm-yyyy` = Process date
     - `Z` = Invoice identifier (A-Z)
     - `ddmmyyyy_hhmmss` = Timestamp (8 digits date + 6 digits time)
   - Example: `OCRsanity_Tayari_15-11-2025_A_15112025_143022.xlsx`

3. **PDF Selection** (`select_pdf_for_sanity.php`)
   - Directory browser starting at `uploads/`
   - Navigate parent/subdirectories
   - Recursive PDF scan (max depth 2)
   - Displays: file size, modification date, directory
   - Options: "Continue with Selected PDF" or "Skip PDF"
   - No naming convention enforced - any PDF file allowed

4. **Session Creation** (`resume_from_sanity.php`)
   - Parses sanity filename for metadata extraction
   - Creates `$_SESSION['harmonizedFlow']` with:
     - `shopName`, `supplierName`, `processDate`, `invoiceId`
     - `sanityFileName`, `sanityFilePath`
     - `pdfFile`, `pdfPath` (if selected)
     - `resumedFromFile: true` (flag for resume detection)
     - `currentStep: 'sanity_verify'`

5. **Flow Continuation**
   - Redirects to `step4_verify_ocr.php`
   - Detects `resumedFromFile` flag → skips OCR creation
   - Loads existing sanity file into verification screen
   - Continues to commercial layer after verification

**Files Involved:**
- `harmonizedFlow/start_harmonized_flow.php` - Selection interface
- `harmonizedFlow/resume_from_sanity.php` - Session handler
- `harmonizedFlow/select_pdf_for_sanity.php` - PDF browser
- `harmonizedFlow/process_pdf_selection.php` - PDF selection handler
- `harmonizedFlow/step4_verify_ocr.php` - Resume detection logic

**Session Key Standardization:**
- All harmonized flow files now use `$_SESSION['harmonizedFlow']` (capital F)
- Previously had inconsistency between `harmonized_flow` and `harmonizedFlow`
- Resume flow now matches normal flow session structure

---

### Recent Bug Fixes & Improvements

**Date:** December 16, 2025

#### 1. Session Key Inconsistency Fix

**Problem:** Resume flow used `$_SESSION['harmonized_flow']` (lowercase) while normal flow used `$_SESSION['harmonizedFlow']` (capital F), causing "Harmonized flow session not found" errors.

**Solution:** Standardized all session keys to `$_SESSION['harmonizedFlow']` across:
- `resume_from_sanity.php`
- `step4_verify_ocr.php`
- `select_pdf_for_sanity.php`
- `process_pdf_selection.php`
- `step5_commercial_layer.php`

**Impact:** Resume workflow now functions correctly end-to-end.

---

#### 2. File Lock Error Handling

**Problem:** When Excel files were open in Excel or another program, PhpSpreadsheet threw cryptic `Unable to identify a reader for this file` errors that didn't indicate the actual problem.

**Root Cause:** Windows file locking prevents reading files that are currently open in Excel or other applications.

**Solution:** Added try-catch blocks with user-friendly error messages for all `IOFactory::load()` calls in recently created files:

**Files Updated:**
- `commercialLayer/process_commercial_layer.php`
  - OCR Sanity file loading
  - Price List file loading
- `commercialLayer/generate_pc_np_files.php`
  - CL file loading
- `BOpackR/process_bopack_r.php`
  - CL file loading (Invoice List)
  - CL file loading (Invoice to Upload)
  - PC file loading
  - NP file loading

**Error Message Format:**
```
❌ Error: Unable to read [File Type] file

📄 File: filename.xlsx

⚠️ Possible causes:
• The file is currently open in Excel or another program
• The file is corrupted or not a valid Excel file
• The file is locked by another process

💡 Solution: Please close the file in Excel and try again.

🔧 Technical details: [Original PhpSpreadsheet error message]
```

**Impact:** Users now get clear, actionable error messages when files are locked, instead of confusing technical errors.

---

#### 3. Optional PDF Handling in Resume Flow

**Problem:** When resuming from sanity file and user skips PDF selection, `step5_commercial_layer.php` expected `pdfPath` and `pdfFile` to exist in session, causing errors.

**Solution:** Made PDF optional in `step5_commercial_layer.php`:
- Used null coalescing operator: `$invoicePdfPath = $flowData['pdfPath'] ?? null`
- Conditional file verification: only check if `$invoicePdfPath` is set
- Conditional `$_FILES['invoice']` setup:
  - If PDF exists: set `UPLOAD_ERR_OK` with valid file data
  - If no PDF: set `UPLOAD_ERR_NO_FILE` with empty data

**Impact:** Resume flow works correctly whether user selects a PDF or skips it.

---

#### 4. Sanity File Timestamp Regex Fix

**Problem:** Warning icons appeared for all sanity files in resume selection screen, even though filenames matched the documented format.

**Root Cause:** Regex pattern expected 6 digits for timestamp date (`\d{6}`) but actual format uses 8 digits (`\d{8}`).

**Incorrect Pattern:**
```php
preg_match('/^OCRsanity_(.+?)_(\d{2}-\d{2}-\d{4})_([A-Z])_(\d{6})_(\d{6})\.xlsx$/i', ...)
```

**Correct Pattern:**
```php
preg_match('/^OCRsanity_(.+?)_(\d{2}-\d{2}-\d{4})_([A-Z])_(\d{8})_(\d{6})\.xlsx$/i', ...)
```

**Files Fixed:**
- `harmonizedFlow/start_harmonized_flow.php`
- `harmonizedFlow/resume_from_sanity.php`

**Impact:** Sanity files now display ✅ status when format is valid.

---

#### 5. BOpack Empty Row Detection Fix

**Problem:** `new_products_list` generation included rows with only zeros (inconsistent empty row detection).

**Root Cause:** Empty row detection checked columns A-D, but actual NP data is in columns D, F, G, K. Also, columns E and G (supplier/department codes) with `origin=0` were being skipped instead of populated from source columns N and O.

**Solution in `process_bopack_r.php`:**
- Changed empty row detection to check key source columns: D (Item), F (Name), G (Cost), K (Sale Price)
- Added special handling for `origin=0` columns:
  - Column E (SupplierCode): populate from NP column N
  - Column G (DepartmentCode): populate from NP column O

**Impact:** New products list now generates correctly without empty zero rows, and supplier/department codes are properly populated.

---

#### 6. Price Change "Change Reason" Column

**Added:** Column R "Change reason" to Price Change files

**Values:**
1. `"Price increase. To meet LMB"` - Preliminary Price below Low Margin Border
2. `"Price decrease. To meet HMB"` - Preliminary Price above High Margin Border
3. `"Cost change. Within margin threshold"` - PP within acceptable range
4. `"No price change. Too close to LMB"` - Price change < PCPT, capped at LMB
5. `"No price change. Too close to HMB"` - Price change < PCPT, capped at HMB

**Terminology Fix:** Changed "Cost increase/decrease" to "Price increase/decrease" (customer-facing pricing, not supplier cost).

**Rec Mrgn Display:** Now calculated and displayed in ALL cases (including "NO. slim difference" recommendations).

**Files Updated:**
- `commercialLayer/generate_pc_np_files.php`

---

#### 7. New Products List Column Fixes

**Column J Header:** Changed from "שם מחלקה" (Department Name) to "שם ספק" (Supplier Name)

**Column K Added:** "שם מחלקה" (Department Name) - maps from NP column I

**Files Updated:**
- `configDir/shops_V2.json`

---

---

#### 8. Commercial Layer & BO Pack Bug Fixes (December 18, 2025)

**File Locking & Error Handling:**
- Added try-catch error handling for Excel file save operations (BOpackR)
- Added safe file deletion with error handling before overwriting files
- User-friendly error messages when files are open or locked

**Missing Cost Price Handling:**
- "No Cost in PL" rows now properly included in PC files with orange highlighting
- Skips margin calculations and marks as "NO - Missing Cost"
- Department margin recommendations now apply before missing cost checks

**Visual Highlighting Improvements:**
- Thick borders on barcode cells with "Not Found" status for easy identification
- Border highlights now persist and refresh correctly after data retrieval
- Created helper endpoint `get_cell_styles.php` for AJAX style reloading

**UX Enhancements:**
- Converted CHP search forms to AJAX (no page reload)
- Converted recalculate margins to AJAX (preserves page state)
- LineTotal Diff Check feature added to OCR Sanity verification (color-coded discrepancy detection)

**Data Integrity:**
- DepartmentCode (column O) auto-fills in New Products based on DepartmentName
- Fixed CountryMZ shop column mappings in shops_V2.json
- Fixed barcode border clearing/reapplication logic in retrieve flow

**Files Updated:**
- `BOpackR/process_bopack_r.php`
- `OCRsanity/verify_ocrsanity.php`
- `commercialLayer/generate_pc_np_files.php`
- `commercialLayer/process_commercial_layer.php`
- `commercialLayer/retrieve_commercial_layer.php`
- `commercialLayer/verify_commercial_layer.php`
- `commercialLayer/verify_new_products.php`
- `commercialLayer/verify_price_changes.php`
- `commercialLayer/get_cell_styles.php` (NEW)
- `configDir/shops_V2.json`

---

---

#### 9. AI Enhancer (AIE) - Experimental LLM OCR Testing Tool (December 28, 2025)

**Purpose:**
A completely separate experimental testing tool for improving OCR accuracy using OpenAI's GPT models. Allows rapid iteration on prompts, models, and approaches without affecting the production harmonized OCR process.

**Key Features:**

**Complete Isolation:**
- Separate directory: `AIocr/AIE/`
- Own configuration: `AIE_config.json` (editable prompts & model settings)
- Separate data directories:
  - `invoice_pdf/` - Test PDF invoices
  - `crops/` - PNG crop files
  - `ocr_extracted/` - JSON output files
- All AIE directories added to `.gitignore` (lines 5-7)
- Changes to AIE do NOT affect production harmonized process

**Two Input Methods:**

1. **PDF Upload & Crop:**
   - Upload PDF or select from existing `invoice_pdf/` directory
   - Interactive crop viewer (`aie_crop_viewer.html`) - draw rectangles on PDF
   - Auto-labeled crops: InvoiceNo, Date, Table1-TableN, Total
   - Saves crops to `AIE/crops/` directory

2. **Pre-Cropped PNG Upload:**
   - Upload ready-made PNG crop files (minimum 4 files)
   - Files must contain keywords: InvoiceNo, Date, Table1, Total
   - Selected files displayed in blue info box with filenames list
   - Example naming: `Osem_22-12-25_A_InvoiceNo.png`

**Processing Features:**

**Unified Workflow:**
- Both PDF and PNG methods redirect to same processing page
- Identical UX and results display
- Loading screen with animated spinner and live timer
- Shows progress while waiting for OpenAI response (20-30 seconds)

**Comprehensive Metrics Display:**
- Total Processing Time
- OpenAI Response Time
- Model Used (configurable in AIE_config.json)
- Crops Processed count
- Tables Found count
- **Prompt Tokens** (sent to OpenAI)
- **Completion Tokens** (received from OpenAI)
- **Total Tokens** (for cost tracking)
- API errors/warnings section (if any)

**Output:**
- JSON files saved to: `AIE/ocr_extracted/`
- Filename format: `AIE_OCRjson_{basename}_{timestamp}.json`
  - Example: `AIE_OCRjson_Osem_22-12-25_A_27122025_143022.json`
- **Hebrew text properly displayed** using `JSON_UNESCAPED_UNICODE` flag
- Downloadable JSON with download button
- Pretty-printed JSON displayed on screen

**Configuration (`AIE_config.json`):**
```json
{
  "model_settings": {
    "model": "gpt-4.1-mini",
    "max_tokens": 16000,
    "temperature": 0,
    "top_p": 1.0,
    "store": true,
    "response_format": {"type": "json_object"}
  },
  "prompt_config": {
    "system_prompt_part1": "...",
    "system_prompt_table_single": "...",
    "system_prompt_table_multiple_prefix": "...",
    "system_prompt_table_multiple_suffix": "...",
    "system_prompt_part2": "..."
  }
}
```

**Technical Implementation:**

**File Structure:**
- `enhancer_ai.php` - Main interface with dual input modes
- `crop_tool.php` - PDF cropping wrapper page
- `aie_crop_viewer.html` - Interactive crop drawing tool
- `save_crops_aie.php` - Crop save handler for PDF workflow
- `process_crops_from_pdf.php` - Unified processing & results page
- `process_with_openai.php` - Legacy reference (no longer used)
- `AIE_config.json` - Editable configuration file
- `README.md` - AIE documentation

**Key Technical Features:**
- **Header redirect fix**: PNG upload handling moved before HTML output (lines 18-75 in enhancer_ai.php)
- **PostMessage API**: Iframe-to-parent communication for loading overlay
- **Session management**: Stores crop files, names, and basename between pages
- **Loading overlay**: JavaScript timer with animated spinner and dots
- **File validation**: Checks for minimum 4 PNG files with required keywords
- **Token extraction**: Parses OpenAI response for usage metrics
- **API timing**: Measures total processing time and OpenAI response time
- **Error handling**: Displays API errors in dedicated warning section

**Usage Workflow:**

**Testing New Prompts:**
1. Edit `AIE_config.json` with new prompt/model settings
2. Process test invoice through AIE (PDF or PNG method)
3. Review JSON output and metrics
4. Check token usage and response time
5. Iterate on prompt until satisfied
6. **Then** implement changes in production harmonized process

**File Naming Conventions:**

**PDF Files (Recommended):**
- Format: `XXXX dd-mm-yy Z.pdf`
- Example: `Osem 22-12-25 A.pdf`
- Naming preserved in all generated files

**PNG Crop Files:**
- Must contain: InvoiceNo, Date, Table1, Total
- Recommended: `XXXX_dd-mm-yy_Z_InvoiceNo.png`
- Minimum: `anything_InvoiceNo.png`

**Use Cases:**
- Test new prompt strategies for better OCR accuracy
- Experiment with different OpenAI models (GPT-4, GPT-4-mini, etc.)
- Debug OCR accuracy issues with specific suppliers
- Compare results with different configurations
- Test table extraction improvements for multi-page invoices
- Measure token costs before production deployment

**Important Notes:**
- Uses same OpenAI API key from `AIocr/config.json`
- No supplier configuration required (testing only)
- All test data ignored by Git
- Completely separate from production harmonized process
- Perfect for rapid prompt iteration and experimentation

**Files Updated:**
- `AIocr/AIE/enhancer_ai.php` (main interface)
- `AIocr/AIE/crop_tool.php` (PDF wrapper)
- `AIocr/AIE/aie_crop_viewer.html` (crop viewer)
- `AIocr/AIE/save_crops_aie.php` (crop saver)
- `AIocr/AIE/process_crops_from_pdf.php` (unified processor)
- `AIocr/AIE/README.md` (documentation)
- `.gitignore` (added AIE directories)

---

## PDF Rectangle Crop Viewer Enhancements (January 26, 2026)

Added zoom in/out buttons (25%-400% range) to the PDF crop viewer. Fixed mouse coordinate mapping for all rotation orientations (0°, 90°, 180°, 270°) so rectangles draw exactly where the mouse pointer is positioned.

**Files Updated:** `AIocr/multi_rectangle_crop_viewer.html`

---

## Commercial Layer - ERP Barcode Replacement (January 26, 2026)

Added configurable `ReplaceBarcodeToERP` parameter in shops_V2.json. When set to "YES", short invoice barcodes are automatically replaced with full ERP barcodes from the price list (when matched via suffix rules), and the cell is highlighted with light brown background (#D2B48C).

**Files Updated:** `configDir/shops_V2.json`, `commercialLayer/process_commercial_layer.php`, `commercialLayer/retrieve_commercial_layer.php`

---

**Last Updated:** January 26, 2026
**Status:** ✅ Phase 0 Complete - PreProcess2 Ready | ✅ Phase 1 Complete - OCR Sanity Ready | ✅ Phase 2 Complete - Commercial Layer Ready | ✅ Harmonized Flow Complete | ✅ Resume from Sanity Feature Complete | ✅ AI Enhancer Tool Ready

---

## TOE Module - Tesseract OCR Environment (February–March 2026)

Experimental module integrating Tesseract OCR in a separate environment alongside the existing AIE environment. Implemented in two phases (Feb 26, Mar 2). Considered experimental — not part of the main production flow.

---

## New Modules: NP Barcode Reader, CHP Fetch, NP Classifier (March 2026)

Three new modules added to support the New Products operation:

- **NP Barcode Reader** (`NPbarcode/`) — reads barcodes from new product images.
- **CHP Fetch** (`CHPfetch/`) — fetches product data from an external source based on barcode.
- **NP Classifier** (`NPclassify/`) — classifies new products into departments/categories.

These modules work together as a pipeline in the NP workflow. Tmp directories for all three are excluded from git via inner `.gitignore` files.

---

## New Products (NP) Workflow (March–April 2026)

Full workflow built out for managing new product intake:

### Directory Structure
Each NP operation creates a dated directory under the customer's archive:
```
{CustomerRoot}/NewProducts/{YYYY}/{MM_MonthName}/{DD-MM-YY NP}/
```
A pre-formatted Excel file (`new_products_list_{date}_to_upload.xlsx`) with Hebrew headers is auto-created in the daily directory.

### Scripts
- **`open_new_NP_directory.ps1`** — original script for creating the NP directory.
- **`open_new_NP_directory_V2.ps1`** — improved version with a GUI form (customer dropdown + date picker), auto-creates the full directory tree and Excel file, opens the folder in Explorer, and pins it to Windows Quick Access.

### NP Directory for Employee
A dedicated NP directory version was created for Michael (employee 1) — March 23, 2026.

### Root Path
All customer archives are stored under:
`Z:\RetailomaticsCloud\RetailomaticsArchive\`

---

## JSON Column Auto-Detection Module (April 2026)

### Overview
Because OpenAI returns invoice table columns in a non-consistent order between runs, a heuristic auto-detection module was built to identify columns by their data characteristics rather than fixed position numbers.

**File:** `OCRsanity/detect_json_mapping.php`  
**Entry point:** `detectJsonMapping(array $tableData, string $sanityMethod, array &$notices, ?array $fallbackMapping): array`

### Toggle per Supplier
Controlled by `"autoDetectMapping"` in `suppliers.json`:
- Omit the field or set `true` → auto-detect enabled (default)
- Set `false` → use only the manual `jsonToOcrSanity` mapping

### Detection Steps (all steps always run; each failure is noted independently)

| Step | Field(s) | Method |
|------|----------|--------|
| 1 | ItemName | Unicode letter fraction × avg string length. Column with ≥30% letter content and highest score wins. |
| 2 | Barcode | Longest pure-digit run per value (strips surrounding `*` or other OCR artifacts). Requires 6–14 digit run, ≥30% row hit-rate. Longest average run wins when multiple columns qualify. |
| 3 | Discount1/2 | Only for Discount1/Discount2 methods. Score = 0.5×(zero fraction) + 0.3×(0–100 range fraction) + 0.2×(% sign fraction). |
| 4 | Qty, UnitPrice (Simple) | Most integer-like column = Qty; next numeric column = UnitPrice (optional). |
| 5 | Qty, UnitPrice, LineTotal | Tries all column permutations for `LineTotal ≈ Qty × UnitPrice` (20% tolerance). Pre-filters columns with <20% decimal-point values as code/sequence columns. After finding the triple, disambiguates Qty vs UnitPrice: more integer-like column = Qty; if both ≤50% integer-like, smaller mean = Qty. |

### Partial Fallback
When a step fails, the module falls back to the corresponding field in the supplier's `jsonToOcrSanity` mapping (if configured) **for that field only**. Auto-detected fields from earlier steps are kept. This means:
- A supplier with no `jsonToOcrSanity` at all will get a fully auto-detected mapping (or fail if detection cannot complete).
- A supplier with a partial or full `jsonToOcrSanity` gets the best of both: auto where possible, fallback only where needed.

### Popup Notification
After processing, `verify_ocrsanity.php` shows a popup listing the result of each field:
- `✅ ItemName: auto-detected (column 3)`
- `⚠️ Barcode: not auto-detected — using fallback (column 1)`
- `❌ Qty: not auto-detected and no fallback configured`

### Key Fixes Applied During Development
- **Barcode with `*` delimiters** (`*5588983*`): uses longest digit-run extraction, not full-value match.
- **Hebrew unit markers** (`"20.00 יח'"`, `"12.00 ש"ח"`): changed `is_numeric()` gate to regex `preg_match('/^-?\d/', ...)` — PHP's `(float)` cast already handles trailing Hebrew text correctly in the multiplicative check.
- **Qty vs UnitPrice swap**: added post-triple disambiguation by integer-like fraction before the final field assignment.

---

**Last Updated:** April 27, 2026
**Status:** ✅ Phase 0 Complete - PreProcess2 Ready | ✅ Phase 1 Complete - OCR Sanity Ready | ✅ Phase 2 Complete - Commercial Layer Ready | ✅ Harmonized Flow Complete | ✅ Resume from Sanity Feature Complete | ✅ AI Enhancer Tool Ready | ✅ NP Workflow Ready | ✅ JSON Column Auto-Detection Ready
**Next Phase:** PDF Split & JPG Conversion, then ERP integration, database migration, reporting dashboard

---

## Retailomatics Invoice Scan (`InvoiceScan/`) - started Nov 16, 2026

A rebuild of the invoice scanning flow: the AI (`gpt-5.5`) reads the whole page - no crop
rectangles, no per-supplier prompt, no manual classification. The old flow (PreProcess2 ->
harmonizedFlow) is unchanged and stays as the fallback; the new one joins it at step 4.

**Basic stage (built):** http://localhost/website/InvoiceScan/

1. `index.php` - choose the shop (configDir/shops_V2.json) and a document waiting in
   `preProcessDir`, as it came: one PDF, or one or more photos (JPG / JPEG / PNG = its pages).
2. `scan.php` -> `lib/InvoiceReader.php` - one call: supplier (name + VAT id), document type,
   number, date, the rows (barcode / description / qty / unit price / discounts / line total),
   the printed header of the column each field came from, totals. The model only copies what is
   printed; the checks are in PHP. State: `InvoiceScan/work/<id>.json` (git-ignored).
3. `confirm.php` - the document next to the identification, for approval ("option A"):
   supplier (found by VAT id first, else the AI sure pick by name; or a new supplier), number,
   date, the invoice type = OCRsanity method, detected by which formula the rows satisfy
   (`InvoiceReader::detectMethod`), the columns, the rows, the rows sum against the printed totals.
4. `approve.php` - the supplier entry in `suppliers.json` learns its `vatId` and the printed name
   (`aliases`); a new supplier is added. The document becomes `<Supplier> dd-mm-yy <Letter>.pdf`
   — **dd-mm-yy is the processing day** ("יום עיבוד", since 22/11/2026; all documents of a day go on together,
   as in the old flow's `processDate`), the letter the first free A–Z for that supplier on that day
   (preProcessDir, that day's archive folder, ZpendingDir). The invoice's own date is required on confirm.php
   (unclear → a date checked with the owner / supplier, or the processing day) and kept in the data:
   OCRjson `invoice_date` → OCRsanity B3 (InvoiceDate). OCRsanity / OCRjson names follow the PDF's date —
   in preProcessDir (photos are put into a PDF with FPDF), the sources move to `TempPP`, an
   OCRjson is written to `AIocr/ocr_extracted`, the harmonizedFlow session is set and the browser
   goes to `harmonizedFlow/step4_create_ocr_sanity.php` -> the existing OCRsanity screen ->
   the existing commercial layer.

**One change to the old code:** `OCRsanity/process_ocrsanity.php` `applyInvoiceScanOverride()` -
when the session has `harmonizedFlow.scanOverride` (method + column mapping approved in
confirm.php) it replaces the supplier own `OCRsanityMethod` / `jsonToOcrSanity` for that run.
Without it (the old flow) nothing changes.

**Several documents at once (Nov 16):** index.php takes any number of files ("select all");
scan.php reads each file on its own, a few in parallel (`InvoiceReader::readMany`), into
`work/batch_<id>.json`. Photos of the same issuer (suppliers.json key, else VAT id, else printed
name) and the same date are a question for the user - `group.php` shows them large, side by
side: one document of several pages, or separate documents (suggested by the document number
read on each page). Pages of one document are merged (`InvoiceReader::merge`: rows of all pages,
header from the first page that has it, totals from the last). `batch.php` lists the documents,
each approved on its own in confirm.php. A PDF is always a whole document.

**A day's photos in one batch (Nov 20):** a document of several pages is only joined when all
its pages are in the same batch, so a day's photos are read together (choosing a few is for tests).
`scan_batch_groups()` now links pages over the whole batch: the same issuer + date (as before),
the same document number (also when one page has no issuer / date), and a page without a header
(`continuation`, or a printed page number above 1) with the page before it in the batch order.
The AI now also returns `page.number` / `page.of` as printed and `continuation` (normalized to
`page_number`, `page_of`, `continuation`); pages of one document are put in their printed page
order when every page has one. `group.php`: such a page is marked "דף המשך (בלי כותרת)" and suggested
with the page before it; the group's header comes from a page that has supplier + date.
Limit: "the page before" is the file-name order — right for WhatsApp names (time), meaningless for
`IMG_<hash>.jpg` (no EXIF time either); the user corrects it on the screen. Tested on the earlier
reads plus a made-up header-less page (joined to the KA chocolate invoice, 3 pages); not yet on a
real run. Restart: the 24 photos read before (12 WhatsApp 16/11 + 12 IMG) were copied back to
preProcessDir from TempPP / Aside_16-11-26 (originals kept); `KAchocolate 27-04-26 A.pdf` (approved 16/11, mid-flow) moved to Aside_16-11-26; two unfinished old readings moved to
`work/old_2026-11-20/`.

**Reading progress (Nov 21):** 24 photos took ~2 min with no sign of life; the user closed the
window — the reading had gone on and finished (`batch_e730d65107c6`, 24 pages, no errors, 17–39 s
each) but nothing led back to it.
- `InvoiceReader::readMany($docs, $shop, $parallel, $onDone)`: a rolling pool — always `$parallel`
  (6) in flight, the next starts as one finishes (was: groups of 6, each waiting for its slowest);
  `$onDone($key, $result, $done, $total)` after each; results in the given order.
- `scan.php` (a batch): saves the batch first (with `files`), then streams a progress page — a bar,
  "נקראו N מתוך M · עבר m:ss · נותר בערך m:ss", a row per file filled as it is read (supplier, date,
  number, rows, seconds) — saving the batch after every file; `ignore_user_abort` + `finished`.
  At the end: on to group.php / the documents (automatic unless some files failed).
  `scan.php?resume=<batch>`: still reading → its count; read → group.php / build the documents.
- index.php: "קריאות שלא הושלמו" (`scan_open_batches()`: batches without documents) with
  "המשך לחלוקה למסמכים" — the 21/11 batch is there. Checked: readMany live on 3 photos + a missing
  file (parallel 2: rolling, the error doesn't stop the rest); the streamed page itself not yet run.

**Page order (Nov 21):** group.php has a "עמוד" choice per page next to "שייך ל"; the suggestion is
`scan_page_rank()` — the printed page number, else a page with a header (1.5), a continuation page last
(99) — and `scan_batch_build_docs($batch, $assign, $order)` sorts each document's pages by the user's
choice, else the suggestion (ties keep the batch order). Before, the order was the printed numbers
only when every page had one, else the file names — random for `IMG_<hash>.jpg`. Checked on the 21/11
Akerman pair (page 1 / continuation suggested right) and the sort in isolation.

**Putting a document aside (Nov 22):** "🗑 הוצא (לא לקומקס)" on batch.php (per row) and confirm.php — a document
not approved yet, or approved and not finished (its PDF still in preProcessDir): then the PDF and the OCRjson go to
Discard ("<base>.pdf", "<base> - OCRjson.json") and its OCRsanity / CL / PRICE-CHANGE / NEW-PRODUCTS files are
deleted, so BOpack does not take it (first use: Gad 22-11-26 A, Nov 22). `discard.php` asks a reason (optional) and moves the source files to the processing
day's `…\dd-mm-yy IN\Discard\` on Z as "<supplier> <number> - <original name>", with "<supplier> <number> - סיבה.txt"
(when, day, supplier + VAT id, number, date, rows, reason). Z down → `ZpendingDir\<shop>\<day>\Discard\` (the
pending list / flush now handle the Discard subfolder). The work file keeps `discarded`; the document leaves the
lists and `scan_batch_next_url` skips it. Also: work / batch JSON are written by `scan_write_json` (bad UTF-8
replaced, never an empty file — a failed encoding used to empty the work file).

**Skip price changes / new products (Nov 22):** "⏭ דלג (בלי שינויי מחיר)" on verify_price_changes.php — the
document's PRICE-CHANGE file is deleted (`action: skipPC`), then the new products step as after "Continue"
(`startNP(true)`: no new products → new_products_complete.php?skip=true). "⏭ דלג (בלי מוצרים חדשים)" on
verify_new_products.php — the NEW-PRODUCTS file is deleted (`action: skipNP`) → new_products_complete.php?skip=true&npSkipped=1
(says whether a price-change file was kept). Cleanup / the archive / BOpack then simply find no such file.
Also: the LineTotal Diff Check popup (verify_ocrsanity.php) used the Discount2 formula (÷) for every invoice; it now
uses the invoice's method — Discount2 divides, the others multiply (as process_ocrsanity.php checks).

**Supplier codes → Comax codes (Nov 22):** `commercialLayer/code_map.php`, a table per shop in
`configDir/codemaps/<shop>.json` (git-ignored): supplier (OCRsanity B2 = the suppliers.json key) + the
printed code (`M3100`), or "שם:<description>" for a row without a code → the shop's code in Comax.
- CL (`process_commercial_layer.php`): column **Q `InvoiceCode`** = the code as printed. A row in the table →
  D = its Comax code (light blue `BDD7EE`), matched only by the same code. A code with a letter not in the
  table → a new product: the next free number after **"last"** (light green `C6EFCE`, "Not Found" → NP) —
  numbers in the price list or already given are skipped (someone opened one in Comax by hand). Such a code
  is never matched by the end of a barcode any more (before: `M3100` → "3100" → any barcode ending 003100).
  A row without a code and not in the table is skipped, as before (may be a deposit / discount line).
  Every code is now tried as the same code first, then by its end (before: the first row whose end matched).
  A code of exactly 6 digits now matches by its end too (the cases were "< 6" and "both > 6": Berman's 497112 was
  never matched to 7290000497112) — process_commercial_layer.php and retrieve_commercial_layer.php.
- Retrieve (`retrieve_commercial_layer.php`): the user types the Comax code over a printed one → learned
  ("confirmed"); the number we had given it is freed (`free`, given first next time, or `last`−1).
  "חדש" / "+" in D → a new number, also for a row without a code. A number given is "new" until it appears
  in the price list (the Comax items) → "confirmed".
- **"last"** = the last number given, set on InvoiceScan's first screen ("מק"ט פנימי אחרון שהוקצה", per
  shop, saved on change; default = the table's last) — `code_map_api.php`; the screen also lists the
  numbers given and not yet in Comax. Not set → such a row stays "Not Found" for the user.
- Writes under a lock (two runs never give the same number); a demo (`demoMode`) reads the table, writes nothing.
- A copy on Z after every change: `Z:\RetailomaticsCloud\RetailomaticsArchive\<shop>\CodeMap\codemap.json` + one per
  day (`codemap YYYY-MM-DD.json`). Z down → InvoiceScan's first screen warns, and opening it copies when Z is back.
  The local file lost → read from Z's copy. YBC's "last" set to 1237 (Nov 22).
- Open: what Comax does when a new product's code already exists (overwrite / reject) — to check once.
- **Cigarettes (Nov 23), BernardYahud:** Globrands prints its own 4-digit item numbers (6100, 6129 ...) and
  Philip Morris prints no code, only names. Seeded from the user's catalog
  (`Dropbox\...\Customers\קטלוג סיגריות 20-03-25.xlsx`: A barcode, B name, C other name, E the Globrands number):
  Globrands 24 numbers; PhilipMorris 101 names (catalog B/C, the Comax names of supplier 100005, names printed
  on the 23-04-26 invoice). The user's choices: 7014 → **7613600003819**, the real barcode of the pack (CPD:
  Shufersal / Politzer, 385–410; 52070082 is the single box, 520700821111 the dummy Bernard's Comax has for the
  pack — "the barcode must match the price", so the pack opens as a new item), 6051 →
  4033100038914 (as entered in April, not 60001018), 6105 left out (its catalog barcode is 6009's), 7044 = 7047,
  "מרלבורו רד סופט" → 7290115190038. Entries carry `src`.
  - suppliers.json **`"internalCodes": true`** (Globrands): a code of up to 6 digits from that supplier is internal
    — never matched by the end of a barcode (6100 would have matched any barcode ending 006100). `cmIsInternal($code, $supplier)`.
  - A name key is letters and digits only (`cmKey`): "ל.מ בלו" = "למ בלו" = "ל"מ  בלו".
  - A name not in the table: the user types the barcode on the CL screen → learned for next time.
  - The Latin "LM" / "L&M" (as OCR reads ל.מ) is "למ" in a name key.
  - **Price guard for name matches** (`process_commercial_layer.php`): a row converted by its name (no printed
    code) is converted only when the invoice price (K) is within ±3% (`CM_NAME_PRICE_TOLERANCE`) of that
    product's cost in the price list. Otherwise D stays empty, orange (`CM_FILL['price']`), with a note —
    shown as a tooltip on the CL screen (`verify_commercial_layer.php` now shows cell notes). Why: the OCR read
    "מרלבורו טאצ'" (30.27) as "מרלבורו אדום" → would have become Marlboro Red (31.87) silently.

**Not built yet:** skipping the approval screen when the identification is sure ("option B"),
the commercial layer on CPD, new product / new price filled from CPD, a way back to the
document list from the old screens (OCRsanity, commercial layer).

`InvoiceTrial/run.php` - the measurement that led here (Nov 16): 12 WhatsApp photos read by
4 models; report in `preProcessDir/Trial/report.html`. gpt-5.5 was the only one that read
suppliers, dates and rows reliably; the VAT id was read the same on every document of a
supplier while its name was not.

## גיול חובות (`Giyul/`) - Nov 22, 2026

`http://localhost/website/Giyul/` (local only). Replaces the manual step: Export.xls → Claude in the browser with a prompt.
- Input: the Export.xls the Comax Gateway action `giyul` (PlaywrightDemo/actions/giyul.js) files in
  `Z:\RetailomaticsCloud\RetailomaticsArchive\<shop>\Collection\<yyyy>\<mm_Month>\<dd-mm-yy> CO\`. It is Comax's HTML
  in windows-1255 (read with iconv + PhpSpreadsheet's Html reader). The page lists the shop's CO folders with an Export
  (newest first) and warns when the export is > 3 days before the run day.
- **▶ בצע** runs it (nothing runs by itself on opening): it lists the CO folders again — an export that arrived since
  (a new download in the Gateway) is chosen by itself, otherwise the chosen one stays — and shows the table and the
  messages. Changing the day or the file hides the result until בצע. Nothing is written before "שמור בתיקייה".
- The table is found by its header ("לקוח" … "יתרה"), not by fixed rows (the HTML's rows differ from Excel's view);
  kept: לקוח | שם לקוח | יתרה | the 4 latest months | "עד …" (the prompt's "delete rows 1–4, columns C–J"), the total row.
- **Run day** (default today): XXXX = the month before it, YYYY = 4 months before it (with their years).
- Save → into the export's CO folder: `גיול חובות - <run day dd-mm-yy>-מעובד.xlsx` (header row 25 high; יתרה > threshold →
  light yellow, not the total; the 4 latest months empty → light purple, over the yellow), `גיול חובות - <dd-mm-yy>.png`
  (the table, made in the browser with html2canvas), `גיול חובות - <dd-mm-yy> - הודעות.txt`. Existing files for that run
  day → a warning (delete by hand, or save anyway → " (2)").
- Messages: big debts (יתרה > threshold), old debts (יתרה > 0 and the 4 latest months empty); by customer number; without
  the excluded customers (the xlsx keeps everyone); copy buttons; editable before copying/saving.
- Per-shop settings `configDir/giyul_settings.json`: recipients + the chosen one
  ("דין" — default until changed), signature, threshold, excluded names, the two intro texts with {XXXX} {XXXX_YEAR}
  {YYYY} {YYYY_YEAR}. BernardYahud: excluded דין פלד, ארז חי, סופר ברקת, חובות אבודים.
- Files: `Giyul/lib.php` (reading, marks, messages, xlsx), `Giyul/api.php` (list / settings / preview / save), `Giyul/index.php`.
