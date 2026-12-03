<?php
// links.php — "קישור מחירונים": the purchasing manager decides which items of different suppliers are the same
// product (lib/PriceLinks.php). Suggestions by name (approve / reject), the linked groups (cheapest marked), a
// manual link by search. The links feed "יש זול יותר" and duplicating an order (approval, next stage).
// Who: a purchasing manager; on this computer also a BOU (to show it).
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/UserProfiles.php';
require_once __DIR__ . '/lib/PriceLinks.php';
$gen = poagent_require_generator();
$isMobile = !empty($_SESSION['poagent_mobile']);
if (!poagent_is_purchasing_manager($gen) && !(!$isMobile && poagent_is_bou($gen))) {
    header('Location: main_menu.php');
    exit;
}
ini_set('memory_limit', '1G');

$tab = in_array($_GET['tab'] ?? '', ['suggest', 'groups', 'same', 'rejected', 'manual'], true) ? $_GET['tab'] : 'suggest';
$msg = $err = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        $a = (string) ($_POST['a'] ?? ''); $b = (string) ($_POST['b'] ?? '');
        switch ($_POST['action'] ?? '') {
            case 'link':   poagent_links_link($a, $b, $gen); $msg = 'קושר'; break;
            case 'reject': poagent_links_reject($a, $b, $gen); $msg = 'סומן "לא אותו מוצר" — לא יוצע שוב'; break;
            case 'unlink': poagent_links_unlink($a); $msg = 'הפריט הוצא מהקבוצה'; break;
            case 'unreject': poagent_links_unreject((string) ($_POST['pair'] ?? '')); $msg = 'הוחזר להצעות'; break;
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    if (!$err) { header('Location: links.php?tab=' . urlencode($_POST['tab'] ?? $tab) . '&msg=' . urlencode($msg) . (in_array($_POST['sort'] ?? '', ['new', 'gap_asc', 'gap_desc'], true) ? '&sort=' . $_POST['sort'] : '') . (isset($_POST['q']) ? '&q=' . urlencode($_POST['q']) . '&q2=' . urlencode($_POST['q2'] ?? '') : '')); exit; }
}
$msg = $msg ?? ($_GET['msg'] ?? null);

$items = poagent_links_items();
$d = poagent_links_load();
$sugg = poagent_links_suggestions(5000);
$delta = poagent_links_delta();
$added = array_flip($delta['added'] ?? []);
$isNew = fn(array $s) => isset($added[$s['a']]) || isset($added[$s['b']]);   // a suggestion with an item new in the last update
$newCount = count(array_filter($sugg, $isNew));
$sort = in_array($_GET['sort'] ?? '', ['new', 'gap_asc', 'gap_desc'], true) ? $_GET['sort'] : 'likely';
if ($sort === 'new') {   // the new first, each part keeping the likeliest-first order
    $sugg = array_merge(array_values(array_filter($sugg, $isNew)), array_values(array_filter($sugg, fn($s) => !$isNew($s))));
}
// the gap in % of the dearer price (as shown in the "הפרש" column); a pair with a ₪0 price has none and goes last
$gapPct = function (array $s) use ($items): ?float {
    $pa = $items[$s['a']]['agorot']; $pb = $items[$s['b']]['agorot'];
    return ($pa > 0 && $pb > 0) ? abs($pa - $pb) / max($pa, $pb) * 100 : null;
};
if ($sort === 'gap_asc' || $sort === 'gap_desc') {
    $dir = $sort === 'gap_asc' ? 1 : -1;
    usort($sugg, function ($x, $y) use ($gapPct, $dir) {
        $gx = $gapPct($x); $gy = $gapPct($y);
        if ($gx === null || $gy === null) return ($gx === null) <=> ($gy === null);
        return $dir * ($gx <=> $gy);
    });
}
$suppliers = count(array_unique(array_column($items, 'supplier')));
$same = poagent_links_same_sku();
// items with a cheaper alternative (same מק"ט elsewhere or linked)
$cheaper = 0; $saving = 0;
foreach ($d['groups'] as $g) {
    $prices = array_map(fn($k) => $items[$k]['agorot'] ?? 0, $g['items']);
    $pos = array_filter($prices, fn($p) => $p > 0);
    if (count($pos) < 2) continue;
    $min = min($pos);
    foreach ($pos as $p) if ($p > $min) { $cheaper++; }
}
foreach ($same as $list) {
    $pos = array_filter(array_column($list, 'agorot'), fn($p) => $p > 0);
    if (count($pos) < 2) continue;
    $min = min($pos);
    foreach ($pos as $p) if ($p > $min) $cheaper++;
}
$money = fn($ag) => $ag > 0 ? '₪' . number_format($ag / 100, 2) : '<span class="muted">מיטבי / 0</span>';
$itemCell = fn($it) => (isset($added[$it['key']]) ? '<span class="newbadge">חדש</span>' : '') . '<b>' . htmlspecialchars($it['name']) . '</b><div class="muted" style="font-size:13px">' . htmlspecialchars($it['supplier']) . ' · מק"ט ' . htmlspecialchars($it['sku']) . '</div>';

poagent_render_head('POAgent – קישור מחירונים', 1200);
?>
<style>
    .card { padding: 36px 32px; }
    .tabs { display: flex; gap: 8px; margin: 10px 0 18px; flex-wrap: wrap; }
    .tabs a { padding: 8px 16px; border-radius: 20px; background: #eef1f4; color: #333; text-decoration: none; font-size: 16px; }
    .tabs a.on { background: #2575a8; color: #fff; }
    .stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 14px; }
    .stat { background: #f6f9fc; border: 1px solid #e1e8ef; border-radius: 8px; padding: 10px 12px; }
    .stat b { display: block; font-size: 24px; color: #2575a8; }
    @media (max-width: 700px) { .stats { grid-template-columns: 1fr 1fr; } .card { padding: 20px 12px; } }
    table td, table th { vertical-align: middle; }
    .pair td { border-bottom: 2px solid #e1e8ef; }
    .bigdiff { color: #a94400; font-size: 13px; }
    .sortbar { margin: 0 0 12px; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; font-size: 15px; }
    .sortbar a { padding: 5px 12px; border-radius: 16px; background: #eef1f4; color: #333; text-decoration: none; font-size: 14px; }
    .sortbar a.on { background: #2575a8; color: #fff; }
    .newbadge { display: inline-block; background: #c0392b; color: #fff; font-size: 11px; font-weight: bold; padding: 1px 7px; border-radius: 9px; margin-left: 4px; vertical-align: middle; }
    tr.isnew td { background: #fff8e6; }
    .delta { background: #f6f9fc; border: 1px solid #dde6ee; border-radius: 8px; padding: 10px 14px; margin: 0 0 14px; }
    .delta summary { cursor: pointer; }
    .delta-cols { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; margin-top: 10px; font-size: 14px; max-height: 420px; overflow: auto; }
    .delta-cols h4 { margin: 4px 0 6px; }
    @media (max-width: 800px) { .delta-cols { grid-template-columns: 1fr; } }
    .save { color: #1e7e34; font-weight: bold; }
    .cheap { background: #e9f7ee; }
    .mini { display: inline-block; width: auto; margin: 2px; padding: 7px 12px; font-size: 14px; }
    .badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; background: #eef1f4; }
    .badge.exact { background: #d4edda; color: #155724; }
</style>
<h2>קישור מחירונים</h2>
<div class="poagent-nav"><a class="btn secondary" href="main_menu.php">← תפריט ראשי</a></div>
<p class="muted">בפריוריטי לכל פריט ספק אחד, לכן מוצר שנקנה משני ספקים הוא שני פריטים עם שני מק"טים. כאן מקשרים אותם — ואז בכל הזמנה רואים אם אותו מוצר זול יותר אצל ספק אחר. הקישור תמיד באישור מנהל הרכש: גודל או אריזה אחרים הם מוצר אחר.</p>
<?php if ($msg): ?><p style="background:#d4edda;color:#155724;padding:10px;border-radius:8px">✔ <?= htmlspecialchars($msg) ?></p><?php endif; ?>
<?php if ($err): ?><p style="background:#f8d7da;color:#721c24;padding:10px;border-radius:8px">✖ <?= htmlspecialchars($err) ?></p><?php endif; ?>

<div class="stats">
    <div class="stat"><b><?= number_format(count($items)) ?></b>פריטים · <?= $suppliers ?> ספקים</div>
    <div class="stat"><b><?= count($sugg) ?></b>הצעות לקישור</div>
    <div class="stat"><b><?= count($d['groups']) ?></b>מוצרים מקושרים</div>
    <div class="stat"><b><?= $cheaper ?></b>פריטים שיש להם חלופה זולה יותר</div>
</div>
<?php $fmtDate = fn($c) => $c ? date('d/m/Y H:i', strtotime($c)) : '?'; ?>
<?php if ($delta): ?>
<details class="delta">
    <summary><b>עדכון המחירונים האחרון</b> (<?= $fmtDate($delta['at']) ?>, לעומת <?= $fmtDate($delta['since']) ?>):
        <span class="save"><?= count($delta['added']) ?> פריטים חדשים</span> ·
        <span class="bigdiff" style="font-size:inherit"><?= count($delta['removed']) ?> הוסרו</span> ·
        <b><?= count($delta['price']) ?> שינויי מחיר</b>
        <?php if ($newCount): ?> · <a href="?tab=suggest&sort=new"><?= $newCount ?> הצעות קישור חדשות ←</a><?php endif; ?>
        <span class="muted" style="font-size:13px">(לחץ לפירוט)</span>
    </summary>
    <div class="delta-cols">
        <div><h4>חדשים (<?= count($delta['added']) ?>)</h4>
            <?php foreach (array_slice($delta['added'], 0, 300) as $k): $it = $items[$k] ?? null; if (!$it) continue; ?>
                <div><?= htmlspecialchars($it['name']) ?> <span class="muted">· <?= htmlspecialchars($it['supplier']) ?> · <?= $money($it['agorot']) ?></span></div>
            <?php endforeach; ?><?= count($delta['added']) > 300 ? '<div class="muted">ועוד ' . (count($delta['added']) - 300) . '…</div>' : '' ?></div>
        <div><h4>הוסרו (<?= count($delta['removed']) ?>)</h4>
            <?php foreach (array_slice($delta['removed'], 0, 300) as $r): ?>
                <div><?= htmlspecialchars($r['name']) ?> <span class="muted">· <?= htmlspecialchars(explode('|', $r['key'])[0]) ?></span></div>
            <?php endforeach; ?><?= count($delta['removed']) > 300 ? '<div class="muted">ועוד ' . (count($delta['removed']) - 300) . '…</div>' : '' ?></div>
        <div><h4>שינויי מחיר (<?= count($delta['price']) ?>)</h4>
            <?php $pr = $delta['price']; usort($pr, fn($a, $b) => abs($b['new'] - $b['old']) * max(1, $a['old']) <=> abs($a['new'] - $a['old']) * max(1, $b['old']));
            foreach (array_slice($pr, 0, 300) as $p): $it = $items[$p['key']] ?? null; if (!$it) continue; $up = $p['new'] > $p['old']; ?>
                <div><?= htmlspecialchars($it['name']) ?> <span class="muted">· <?= htmlspecialchars($it['supplier']) ?></span>
                    <?= $money($p['old']) ?> → <b style="color:<?= $up ? '#c0392b' : '#1e7e34' ?>"><?= $money($p['new']) ?> <?= $up ? '▲' : '▼' ?><?= $p['old'] > 0 ? ' ' . round(abs($p['new'] - $p['old']) / $p['old'] * 100) . '%' : '' ?></b></div>
            <?php endforeach; ?><?= count($pr) > 300 ? '<div class="muted">ועוד ' . (count($pr) - 300) . '…</div>' : '' ?></div>
    </div>
</details>
<?php else: ?>
<p class="muted" style="font-size:13px">עדכון מחירונים: בעדכון הבא של קובץ הפריטים מפריוריטי יוצג כאן מה השתנה (פריטים חדשים, שהוסרו ושינויי מחיר), וההצעות החדשות יסומנו "חדש".</p>
<?php endif; ?>
<div class="tabs">
    <a href="?tab=suggest" class="<?= $tab === 'suggest' ? 'on' : '' ?>">הצעות (<?= count($sugg) ?><?= $newCount ? ", <span style=\"color:#c0392b;font-weight:bold\">$newCount חדשות</span>" : '' ?>)</a>
    <a href="?tab=groups" class="<?= $tab === 'groups' ? 'on' : '' ?>">מקושרים (<?= count($d['groups']) ?>)</a>
    <a href="?tab=same" class="<?= $tab === 'same' ? 'on' : '' ?>">אותו מק"ט אצל כמה ספקים (<?= count($same) ?>)</a>
    <a href="?tab=rejected" class="<?= $tab === 'rejected' ? 'on' : '' ?>">נדחו (<?= count($d['rejected']) ?>)</a>
    <a href="?tab=manual" class="<?= $tab === 'manual' ? 'on' : '' ?>">קישור ידני</a>
</div>

<?php if ($tab === 'suggest'): ?>
    <div class="sortbar">מיון:
        <a href="?tab=suggest" class="<?= $sort === 'likely' ? 'on' : '' ?>">הסבירות ביותר קודם</a>
        <?php if ($newCount): ?><a href="?tab=suggest&sort=new" class="<?= $sort === 'new' ? 'on' : '' ?>">חדשות קודם (<?= $newCount ?>)</a><?php endif; ?>
        <a href="?tab=suggest&sort=gap_asc" class="<?= $sort === 'gap_asc' ? 'on' : '' ?>">פער באחוזים: מהקטן לגדול ↑</a>
        <a href="?tab=suggest&sort=gap_desc" class="<?= $sort === 'gap_desc' ? 'on' : '' ?>">פער באחוזים: מהגדול לקטן ↓</a>
        <span class="muted" style="font-size:13px">(הצעות עם מחיר ₪0 — בסוף)</span>
    </div>
    <?php if (!$sugg): ?><p class="muted">אין הצעות פתוחות.</p><?php else: ?>
    <table>
        <tr><th>פריט</th><th>מחיר</th><th>פריט אצל ספק אחר</th><th>מחיר</th><th>הפרש</th><th></th></tr>
        <?php foreach (array_slice($sugg, 0, 150) as $s): $A = $items[$s['a']]; $B = $items[$s['b']];
            if ($A['agorot'] > $B['agorot']) { [$A, $B] = [$B, $A]; }   // the cheaper first
            $diff = $B['agorot'] - $A['agorot'];
            $ratio = ($A['agorot'] > 0 && $B['agorot'] > 0) ? $B['agorot'] / $A['agorot'] : 0; ?>
        <tr class="pair<?= $isNew($s) ? ' isnew' : '' ?>">
            <td><?= $itemCell($A) ?></td><td style="white-space:nowrap"><?= $money($A['agorot']) ?></td>
            <td><?= $itemCell($B) ?></td><td style="white-space:nowrap"><?= $money($B['agorot']) ?></td>
            <td style="white-space:nowrap"><span class="badge <?= $s['reason'] ?>"><?= $s['reason'] === 'exact' ? 'שם זהה' : 'שם דומה ' . round($s['score'] * 100) . '%' ?></span>
                <?php if ($A['agorot'] > 0 && $B['agorot'] > 0 && $diff > 0): ?><div class="save">זול ב-₪<?= number_format($diff / 100, 2) ?> (<?= round((1 - 1 / $ratio) * 100) ?>%)</div><?php endif; ?>
                <?php if ($ratio > 2): ?><div class="bigdiff">פי <?= number_format($ratio, 1) ?> — אולי אריזה אחרת</div><?php endif; ?></td>
            <td style="white-space:nowrap"><form method="post" style="margin:0"><input type="hidden" name="a" value="<?= htmlspecialchars($s['a']) ?>"><input type="hidden" name="b" value="<?= htmlspecialchars($s['b']) ?>"><input type="hidden" name="tab" value="suggest"><input type="hidden" name="sort" value="<?= $sort ?>">
                <button class="mini" name="action" value="link" style="background:#2e7d32">✔ אותו מוצר</button>
                <button class="mini" name="action" value="reject" style="background:#7f8c8d">✘ לא</button></form></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php if (count($sugg) > 150): ?><p class="muted">מוצגות 150 הראשונות — אחרי ההחלטות יופיעו הבאות.</p><?php endif; ?>
    <?php endif; ?>

<?php elseif ($tab === 'groups'): ?>
    <?php if (!$d['groups']): ?><p class="muted">עוד אין מוצרים מקושרים — אשר הצעות או קשר ידנית.</p><?php endif; ?>
    <?php foreach (array_reverse($d['groups'], true) as $gid => $g):
        $list = array_values(array_filter(array_map(fn($k) => $items[$k] ?? null, $g['items'])));
        usort($list, fn($x, $y) => ($x['agorot'] ?: PHP_INT_MAX) <=> ($y['agorot'] ?: PHP_INT_MAX));
        $missing = array_diff($g['items'], array_column($list, 'key')); ?>
    <table style="margin-bottom:12px">
        <?php foreach ($list as $i => $it): ?>
        <tr class="<?= $i === 0 && $it['agorot'] > 0 ? 'cheap' : '' ?>"><td><?= $itemCell($it) ?></td><td style="white-space:nowrap"><?= $money($it['agorot']) ?><?= $i === 0 && $it['agorot'] > 0 && count($list) > 1 ? ' <span class="save">הזול</span>' : '' ?></td>
            <td style="width:1%"><form method="post" style="margin:0"><input type="hidden" name="a" value="<?= htmlspecialchars($it['key']) ?>"><input type="hidden" name="tab" value="groups"><button class="mini" name="action" value="unlink" style="background:#fff;color:#c0392b;border:1px solid #c0392b">הוצא</button></form></td></tr>
        <?php endforeach; ?>
        <?php if ($missing): ?><tr><td colspan="3" class="bigdiff">לא במחירונים יותר: <?= htmlspecialchars(implode(', ', $missing)) ?></td></tr><?php endif; ?>
    </table>
    <?php endforeach; ?>

<?php elseif ($tab === 'rejected'): ?>
    <p class="muted">זוגות שסומנו "לא אותו מוצר" — לא מוצעים שוב. "החזר להצעות" מבטל את ההחלטה.</p>
    <?php if (!$d['rejected']): ?><p class="muted">אין זוגות שנדחו.</p><?php else: ?>
    <table>
        <tr><th>פריט</th><th>מחיר</th><th>פריט אצל ספק אחר</th><th>מחיר</th><th>נדחה</th><th></th></tr>
        <?php foreach (array_reverse($d['rejected'], true) as $pair => $r): [$ka, $kb] = explode('#', $pair, 2); $A = $items[$ka] ?? null; $B = $items[$kb] ?? null; ?>
        <tr class="pair">
            <td><?= $A ? $itemCell($A) : htmlspecialchars($ka) . ' <span class="bigdiff">(לא במחירונים)</span>' ?></td><td><?= $A ? $money($A['agorot']) : '' ?></td>
            <td><?= $B ? $itemCell($B) : htmlspecialchars($kb) . ' <span class="bigdiff">(לא במחירונים)</span>' ?></td><td><?= $B ? $money($B['agorot']) : '' ?></td>
            <td class="muted" style="font-size:13px;white-space:nowrap"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($r['at'] ?? 'now'))) ?></td>
            <td style="white-space:nowrap"><form method="post" style="margin:0"><input type="hidden" name="pair" value="<?= htmlspecialchars($pair) ?>"><input type="hidden" name="tab" value="rejected">
                <button class="mini" name="action" value="unreject" style="background:#2575a8">↩ החזר להצעות</button></form></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>

<?php elseif ($tab === 'same'): ?>
    <p class="muted">אותו מק"ט אצל יותר מספק אחד — זה אותו מוצר, בלי צורך בקישור. (כרגע: ספק ההדגמה "האחים לוי", שנבנה מהמק"טים של אחים כהן.)</p>
    <?php if (!$same): ?><p class="muted">אין מק"טים אצל יותר מספק אחד.</p><?php else: ?>
    <table>
        <tr><th>מק"ט</th><th>מוצר</th><th>ספקים ומחירים (הזול ראשון)</th><th>חיסכון</th></tr>
        <?php foreach ($same as $sku => $list): $pos = array_filter(array_column($list, 'agorot'), fn($p) => $p > 0); $gap = count($pos) > 1 ? max($pos) - min($pos) : 0; ?>
        <tr><td style="white-space:nowrap"><?= htmlspecialchars((string) $sku) ?></td><td><b><?= htmlspecialchars($list[0]['name']) ?></b></td>
            <td><?php foreach ($list as $i => $it): ?><div<?= $i === 0 && $it['agorot'] > 0 ? ' class="save"' : '' ?>><?= htmlspecialchars($it['supplier']) ?> — <?= $money($it['agorot']) ?></div><?php endforeach; ?></td>
            <td style="white-space:nowrap"><?= $gap ? '<span class="save">₪' . number_format($gap / 100, 2) . '</span>' : '' ?></td></tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>

<?php else:
    $q = trim((string) ($_GET['q'] ?? '')); $q2 = trim((string) ($_GET['q2'] ?? ''));
    $find = function (string $q) use ($items) {
        if (mb_strlen($q) < 2) return [];
        $n = poagent_links_norm($q);
        return array_slice(array_values(array_filter($items, fn($it) => str_contains(poagent_links_norm($it['name']), $n) || $it['sku'] === $q)), 0, 40);
    };
    $ra = $find($q); $rb = $find($q2); ?>
    <form method="get"><input type="hidden" name="tab" value="manual">
        <div style="display:flex;gap:10px;flex-wrap:wrap">
            <input name="q" value="<?= htmlspecialchars($q) ?>" placeholder="פריט א' — שם או מק&quot;ט" style="flex:1;min-width:200px">
            <input name="q2" value="<?= htmlspecialchars($q2) ?>" placeholder="פריט ב' — שם או מק&quot;ט" style="flex:1;min-width:200px">
            <button style="width:auto;margin:0;padding:10px 20px">חפש</button>
        </div>
    </form>
    <?php if ($ra || $rb): ?>
    <form method="post" style="margin-top:12px"><input type="hidden" name="tab" value="manual"><input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>"><input type="hidden" name="q2" value="<?= htmlspecialchars($q2) ?>">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
            <?php foreach ([['a', $ra], ['b', $rb]] as [$fld, $res]): ?>
            <div><?php foreach ($res as $it): ?><label style="display:flex;gap:8px;padding:6px;border-bottom:1px solid #eee;cursor:pointer"><input type="radio" name="<?= $fld ?>" value="<?= htmlspecialchars($it['key']) ?>" style="width:auto"><span><?= $itemCell($it) ?> <?= $money($it['agorot']) ?></span></label><?php endforeach; ?>
                <?php if (!$res): ?><p class="muted">אין תוצאות</p><?php endif; ?></div>
            <?php endforeach; ?>
        </div>
        <button name="action" value="link" style="margin-top:12px;background:#2e7d32">קשר את שני הפריטים שנבחרו</button>
    </form>
    <?php endif; ?>
<?php endif; ?>
<?php poagent_render_foot(); ?>
