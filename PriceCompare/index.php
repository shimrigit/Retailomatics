<?php
// השוואת מחירים ממוקדת — the opening page: shop, sales file, how many top products, chain, branch → "חשב" (run.php).
require_once __DIR__ . '/lib.php';
$shops = pc_shops();
$labels = pc_shop_labels();
try {
    $chains = pc_chains();
    $dbErr = '';
} catch (Throwable $e) {
    $chains = [];
    $dbErr = 'מאגר המחירים (CPD) לא נפתח: ' . $e->getMessage();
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
<p class="sub">המוצרים המובילים של החנות מול סניף אחד של רשת — לפי מחירי שקיפות המחירים של הסניף, שמורדים ברגע החישוב.</p>

<?php if ($dbErr): ?><div class="err"><?= pc_h($dbErr) ?></div><?php endif; ?>

<form class="card" action="run.php" method="post" enctype="multipart/form-data" id="f">
    <div class="row">
        <div>
            <label for="shop">חנות</label>
            <select name="shop" id="shop" required>
                <option value="">בחר חנות…</option>
                <?php foreach ($shops as $s): ?><option value="<?= pc_h($s) ?>" data-label="<?= pc_h($labels[$s] ?? $s) ?>"><?= pc_h(($labels[$s] ?? $s) !== $s ? "{$labels[$s]} ($s)" : $s) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="shopLabel">שם החנות בדוח</label>
            <input type="text" name="shopLabel" id="shopLabel">
            <div class="hint">כך תיקרא החנות בכותרות ובסיכום — מתמלא מהשם בעברית (ShopHebrewName ב-shops_V2.json), אפשר לשנות</div>
        </div>
    </div>

    <label for="sales">קובץ מכירות</label>
    <input type="file" name="sales" id="sales" accept=".xlsx,.xls" required>
    <div class="hint">דוח המכירות מקומקס (xlsx / xls) — עמודות מחלקה, פריט, שם פריט, כמות, מכירה נטו</div>

    <label for="top">כמות המוצרים המובילים לבדיקה</label>
    <input type="number" name="top" id="top" value="300" min="10" max="5000" step="10" required>
    <div class="hint">לפי מכירה נטו בקובץ (בלי קצביה, פירות וירקות וקודים כלליים)</div>

    <div class="row">
        <div>
            <label for="chain">רשת</label>
            <select name="chain" id="chain" required>
                <option value="">בחר רשת…</option>
                <?php foreach ($chains as $c): ?><option value="<?= pc_h($c['key']) ?>"><?= pc_h($c['name']) ?> (<?= $c['stores'] ?> סניפים)</option><?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="store">סניף</label>
            <select name="store" id="store" required disabled><option value="">בחר קודם רשת</option></select>
            <input type="hidden" name="storeName" id="storeName">
        </div>
    </div>

    <div class="actions"><button type="submit" id="go">חשב</button></div>
</form>
</div>
<script>
const chain = document.getElementById('chain'), store = document.getElementById('store');
document.getElementById('shop').addEventListener('change', e => {
    const o = e.target.selectedOptions[0];
    document.getElementById('shopLabel').value = o && o.value ? (o.dataset.label || o.value) : '';
});
chain.addEventListener('change', async () => {
    store.innerHTML = '<option value="">טוען סניפים…</option>';
    store.disabled = true;
    if (!chain.value) { store.innerHTML = '<option value="">בחר קודם רשת</option>'; return; }
    try {
        const list = await (await fetch('api.php?chain=' + encodeURIComponent(chain.value))).json();
        store.innerHTML = '<option value="">בחר סניף…</option>' + list.map(s => {
            const label = (s.city && s.city !== 'לא ידוע' && !s.name.includes(s.city.split(/[\s-]/)[0]) ? s.city + ' — ' : '') + s.name;
            return `<option value="${s.id}" data-name="${s.name.replace(/"/g, '&quot;')}">${label.replace(/</g, '&lt;')}</option>`;
        }).join('');
        store.disabled = false;
    } catch (e) {
        store.innerHTML = '<option value="">טעינת הסניפים נכשלה</option>';
    }
});
store.addEventListener('change', () => {
    const o = store.selectedOptions[0];
    document.getElementById('storeName').value = o ? (o.dataset.name || '') : '';
});
document.getElementById('f').addEventListener('submit', () => {
    const b = document.getElementById('go');
    setTimeout(() => { b.disabled = true; b.textContent = 'מחשב…'; }, 0);
});
</script>
</body>
</html>
