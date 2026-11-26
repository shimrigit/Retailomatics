<?php
// השוואת מחירים ממוקדת — "חשב": reads the sales file and the price list, downloads the branch's prices
// (only that branch, now), compares, writes the report and shows its summary. Progress is streamed.
require_once __DIR__ . '/lib.php';
set_time_limit(900);
ini_set('memory_limit', '1G');

header('Content-Type: text/html; charset=utf-8');
header('X-Accel-Buffering: no');
while (ob_get_level() > 0) ob_end_flush();
ob_implicit_flush(true);
function pc_flush() { echo str_pad('', 512, ' '); flush(); }
function pc_step(string $text, string $cls = 'done') { echo '<p class="' . $cls . '">' . pc_h($text) . "</p>\n"; pc_flush(); }
function pc_fail(string $text)
{
    echo '</div><div class="err">' . pc_h($text) . '</div><div class="actions"><a class="btn" href="index.php">חזרה</a></div></div></body></html>';
    exit;
}
?>
<!DOCTYPE html>
<html lang="he" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>השוואת מחירים ממוקדת</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<div class="wrap">
<h1>השוואת מחירים ממוקדת</h1>
<div class="card steps">
<?php
pc_flush();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') pc_fail('אין נתונים — התחל מדף הפתיחה.');

$shop = basename((string) ($_POST['shop'] ?? ''));
$shopLabel = trim((string) ($_POST['shopLabel'] ?? '')) ?: (pc_shop_labels()[$shop] ?? $shop);
$shopLabel = str_replace(['"', "'"], '', $shopLabel);
$top = max(1, min(5000, (int) ($_POST['top'] ?? 300)));
$chainKey = (string) ($_POST['chain'] ?? '');
$storeId = (string) ($_POST['store'] ?? '');
$up = $_FILES['sales'] ?? null;

if (!in_array($shop, pc_shops(), true)) pc_fail('בחר חנות מהרשימה.');
$chainCfg = array_values(array_filter(pc_chains_config(), fn($c) => $c['key'] === $chainKey))[0] ?? null;
if (!$chainCfg) pc_fail('בחר רשת מהרשימה.');
$storeRow = array_values(array_filter(pc_stores($chainKey), fn($s) => (string) $s['id'] === $storeId))[0] ?? null;
if (!$storeRow) pc_fail('בחר סניף מהרשימה.');
if (!$up || $up['error'] !== UPLOAD_ERR_OK) pc_fail('קובץ המכירות לא הועלה' . ($up && $up['error'] === UPLOAD_ERR_INI_SIZE ? ' (גדול מדי)' : '') . '.');
$ext = strtolower(pathinfo($up['name'], PATHINFO_EXTENSION));
if (!in_array($ext, ['xlsx', 'xls'], true)) pc_fail('קובץ המכירות צריך להיות xlsx או xls.');

// The run's folder: the uploaded file and the report
$runId = date('ymd_His') . '_' . substr(md5(uniqid('', true)), 0, 4);
$runDir = PC_OUT_DIR . '/' . $runId;
mkdir($runDir, 0777, true);
$salesPath = "$runDir/sales.$ext";
move_uploaded_file($up['tmp_name'], $salesPath);
$chainName = $chainCfg['name'];
$chainShort = trim(preg_replace('/\s*\(.*\)$/u', '', $chainName));   // "דור אלון (AM:PM, אלונית)" → "דור אלון"
$storeName = $storeRow['name'];

// 1. the sales
$sales = pc_read_sales($salesPath);
if (is_string($sales)) pc_fail($sales);
pc_step('✔ קובץ המכירות: ' . count($sales) . ' פריטים (' . $up['name'] . ')');

// 2. the shop's price list
$pl = pc_price_list($shop);
pc_step($pl ? "✔ מחירון $shop: {$pl['name']} (" . count($pl['prices']) . ' מחירים)' : "⚠ לחנות $shop אין מחירון — ההשוואה תהיה מול המחיר הממוצע בקובץ המכירות", $pl ? 'done' : 'bad');

// 3. the branch's prices — downloaded now, only this branch
pc_step("מוריד את מחירי $chainShort $storeName מאתר שקיפות המחירים…", '');
$store = pc_store_prices($chainKey, $storeId);
if (is_string($store)) pc_fail($store);
pc_step("✔ מחירי $chainShort $storeName: " . count($store['items']) . " מוצרים (קובץ {$store['file']}, הורד {$store['fetched']})");

// 4. compare + the report
$period = pc_period($up['name']);
$p = ['shop' => $shop, 'shopLabel' => $shopLabel, 'chainName' => $chainShort, 'storeName' => $storeName, 'top' => $top,
    'sales' => $sales, 'pl' => $pl, 'store' => $store, 'period' => $period];
$res = pc_compare($p);
if (!$res['rows']) pc_fail('אין מוצרים להשוואה בקובץ המכירות.');
$fileName = preg_replace('/[\\\\\/:*?"<>|]+/u', '', "השוואת מחירים $shopLabel מול $chainShort $storeName" . ($period ? " $period" : '')) . '.xlsx';
try {
    pc_write_report($p, $res, "$runDir/$fileName");
} catch (Throwable $e) {
    pc_fail('כתיבת הדוח נכשלה: ' . $e->getMessage());
}
pc_step('✔ הדוח נשמר: ' . $fileName);
@unlink($salesPath);
echo '</div>';

$fmt = function ($v, string $f) {
    if ($v === null || $v === '') return '—';
    if ($f === '%') return ($v > 0 ? '+' : '') . number_format($v * 100, 1) . '%';
    if ($f === '₪') return '₪' . number_format($v, 2);
    return number_format($v);
};
$subRows = [12, 13];   // the "  מתוכם" lines
$keyRows = [3, 4, 7, 8, 9];
$lossRow = 10;
// a % in words: who is dearer
$words = fn($v) => $v === null ? '' : (round($v, 3) > 0 ? "$shopLabel יקר ב-" . number_format($v * 100, 1) . '%' : (round($v, 3) < 0 ? "$shopLabel זול ב-" . number_format(-$v * 100, 1) . '%' : 'אותו מחיר'));
?>
<div class="card">
    <h2 style="margin:0 0 6px;color:#1F4E78">סיכום — <?= pc_h("$shopLabel מול $chainShort $storeName") ?><?= $period ? ' · ' . pc_h($period) : '' ?></h2>
    <div class="meta"><?= pc_h(count($res['rows'])) ?> המוצרים המובילים לפי מכירה נטו, <b>ללא פירות, ירקות ובשר</b> · <?= pc_h(count($res['loss'])) ?> מוצרים ש<?= pc_h($shopLabel) ?> מוכר בזול מ<?= pc_h($chainShort) ?> (גיליון "הפסד פדיון")</div>
    <table class="sum">
        <?php foreach ($res['summary'] as $i => [$label, $value, $f]): ?>
        <tr class="<?= in_array($i, $subRows, true) ? 'sub' : '' ?><?= in_array($i, $keyRows, true) ? ' key' : '' ?><?= $i === $lossRow ? ' loss' : '' ?>">
            <td><?= pc_h(trim($label)) ?></td><td class="v"><?= pc_h($fmt($value, $f)) ?></td><td class="w"><?= $f === '%' ? pc_h($words($value)) : '' ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <div class="notes">
        מחירי <?= pc_h($chainShort) ?> הם מחיר מדף רגיל, ללא מבצעים/מועדון. ההתאמה לפי ברקוד — מוצרים עם קוד פנימי לא נמצאים.
        <?php if ($res['excluded']): ?>הוחרגו <?= (int) $res['excluded'] ?> פריטים (קצביה, פירות וירקות, קודים כלליים).<?php endif; ?>
        <br>הפסד פדיון חודשי: במוצרים ש<?= pc_h($shopLabel) ?> מוכר בזול מ<?= pc_h($chainShort) ?> — (מחיר <?= pc_h($chainShort) ?> − מחיר <?= pc_h($shopLabel) ?>) × הכמות שנמכרה בקובץ המכירות: כמה היה נכנס אילו המחיר היה כמו ב<?= pc_h($chainShort) ?>.
    </div>
    <div class="actions">
        <a class="btn green" href="download.php?f=<?= rawurlencode($runId) ?>/<?= rawurlencode($fileName) ?>">⬇ הורד את הדוח</a>
        <a class="btn" href="index.php">השוואה חדשה</a>
    </div>
</div>
</div>
</body>
</html>
