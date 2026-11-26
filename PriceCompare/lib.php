<?php
/**
 * PriceCompare — "השוואת מחירים ממוקדת": a shop's top sellers (its sales report) against one branch of
 * one chain, by barcode. The branch's prices are its current PriceFull file from the chain's
 * price-transparency site (C:\RetailAgents\PriceTransparency\store_prices.js, any store in the
 * country, kept for the day); the shop's price = its price list (commercialLayer/price_list_files),
 * and the sales report gives the quantities and the average price actually paid.
 * The report: סיכום / השוואת מחירים / הפסד פדיון (like the BernardYahud October 2026 one).
 */
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../commercialLayer/price_list_source.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

const PC_ROOT       = __DIR__ . '/..';
const PC_PT_DIR     = 'C:/RetailAgents/PriceTransparency';
const PC_CPD        = PC_PT_DIR . '/data/cpd.sqlite';
const PC_OUT_DIR    = __DIR__ . '/output';
const PC_SAME       = 0.05;   // ±5 agorot = the same price
// Left out of the comparison: fresh produce and the butcher's (sold by weight, no barcode match),
// and the general codes.
const PC_EXCLUDE_DEPTS = '/קצביה|פירות\s*וירקות/u';
const PC_EXCLUDE_CODES = ['999', '888'];

function pc_h($v): string { return htmlspecialchars((string) $v, ENT_QUOTES); }

function pc_shops(): array
{
    $shops = json_decode((string) @file_get_contents(PC_ROOT . '/configDir/shops_V2.json'), true) ?: [];
    return array_values(array_filter(array_column($shops, 'ShopName')));
}

/**
 * Each shop's name for people: ShopHebrewName in shops_V2.json; else the Gateway's Comax company name
 * (comax_shops.json) without "בע"מ" / ח.פ; else ShopName. [ShopName => name]
 */
function pc_shop_labels(): array
{
    $shops = json_decode((string) @file_get_contents(PC_ROOT . '/configDir/shops_V2.json'), true) ?: [];
    $comax = json_decode((string) @file_get_contents('C:/RetailAgents/Playwright/PlaywrightDemo/comax_shops.json'), true) ?: [];
    $out = [];
    foreach ($shops as $s) {
        $k = $s['ShopName'] ?? '';
        if ($k === '') continue;
        $name = trim((string) ($s['ShopHebrewName'] ?? ''));
        if ($name === '' && !empty($comax[$k]['name'])) {
            $name = trim(preg_replace(['/ח\.?פ\.?\s*\d+/u', '/בע["״]?מ/u', '/\s+/u'], ['', '', ' '], $comax[$k]['name']));
        }
        $out[$k] = $name !== '' ? $name : $k;
    }
    return $out;
}

function pc_chains_config(): array
{
    return json_decode((string) file_get_contents(PC_PT_DIR . '/chains.json'), true)['chains'] ?? [];
}

function pc_db(): PDO
{
    return new PDO('sqlite:' . PC_CPD, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
}

/** The chains with stores in the national store list: [[key, name, stores]]. */
function pc_chains(): array
{
    $n = [];
    foreach (pc_db()->query('SELECT chain, COUNT(*) n FROM catalog_stores GROUP BY chain') as $r) $n[$r['chain']] = (int) $r['n'];
    $out = [];
    foreach (pc_chains_config() as $c) if (!empty($n[$c['key']])) $out[] = ['key' => $c['key'], 'name' => $c['name'], 'stores' => $n[$c['key']]];
    return $out;
}

/** A chain's stores (the chain's excludeStores pattern left out), by city then name: [[id, name, city]]. */
function pc_stores(string $chain): array
{
    $cfg = array_values(array_filter(pc_chains_config(), fn($c) => $c['key'] === $chain))[0] ?? null;
    if (!$cfg) return [];
    $ex = !empty($cfg['excludeStores']) ? '/' . str_replace('/', '\/', $cfg['excludeStores']) . '/u' : null;
    $q = pc_db()->prepare('SELECT store_id, name, city FROM catalog_stores WHERE chain = ? ORDER BY city, name');
    $q->execute([$chain]);
    $out = [];
    foreach ($q as $r) {
        if ($ex && @preg_match($ex, $r['name'])) continue;
        $out[] = ['id' => $r['store_id'], 'name' => trim(preg_replace('/\s+/u', ' ', $r['name'])), 'city' => $r['city']];
    }
    return $out;
}

/** A number as a report shows it ("1,234.50", " 12 ", "₪9.90"), or null. */
function pc_num($v): ?float
{
    if (is_int($v) || is_float($v)) return (float) $v;
    $t = preg_replace('/[,\s₪\x{200E}\x{200F}]/u', '', (string) $v);
    return is_numeric($t) ? (float) $t : null;
}

/** Runs $fn with libxml's warnings kept off the page (Excel's HTML has <![if …]> comments). */
function pc_quiet(callable $fn)
{
    $old = libxml_use_internal_errors(true);
    try { return $fn(); } finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
}

function pc_norm_barcode($v): string
{
    if (is_float($v) || is_int($v)) $v = sprintf('%.0f', $v);
    return ltrim(preg_replace('/\D/', '', (string) $v), '0');
}

/**
 * The sales report (Comax "דוח מכירות"): columns found by their headers — מחלקה (number + name), פריט,
 * שם פריט, כמות, מכירה נטו. Rows of the same barcode are added up.
 * → [barcode => [code, name, dept, qty, sales]] or a string (what is wrong).
 */
function pc_read_sales(string $path)
{
    try {
        $html = pc_html_table($path);
        if (isset($html['error'])) return $html['error'];
        $html = $html['path'] ?? '';
        $rows = $html
            ? pc_quiet(fn() => (new \PhpOffice\PhpSpreadsheet\Reader\Html())->load($html))->getActiveSheet()->toArray(null, true, false, false)
            : IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);
        if ($html) @unlink($html);
    } catch (Throwable $e) {
        return 'לא ניתן לקרוא את קובץ המכירות: ' . $e->getMessage();
    }
    $col = [];
    $hdrRow = null;
    foreach (array_slice($rows, 0, 10, true) as $i => $r) {
        $cells = array_map(fn($v) => trim((string) $v), $r);
        if (in_array('פריט', $cells, true) && in_array('כמות', $cells, true)) { $hdrRow = $i; break; }
    }
    if ($hdrRow === null) return 'בקובץ המכירות לא נמצאה שורת כותרת עם "פריט" ו"כמות"';
    foreach ($rows[$hdrRow] as $j => $v) {
        $v = trim((string) $v);
        if ($v === 'מחלקה') $col['dept'][] = $j;
        elseif ($v === 'פריט' && !isset($col['code'])) $col['code'] = $j;
        elseif ($v === 'שם פריט') $col['name'] = $j;
        elseif ($v === 'כמות') $col['qty'] = $j;
        elseif ($v === 'מכירה נטו' || $v === 'מכירה') $col['sales'] = $col['sales'] ?? $j;
    }
    foreach (['code' => 'פריט', 'name' => 'שם פריט', 'qty' => 'כמות', 'sales' => 'מכירה נטו'] as $k => $label) {
        if (!isset($col[$k])) return "בקובץ המכירות אין עמודה \"$label\"";
    }
    $out = [];
    foreach (array_slice($rows, $hdrRow + 1) as $r) {
        $code = trim((string) ($r[$col['code']] ?? ''));
        if ($code === '' || pc_num($r[$col['qty']] ?? null) === null) continue;
        $dept = '';
        foreach ($col['dept'] ?? [] as $j) if (!is_numeric($r[$j] ?? '') && trim((string) ($r[$j] ?? '')) !== '') $dept = trim((string) $r[$j]);
        $b = pc_norm_barcode($code) ?: $code;
        if (!isset($out[$b])) $out[$b] = ['code' => $code, 'name' => trim((string) ($r[$col['name']] ?? '')), 'dept' => $dept, 'qty' => 0.0, 'sales' => 0.0];
        $out[$b]['qty']   += pc_num($r[$col['qty']]);
        $out[$b]['sales'] += pc_num($r[$col['sales']] ?? 0) ?? 0;
    }
    return $out ?: 'בקובץ המכירות לא נמצאו שורות מוצרים';
}

/**
 * An ".xls" that is really a web page (Excel's / Comax's HTML export, often UTF-16): [] when the file is
 * a real spreadsheet; ['path' => a UTF-8 copy (.html) to read with the HTML reader]; or ['error' => …] when
 * the page holds no table — Excel's "web page" save keeps the data in the "<name>_files" folder.
 */
function pc_html_table(string $path): array
{
    $head = (string) file_get_contents($path, false, null, 0, 4096);
    $probe = str_starts_with($head, "\xFF\xFE") ? mb_convert_encoding(substr($head, 2), 'UTF-8', 'UTF-16LE') : $head;
    if (!preg_match('/<html|<table|<!doctype/i', $probe)) return [];
    $raw = (string) file_get_contents($path);
    if (str_starts_with($raw, "\xFF\xFE")) $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
    elseif (str_starts_with($raw, "\xFE\xFF")) $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
    elseif (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    if (preg_match('/<frameset|_files\/sheet\d+\.htm/i', $raw) || stripos($raw, '<td') === false) {
        return ['error' => 'הקובץ הוא דף אינטרנט בלי הנתונים עצמם (אקסל שמר אותם בתיקייה "_files" שלידו). פתח אותו באקסל ושמור כ-xlsx, או הורד שוב את הדוח מקומקס.'];
    }
    $raw = preg_replace('/<meta[^>]+charset=[^>]*>/i', '', $raw);
    $raw = preg_replace('/<head>/i', '<head><meta charset="UTF-8">', $raw, 1);
    $tmp = $path . '.html';
    file_put_contents($tmp, $raw);
    return ['path' => $tmp];
}

/** The shop's price list: [barcode => sale price] and its label, or null. */
function pc_price_list(string $shop): ?array
{
    $pl = clFindPriceList($shop);
    if (!$pl) return null;
    $sheet = IOFactory::load($pl['path'])->getActiveSheet();
    $cols = clPriceListColumns($sheet, ['ItemERPName' => 2, 'Barcode' => 3, 'Department' => 4, 'CostPrice' => 7, 'SalesPrice' => 6]);
    $prices = [];
    foreach ($sheet->toArray(null, false, false, false) as $i => $row) {
        if ($i === 0) continue;
        $b = pc_norm_barcode($row[$cols['Barcode'] - 1] ?? '');
        $p = $row[$cols['SalesPrice'] - 1] ?? null;
        if ($b !== '' && is_numeric($p) && $p > 0) $prices[$b] = round((float) $p, 2);
    }
    return ['prices' => $prices, 'name' => $pl['name'], 'date' => date('d/m', strtotime($pl['when']))];
}

/** The branch's prices (store_prices.js): ['items' => [barcode => [price, name]], 'file', 'fetched'] or a string (the error). */
function pc_store_prices(string $chain, string $store)
{
    if (!preg_match('/^[a-z]+$/', $chain) || !preg_match('/^\d+$/', $store)) return 'רשת או סניף לא תקינים';
    $cmd = 'cd /d ' . escapeshellarg(PC_PT_DIR) . ' && node store_prices.js ' . escapeshellarg($chain) . ' ' . escapeshellarg($store) . ' 2>&1';
    $raw = (string) shell_exec($cmd);
    $line = '';
    foreach (array_reverse(explode("\n", trim($raw))) as $l) if (str_starts_with(trim($l), '{')) { $line = trim($l); break; }
    $res = json_decode($line, true);
    if (!$res) return 'הורדת מחירי הסניף נכשלה: ' . mb_substr(trim($raw), 0, 300);
    if (empty($res['ok'])) return 'הורדת מחירי הסניף נכשלה: ' . ($res['error'] ?? '');
    $data = json_decode((string) file_get_contents($res['path']), true);
    return $data ?: 'קובץ המחירים של הסניף לא נקרא';
}

/** "אוקטובר 2026" from the sales file's name, else ''. */
function pc_period(string $fileName): string
{
    $months = 'ינואר|פברואר|מרץ|מרס|אפריל|מאי|יוני|יולי|אוגוסט|ספטמבר|אוקטובר|נובמבר|דצמבר';
    return preg_match("/($months)\s*(\d{4})?/u", $fileName, $m) ? trim($m[1] . ' ' . ($m[2] ?? '')) : '';
}

/**
 * The comparison. $p: shop, shopLabel, chainName, storeName, top, sales (pc_read_sales),
 * pl (pc_price_list or null), store (pc_store_prices), period.
 * → ['rows' => [...], 'summary' => [[label, value, format]], 'loss' => [...], 'excluded' => n]
 */
function pc_compare(array $p): array
{
    $S = $p['shopLabel'];
    $C = $p['chainName'];
    $items = $p['store']['items'];
    $pl = $p['pl']['prices'] ?? [];
    $all = [];
    $excluded = 0;
    foreach ($p['sales'] as $b => $s) {
        if ($s['sales'] <= 0 || $s['qty'] <= 0) continue;
        if (preg_match(PC_EXCLUDE_DEPTS, $s['dept']) || in_array((string) $s['code'], PC_EXCLUDE_CODES, true)) { $excluded++; continue; }
        $all[$b] = $s;
    }
    uasort($all, fn($x, $y) => $y['sales'] <=> $x['sales']);
    $rows = [];
    $rank = 0;
    foreach (array_slice($all, 0, $p['top'], true) as $b => $s) {
        $avg = round($s['sales'] / $s['qty'], 2);
        $own = $pl[$b] ?? ($pl ? null : $avg);   // no price list at all: the average price stands in
        $their = $items[$b][0] ?? null;
        $row = ['rank' => ++$rank, 'barcode' => (string) $s['code'], 'name' => $s['name'], 'dept' => $s['dept'],
            'qty' => $s['qty'], 'sales' => round($s['sales'], 2), 'own' => $own, 'their' => $their,
            'branch' => $their !== null ? $p['storeName'] : 'לא נמצא בסניף', 'avg' => $avg];
        if ($own !== null && $their !== null) {
            $row['diff'] = $own - $their;
            $row['pct'] = $their > 0 ? $own / $their - 1 : null;
            $row['cheaper'] = round(abs($own - $their), 2) < PC_SAME ? 'זהה' : ($own < $their ? $S : $C);
        }
        if ($own !== null && $own > 0) {
            $row['avgStatus'] = round(abs($avg - $own), 2) < PC_SAME ? 'ללא שינוי' : ($avg < $own ? 'ממוצע נמוך - מבצע או התייקרות' : 'ממוצע גבוה - המחיר ירד');
        }
        $rows[] = $row;
    }

    // ── the summary (the same numbers the סיכום sheet's formulas give) ──
    $found = array_filter($rows, fn($r) => $r['their'] !== null);
    $cmp = array_filter($found, fn($r) => isset($r['pct']));

    // ── revenue loss: the branch sells it dearer — the shop could charge more: (their − own) × qty ──
    $loss = array_values(array_filter($cmp, fn($r) => round($r['their'] - $r['own'], 2) >= PC_SAME));
    usort($loss, fn($x, $y) => ($y['their'] - $y['own']) * $y['qty'] <=> ($x['their'] - $x['own']) * $x['qty']);
    $lossSum = array_sum(array_map(fn($r) => ($r['their'] - $r['own']) * $r['qty'], $loss));
    $count = fn($k, $v) => count(array_filter($rows, fn($r) => ($r[$k] ?? null) === $v));
    $sumOwn = array_sum(array_map(fn($r) => $r['qty'] * ($r['own'] ?? 0), $cmp));
    $sumTheir = array_sum(array_map(fn($r) => $r['qty'] * $r['their'], $cmp));
    $sumAvg = array_sum(array_map(fn($r) => $r['qty'] * $r['avg'], $found));
    $period = $p['period'] !== '' ? $p['period'] : 'התקופה';
    $avgStat = array_filter($rows, fn($r) => isset($r['avgStatus']));
    $summary = [
        ['סה"כ מוצרים בניתוח (ללא פירות, ירקות ובשר)', count($rows), 'n'],
        ["נמצא מחיר ב{$C} {$p['storeName']}", count($found), 'n'],
        ['לא נמצא', count($rows) - count($found), 'n'],
        ["$S זול יותר", $count('cheaper', $S), 'n'],
        ["$C זול יותר", $count('cheaper', $C), 'n'],
        ["מחיר זהה (±5 אג')", $count('cheaper', 'זהה'), 'n'],
        ["הפרש ממוצע % במחירון (+ = $S יקר יותר, − = $S זול יותר)", $cmp ? array_sum(array_column($cmp, 'pct')) / count($cmp) : null, '%'],
        ["הפרש משוקלל לפי כמות % (+ = $S יקר יותר, − = $S זול יותר)", $sumTheir > 0 ? $sumOwn / $sumTheir - 1 : null, '%'],
        ["סל לפי כמויות $period - $S (מחירון) ₪", $sumOwn, '₪'],
        ["אותו סל ב{$C} ₪", $sumTheir, '₪'],
        ["הפסד פדיון חודשי — מוצרים שזולים ב$S מ$C (הפרש × כמות) ₪", $lossSum, '₪'],
        ['מוצרים שהממוצע שונה מהמחירון', count(array_filter($avgStat, fn($r) => $r['avgStatus'] !== 'ללא שינוי')), 'n'],
        ['  ממוצע נמוך מהמחירון (מבצע או התייקרות)', count(array_filter($avgStat, fn($r) => str_starts_with($r['avgStatus'], 'ממוצע נמוך'))), 'n'],
        ['  ממוצע גבוה מהמחירון', count(array_filter($avgStat, fn($r) => str_starts_with($r['avgStatus'], 'ממוצע גבוה'))), 'n'],
        ["סל $period לפי מחיר ממוצע (כולל מבצעים) ₪", $sumAvg, '₪'],
    ];


    return ['rows' => $rows, 'summary' => $summary, 'loss' => $loss, 'excluded' => $excluded];
}

/** The report file (three sheets, formulas like the original). Returns its path. */
function pc_write_report(array $p, array $res, string $path): string
{
    $S = $p['shopLabel'];
    $C = $p['chainName'];
    $period = $p['period'] !== '' ? $p['period'] : 'התקופה';
    $plLabel = $p['pl'] ? "מחיר מחירון $S {$p['pl']['date']} ₪" : "מחיר $S (ממוצע) ₪";
    $book = new Spreadsheet();
    $head = function ($sheet, string $range) {
        $st = $sheet->getStyle($range);
        $st->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F4E78');
        $st->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER)->setHorizontal(Alignment::HORIZONTAL_CENTER);
    };

    // ── השוואת מחירים ──
    $cmp = $book->getActiveSheet();
    $cmp->setTitle('השוואת מחירים');
    $cmp->setRightToLeft(true);
    $hdr = ['דירוג', 'ברקוד', 'שם פריט', 'מחלקה', 'כמות שנמכרה', 'מכירה נטו ₪', $plLabel, "מחיר $C ₪", "סניף $C",
        "הפרש ₪ ($S-$C)", 'הפרש %', 'זול יותר ב-', "מחיר ממוצע $period ₪", 'הפרש ממוצע מול מחירון ₪', 'הפרש ממוצע מול מחירון %', "סטטוס מחיר $S"];
    $cmp->fromArray($hdr, null, 'A1');
    $head($cmp, 'A1:P1');
    $n = count($res['rows']);
    $last = $n + 1;
    foreach ($res['rows'] as $i => $r) {
        $x = $i + 2;
        $cmp->setCellValue("A$x", $r['rank']);
        $cmp->setCellValueExplicit("B$x", $r['barcode'], DataType::TYPE_STRING);
        $cmp->setCellValue("C$x", $r['name']);
        $cmp->setCellValue("D$x", $r['dept']);
        $cmp->setCellValue("E$x", $r['qty']);
        $cmp->setCellValue("F$x", $r['sales']);
        if ($r['own'] !== null) $cmp->setCellValue("G$x", $r['own']);
        if ($r['their'] !== null) $cmp->setCellValue("H$x", $r['their']);
        $cmp->setCellValue("I$x", $r['branch']);
        $cmp->setCellValue("J$x", "=IF(OR(G$x=\"\",H$x=\"\"),\"\",G$x-H$x)");
        $cmp->setCellValue("K$x", "=IF(OR(G$x=\"\",H$x=\"\"),\"\",G$x/H$x-1)");
        $cmp->setCellValue("L$x", "=IF(OR(G$x=\"\",H$x=\"\"),\"\",IF(ROUND(ABS(G$x-H$x),2)<0.05,\"זהה\",IF(G$x<H$x,\"$S\",\"$C\")))");
        $cmp->setCellValue("M$x", $r['avg']);
        $cmp->setCellValue("N$x", "=IF(G$x=\"\",\"\",M$x-G$x)");
        $cmp->setCellValue("O$x", "=IF(G$x=\"\",\"\",M$x/G$x-1)");
        $cmp->setCellValue("P$x", "=IF(G$x=\"\",\"\",IF(ROUND(ABS(M$x-G$x),2)<0.05,\"ללא שינוי\",IF(M$x<G$x,\"ממוצע נמוך - מבצע או התייקרות\",\"ממוצע גבוה - המחיר ירד\")))");
        if ($r['their'] === null) $cmp->getStyle("H$x:I$x")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EDEDED');
        if (isset($r['cheaper']) && $r['cheaper'] !== 'זהה') {
            $cmp->getStyle("J$x:L$x")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($r['cheaper'] === $S ? 'E2EFDA' : 'FCE4D6');
        }
        if (($r['avgStatus'] ?? 'ללא שינוי') !== 'ללא שינוי') $cmp->getStyle("M$x:P$x")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF2CC');
    }
    if ($n) {
        $cmp->getStyle("E2:E$last")->getNumberFormat()->setFormatCode('#,##0.##');
        foreach (['F', 'G', 'H', 'J', 'M', 'N'] as $c) $cmp->getStyle("{$c}2:$c$last")->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (['K', 'O'] as $c) $cmp->getStyle("{$c}2:$c$last")->getNumberFormat()->setFormatCode('0.0%');
    }
    foreach (['A' => 6, 'B' => 15, 'C' => 46, 'D' => 20, 'E' => 11, 'F' => 12, 'G' => 13, 'H' => 13, 'I' => 22, 'J' => 13, 'K' => 10, 'L' => 11, 'M' => 13, 'N' => 13, 'O' => 11, 'P' => 26] as $c => $w) {
        $cmp->getColumnDimension($c)->setWidth($w);
    }
    $cmp->getRowDimension(1)->setRowHeight(45);
    $cmp->freezePane('D2');
    $cmp->setAutoFilter("A1:P$last");

    // ── סיכום ── (formulas over the comparison sheet)
    $sum = $book->createSheet(0);
    $sum->setTitle('סיכום');
    $sum->setRightToLeft(true);
    $q = "'השוואת מחירים'!";
    $rg = fn($c) => "{$q}{$c}2:{$c}$last";
    $both = "({$rg('G')}<>\"\")*({$rg('H')}<>\"\")";
    $formulas = [
        "=COUNTA({$rg('B')})",
        "=COUNT({$rg('H')})",
        '=B1-B2',
        "=COUNTIF({$rg('L')},\"$S\")",
        "=COUNTIF({$rg('L')},\"$C\")",
        "=COUNTIF({$rg('L')},\"זהה\")",
        "=IFERROR(AVERAGE({$rg('K')}),\"\")",
        "=IFERROR(SUMPRODUCT($both*{$rg('E')}*{$rg('G')})/SUMPRODUCT($both*{$rg('E')}*{$rg('H')})-1,\"\")",
        "=SUMPRODUCT($both*{$rg('E')}*{$rg('G')})",
        "=SUMPRODUCT($both*{$rg('E')}*{$rg('H')})",
        count($res['loss']) ? "=SUM('הפסד פדיון'!K2:K" . (count($res['loss']) + 1) . ")" : 0,
        "=COUNTIF({$rg('P')},\"ממוצע*\")",
        "=COUNTIF({$rg('P')},\"ממוצע נמוך*\")",
        "=COUNTIF({$rg('P')},\"ממוצע גבוה*\")",
        "=SUMPRODUCT(({$rg('H')}<>\"\")*{$rg('E')}*{$rg('M')})",
    ];
    foreach ($res['summary'] as $i => [$label, $value, $fmt]) {
        $x = $i + 1;
        $sum->setCellValue("A$x", $label);
        $sum->setCellValue("B$x", $n ? $formulas[$i] : $value);
        $sum->getStyle("B$x")->getNumberFormat()->setFormatCode($fmt === '%' ? '0.0%' : ($fmt === '₪' ? '#,##0.00' : '#,##0'));
        if ($fmt === '%') {   // in words: who is dearer
            $sum->setCellValue("C$x", "=IF(B$x=\"\",\"\",IF(B$x>0,\"$S יקר ב-\"&TEXT(B$x,\"0.0%\"),IF(B$x<0,\"$S זול ב-\"&TEXT(-B$x,\"0.0%\"),\"אותו מחיר\")))");
        }
        if (str_starts_with($label, 'הפסד פדיון')) $sum->getStyle("A$x:B$x")->getFont()->setBold(true);
    }
    $sum->getColumnDimension('C')->setWidth(24);
    $notes = [
        'הערות:',
        "מחירי $C: קובץ PriceFull של סניף {$p['storeName']} מאתר שקיפות המחירים של הרשת ({$p['store']['file']}), הורד {$p['store']['fetched']}.",
        $p['pl'] ? "מחיר $S להשוואה = מחיר מכירה מהמחירון {$p['pl']['name']}. עמודות M-P: המחיר הממוצע ב$period (מכירה נטו / כמות) והפרש מול המחירון - מסומן בצהוב."
                 : "לחנות אין מחירון — מחיר $S להשוואה הוא המחיר הממוצע ב$period (מכירה נטו / כמות).",
        "מחירי $C הם מחיר מדף רגיל, ללא מבצעים/מועדון.",
        "הפסד פדיון חודשי: במוצרים ש$S מוכר בזול מ$C — (מחיר $C − מחיר $S) × הכמות שנמכרה; הפירוט בגיליון \"הפסד פדיון\".",
        "המוצרים: {$p['top']} המוצרים המובילים לפי מכירה נטו, ללא פירות, ירקות ובשר: הוחרגו מחלקות קצביה ופירות וירקות, וקודים כלליים (999/888)" . ($res['excluded'] ? " — {$res['excluded']} פריטים." : '.'),
        "ההתאמה לפי ברקוד. מוצרים עם קוד פנימי/מותג פרטי של $S לא נמצאו.",
    ];
    $x = count($res['summary']) + 2;
    foreach ($notes as $i => $t) {
        $sum->setCellValue('A' . ($x + $i), $t);
        if ($i === 0) $sum->getStyle('A' . ($x + $i))->getFont()->setBold(true);
    }
    $sum->getColumnDimension('A')->setWidth(48);
    $sum->getColumnDimension('B')->setWidth(16);

    // ── הפסד פדיון ──
    $ls = $book->createSheet();
    $ls->setTitle('הפסד פדיון');
    $ls->setRightToLeft(true);
    $ls->fromArray(['דירוג', 'ברקוד', 'שם פריט', 'מחלקה', "כמות שנמכרה ב$period", $plLabel, "מחיר $C ₪", "סניף $C",
        'הפרש ליחידה ₪', 'הפרש %', 'הפסד פדיון ₪', '% מסך ההפסד', 'מצטבר %'], null, 'A1');
    $head($ls, 'A1:M1');
    $m = count($res['loss']);
    $end = $m + 1;
    foreach ($res['loss'] as $i => $r) {
        $x = $i + 2;
        $ls->setCellValue("A$x", $i + 1);
        $ls->setCellValueExplicit("B$x", $r['barcode'], DataType::TYPE_STRING);
        $ls->setCellValue("C$x", $r['name']);
        $ls->setCellValue("D$x", $r['dept']);
        $ls->setCellValue("E$x", $r['qty']);
        $ls->setCellValue("F$x", $r['own']);
        $ls->setCellValue("G$x", $r['their']);
        $ls->setCellValue("H$x", $r['branch']);
        $ls->setCellValue("I$x", "=G$x-F$x");
        $ls->setCellValue("J$x", "=G$x/F$x-1");
        $ls->setCellValue("K$x", "=I$x*E$x");
        $ls->setCellValue("L$x", "=K$x/SUM(\$K\$2:\$K\$$end)");
        $ls->setCellValue("M$x", "=SUM(\$K\$2:K$x)/SUM(\$K\$2:\$K\$$end)");
    }
    if ($m) {
        $t = $end + 1;
        $ls->setCellValue("C$t", 'סה"כ');
        $ls->setCellValue("K$t", "=SUM(K2:K$end)");
        $ls->getStyle("C$t:K$t")->getFont()->setBold(true);
        foreach (['F', 'G', 'I', 'K'] as $c) $ls->getStyle("{$c}2:$c$t")->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (['J', 'L', 'M'] as $c) $ls->getStyle("{$c}2:$c$end")->getNumberFormat()->setFormatCode('0.0%');
    }
    foreach (['A' => 6, 'B' => 15, 'C' => 46, 'D' => 20, 'E' => 12, 'F' => 13, 'G' => 13, 'H' => 22, 'I' => 12, 'J' => 10, 'K' => 14, 'L' => 11, 'M' => 11] as $c => $w) {
        $ls->getColumnDimension($c)->setWidth($w);
    }
    $ls->getRowDimension(1)->setRowHeight(45);
    $ls->freezePane('D2');

    $book->setActiveSheetIndex(0);
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0777, true);
    IOFactory::createWriter($book, 'Xlsx')->save($path);
    return $path;
}
