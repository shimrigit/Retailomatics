<?php
// "שינוי מחיר סדרה" — אישור: the series' items get the new price as a fixed price (series.json
// decisions, price_fixes.json), and Series\PriceChanges\<stamp>_<series>.json is written for the
// Gateway's uploadSeriesPrices. Items Comax already sells at the new price are left out.
ini_set('memory_limit', '1G');
require_once __DIR__ . '/common.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: price_series.php'); exit; }
$shop = seriesRequestShop();
$sid = (string) ($_POST['series'] ?? '');
$barcode = (string) ($_POST['barcode'] ?? '');
$back = 'price_series.php?shop=' . urlencode($shop) . '&b=' . urlencode($barcode);
$fail = function (string $msg) use ($back) { header('Location: ' . $back . '&error=' . urlencode($msg)); exit; };

$price = trim(str_replace(',', '.', (string) ($_POST['price'] ?? '')));
if (!is_numeric($price) || (float) $price <= 0 || (float) $price > 100000) $fail('"' . $price . '" אינו מחיר');
$price = round((float) $price, 2);

$data = seriesLoad($shop);
if (!$data) $fail('לחנות אין חלוקה לסדרות');
$series = null;
foreach (seriesApply($data)['series'] as $s) if ((string) $s['id'] === $sid) { $series = $s; break; }
if (!$series) $fail('הסדרה לא נמצאה — אולי החלוקה עודכנה בינתיים. חפש שוב.');

// Only the items ticked on the page (the checkboxes; all by default)
$sel = array_map('strval', (array) ($_POST['sel'] ?? []));
if (!$sel) $fail('לא נבחרו פריטים לשינוי מחיר');
$inSeries = array_map(fn($it) => (string) $it['barcode'], $series['items']);
if (array_diff($sel, $inSeries)) $fail('נבחר פריט שאינו בסדרה — חפש שוב.');

$now = date('Y-m-d H:i:s');
$rows = [];
foreach ($series['items'] as $it) {
    $bc = $it['barcode'];
    if (!in_array((string) $bc, $sel, true)) continue;   // not ticked: its decisions stay as they are
    $d = $data['decisions'][$bc] ?? [];
    if (abs((float) $it['price'] - $price) < 0.005) {
        unset($d['fixPrice'], $d['fixAt']);   // Comax already has it
    } else {
        $d['fixPrice'] = $price;
        $d['fixAt'] = $now;
        $rows[] = ['barcode' => (string) $bc, 'code' => (string) $it['code'], 'name' => $it['name'], 'oldPrice' => (float) $it['price'], 'newPrice' => $price];
    }
    if (($d['assign'] ?? '') === '' && !isset($d['fixPrice']) && !isset($d['rename'])) unset($data['decisions'][$bc]);
    else $data['decisions'][$bc] = $d;
}
if (!$rows) $fail('כל הפריטים שנבחרו כבר במחיר ' . money($price) . ' בקומקס — אין מה לשנות.');

seriesSave($shop, $data);
seriesWritePriceFixes($shop, $data);

$dir = seriesDir($shop) . '/PriceChanges';
if (!is_dir($dir)) mkdir($dir, 0777, true);
$file = date('ymd_His') . '_s' . preg_replace('/[^A-Za-z0-9]/', '', $sid) . '.json';
$title = '#' . $series['id'] . ' · ' . ($series['brand'] ?: 'ללא יצרן') . ' · ' . $series['line'] . ' · ' . $series['sizeText'];
file_put_contents("$dir/$file", json_encode(['shop' => $shop, 'created' => $now, 'series' => ['id' => (string) $series['id'], 'title' => $title],
    'newPrice' => $price, 'barcode' => $barcode, 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
header('Location: price_series.php?shop=' . urlencode($shop) . '&file=' . urlencode($file));
