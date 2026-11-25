<?php
/**
 * The barcodes of a document, checked while it is confirmed (confirm.php) — so a misread barcode is
 * seen here, not later as a "new product". The NUMBER decides; the row's text only orders a list of
 * candidates, and the price is the warning for a number that fell on another existing product.
 *
 * POST JSON {id: <work id>, supplier, barcodes: [...], descs: {barcode: text}, prices: {barcode: net unit price}}
 * → {"<barcode>": {"s": status, …}, "_pl": <price list name>}. In this order:
 *   map         0. the shop's code table, for the chosen supplier → its Comax code
 *   code        0. a supplier with "internalCodes" (Globrands), up to 6 digits: its own number
 *   pl          1. in the shop's price list as is (DemoPriceList in a demo)
 *   suffix      1./2. the end of exactly one barcode — src 'pl' (the price list) or 'cpd'; `full`
 *   suffixmany  1./2. the end of several (list, the likeliest first: price, then text) — choose
 *   cpd         2. not in the price list, in CPD as is (8+ digits): a product new to the shop
 *   bad         3. found nowhere, 12–14 digits, wrong check digit: misread
 *   unknown     4. found nowhere otherwise (check digit fine, or no check-digit length): alert
 * `name` = the price list's / CPD's name (a hint only). `price` = the price list's cost when the
 * invoice's net unit price is less than half or more than twice it ("the price doesn't fit").
 * Several suffix candidates in the price list and exactly one near the invoice price (±35%) → that one.
 * Leading zeros don't matter (040000497547 = 40000497547). The price list's barcodes are cached per
 * file (work/plcache2_<md5>.json), so only the first check after a new price list reads the xlsx.
 */
session_start();
session_write_close();
require_once __DIR__ . '/lib/common.php';
require_once SCAN_ROOT . '/vendor/autoload.php';
require_once SCAN_ROOT . '/commercialLayer/price_list_source.php';
require_once SCAN_ROOT . '/commercialLayer/code_map.php';
header('Content-Type: application/json; charset=utf-8');

$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
$work = scan_load((string) ($in['id'] ?? ''));
$codes = array_values(array_unique(array_filter(array_map(fn($b) => preg_replace('/\s+/', '', (string) $b), (array) ($in['barcodes'] ?? [])), fn($b) => preg_match('/^\d+$/', $b))));
$descs = array_map('strval', (array) ($in['descs'] ?? []));
$prices = array_map(fn($p) => is_numeric($p) ? (float) $p : null, (array) ($in['prices'] ?? []));

/** GTIN check digit (UPC-A, EAN-13, GTIN-14 — and EAN-8); null for another length. */
function bcCheckDigitOk(string $b): ?bool
{
    if (!in_array(strlen($b), [8, 12, 13, 14], true)) return null;
    $sum = 0;
    $digits = strrev(substr($b, 0, -1));
    for ($i = 0, $n = strlen($digits); $i < $n; $i++) $sum += (int) $digits[$i] * ($i % 2 === 0 ? 3 : 1);
    return (10 - $sum % 10) % 10 === (int) substr($b, -1);
}

/** The words of a name, for comparing: letters / digits, 2+ characters, quotes and % aside. */
function bcWords(string $s): array
{
    $s = mb_strtolower(preg_replace('/["\'״׳%`]/u', '', $s));
    return array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}.]+/u', $s), fn($w) => mb_strlen($w) >= 2 || ctype_digit($w))));
}

/** How much a name looks like a row's text (only to order candidates): a shared word 1 (or its 3+ letter start), a number 0.1. */
function bcFit(string $desc, string $name): float
{
    $fit = 0.0;
    $nw = bcWords($name);
    foreach (bcWords($desc) as $w) {
        $num = (bool) preg_match('/^[\d.]+$/', $w);
        foreach ($nw as $x) {
            $x = rtrim($x, '.');
            if ($w === $x || (!$num && min(mb_strlen($w), mb_strlen($x)) >= 3 && (str_starts_with($w, $x) || str_starts_with($x, $w)))) { $fit += $num ? 0.1 : 1; break; }
        }
    }
    return $fit;
}

/** The invoice price is far from the cost: under half or over twice. */
function bcPriceOff(?float $invoice, $cost): bool
{
    return $invoice !== null && $invoice > 0 && is_numeric($cost) && (float) $cost > 0
        && ($invoice / (float) $cost > 2 || $invoice / (float) $cost < 0.5);
}

/** The price list: [normalized barcode => [name, cost]], cached per file and its time. */
function bcPriceList(array $pl): array
{
    $cache = SCAN_WORK_DIR . '/plcache2_' . md5($pl['path'] . '|' . filemtime($pl['path'])) . '.json';
    if (is_file($cache)) return json_decode((string) file_get_contents($cache), true) ?: [];
    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($pl['path'])->getActiveSheet();
    $cols = clPriceListColumns($sheet, ['ItemERPName' => 2, 'Barcode' => 3, 'Department' => 4, 'CostPrice' => 7, 'SalesPrice' => 6]);
    $out = [];
    foreach ($sheet->toArray(null, false, false, false) as $i => $row) {
        if ($i === 0) continue;
        $b = ltrim(preg_replace('/\D/', '', (string) ($row[$cols['Barcode'] - 1] ?? '')), '0');
        $cost = $row[$cols['CostPrice'] - 1] ?? null;
        if ($b !== '') $out[$b] = [trim((string) ($row[$cols['ItemERPName'] - 1] ?? '')), is_numeric($cost) ? round((float) $cost, 2) : null];
    }
    foreach (glob(SCAN_WORK_DIR . '/plcache*.json') ?: [] as $old) @unlink($old);   // one cache at a time
    file_put_contents($cache, json_encode($out, JSON_UNESCAPED_UNICODE));
    return $out;
}

/** CPD: [barcode => name] for barcodes exactly as given (several forms each), or by suffix (LIKE). */
function bcCpd(): ?PDO
{
    static $db = false;
    if ($db === false) {
        try {
            $db = new PDO('sqlite:C:/RetailAgents/PriceTransparency/data/cpd.sqlite', null, null,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        } catch (Throwable $e) {
            $db = null;
        }
    }
    return $db;
}

$supplier = basename((string) ($in['supplier'] ?? ''));
$cmRows = $supplier !== '' ? (cmLoad($work['shop'])['map'][$supplier] ?? []) : [];
$internal = $supplier !== '' && cmInternalCodesSupplier($supplier);
$pl = !empty($work['demo']) ? clFindDemoPriceList() : clFindPriceList($work['shop']);
try {
    $plRows = $pl ? bcPriceList($pl) : [];
} catch (Throwable $e) {
    $plRows = [];
}
$db = bcCpd();

$out = [];
foreach ($codes as $b) {
    $n = ltrim($b, '0');
    $len = strlen($n);
    $price = $prices[$b] ?? null;
    $desc = $descs[$b] ?? '';

    // 0. the supplier's own codes
    if ($hit = $cmRows[cmKey($b, '')] ?? null) {
        $c = ltrim(preg_replace('/\D/', '', (string) $hit['code']), '0');
        $out[$b] = ['s' => 'map', 'name' => $hit['code'] . ' · ' . ($plRows[$c][0] ?? $hit['name'] ?? '')];
        continue;
    }
    if ($internal && $len <= 6) { $out[$b] = ['s' => 'code']; continue; }

    // 1. the shop's price list: as is, else as the end of a barcode (5+ digits)
    if (isset($plRows[$n])) {
        [$name, $cost] = $plRows[$n];
        $out[$b] = ['s' => 'pl', 'name' => $name] + (bcPriceOff($price, $cost) ? ['price' => $cost] : []);
        continue;
    }
    $cands = [];
    if ($len >= 5 && $len <= 11) {
        foreach ($plRows as $c => [$name, $cost]) {
            if (strlen((string) $c) > $len && str_ends_with((string) $c, $n)) $cands[] = ['barcode' => (string) $c, 'name' => $name, 'cost' => $cost, 'src' => 'pl'];
        }
    }
    if (count($cands) > 1 && $price) {   // the price picks one when only one is near it
        $near = array_values(array_filter($cands, fn($h) => is_numeric($h['cost']) && $h['cost'] > 0 && abs($price / $h['cost'] - 1) <= 0.35));
        if (count($near) === 1) $cands = $near;
    }
    if (count($cands) === 1) {
        $h = $cands[0];
        $out[$b] = ['s' => 'suffix', 'src' => 'pl', 'full' => $h['barcode'], 'name' => $h['name']] + (bcPriceOff($price, $h['cost']) ? ['price' => $h['cost']] : []);
        continue;
    }
    if ($cands) {
        usort($cands, fn($x, $y) => bcFit($desc, $y['name']) <=> bcFit($desc, $x['name']));
        $out[$b] = ['s' => 'suffixmany', 'list' => array_slice($cands, 0, 8)];
        continue;
    }

    // 2. CPD: as is (8+ digits — a shorter one there is a chain's own code), else as the end of a barcode
    if ($db) {
        if ($len >= 8) {
            $forms = [$n];
            foreach ([12, 13, 14] as $l) if ($len < $l) $forms[] = str_pad($n, $l, '0', STR_PAD_LEFT);
            $q = implode(',', array_map(fn($f) => $db->quote($f), $forms));
            $name = $db->query("SELECT name FROM (SELECT name FROM products WHERE barcode IN ($q) UNION ALL SELECT name FROM variants WHERE barcode IN ($q)) ORDER BY length(name) DESC LIMIT 1")->fetchColumn();
            if ($name !== false) { $out[$b] = ['s' => 'cpd', 'name' => (string) $name]; continue; }
        }
        if ($len >= 5 && $len <= 11) {
            $s = $db->prepare("SELECT barcode, name FROM products WHERE barcode LIKE ? LIMIT 80");
            $s->execute(['%' . $n]);
            $cands = [];
            foreach ($s as $r) if (strlen($r['barcode']) >= 12) $cands[] = ['barcode' => $r['barcode'], 'name' => trim(preg_replace('/\s+/u', ' ', $r['name'])), 'src' => 'cpd'];
            if (count($cands) === 1) { $out[$b] = ['s' => 'suffix', 'src' => 'cpd', 'full' => $cands[0]['barcode'], 'name' => $cands[0]['name']]; continue; }
            if ($cands) {
                usort($cands, fn($x, $y) => bcFit($desc, $y['name']) <=> bcFit($desc, $x['name']));
                $out[$b] = ['s' => 'suffixmany', 'list' => array_slice($cands, 0, 8)];
                continue;
            }
        }
    }

    // 3. / 4. found nowhere: a full barcode with a wrong check digit is misread; anything else, an alert
    $out[$b] = $len >= 12 && bcCheckDigitOk($b) === false ? ['s' => 'bad'] : ['s' => 'unknown'] + ($db ? [] : ['nocpd' => true]);
}
echo json_encode($out + ['_pl' => $pl['name'] ?? null], JSON_UNESCAPED_UNICODE);
