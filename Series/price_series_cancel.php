<?php
// "שינוי מחיר סדרה" — בטל: a change not yet loaded into Comax is removed: its fixed prices are taken
// back out of series.json (only where the fix is still this change's — same price, same time) and
// price_fixes.json is rewritten; the PriceChanges file is deleted. A loaded change is refused.
ini_set('memory_limit', '1G');
require_once __DIR__ . '/common.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: price_series.php'); exit; }
$shop = seriesRequestShop();
$file = (string) ($_POST['file'] ?? '');
$path = seriesDir($shop) . '/PriceChanges/' . $file;
$back = fn(string $q) => header('Location: price_series.php?shop=' . urlencode($shop) . $q);
if (!preg_match('/^[A-Za-z0-9_-]+\.json$/', $file) || !is_file($path)) { $back('&error=' . urlencode('שינוי המחיר לא נמצא')); exit; }
$change = json_decode((string) file_get_contents($path), true) ?: [];
if (!empty($change['loaded'])) { $back('&file=' . urlencode($file) . '&error=' . urlencode('השינוי כבר נטען לקומקס (' . $change['loaded']['at'] . ') — אי אפשר לבטל אותו מכאן')); exit; }

$data = seriesLoad($shop);
$undone = 0;
if ($data) {
    foreach ($change['rows'] ?? [] as $r) {
        $bc = $r['barcode'];
        $d = $data['decisions'][$bc] ?? null;
        if (!$d || !isset($d['fixPrice']) || abs($d['fixPrice'] - $r['newPrice']) > 0.001 || ($d['fixAt'] ?? '') !== ($change['created'] ?? '')) continue;
        unset($d['fixPrice'], $d['fixAt']);
        if (($d['assign'] ?? '') === '' && !isset($d['rename'])) unset($data['decisions'][$bc]);
        else $data['decisions'][$bc] = $d;
        $undone++;
    }
    seriesSave($shop, $data);
    seriesWritePriceFixes($shop, $data);
}
unlink($path);
$back('&cancelled=' . urlencode(($change['series']['title'] ?? $file) . ' → ₪' . money($change['newPrice'] ?? 0) . " ($undone פריטים)"));
