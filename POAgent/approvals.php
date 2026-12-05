<?php
// approvals.php — "אישור הזמנות": a purchasing manager approves or rejects the orders waiting for him
// (lib/Approvals.php). Each order with its lines, and per line the same product cheaper at another supplier
// ("קישור מחירונים" + the same מק"ט, lib/PriceLinks.php). Works on the phone (the WhatsApp login link) and here.
// ?core_name=… opens one order first (the link in the notification).
// "שכפל לספק אחר": per line any supplier that carries it (cheaper or dearer) → one new approved order per
// supplier, drafts waiting here (poagent_approval_duplicate). "ערוך הזמנה": quantities, remove, add from the
// supplier's price list, no price change (poagent_approval_edit).
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/Approvals.php';
require_once __DIR__ . '/lib/PriceLinks.php';
require_once __DIR__ . '/lib/SupplierStore.php';
$gen = poagent_require_generator();
if (!poagent_is_purchasing_manager($gen)) {
    header('Location: main_menu.php');
    exit;
}
$pmName = (string) ($_SESSION['poagent_display_name'] ?? $gen);

$err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $core = (string) ($_POST['core_name'] ?? '');
    try {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $core)) throw new RuntimeException('הזמנה לא תקינה');
        if (($_POST['decision'] ?? '') === 'edit') {
            $add = [];
            foreach ((array) ($_POST['add_barcode'] ?? []) as $k => $bc) $add[] = ['barcode' => explode(' ', trim((string) $bc))[0], 'qty' => $_POST['add_qty'][$k] ?? ''];
            $po = poagent_approval_edit($core, (array) ($_POST['qty'] ?? []), $add, $gen, $pmName);
            header('Location: approvals.php?msg=' . urlencode('עודכנה: הזמנה ' . ($po['unique_id'] ?? '') . ' · סה"כ ' . '₪' . number_format(POStore::totalAgorot($po) / 100, 2) . ' — עדיין ממתינה לאישור')
                . '&core_name=' . urlencode($core) . '#' . urlencode($core));
            exit;
        }
        if (($_POST['decision'] ?? '') === 'duplicate') {
            $orig = in_array($_POST['original'] ?? '', ['keep', 'move', 'reject'], true) ? $_POST['original'] : 'keep';
            $new = poagent_approval_duplicate($core, (array) ($_POST['to'] ?? []), $gen, $pmName, $orig, (string) ($_POST['note'] ?? ''));
            $after = POStore::loadByCoreName($core);
            $reject = ($after['status'] ?? '') === 'cancelled';
            $msg = 'שוכפלה: ' . implode(' · ', array_map(fn($p) => $p['unique_id'] . ' ' . $p['supplier_id'], $new))
                . ' (ממתינות למטה לעריכה ואישור)' . ($reject ? ' — המקורית נדחתה' : ($orig === 'move' ? ' — השורות הוסרו מהמקורית' : ' — המקורית עדיין ממתינה לאישור'));
            header('Location: approvals.php?msg=' . urlencode($msg) . '&core_name=' . urlencode($new[0]['core_name']) . '#' . urlencode($new[0]['core_name']));
            exit;
        }
        $po = poagent_approval_decide($core, (string) ($_POST['decision'] ?? ''), $gen, $pmName, (string) ($_POST['note'] ?? ''));
        $msg = ($po['status'] === 'open' ? 'אושרה' : 'נדחתה') . ': הזמנה ' . ($po['unique_id'] ?? '') . ' · ' . ($po['supplier_id'] ?? '')
            . ($po['status'] === 'open' && !empty($po['pdf_sent']) ? ' · 📄 PDF להעברה לספק: ' . (poagent_po_pdf_label($po['pdf_sent']) ?: 'לא נשלח — ' . ($po['pdf_sent']['error'] ?? '')) : '');
        header('Location: approvals.php?msg=' . urlencode($msg));
        exit;
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}
$msg = $_GET['msg'] ?? null;
$focus = (string) ($_GET['core_name'] ?? '');

$pending = poagent_pending_approvals();
if ($focus !== '') {   // the order from the notification first
    usort($pending, fn($a, $b) => (($b['core_name'] ?? '') === $focus) <=> (($a['core_name'] ?? '') === $focus));
}
$money = fn(int $ag) => '₪' . number_format($ag / 100, 2);


poagent_render_head('POAgent – אישור הזמנות', 1100);
?>
<style>
    .apo { border: 1px solid #dde3ea; border-radius: 10px; padding: 14px 16px; margin: 0 0 18px; background: #fff; }
    .apo.focus { border: 2px solid #8e44ad; }
    .apo h3 { margin: 0 0 6px; }
    .apo .meta { color: #555; font-size: 15px; margin-bottom: 10px; }
    .apo table { width: 100%; border-collapse: collapse; font-size: 15px; }
    .apo th, .apo td { padding: 6px 8px; border-bottom: 1px solid #eef1f4; text-align: right; vertical-align: top; }
    .alt { color: #1e7e34; font-size: 14px; }
    .alt b { font-weight: bold; }
    .altbest { color: #2575a8; font-size: 14px; }
    .altdear { color: #8a5a00; font-size: 14px; }
    .altsame { color: #555; font-size: 14px; }
    .saving { background: #e9f7ee; color: #155724; padding: 8px 12px; border-radius: 8px; margin: 10px 0; }
    .actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-start; margin-top: 12px; }
    .actions form { margin: 0; }
    .actions .btn { width: auto; margin: 0; }
    .reject { display: flex; gap: 6px; flex-wrap: wrap; }
    .reject input { margin: 0; width: 220px; }
    details.dup { margin-top: 12px; border: 1px dashed #b39ddb; border-radius: 8px; padding: 8px 12px; background: #faf7fd; }
    details.dup summary { cursor: pointer; font-weight: bold; color: #6a1b9a; }
    details.dup .dline { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; padding: 6px 0; border-bottom: 1px solid #eee; }
    details.dup .dline span { flex: 1 1 220px; }
    details.dup select { margin: 0; width: 100%; min-width: 0; flex: 1 1 260px; }
    .apo td { overflow-wrap: anywhere; }
    details.dup .opts { margin: 10px 0; display: flex; flex-direction: column; gap: 4px; }
    details.edit { margin-top: 12px; border: 1px dashed #90caf9; border-radius: 8px; padding: 8px 12px; background: #f5faff; }
    details.edit summary { cursor: pointer; font-weight: bold; color: #1565c0; }
    details.edit .eline { display: flex; gap: 8px; align-items: center; padding: 6px 0; border-bottom: 1px solid #eee; flex-wrap: wrap; }
    details.edit .eline span { flex: 1 1 200px; }
    details.edit input.q { width: 80px; margin: 0; }
    details.edit input.bc { flex: 1 1 220px; min-width: 0; margin: 0; padding: 10px; font-size: 16px; border: 1px solid #ccd; border-radius: 6px; }
    .edits { background: #e3f2fd; color: #0d47a1; padding: 8px 12px; border-radius: 8px; margin: 10px 0; font-size: 14px; }
    .dupdone { background: #f3e5f5; color: #4a148c; padding: 8px 12px; border-radius: 8px; margin: 10px 0; font-size: 15px; }
    @media (max-width: 700px) {
        .apo table thead { display: none; }
        .apo table, .apo tbody, .apo tr, .apo td { display: block; width: 100%; }
        .apo tr { border-bottom: 2px solid #e1e8ef; padding: 6px 0; }
        .apo td { border: 0; padding: 2px 4px; }
        .apo td[data-label]::before { content: attr(data-label) ": "; color: #888; font-size: 13px; }
        .reject input { width: 100%; }
    }
</style>
<h2>אישור הזמנות</h2>
<?php poagent_render_nav(['חזרה לתפריט' => 'main_menu.php']); ?>
<p class="muted">הזמנות של עובדים שאינם מנהלי רכש ממתינות כאן לאישור. עד האישור הן לא נפתחות בפריוריטי ולא נקלטות להן תעודות משלוח. ליד כל שורה — אותו מוצר אצל ספקים אחרים, זולים ויקרים (לפי "קישור מחירונים" ואותו מק"ט).</p>
<?php if ($msg): ?><p style="background:#d4edda;color:#155724;padding:10px;border-radius:8px">✔ <?= htmlspecialchars($msg) ?></p><?php endif; ?>
<?php if ($err): ?><p style="background:#f8d7da;color:#721c24;padding:10px;border-radius:8px">✖ <?= htmlspecialchars($err) ?></p><?php endif; ?>

<?php if (!$pending): ?>
    <p style="font-size:18px">אין הזמנות שממתינות לאישור. 👍</p>
<?php endif; ?>

<?php foreach ($pending as $po):
    $core = (string) $po['core_name'];
    $total = POStore::totalAgorot($po);
    $alt = poagent_approval_alternatives($po);
    ['rows' => $rows, 'saving' => $saving, 'cheaperLines' => $linesCheaper, 'bySupplier' => $bySupplier, 'carriers' => $carriers] = $alt;
?>
<div class="apo<?= $core === $focus ? ' focus' : '' ?>" id="<?= htmlspecialchars($core) ?>">
    <h3><?= htmlspecialchars($po['unique_id'] ?? '') ?> · <?= htmlspecialchars($po['supplier_id'] ?? '') ?> · <?= $money($total) ?></h3>
    <div class="meta">
        הוזמנה ע"י <b><?= htmlspecialchars(poagent_generator_display($po)) ?></b>
        · <?= htmlspecialchars(date('d/m/Y H:i', strtotime($po['date_generated'] ?? 'now'))) ?>
        <?php if (!empty($po['delivery_date'])): ?> · אספקה <?= htmlspecialchars(date('d/m/Y', strtotime($po['delivery_date']))) ?><?php endif; ?>
        · <?= count($po['items'] ?? []) ?> שורות
        · <a href="po_view.php?core_name=<?= urlencode($core) ?>">פרטי ההזמנה</a>
    </div>
    <table>
        <thead><tr><th>פריט</th><th>כמות</th><th>מחיר</th><th>סה"כ</th><th>אותו מוצר אצל ספקים אחרים</th></tr></thead>
        <tbody>
        <?php foreach ($rows as [$line, $alts]): $price = (int) ($line['unit_price_agorot'] ?? 0); $qty = (int) $line['qty']; ?>
            <tr>
                <td data-label="פריט"><b><?= htmlspecialchars($line['name'] ?? '') ?></b> <span class="muted" style="font-size:13px">מק"ט <?= htmlspecialchars($line['barcode'] ?? '') ?></span></td>
                <td data-label="כמות"><?= (int) $line['qty'] ?></td>
                <td data-label="מחיר"><?= $price > 0 ? $money($price) : '<span class="muted">מיטבי</span>' ?></td>
                <td data-label="סה&quot;כ"><?= $money($price * (int) $line['qty']) ?></td>
                <td data-label="ספקים אחרים">
                    <?php foreach ($alts as $c): $cls = $c['diff'] === null ? 'altbest' : ($c['diff'] < 0 ? 'alt' : ($c['diff'] > 0 ? 'altdear' : 'altsame')); ?>
                        <div class="<?= $cls ?>"><b><?= htmlspecialchars($c['supplier']) ?></b>
                            <?= $c['agorot'] > 0 ? $money($c['agorot']) : 'מחיר מיטבי' ?>
                            <?php if ($c['diff'] !== null && $c['diff'] < 0): ?>(חיסכון <?= $money(-$c['diff'] * $qty) ?>)
                            <?php elseif ($c['diff'] !== null && $c['diff'] > 0): ?>(יקר ב-<?= $money($c['diff'] * $qty) ?>)
                            <?php elseif ($c['diff'] === 0): ?>(אותו מחיר)<?php endif; ?>
                            <?= $c['via'] === 'sku' ? '' : '<span class="muted" style="font-size:12px">· ' . htmlspecialchars($c['name']) . '</span>' ?></div>
                    <?php endforeach; ?>
                    <?php if (!$alts): ?><span class="muted" style="font-size:13px">רק אצל הספק הזה</span><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if ($carriers): ?>
        <div class="muted" style="font-size:14px;margin-top:8px">ספקים אחרים שמחזיקים מוצרים מההזמנה:
            <?= htmlspecialchars(implode(' · ', array_map(fn($s, $c) => "$s ($c/" . count($rows) . ')', array_keys($carriers), $carriers))) ?></div>
    <?php endif; ?>
    <?php if ($saving > 0): ?>
        <div class="saving">💡 <?= $linesCheaper ?> שורות זולות יותר אצל ספק אחר — חיסכון אפשרי <b><?= $money($saving) ?></b>
            (<?= htmlspecialchars(implode(' · ', array_map(fn($s, $v) => "$s " . $money($v), array_keys($bySupplier), $bySupplier))) ?>).
            </div>
    <?php endif; ?>
    <div class="actions">
        <form method="post">
            <input type="hidden" name="core_name" value="<?= htmlspecialchars($core) ?>">
            <button class="btn" name="decision" value="approve" style="background:#2e7d32">✔ אשר</button>
        </form>
        <form method="post" class="reject" onsubmit="return this.note.value.trim() !== '' || (alert('כתוב סיבה לדחייה'), false);">
            <input type="hidden" name="core_name" value="<?= htmlspecialchars($core) ?>">
            <input type="text" name="note" placeholder="סיבת הדחייה (חובה)">
            <button class="btn secondary" name="decision" value="reject" style="background:#c0392b;color:#fff">✖ דחה</button>
        </form>
    </div>
    <?php if (!empty($po['duplicated_from'])): ?>
        <div class="edits">🔁 שוכפלה מהזמנה <?= htmlspecialchars($po['duplicated_from']['unique_id']) ?> (<?= htmlspecialchars($po['duplicated_from']['supplier_id']) ?>) — בדוק, ערוך לפי הצורך ואשר.</div>
    <?php endif; ?>
    <?php foreach ($po['edits'] ?? [] as $e): ?>
        <div class="edits">✏ <?= htmlspecialchars(($e['by_name'] ?? '') . ' · ' . date('d/m H:i', strtotime($e['at'] ?? 'now'))) ?>: <?= htmlspecialchars(implode(' · ', $e['changes'] ?? [])) ?></div>
    <?php endforeach; ?>
    <details class="edit">
        <summary>✏ ערוך הזמנה</summary>
        <form method="post">
            <input type="hidden" name="core_name" value="<?= htmlspecialchars($core) ?>">
            <div class="muted" style="font-size:14px;margin:6px 0">שנה כמויות (0 = הסר שורה) או הוסף פריטים מהמחירון של <?= htmlspecialchars($po['supplier_id'] ?? '') ?>. המחירים לא משתנים — לפי המחירון. ההזמנה נשארת ממתינה עד שתאשר.</div>
            <?php foreach (array_values($po['items'] ?? []) as $i => $line): ?>
                <div class="eline"><span><?= htmlspecialchars($line['name'] ?? '') ?> <span class="muted" style="font-size:13px"><?= ($p = (int) ($line['unit_price_agorot'] ?? 0)) > 0 ? $money($p) : 'מיטבי' ?></span></span>
                    <input class="q" type="number" min="0" max="999999" name="qty[<?= $i ?>]" value="<?= (int) $line['qty'] ?>" inputmode="numeric"></div>
            <?php endforeach; ?>
            <?php $dl = 'cat_' . md5($core); ?>
            <datalist id="<?= $dl ?>">
                <?php try { foreach (SupplierStore::getCatalog((string) $po['supplier_id']) as $c): ?>
                    <option value="<?= htmlspecialchars($c['barcode'] . ' ' . $c['name']) ?>"><?= $c['price_agorot'] > 0 ? $money((int) $c['price_agorot']) : 'מיטבי' ?></option>
                <?php endforeach; } catch (Throwable $e) {} ?>
            </datalist>
            <div class="addrows">
                <div class="eline"><input class="bc" name="add_barcode[]" list="<?= $dl ?>" placeholder="➕ הוסף פריט — הקלד שם או מק&quot;ט"><input class="q" type="number" min="1" name="add_qty[]" placeholder="כמות" inputmode="numeric"></div>
            </div>
            <button type="button" class="btn secondary" style="width:auto;margin:6px 0;padding:6px 12px;font-size:14px"
                onclick="const r = this.previousElementSibling; const c = r.lastElementChild.cloneNode(true); c.querySelectorAll('input').forEach(i => i.value = ''); r.appendChild(c);">+ עוד פריט</button>
            <div><button class="btn" name="decision" value="edit" style="background:#1565c0;width:auto">💾 שמור שינויים</button></div>
        </form>
    </details>
    <?php if (!empty($po['duplicates'])): ?>
        <div class="dupdone">🔁 כבר שוכפלה ל:
            <?php foreach ($po['duplicates'] as $d): ?><a href="po_view.php?core_name=<?= urlencode($d['core_name']) ?>"><?= htmlspecialchars($d['unique_id']) ?></a> <?= htmlspecialchars($d['supplier_id']) ?> · <?php endforeach; ?>
            ההזמנה המקורית עדיין ממתינה — אשר או דחה אותה.</div>
    <?php endif; ?>
    <?php if ($carriers): ?>
    <details class="dup">
        <summary>🔁 שכפל לספק אחר</summary>
        <form method="post" onsubmit="return [...this.querySelectorAll('select.to')].some(s => s.value !== '') || (alert('בחר ספק לפחות לשורה אחת'), false);">
            <input type="hidden" name="core_name" value="<?= htmlspecialchars($core) ?>">
            <div class="muted" style="font-size:14px;margin:6px 0">לכל שורה — לאיזה ספק לשכפל (כל ספק שמחזיק את המוצר, גם יקר יותר). לכל ספק שנבחר נוצרת הזמנה חדשה, ממתינה כאן לעריכה ואישור, על שם <?= htmlspecialchars(poagent_generator_display($po)) ?>, באותן כמויות ובאותו תאריך אספקה.</div>
            <div class="dline"><span><b>כל השורות אל:</b></span>
                <select onchange="for (const s of this.form.querySelectorAll('select.to')) { if (this.value === '') { s.value = ''; continue; } if ([...s.options].some(o => o.value === this.value)) s.value = this.value; else s.value = ''; }">
                    <option value="">— בחר —</option>
                    <?php foreach ($carriers as $sup => $n): ?><option value="<?= htmlspecialchars($sup) ?>"><?= htmlspecialchars($sup) ?> (<?= $n ?>/<?= count($rows) ?> שורות)</option><?php endforeach; ?>
                </select></div>
            <?php foreach ($rows as $i => [$line, $alts]): $qty = (int) $line['qty'];
                $best = null; foreach ($alts as $c) if ($c['diff'] !== null && $c['diff'] < 0 && ($best === null || $c['diff'] < $best['diff'])) $best = $c; ?>
                <div class="dline"><span><?= htmlspecialchars($line['name'] ?? '') ?> × <?= $qty ?></span>
                    <?php if ($alts): ?>
                    <select class="to" name="to[<?= $i ?>]">
                        <option value="">— לא לשכפל —</option>
                        <?php foreach ($alts as $c): ?>
                            <option value="<?= htmlspecialchars($c['supplier']) ?>"<?= ($best && $best['supplier'] === $c['supplier']) ? ' selected' : '' ?>><?= htmlspecialchars($c['supplier']) ?> · <?= $c['agorot'] > 0 ? $money($c['agorot']) : 'מיטבי' ?> <?= $c['diff'] === null ? '' : ($c['diff'] < 0 ? '(חיסכון ' . $money(-$c['diff'] * $qty) . ')' : ($c['diff'] > 0 ? '(יקר ב-' . $money($c['diff'] * $qty) . ')' : '(אותו מחיר)')) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php else: ?><span class="muted" style="font-size:13px">רק אצל הספק הזה</span><?php endif; ?>
                </div>
            <?php endforeach; ?>
            <div class="opts">
                <label><input type="radio" name="original" value="keep" checked style="width:auto"> ההזמנה המקורית נשארת ממתינה (אחליט עליה אחר כך)</label>
                <label><input type="radio" name="original" value="move" style="width:auto"> העבר — הסר מההזמנה המקורית את השורות ששוכפלו (כולן → היא נדחית)</label>
                <label><input type="radio" name="original" value="reject" style="width:auto"> דחה את ההזמנה המקורית (הוחלפה בשכפול)</label>
                <input type="text" name="note" placeholder="הערה ליוצר ההזמנה (לא חובה) — למשל זמינות, איכות, תנאי תשלום" style="margin:4px 0 0">
            </div>
            <button class="btn" name="decision" value="duplicate" style="background:#6a1b9a;width:auto">🔁 צור הזמנות משוכפלות</button>
        </form>
    </details>
    <?php endif; ?>
</div>
<?php endforeach; ?>

<?php $recent = poagent_recent_approvals(); if ($recent): ?>
<h3 style="margin-top:28px">החלטות אחרונות</h3>
<table class="responsive-table">
    <thead><tr><th>הזמנה</th><th>ספק</th><th>הוזמנה ע"י</th><th>סה"כ</th><th>החלטה</th></tr></thead>
    <?php foreach ($recent as $po): ?>
    <tr>
        <td data-label="הזמנה"><a href="po_view.php?core_name=<?= urlencode($po['core_name']) ?>"><?= htmlspecialchars($po['unique_id'] ?? '') ?></a></td>
        <td data-label="ספק"><?= htmlspecialchars($po['supplier_id'] ?? '') ?></td>
        <td data-label="הוזמנה ע&quot;י"><?= htmlspecialchars(poagent_generator_display($po)) ?></td>
        <td data-label="סה&quot;כ"><?= $money(POStore::totalAgorot($po)) ?></td>
        <td data-label="החלטה"><?= htmlspecialchars(poagent_approval_label($po)) ?></td>
    </tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>
<?php poagent_render_foot(); ?>
