<?php
// "שינוי מחיר סדרה": a barcode → its series (with the user's sub-series) and the prices in Comax →
// a new price for the whole series → אישור (price_series_save.php) → load into Comax through the
// Gateway (gateway.php → uploadSeriesPrices), which stops before the final V for the user.
ini_set('memory_limit', '1G');
require_once __DIR__ . '/common.php';

$shops = array_values(array_filter(seriesShops(), fn($s) => is_file(seriesDir($s) . '/series.json')));
$shop = (string) ($_GET['shop'] ?? ($shops[0] ?? ''));
if ($shop !== '' && !in_array($shop, $shops, true)) $shop = '';
$b = preg_replace('/\D/', '', (string) ($_GET['b'] ?? ''));
$file = (string) ($_GET['file'] ?? '');
$error = (string) ($_GET['error'] ?? '');

// ── the barcode's series ──
$series = null; $loose = null; $notFound = false; $data = null;
if ($shop !== '' && $b !== '' && $file === '') {
    $data = seriesLoad($shop);
    $applied = seriesApply($data);
    $norm = ltrim($b, '0');
    foreach ($applied['series'] as $s) {
        foreach ($s['items'] as $it) if (ltrim((string) $it['barcode'], '0') === $norm || ltrim((string) $it['code'], '0') === $norm) { $series = $s; break 2; }
    }
    if (!$series) {
        foreach ($applied['loose'] as $it) if (ltrim((string) $it['barcode'], '0') === $norm) { $loose = $it; break; }
        $notFound = !$loose;
    }
}

// ── a saved change ──
$change = null;
if ($shop !== '' && preg_match('/^[A-Za-z0-9_-]+\.json$/', $file) && is_file(seriesDir($shop) . "/PriceChanges/$file")) {
    $change = json_decode((string) file_get_contents(seriesDir($shop) . "/PriceChanges/$file"), true);
}
$recent = [];
if ($shop !== '') {
    $fs = glob(seriesDir($shop) . '/PriceChanges/*.json') ?: [];
    rsort($fs);
    foreach (array_slice($fs, 0, 40) as $f) $recent[basename($f)] = json_decode((string) file_get_contents($f), true);
}

seriesPageHead('שינוי מחיר סדרה');
?>
<style>
    .search { display: flex; gap: 14px; align-items: flex-end; flex-wrap: wrap; }
    .search label { display: block; font-size: 16px; color: #555; margin-bottom: 5px; }
    .search select, .search input, .price input { font-size: 20px; padding: 8px 12px; border: 1px solid #bbb; border-radius: 7px; }
    .search input { width: 240px; direction: ltr; text-align: right; }
    .card-head { padding: 14px 20px; font-size: 21px; background: #f7fafc; border-bottom: 1px solid #e3e9ef; display: flex; gap: 20px; flex-wrap: wrap; align-items: baseline; }
    .card { background: #fff; border-radius: 10px; box-shadow: 0 1px 6px rgba(0,0,0,.1); margin-bottom: 22px; overflow: hidden; }
    .card table { box-shadow: none; border-radius: 0; }
    .card th { background: #eef3f8; color: #444; font-size: 17px; }
    .price { padding: 16px 20px; display: flex; gap: 16px; align-items: center; flex-wrap: wrap; border-top: 1px solid #e3e9ef; }
    .price input { width: 130px; direction: ltr; }
    tr.me td { background: #fffbe6; }
    td.new { font-weight: bold; } td.new.up { color: #c0392b; } td.new.down { color: #2a7d2a; } td.same { color: #999; }
    .checks div { padding: 6px 0; font-size: 18px; }
    .log { background: #111827; color: #e5e7eb; border-radius: 8px; padding: 12px 16px; font-family: Consolas, monospace; font-size: 15px; white-space: pre-wrap; max-height: 360px; overflow: auto; direction: rtl; }
    .pill { display: inline-block; padding: 2px 10px; border-radius: 12px; font-size: 15px; }
    .pill.done { background: #e3f4e3; color: #2a7d2a; } .pill.wait { background: #fff4d6; color: #8a6100; }
</style>
<h2>שינוי מחיר סדרה</h2>
<p class="sub">ברקוד ← הסדרה שלו והמחירים בקומקס ← בחירת הפריטים ומחיר חדש ← טעינה לקומקס דרך ה-Gateway (עוצר לפני ה-V הסופי שלך). <a href="index.php">סדרות מוצרים</a></p>
<?php if ($error): ?><div class="err">⚠ <?= h($error) ?></div><?php endif; ?>
<?php if (!empty($_GET['cancelled'])): ?><div class="box ok">✔ שינוי המחיר בוטל: <?= h($_GET['cancelled']) ?></div><?php endif; ?>

<?php if (!$shops): ?>
    <div class="err">לאף חנות אין חלוקה לסדרות — חלק לסדרות במסך <a href="index.php">סדרות מוצרים</a>.</div>
<?php else: ?>
<form class="box search" method="get">
    <div><label>חנות</label>
        <select name="shop" onchange="this.form.b.value='';this.form.submit()">
            <?php foreach ($shops as $s): ?><option value="<?= h($s) ?>" <?= $s === $shop ? 'selected' : '' ?>><?= h(seriesShopLabel($s)) ?></option><?php endforeach; ?>
        </select></div>
    <div><label>ברקוד</label><input name="b" value="<?= h($b) ?>" autofocus inputmode="numeric" placeholder="סרוק או הקלד"></div>
    <button class="btn">חפש סדרה</button>
</form>
<?php endif; ?>

<?php if ($notFound): ?>
    <div class="err">הברקוד <?= h($b) ?> לא נמצא ברשימת המוצרים של <?= h(seriesShopLabel($shop)) ?> (הורדה מקומקס: <?= h($data['meta']['source'] ?? '') ?>).</div>
<?php elseif ($loose): ?>
    <div class="err">"<?= h($loose['name']) ?>" (<?= h($loose['barcode']) ?>, ₪<?= money($loose['price']) ?>) לא שייך לסדרה<?= !empty($loose['why']) ? ' — ' . h($loose['why']) : '' ?>.
        אפשר לשייך אותו לסדרה במסך <a href="view.php?shop=<?= urlencode($shop) ?>">הסדרות</a>.</div>
<?php elseif ($series):
    $dec = $data['decisions'] ?? []; ?>
<form class="card" method="post" action="price_series_save.php" id="pf">
    <input type="hidden" name="shop" value="<?= h($shop) ?>">
    <input type="hidden" name="series" value="<?= h($series['id']) ?>">
    <input type="hidden" name="barcode" value="<?= h($b) ?>">
    <div class="card-head">
        <span><b>#<?= h($series['id']) ?> · <?= h($series['brand'] ?: 'ללא יצרן') ?> · <?= h($series['line']) ?> · <?= h($series['sizeText']) ?></b></span>
        <span><?= count($series['items']) ?> פריטים</span>
        <span>מחיר הסדרה: <b>₪<?= money($series['price']) ?></b><?= $series['conflict'] ? ' <span class="warn">(יש בה כמה מחירים: ' . h(implode(' / ', array_keys($series['prices']))) . ')</span>' : '' ?></span>
    </div>
    <table>
        <tr><th style="width:1%;white-space:nowrap"><button type="button" class="btn light" id="all" style="padding:4px 12px;font-size:15px">נקה הכל</button></th><th>שם פריט</th><th>ברקוד</th><th>מחיר בקומקס</th><th>תיקון ממתין</th><th>מחיר חדש</th></tr>
        <?php foreach ($series['items'] as $it): $fx = $dec[$it['barcode']]['fixPrice'] ?? null; ?>
        <tr class="<?= ltrim((string) $it['barcode'], '0') === ltrim($b, '0') ? 'me' : '' ?>" data-price="<?= h($it['price']) ?>">
            <td style="text-align:center"><input type="checkbox" name="sel[]" value="<?= h($it['barcode']) ?>" checked style="width:20px;height:20px"></td>
            <td><?= h($it['name']) ?></td>
            <td style="direction:ltr;text-align:right"><?= h($it['barcode']) ?></td>
            <td>₪<?= money($it['price']) ?></td>
            <td><?= $fx !== null ? '₪' . money($fx) : '<span class="muted">—</span>' ?></td>
            <td class="new muted">—</td>
        </tr>
        <?php endforeach; ?>
    </table>
    <div class="price">
        <label style="font-size:19px"><b>מחיר חדש לפריטים שנבחרו ₪</b> <input name="price" id="np" inputmode="decimal" required></label>
        <span id="cnt" class="muted"></span>
        <button class="btn green" id="ok" disabled>אשר שינוי מחיר</button>
    </div>
</form>
<script>
const np = document.getElementById('np'), ok = document.getElementById('ok'), cnt = document.getElementById('cnt');
const boxes = [...document.querySelectorAll('#pf input[name="sel[]"]')], allBtn = document.getElementById('all');
function refresh() {
    const v = parseFloat(np.value.replace(',', '.'));
    let n = 0;
    const picked = boxes.filter(x => x.checked).length;
    allBtn.textContent = picked === boxes.length ? 'נקה הכל' : 'בחר את כולם';
    document.querySelectorAll('#pf tr[data-price]').forEach(tr => {
        const td = tr.querySelector('td.new'), cur = parseFloat(tr.dataset.price);
        tr.style.opacity = tr.querySelector('input[type=checkbox]').checked ? '' : '.45';
        if (!tr.querySelector('input[type=checkbox]').checked) { td.className = 'new muted'; td.textContent = 'לא נבחר'; return; }
        if (!(v > 0)) { td.className = 'new muted'; td.textContent = '—'; return; }
        if (Math.abs(cur - v) < 0.005) { td.className = 'new same'; td.textContent = 'ללא שינוי'; return; }
        n++;
        td.className = 'new ' + (v > cur ? 'up' : 'down');
        td.textContent = '₪' + v.toFixed(2) + (v > cur ? ' ▲' : ' ▼');
    });
    ok.disabled = !(v > 0) || n === 0;
    cnt.textContent = !picked ? 'לא נבחרו פריטים' : v > 0 ? (n ? `${n} פריטים ישתנו בקומקס (נבחרו ${picked} מתוך ${boxes.length})` : 'כל הפריטים שנבחרו כבר במחיר הזה') : `נבחרו ${picked} מתוך ${boxes.length}`;
}
np.addEventListener('input', refresh);
boxes.forEach(x => x.addEventListener('change', refresh));
allBtn.addEventListener('click', () => { const on = boxes.some(x => !x.checked); boxes.forEach(x => { x.checked = on; }); refresh(); });
refresh();
document.getElementById('pf').addEventListener('submit', () => setTimeout(() => { ok.disabled = true; ok.textContent = 'שומר…'; }, 0));
</script>
<?php endif; ?>

<?php if ($change): ?>
<div class="card">
    <div class="card-head">
        <span><b><?= h($change['series']['title'] ?? '') ?></b></span>
        <span>מחיר חדש: <b>₪<?= money($change['newPrice']) ?></b> · <?= count($change['rows']) ?> פריטים</span>
        <span class="muted" style="font-size:16px">נשמר <?= h($change['created']) ?></span>
    </div>
    <table>
        <tr><th>שם פריט</th><th>ברקוד</th><th>מחיר בקומקס</th><th>מחיר חדש</th></tr>
        <?php foreach ($change['rows'] as $r): ?>
        <tr><td><?= h($r['name']) ?></td><td style="direction:ltr;text-align:right"><?= h($r['barcode']) ?></td><td>₪<?= money($r['oldPrice']) ?></td><td class="new <?= $r['newPrice'] > $r['oldPrice'] ? 'up' : 'down' ?>">₪<?= money($r['newPrice']) ?></td></tr>
        <?php endforeach; ?>
    </table>
</div>

<div class="box">
    <h3 style="margin:0 0 10px">טעינה לקומקס דרך ה-Gateway</h3>
    <?php if (!empty($change['loaded'])): ?>
        <p class="ok">✔ נטען לקומקס ב-<?= h($change['loaded']['at']) ?> (עבודה <?= h($change['loaded']['job']) ?>) — ה-Gateway עצר לפני ה-V הסופי; אם אישרת בקומקס, המחיר עודכן.</p>
    <?php else: ?>
        <div class="checks" id="checks"><div class="muted">בודק את ה-Gateway…</div></div>
        <div style="margin-top:14px;display:flex;gap:12px">
            <button class="btn green" id="run" disabled>טען לקומקס</button>
            <button class="btn light" id="recheck" type="button">בדוק שוב</button>
            <form method="post" action="price_series_cancel.php" style="margin-right:auto" onsubmit="return confirm('לבטל את שינוי המחיר? התיקונים הממתינים שלו יוסרו מהסדרה והקובץ יימחק.')">
                <input type="hidden" name="shop" value="<?= h($shop) ?>"><input type="hidden" name="file" value="<?= h($file) ?>">
                <button class="btn light" id="cancel" style="color:#c0392b;border-color:#c0392b">✘ בטל שינוי מחיר</button>
            </form>
        </div>
        <div id="job" style="margin-top:16px;display:none"><div id="jobState" style="font-size:19px;margin-bottom:8px"></div><div class="log" id="log"></div></div>
    <?php endif; ?>
</div>
<?php if (empty($change['loaded'])): ?>
<script>
const SHOP = <?= json_encode($shop) ?>, FILE = <?= json_encode($file) ?>;
const runBtn = document.getElementById('run'), checksEl = document.getElementById('checks');
const icon = ok => ok === true ? '<span class="ok">✔</span>' : ok === false ? '<span class="warn">✘</span>' : '<span class="muted">…</span>';
const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
async function check() {
    runBtn.disabled = true;
    checksEl.innerHTML = '<div class="muted">בודק את ה-Gateway…</div>';
    try {
        const r = await (await fetch('gateway.php?op=status&shop=' + encodeURIComponent(SHOP))).json();
        checksEl.innerHTML = r.checks.map(c => `<div>${icon(c.ok)} ${esc(c.text)}</div>`).join('')
            + (r.ready ? '<div class="ok">הכל מוכן — אפשר לטעון.</div>' : '<div class="warn">תקן את מה שמסומן ב-✘ ולחץ "בדוק שוב".</div>');
        runBtn.disabled = !r.ready;
    } catch (e) {
        checksEl.innerHTML = '<div class="warn">✘ הבדיקה נכשלה: ' + esc(e.message) + '</div>';
    }
}
document.getElementById('recheck').addEventListener('click', check);
runBtn.addEventListener('click', async () => {
    runBtn.disabled = true;
    document.getElementById('recheck').disabled = true;
    document.getElementById('cancel').disabled = true;   // once sent, the Gateway may already be in Comax
    const body = new URLSearchParams({ op: 'run', shop: SHOP, file: FILE });
    const res = await fetch('gateway.php', { method: 'POST', body });
    const r = await res.json();
    if (!res.ok) {
        alert(r.error || 'השליחה ל-Gateway נכשלה');
        document.getElementById('recheck').disabled = false;
        return check();
    }
    document.getElementById('job').style.display = '';
    poll(r.job.id);
});
async function poll(id) {
    const st = document.getElementById('jobState'), log = document.getElementById('log');
    const j = await (await fetch('gateway.php?op=job&id=' + encodeURIComponent(id))).json();
    log.textContent = (j.log || []).map(l => new Date(l.t).toLocaleTimeString('he-IL') + '  ' + l.msg).join('\n');
    log.scrollTop = log.scrollHeight;
    const states = { queued: '<span class="pill wait">ממתין בתור</span>', running: '<span class="pill wait">רץ בקומקס…</span>',
        done: '<span class="pill done">✔ המסך בקומקס מוכן</span> — בדוק בקומקס ואשר בעצמך ב-V.',
        failed: '<span class="warn">✘ נכשל:</span> ' + esc(j.error || ''), interrupted: '<span class="warn">✘ נקטע</span>' };
    st.innerHTML = states[j.status] || esc(j.status || j.error || '');
    if (j.status === 'queued' || j.status === 'running') setTimeout(() => poll(id), 2000);
    else if (j.status !== 'done') { document.getElementById('recheck').disabled = false; check(); }
}
check();
</script>
<?php endif; ?>
<?php endif; ?>

<?php if ($recent && !$change): $nLoaded = count(array_filter($recent, fn($c) => !empty($c['loaded']))); ?>
<div class="box">
    <h3 style="margin:0 0 10px">שינויי מחיר סדרה — <?= h(seriesShopLabel($shop)) ?></h3>
    <?php if (!empty($_GET['removed'])): ?><div class="ok" style="margin-bottom:8px">✔ הוסרו מהתיעוד: <?= (int) $_GET['removed'] ?></div><?php endif; ?>
    <?php if ($nLoaded): ?><div class="muted" style="font-size:16px;margin-bottom:6px">סמן שינויים שנטענו כדי להסיר אותם מהתיעוד (לא מופיעים יותר במסך). שינוי שטרם נטען — "בטל".</div><?php endif; ?>
    <?php foreach ($recent as $f => $c): ?>
        <div style="padding:5px 0;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <?php if (!empty($c['loaded'])): ?><input type="checkbox" form="rmf" name="files[]" value="<?= h($f) ?>" class="rm" style="width:19px;height:19px"><?php else: ?><span style="width:19px"></span><?php endif; ?>
            <a href="?shop=<?= urlencode($shop) ?>&file=<?= urlencode($f) ?>"><?= h($c['created'] ?? $f) ?> · <?= h($c['series']['title'] ?? '') ?> → ₪<?= money($c['newPrice'] ?? 0) ?></a>
            <?php if (!empty($c['loaded'])): ?><span class="pill done">נטען <?= h($c['loaded']['at']) ?></span>
            <?php else: ?><span class="pill wait">טרם נטען</span>
                <form method="post" action="price_series_cancel.php" style="display:inline" onsubmit="return confirm('לבטל את שינוי המחיר? התיקונים הממתינים שלו יוסרו מהסדרה והקובץ יימחק.')">
                    <input type="hidden" name="shop" value="<?= h($shop) ?>"><input type="hidden" name="file" value="<?= h($f) ?>">
                    <button class="btn light" style="padding:2px 12px;font-size:15px;color:#c0392b;border-color:#c0392b">בטל</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($nLoaded): ?>
    <form id="rmf" method="post" action="price_series_remove.php" style="margin-top:12px;display:flex;gap:12px;align-items:center" onsubmit="return document.querySelectorAll('.rm:checked').length > 0 &amp;&amp; confirm('להסיר את השינויים המסומנים מהתיעוד?')">
        <input type="hidden" name="shop" value="<?= h($shop) ?>">
        <button type="button" class="btn light" style="padding:6px 14px;font-size:16px" onclick="const b=[...document.querySelectorAll('.rm')], on=b.some(x=>!x.checked); b.forEach(x=>x.checked=on)">בחר את כל שנטענו</button>
        <button class="btn light" style="padding:6px 14px;font-size:16px;color:#c0392b;border-color:#c0392b">הסר את המסומנים מהתיעוד</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>
</body>
</html>
