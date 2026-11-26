<?php
// "שינוי מחיר סדרה" — הסר מהתיעוד: loaded changes the user ticked leave the list. Their files move to
// Series\PriceChanges\Removed\ (kept, not shown). Only loaded ones — a change not yet loaded is cancelled ("בטל").
require_once __DIR__ . '/common.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: price_series.php'); exit; }
$shop = seriesRequestShop();
$dir = seriesDir($shop) . '/PriceChanges';
$n = 0;
foreach ((array) ($_POST['files'] ?? []) as $file) {
    $file = (string) $file;
    if (!preg_match('/^[A-Za-z0-9_-]+\.json$/', $file) || !is_file("$dir/$file")) continue;
    $c = json_decode((string) file_get_contents("$dir/$file"), true);
    if (empty($c['loaded'])) continue;
    if (!is_dir("$dir/Removed")) mkdir("$dir/Removed", 0777, true);
    if (rename("$dir/$file", "$dir/Removed/$file")) $n++;
}
header('Location: price_series.php?shop=' . urlencode($shop) . '&removed=' . $n);
