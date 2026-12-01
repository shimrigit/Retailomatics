<?php
/**
 * InvoiceSplit — the month's customer invoices (Comax "חשבונית לקוח מרכזת"), split per customer and checked.
 * Replaces the manual steps of "הפקת חשבוניות אמת וחלוקה לתיקיות.docx": the AI split (prompt + ZIP) and the
 * page counting. No AI: every page is read as text (pdftotext) and carries what is needed —
 *   "חשבונית מס <no> מקור" (a real invoice) / "מהלך סרק" (the draft run), "תאריך dd/mm/yyyy", "דף N",
 *   "לכבוד" + "<name> (<customer no>)" (in the text: "<name> )(<no>"), and on its last page the total
 *   ("סה''כ" when part is VAT-exempt, else "סה''כ כולל מע''מ").
 * Pages are cut with C:\RetailAgents\PdfTools\split.js (pdf-lib — the free FPDI can't read Comax's PDFs).
 *
 * Folders (BernardYahud): Z:\RetailomaticsCloud\RetailomaticsArchive\<shop>\Collection\<year>\
 *   <MM>_<Month>\Invoices_<Month>\           the draft + the real-run PDFs (October's is spelled "Invoices_Ocober")
 *   <MM>_<Month>\Invoices_<Month>\InvoicePull\   one PDF per invoice, named "חשבונית <חודש> <שנה> - <name> <no>.pdf"
 *                                                 (a customer split by dates: "… <no> (1-15).pdf")
 *   ShopCustomersCollection\<no> - <name>\    every customer's invoices (distribution: a later stage)
 */
date_default_timezone_set('Asia/Jerusalem');

const IS_ARCHIVE    = 'Z:/RetailomaticsCloud/RetailomaticsArchive';
const IS_PDFTOTEXT  = 'C:/Program Files/Git/mingw64/bin/pdftotext.exe';
const IS_SPLIT_JS   = 'C:/RetailAgents/PdfTools/split.js';
const IS_LIMIT      = 5000.0;   // no invoice above it BEFORE VAT (Israel invoice / allocation number — the law counts the amount before VAT)
const IS_VAT        = 0.18;
const IS_SHOPS = [
    'BernardYahud' => ['label' => 'סופר ברנהרד', 'mailName' => 'סופר ברנרד', 'noRealInvoice' => ['147' => 'סופר ברקת — בעל החנות מוציא את החשבונית בעצמו']],
];
const IS_MONTHS = [1 => ['January', 'ינואר'], ['February', 'פברואר'], ['March', 'מרץ'], ['April', 'אפריל'], ['May', 'מאי'],
    ['Jun', 'יוני'], ['July', 'יולי'], ['August', 'אוגוסט'], ['September', 'ספטמבר'], ['October', 'אוקטובר'], ['November', 'נובמבר'], ['December', 'דצמבר']];

function is_h($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function is_money($v): string { return number_format((float) $v, 2); }

/** The month's folders: ['month' => '<MM>_<Month>' path, 'invoices' => Invoices_* path or null, 'pull' => …/InvoicePull]. */
function is_month_dirs(string $shop, int $year, int $month): array
{
    $dir = IS_ARCHIVE . '/' . $shop . '/Collection/' . $year . '/' . sprintf('%02d', $month) . '_' . IS_MONTHS[$month][0];
    $inv = null;
    foreach (glob($dir . '/Invoices_*', GLOB_ONLYDIR) ?: [] as $d) { $inv = $d; break; }
    return ['month' => $dir, 'invoices' => $inv, 'pull' => $inv ? $inv . '/InvoicePull' : null,
        'customers' => IS_ARCHIVE . '/' . $shop . '/Collection/' . $year . '/ShopCustomersCollection'];
}

/** The PDF's text per page. pdftotext can't open a Hebrew path, so the file is read from an ASCII-named copy. */
function is_pdf_pages(string $path): array
{
    $tmp = sys_get_temp_dir() . '/is_' . md5($path . filemtime($path)) . '.pdf';
    if (!is_file($tmp)) copy($path, $tmp);
    $txt = $tmp . '.txt';
    if (!is_file($txt)) {
        exec('"' . IS_PDFTOTEXT . '" -enc UTF-8 ' . escapeshellarg($tmp) . ' ' . escapeshellarg($txt) . ' 2>&1', $out, $code);
        if ($code !== 0 || !is_file($txt)) throw new RuntimeException('pdftotext נכשל: ' . implode(' ', $out));
    }
    $t = preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}]/u', '', (string) file_get_contents($txt));
    $pages = explode("\f", $t);
    if (trim((string) end($pages)) === '') array_pop($pages);
    return $pages;
}

/** One page: kind real|draft|other, invoice no, date, page no, customer no + name, total and total before VAT (last page only). */
function is_parse_page(string $p): array
{
    $r = ['copy' => false, 'kind' => 'other', 'invoice' => null, 'date' => null, 'pageNo' => null, 'cust' => null, 'name' => null, 'total' => null, 'beforeVat' => null];
    // the number may sit a few lines below "חשבונית מס" (page 3 of a long invoice, October 2026)
    // "מקור", or a copy printed later: "העתק נאמן למקור" (249 1–22, November 2026 — the original wasn't saved)
    if (preg_match('/חשבונית מס[\s\S]{0,160}?(\d{5,})\s*(העתק\s*נאמן\s*ל)?מקור/u', $p, $m)) { $r['kind'] = 'real'; $r['invoice'] = $m[1]; $r['copy'] = !empty($m[2]); }
    elseif (preg_match('/מהלך סרק/u', $p)) $r['kind'] = 'draft';
    if (preg_match('~תאריך\s*(\d{2})/(\d{2})/(\d{4})~u', $p, $m)) $r['date'] = "$m[3]-$m[2]-$m[1]";
    if (preg_match('/דף\s*(\d+)\s*:/u', $p, $m)) $r['pageNo'] = (int) $m[1];
    if (preg_match('/לכבוד\s*\n\s*(.+?)\s*\)\s*\(\s*(\d+)\s*$/mu', $p, $m) || preg_match('/לכבוד\s*\n\s*(.+?)\s*\(\s*(\d+)\s*\)/mu', $p, $m)) {
        // pdftotext drops the space after a hyphen in a right-to-left name: "גני תקווה  -חשבון" → "גני תקווה - חשבון"
        $r['name'] = trim(preg_replace(['/\s+-(?=\S)/u', '/\s+/u'], [' - ', ' '], $m[1]));
        $r['cust'] = $m[2];
    }
    $num = fn($s) => (float) str_replace(',', '', $s);
    // The total: the LAST bare "סה''כ <amount>" (a label can lose its words in the text — customer 130, November
    // 2026, has "סה''כ175.20" = before VAT, then "סה''כ201.76" = the total); none when nothing is VAT-exempt → "סה''כ כולל מע''מ".
    if (preg_match_all("/סה''כ\s*([\d,]+\.\d{2})\s*:/u", $p, $m)) $r['total'] = $num(end($m[1]));
    elseif (preg_match("/סה''כ כולל מע''מ\s*([\d,]+\.\d{2})\s*:/u", $p, $m)) $r['total'] = $num($m[1]);
    // Before VAT (the 5,000 limit): its own line, else taxable before VAT + exempt (a small invoice has no such line)
    if (preg_match("/סה''כ לפני מע''מ\s*([\d,]+\.\d{2})\s*:/u", $p, $m)) $r['beforeVat'] = $num($m[1]);
    elseif (preg_match("/סה''כ חייב מע''מ\s*([\d,]+\.\d{2})\s*:/u", $p, $m)) {
        $r['beforeVat'] = round($num($m[1]) + (preg_match("/סה''כ פטור מע''מ\s*([\d,]+\.\d{2})\s*:/u", $p, $x) ? $num($x[1]) : 0), 2);
    }
    return $r;
}

/**
 * A PDF read into its invoices: real ones by invoice number, a draft by customer. Each invoice:
 * {key, kind, invoice, cust, name, date, pages: [file page numbers], total, problems: []}. Also the file's problems.
 */
function is_read_pdf(string $path): array
{
    $pages = is_pdf_pages($path);
    $invoices = []; $problems = []; $kinds = [];
    $prevKey = null;
    foreach ($pages as $i => $text) {
        $pg = is_parse_page($text);
        $kinds[$pg['kind']] = true;
        $n = $i + 1;
        if ($pg['cust'] === null || $pg['pageNo'] === null || ($pg['kind'] === 'real' && $pg['invoice'] === null)) {
            $problems[] = "עמוד $n: לא זוהו לקוח / מספר דף" . ($pg['kind'] === 'real' ? ' / מספר חשבונית' : '');
            continue;
        }
        $key = $pg['kind'] === 'real' ? $pg['invoice'] : $pg['cust'];
        if (!isset($invoices[$key])) {
            $invoices[$key] = ['key' => $key, 'kind' => $pg['kind'], 'invoice' => $pg['invoice'], 'cust' => $pg['cust'], 'name' => $pg['name'],
                'date' => $pg['date'], 'pages' => [], 'pageNos' => [], 'total' => null, 'beforeVat' => null, 'copy' => $pg['copy'], 'problems' => []];
        } elseif ($prevKey !== $key) {
            $invoices[$key]['problems'][] = "העמודים לא רצופים בקובץ (עמוד $n)";
        }
        $inv = &$invoices[$key];
        if ($inv['cust'] !== $pg['cust']) $inv['problems'][] = "בעמוד $n לקוח אחר ({$pg['cust']})";
        $inv['pages'][] = $n;
        $inv['pageNos'][] = $pg['pageNo'];
        if ($pg['total'] !== null) $inv['total'] = $pg['total'];
        if ($pg['beforeVat'] !== null) $inv['beforeVat'] = $pg['beforeVat'];
        unset($inv);
        $prevKey = $key;
    }
    foreach ($invoices as &$inv) {
        if ($inv['pageNos'] !== range(1, count($inv['pageNos']))) $inv['problems'][] = 'מספרי הדפים לא 1 עד ' . count($inv['pageNos']) . ' (' . implode(',', $inv['pageNos']) . ')';
        if ($inv['total'] === null) $inv['problems'][] = 'לא נמצא סה"כ בעמוד האחרון';
        if ($inv['beforeVat'] === null) $inv['problems'][] = 'לא נמצא "סה"כ לפני מע"מ" בעמוד האחרון';
    }
    unset($inv);
    unset($kinds['other']);
    return ['path' => $path, 'name' => basename($path), 'pageCount' => count($pages), 'kind' => count($kinds) === 1 ? array_key_first($kinds) : ($kinds ? 'mixed' : 'other'),
        'invoices' => array_values($invoices), 'problems' => $problems];
}

/**
 * A draft invoice's purchases by day: [day => ['incl' => incl. VAT, 'before' => before VAT]], from its lines
 * (pdftotext -table: one row per line — amount first, then … item code, line no., delivery note, date).
 * VAT-exempt lines = items of a VAT-exempt department in the shop's price list (BernardYahud: 3 "פירות וירקות פטור
 * מע"מ" — exact to the agora on November 2026's 127 / 141 / 249); without a price list, produce codes 30xxx / 31xxx. Checked against the invoice's own
 * footer ("סה''כ פטור מע''מ" / "סה''כ לפני מע''מ"): when they don't agree, before VAT is taken per day in the
 * invoice's own proportion, and 'method' says so. Returns ['days' => …, 'method' => 'lines'|'proportional', 'note' => '…'].
 */
function is_daily(string $pdfPath, array $inv, ?array $exempt = null): array
{
    $tmp = sys_get_temp_dir() . '/is_' . md5($pdfPath . filemtime($pdfPath)) . '.pdf';
    if (!is_file($tmp)) copy($pdfPath, $tmp);
    $t = (string) shell_exec('"' . IS_PDFTOTEXT . '" -table -enc UTF-8 -f ' . min($inv['pages']) . ' -l ' . max($inv['pages']) . ' ' . escapeshellarg($tmp) . ' -');
    $t = preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}]/u', '', $t);
    $days = [];
    foreach (explode("\n", $t) as $line) {
        if (!preg_match('~(\d{2})/(\d{2})/(\d{4})\s*$~', $line, $d) || !preg_match('/^\s*(-?[\d,]+\.\d{2})\s/', $line, $a)) continue;
        $amt = (float) str_replace(',', '', $a[1]);
        preg_match_all('/\b(\d{3,14})\b/', $line, $nums);
        $code = ltrim($nums[1][count($nums[1]) - 3] ?? '', '0');
        $day = (int) $d[1];
        $days[$day]['incl'] = ($days[$day]['incl'] ?? 0) + $amt;
        $isEx = $exempt !== null ? isset($exempt[$code]) : (bool) preg_match('/^3[01]\d{3}$/', $code);
        $days[$day]['ex'] = ($days[$day]['ex'] ?? 0) + ($isEx ? $amt : 0);
    }
    ksort($days);
    $sumIncl = array_sum(array_column($days, 'incl'));
    $sumEx = array_sum(array_column($days, 'ex'));
    $before = fn($d) => ($d['incl'] - $d['ex']) / (1 + IS_VAT) + $d['ex'];
    $sumBefore = array_sum(array_map($before, $days));
    $ok = $inv['beforeVat'] !== null && abs($sumBefore - $inv['beforeVat']) <= 1.0 && abs($sumIncl - (float) $inv['total']) <= 1.0;
    $out = [];
    foreach ($days as $day => $d) {
        $out[$day] = ['incl' => round($d['incl'], 2),
            'before' => round($ok || !$sumIncl ? $before($d) : $d['incl'] * (float) $inv['beforeVat'] / (float) $inv['total'], 2)];
    }
    return ['days' => $out, 'method' => $ok ? 'lines' : 'proportional',
        'note' => $ok ? '' : 'החישוב לפי יום משוער (לפי יחס החשבונית) — השורות לא הסתכמו בדיוק לסיכום החשבונית'];
}

/**
 * The shop's VAT-exempt items: [barcode without leading zeros => true] — items in a department whose name has "פטור"
 * (the shop's price list, commercialLayer/price_list_files). Cached per price-list file. Null when there is no price list.
 */
function is_exempt_items(string $shop): ?array
{
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/../commercialLayer/price_list_source.php';
    $pl = clFindPriceList($shop);
    if (!$pl) return null;
    $cache = sys_get_temp_dir() . '/is_exempt_' . md5($pl['path'] . filemtime($pl['path'])) . '.json';
    if (is_file($cache)) return json_decode((string) file_get_contents($cache), true) ?: [];
    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($pl['path'])->getActiveSheet();
    $cols = clPriceListColumns($sheet, ['ItemERPName' => 2, 'Barcode' => 3, 'Department' => 4, 'CostPrice' => 7, 'SalesPrice' => 6]);
    $out = [];
    foreach ($sheet->toArray(null, false, false, false) as $i => $r) {
        if (!$i) continue;
        $deptName = (string) ($r[$cols['Department']] ?? '');   // שם מחלקה: the column after the department number
        if (!str_contains($deptName, 'פטור')) continue;
        $b = ltrim(preg_replace('/\D/', '', (string) $r[$cols['Barcode'] - 1]), '0');
        if ($b !== '') $out[$b] = true;
    }
    file_put_contents($cache, json_encode($out));
    return $out;
}

/** Parts by day ranges: [[from, to], …] → per part the purchases before / incl. VAT. */
function is_parts_sum(array $days, array $ranges): array
{
    return array_map(function ($r) use ($days) {
        $in = array_filter($days, fn($d) => $d >= $r[0] && $d <= $r[1], ARRAY_FILTER_USE_KEY);
        return ['from' => $r[0], 'to' => $r[1], 'before' => round(array_sum(array_column($in, 'before')), 2), 'incl' => round(array_sum(array_column($in, 'incl')), 2), 'days' => count($in)];
    }, $ranges);
}

/** A part with no purchase is folded into the next one (the last into the one before), so every invoice has something. */
function is_fold_empty(array $parts): array
{
    $out = [];
    foreach ($parts as $p) {
        if (!$p['days'] && $out === []) { $carry = $p['from']; continue; }
        if (!$p['days']) { $out[count($out) - 1]['to'] = $p['to']; continue; }
        if (isset($carry)) { $p['from'] = $carry; unset($carry); }
        $out[] = $p;
    }
    return $out;
}

/**
 * How a customer over the limit is split (the user's rule, Dec 1 2026), on the amount before VAT:
 * halves 1–15 / 16–end if both fit; else thirds 1–10 / 11–20 / 21–end if all fit; else the fewest parts
 * that fit, cut between purchase days. ['rule' => 'halves'|'thirds'|'days'|'impossible', 'parts' => [...], 'days' => …].
 */
function is_split_plan(string $pdfPath, array $inv, int $year, int $month, ?array $exempt = null): array
{
    $daily = is_daily($pdfPath, $inv, $exempt);
    $days = $daily['days'];
    $last = cal_days_in_month(CAL_GREGORIAN, $month, $year);
    $fits = fn($parts) => !array_filter($parts, fn($p) => $p['before'] > IS_LIMIT);
    foreach (['halves' => [[1, 15], [16, $last]], 'thirds' => [[1, 10], [11, 20], [21, $last]]] as $rule => $ranges) {
        $parts = is_fold_empty(is_parts_sum($days, $ranges));
        if ($fits($parts)) return ['rule' => $rule, 'parts' => $parts] + $daily;
    }
    // the fewest parts: add days while the part stays under the limit; a part ends the day before the next one starts
    $ranges = []; $start = 1; $sum = 0; $prevDay = null;
    foreach ($days as $day => $d) {
        if ($d['before'] > IS_LIMIT) return ['rule' => 'impossible', 'parts' => [], 'bigDay' => $day] + $daily;
        if ($prevDay !== null && $sum + $d['before'] > IS_LIMIT) { $ranges[] = [$start, $day - 1]; $start = $day; $sum = 0; }
        $sum += $d['before'];
        $prevDay = $day;
    }
    $ranges[] = [$start, $last];
    return ['rule' => 'days', 'parts' => is_parts_sum($days, $ranges)] + $daily;
}

/** Consecutive customer-number ranges for the real run, without the excluded (over the limit / no real invoice). */
function is_run_ranges(array $custNos, array $exclude): array
{
    // spans between the excluded numbers, from the first customer to the last (as typed in Comax: "142 עד 146");
    // a span with no customer of this month in it is left out
    $all = array_map('intval', $custNos); sort($all);
    if (!$all) return [];
    $ex = array_values(array_unique(array_filter(array_map('intval', $exclude), fn($n) => $n >= $all[0] && $n <= end($all))));
    sort($ex);
    $ranges = []; $start = $all[0];
    foreach (array_merge($ex, [end($all) + 1]) as $cut) {
        $end = $cut - 1;
        $has = array_filter($all, fn($n) => $n >= $start && $n <= $end);
        if ($has) $ranges[] = $start === $end ? (string) $start : "{$start}–{$end}";
        $start = $cut + 1;
    }
    return $ranges;
}

/**
 * A customer folder's [number, name]: "<no> - <name>" (the older folders) or "<name> - <no>" (from 230 on,
 * e.g. "גן גפן - 240"), else null.
 */
function is_folder_parts(string $folder): ?array
{
    if (preg_match('/^(\d{3,})\s*-\s*(.+)$/u', $folder, $m)) return [$m[1], trim($m[2])];
    if (preg_match('/^(.+?)\s*-\s*(\d{3,})$/u', $folder, $m)) return [$m[2], trim($m[1])];
    return null;
}

/** The customers' folders (ShopCustomersCollection\<no> - <name>): [no => name] — the name the files keep from month to month. */
function is_customer_folders(string $dir): array
{
    $out = [];
    foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        if ($p = is_folder_parts(basename($d))) $out[$p[0]] = $p[1];
    }
    return $out;
}

/** A file-name-safe customer name: Windows' forbidden characters out, " → ״ (as in the existing folders). */
function is_safe_name(string $s): string
{
    $s = str_replace('"', '״', $s);
    return trim(preg_replace('/\s+/u', ' ', preg_replace('/[\\\\\/:*?<>|]+/u', ' ', $s)));
}

/**
 * The real run's invoices (all real PDFs in the folder) → the files for InvoicePull, with every check:
 * the same invoice in two PDFs, an excluded customer, an invoice over the limit, against the draft
 * (each draft customer billed, the same total). Returns ['invoices' => [... + 'file'], 'checks' => [[ok, text]], 'files' => [read PDFs]].
 */
function is_plan(string $shop, int $year, int $month, array $files, array $folders = []): array
{
    $excluded = IS_SHOPS[$shop]['noRealInvoice'] ?? [];
    $mName = IS_MONTHS[$month][1];
    $real = array_values(array_filter($files, fn($f) => $f['kind'] === 'real'));
    $draft = array_values(array_filter($files, fn($f) => $f['kind'] === 'draft'))[0] ?? null;
    $checks = [];
    $invoices = []; $seen = [];
    foreach ($real as $f) {
        foreach ($f['problems'] as $p) $checks[] = [false, "{$f['name']}: $p"];
        foreach ($f['invoices'] as $inv) {
            if (isset($seen[$inv['invoice']])) { $checks[] = [false, "חשבונית {$inv['invoice']} מופיעה גם ב-{$seen[$inv['invoice']]} וגם ב-{$f['name']}"]; continue; }
            $seen[$inv['invoice']] = $f['name'];
            $inv['source'] = $f['path'];
            $invoices[] = $inv;
        }
    }
    // file names: a customer with more than one invoice gets the days of each (by invoice date)
    $byCust = [];
    foreach ($invoices as $i => $inv) $byCust[$inv['cust']][] = $i;
    foreach ($byCust as $cust => $idx) {
        usort($idx, fn($a, $b) => strcmp((string) $invoices[$a]['date'], (string) $invoices[$b]['date']));
        $from = 1;
        foreach ($idx as $i) {
            $base = "חשבונית $mName $year - " . is_safe_name($invoices[$i]['name']) . " $cust";
            if (count($idx) > 1) {
                $to = $invoices[$i]['date'] ? (int) substr($invoices[$i]['date'], 8, 2) : 0;
                $base .= " ($from-$to)";
                $from = $to + 1;
            }
            $invoices[$i]['file'] = $base . '.pdf';
        }
    }
    usort($invoices, fn($a, $b) => [(int) $a['cust'], (string) $a['date']] <=> [(int) $b['cust'], (string) $b['date']]);

    if (!$real) $checks[] = [false, 'אין בתיקייה קובצי חשבוניות אמת (קבצים עם "חשבונית מס … מקור")'];
    $bad = array_filter($invoices, fn($i) => $i['problems']);
    $checks[] = [!$bad, $bad ? count($bad) . ' חשבוניות עם בעיה בעמודים / בסה"כ (ראה בטבלה)' : 'כל החשבוניות: דפים 1 עד הסוף ברצף, לקוח אחד, סה"כ בעמוד האחרון'];
    $pagesIn = array_sum(array_column($real, 'pageCount'));
    $pagesOut = array_sum(array_map(fn($i) => count($i['pages']), $invoices));
    $checks[] = [$pagesIn === $pagesOut, "עמודים: $pagesIn בקובצי המקור, $pagesOut בחשבוניות" . ($pagesIn === $pagesOut ? '' : ' — יש עמודים שלא שויכו')];
    $over = array_filter($invoices, fn($i) => ($i['beforeVat'] ?? $i['total'] ?? 0) > IS_LIMIT);
    $checks[] = [!$over, $over ? 'חשבוניות מעל 5,000 לפני מע"מ: ' . implode(', ', array_map(fn($i) => "{$i['name']} {$i['cust']} (" . is_money($i['beforeVat'] ?? $i['total']) . ')', $over)) : 'אין חשבונית מעל 5,000 לפני מע"מ'];
    $ex = array_filter($invoices, fn($i) => isset($excluded[$i['cust']]));
    $checks[] = [!$ex, $ex ? 'יש חשבונית אמת ללקוח שלא מוציאים לו: ' . implode(', ', array_unique(array_map(fn($i) => "{$i['name']} {$i['cust']}", $ex))) : 'אין חשבונית ללקוחות שלא מוציאים להם (' . implode(', ', array_keys($excluded)) . ')'];
    // the customers' folders (for the distribution, a later stage): new customers, and names changed since the folder was made
    if ($folders) {
        $newCust = $renamed = [];
        foreach ($invoices as $i) {
            if (!isset($folders[$i['cust']])) $newCust[$i['cust']] = "{$i['name']} {$i['cust']}";
            elseif (is_safe_name($folders[$i['cust']]) !== is_safe_name($i['name'])) $renamed[$i['cust']] = "{$i['cust']}: תיקייה \"{$folders[$i['cust']]}\", חשבונית \"{$i['name']}\"";
        }
        $checks[] = [null, $newCust ? 'לקוחות חדשים — אין להם תיקייה ב-ShopCustomersCollection: ' . implode(', ', $newCust) : 'לכל הלקוחות יש תיקייה ב-ShopCustomersCollection'];
        if ($renamed) $checks[] = [null, 'שם בחשבונית שונה משם התיקייה: ' . implode(' · ', $renamed)];
    }
    $copies = array_filter($invoices, fn($i) => !empty($i['copy']));
    if ($copies) $checks[] = [null, 'מודפסות "העתק נאמן למקור" (לא "מקור"): ' . implode(', ', array_map(fn($i) => "{$i['name']} {$i['cust']} — חשבונית {$i['invoice']}", $copies))];
    $names = array_count_values(array_column($invoices, 'file'));
    $dupNames = array_keys(array_filter($names, fn($c) => $c > 1));
    $checks[] = [!$dupNames, $dupNames ? 'שני קבצים באותו שם: ' . implode(', ', $dupNames) : 'שמות הקבצים ייחודיים'];

    if ($draft) {
        $realTotal = [];
        foreach ($invoices as $i) $realTotal[$i['cust']] = ($realTotal[$i['cust']] ?? 0) + (float) $i['total'];
        $missing = []; $diff = [];
        foreach ($draft['invoices'] as $d) {
            if (isset($excluded[$d['cust']])) continue;
            if (!isset($realTotal[$d['cust']])) { $missing[] = "{$d['name']} {$d['cust']}"; continue; }
            if (abs($realTotal[$d['cust']] - (float) $d['total']) > 0.05) $diff[] = "{$d['name']} {$d['cust']}: סרק " . is_money($d['total']) . ', אמת ' . is_money($realTotal[$d['cust']]);
        }
        $extra = array_diff(array_keys($realTotal), array_column($draft['invoices'], 'cust'));
        $checks[] = [!$missing, $missing ? 'לקוחות מהסרק בלי חשבונית אמת: ' . implode(', ', $missing) : 'לכל לקוח בסרק יש חשבונית אמת (' . (count($draft['invoices']) - count(array_intersect(array_column($draft['invoices'], 'cust'), array_keys($excluded)))) . ' לקוחות)'];
        $checks[] = [!$diff, $diff ? 'סכום שונה מהסרק: ' . implode(' · ', $diff) : 'הסכומים זהים לסרק, לכל לקוח'];
        if ($extra) $checks[] = [false, 'חשבוניות אמת ללקוחות שלא בסרק: ' . implode(', ', $extra)];
    } else {
        $checks[] = [null, 'אין בתיקייה קובץ סרק — אין השוואה מול הסרק'];
    }
    return ['invoices' => $invoices, 'checks' => $checks, 'real' => $real, 'draft' => $draft];
}

/** Cuts the invoices into InvoicePull (split.js; a file that exists is left alone and reported). Returns the parts' results. */
function is_write_pull(array $invoices, string $pullDir): array
{
    if (!is_dir($pullDir) && !mkdir($pullDir, 0777, true)) throw new RuntimeException("לא ניתן ליצור את $pullDir");
    $bySource = [];
    foreach ($invoices as $inv) $bySource[$inv['source']][] = $inv;
    $results = [];
    foreach ($bySource as $source => $list) {
        $tmpSrc = sys_get_temp_dir() . '/is_' . md5($source . filemtime($source)) . '.pdf';
        if (!is_file($tmpSrc)) copy($source, $tmpSrc);
        $job = ['source' => $tmpSrc, 'parts' => array_map(fn($i) => ['out' => $pullDir . '/' . $i['file'], 'pages' => $i['pages']], $list)];
        $jobFile = sys_get_temp_dir() . '/is_job_' . md5(json_encode($job)) . '.json';
        file_put_contents($jobFile, json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $out = (string) shell_exec('cd /d ' . escapeshellarg(dirname(IS_SPLIT_JS)) . ' && node ' . escapeshellarg(basename(IS_SPLIT_JS)) . ' ' . escapeshellarg($jobFile) . ' 2>&1');
        @unlink($jobFile);
        $res = json_decode(trim((string) array_slice(explode("\n", trim($out)), -1)[0]), true);
        if (!$res) throw new RuntimeException('הפיצול נכשל: ' . mb_substr($out, 0, 300));
        foreach ($res['parts'] ?? [] as $p) $results[] = $p + ['file' => basename($p['out'])];
        if (!empty($res['error'])) throw new RuntimeException('הפיצול נכשל: ' . $res['error']);
    }
    return $results;
}

/** The summary table as xlsx: # / לקוח / מספר לקוח / חשבונית / תאריך / דפים / סה"כ / קובץ. */
function is_summary_xlsx(array $invoices, string $path): void
{
    require_once __DIR__ . '/../vendor/autoload.php';
    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sh = $book->getActiveSheet();
    $sh->setRightToLeft(true);
    $sh->setTitle('חשבוניות');
    $sh->fromArray(['#', 'שם לקוח', 'מספר לקוח', 'מספר חשבונית', 'תאריך', 'דפים', 'סה"כ ₪', 'קובץ', 'לפני מע"מ ₪'], null, 'A1');
    $sh->getStyle('A1:I1')->getFont()->setBold(true);
    foreach (array_values($invoices) as $i => $inv) {
        $sh->fromArray([$i + 1, $inv['name'], (int) $inv['cust'], (int) $inv['invoice'], $inv['date'] ? date('d/m/Y', strtotime($inv['date'])) : '', count($inv['pages']), (float) $inv['total'], $inv['file'], (float) $inv['beforeVat']], null, 'A' . ($i + 2));
    }
    $last = count($invoices) + 1;
    $sh->setCellValue('E' . ($last + 1), 'סה"כ');
    $sh->setCellValue('F' . ($last + 1), "=SUM(F2:F$last)");
    $sh->setCellValue('G' . ($last + 1), "=SUM(G2:G$last)");
    $sh->setCellValue('I' . ($last + 1), "=SUM(I2:I$last)");
    $sh->getStyle('I2:I' . ($last + 1))->getNumberFormat()->setFormatCode('#,##0.00');
    $sh->getStyle('G2:G' . ($last + 1))->getNumberFormat()->setFormatCode('#,##0.00');
    $sh->getStyle('E' . ($last + 1) . ':G' . ($last + 1))->getFont()->setBold(true);
    foreach (['A' => 5, 'B' => 34, 'C' => 11, 'D' => 13, 'E' => 12, 'F' => 7, 'G' => 13, 'H' => 52, 'I' => 13] as $c => $w) $sh->getColumnDimension($c)->setWidth($w);
    \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, 'Xlsx')->save($path);
}

// ── Distribution: InvoicePull → ShopCustomersCollection\<no> - <name>\ ─────────────────────────────────────────

/** The customer number in an invoice file's name: "… <name> <no>.pdf" or "… <no> (1-15).pdf". */
function is_file_customer(string $file): ?string
{
    return preg_match('/\s(\d{3,})(?:\s*\(\d+-\d+\))?\.pdf$/iu', $file, $m) ? $m[1] : null;
}

/** The customers' folders by number: [no => [folder names]] (more than one = a duplicate number). */
function is_folders_by_number(string $dir): array
{
    $out = [];
    foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        if ($p = is_folder_parts(basename($d))) $out[$p[0]][] = basename($d);
    }
    return $out;
}

/** PDFs in all customer folders: total, and those of the month ("חשבונית <חודש> <שנה>"). */
function is_count_customers(string $dir, string $mHe, int $year): array
{
    $all = 0; $month = 0;
    foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        foreach (glob($d . '/*.pdf') ?: [] as $f) {
            $all++;
            if (str_starts_with(basename($f), "חשבונית $mHe $year")) $month++;
        }
    }
    return ['all' => $all, 'month' => $month];
}

/**
 * What the distribution will do, per InvoicePull file: action copy | new (a new customer folder, then copy) |
 * same (already there, the same file) | conflict (a different file of that name is there — never overwritten) |
 * nocustomer (no customer number in the name) | duplicate (two folders with that number).
 */
function is_distribution_plan(string $pullDir, string $customersDir, array $names = []): array
{
    $folders = is_folders_by_number($customersDir);
    $rows = [];
    foreach (glob($pullDir . '/*.pdf') ?: [] as $f) {
        $file = basename($f);
        $no = is_file_customer($file);
        $row = ['file' => $file, 'src' => $f, 'cust' => $no, 'folder' => null, 'action' => null];
        if ($no === null) { $row['action'] = 'nocustomer'; }
        elseif (count($folders[$no] ?? []) > 1) { $row['action'] = 'duplicate'; $row['folder'] = implode(' / ', $folders[$no]); }
        elseif (isset($folders[$no])) {
            $row['folder'] = $folders[$no][0];
            $dst = $customersDir . '/' . $row['folder'] . '/' . $file;
            $row['action'] = !is_file($dst) ? 'copy' : (md5_file($dst) === md5_file($f) ? 'same' : 'conflict');
        } else {
            // a new customer: "<no> - <name>" — the name from the invoice (the file name), as the other folders
            $name = $names[$no] ?? trim(preg_replace(['/\.pdf$/iu', '/^חשבונית\s+\S+\s+\d{4}\s*-\s*/u', '/\s*\(\d+-\d+\)$/u', '/\s+' . $no . '$/u'], '', $file));
            $row['folder'] = $no . ' - ' . is_safe_name($name);
            $row['action'] = 'new';
        }
        $rows[] = $row;
    }
    usort($rows, fn($a, $b) => [(int) $a['cust'], $a['file']] <=> [(int) $b['cust'], $b['file']]);
    return $rows;
}

/** Copies the plan's copy / new files (new folders made first); never overwrites. Returns the rows with 'done' / 'error'. */
function is_distribute(array $rows, string $customersDir): array
{
    foreach ($rows as &$r) {
        if (!in_array($r['action'], ['copy', 'new'], true)) continue;
        $dir = $customersDir . '/' . $r['folder'];
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) { $r['error'] = 'לא ניתן ליצור את התיקייה'; continue; }
        $dst = $dir . '/' . $r['file'];
        if (is_file($dst)) { $r['error'] = 'הקובץ כבר קיים — לא נדרס'; continue; }
        if (!copy($r['src'], $dst) || filesize($dst) !== filesize($r['src'])) { $r['error'] = 'ההעתקה נכשלה'; continue; }
        $r['done'] = true;
    }
    unset($r);
    return $rows;
}

// ── The month's log: Invoices_<Month>\יומן חשבוניות <חודש> <שנה>.xlsx ────────────────────────────────────────
// Every action adds an event to a JSON record next to it (".יומן חשבוניות … .json", append only — always written),
// and the xlsx is rebuilt from it (sheet "יומן": one row per event; sheet "פירוט": one row per file). When the
// xlsx is open in Excel it can't be written — the record keeps everything and the next action rebuilds it.

function is_log_paths(array $dirs, string $mHe, int $year): array
{
    $base = $dirs['invoices'] . "/יומן חשבוניות $mHe $year";
    return ['json' => $dirs['invoices'] . "/.יומן חשבוניות $mHe $year.json", 'xlsx' => $base . '.xlsx'];
}

function is_log_read(array $paths): array
{
    $d = json_decode((string) @file_get_contents($paths['json']), true);
    return is_array($d) ? $d : [];
}

/**
 * Adds an event: $action (Hebrew), $summary (one line), $checks [[ok, text]], $rows [[file, customer, target, result]].
 * Returns null, or a warning when the xlsx couldn't be written.
 */
function is_log_add(array $paths, string $action, string $summary, array $checks = [], array $rows = []): ?string
{
    $log = is_log_read($paths);
    $log[] = ['at' => date('Y-m-d H:i:s'), 'action' => $action, 'summary' => $summary, 'checks' => $checks, 'rows' => $rows,
        'by' => getenv('USERNAME') ?: ''];
    file_put_contents($paths['json'], json_encode($log, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    return is_log_xlsx($paths, $log);
}

function is_log_xlsx(array $paths, array $log): ?string
{
    require_once __DIR__ . '/../vendor/autoload.php';
    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sh = $book->getActiveSheet();
    $sh->setTitle('יומן');
    $sh->setRightToLeft(true);
    $sh->fromArray(['מתי', 'פעולה', 'מה קרה', 'בדיקות'], null, 'A1');
    $det = $book->createSheet();
    $det->setTitle('פירוט');
    $det->setRightToLeft(true);
    $det->fromArray(['מתי', 'פעולה', 'קובץ', 'לקוח', 'יעד', 'תוצאה'], null, 'A1');
    $r = 2; $d = 2;
    foreach ($log as $e) {
        $when = date('d/m/Y H:i', strtotime($e['at']));
        $checks = implode("\n", array_map(fn($c) => ($c[0] === true ? '✔ ' : ($c[0] === false ? '✘ ' : 'ℹ ')) . $c[1], $e['checks'] ?? []));
        $sh->fromArray([$when, $e['action'], $e['summary'], $checks], null, "A$r");
        $sh->getStyle("C$r:D$r")->getAlignment()->setWrapText(true);
        $r++;
        foreach ($e['rows'] ?? [] as $row) { $det->fromArray(array_merge([$when, $e['action']], array_map('strval', $row)), null, "A$d"); $d++; }
    }
    foreach ([$sh, $det] as $s) $s->getStyle('A1:F1')->getFont()->setBold(true);
    foreach (['A' => 17, 'B' => 18, 'C' => 70, 'D' => 80] as $c => $w) $sh->getColumnDimension($c)->setWidth($w);
    foreach (['A' => 17, 'B' => 18, 'C' => 60, 'D' => 9, 'E' => 46, 'F' => 26] as $c => $w) $det->getColumnDimension($c)->setWidth($w);
    $sh->getStyle('A:D')->getAlignment()->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP);
    try {
        $tmp = $paths['xlsx'] . '.tmp';
        \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, 'Xlsx')->save($tmp);
        if (!@rename($tmp, $paths['xlsx'])) { @unlink($tmp); return 'קובץ היומן לא עודכן — כנראה פתוח באקסל. הפעולה נרשמה, והוא יתעדכן בפעולה הבאה.'; }
    } catch (Throwable $e) {
        return 'קובץ היומן לא עודכן: ' . $e->getMessage();
    }
    return null;
}
