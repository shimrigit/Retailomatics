<?php
// "📊 דוחות" — the order status report (stage 7, lib/StatusReport.php): from–to dates (default: the 1st of this
// month → today), "רק פתוחות", "רק עם הפרשי מחיר"; a summary, the table, and "שלח במייל" (to me / the purchasing
// managers). Later: the same report mailed automatically.
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/StatusReport.php';
require_once __DIR__ . '/lib/FlowDiagram.php';
require_once __DIR__ . '/lib/UserRoles.php';
require_once __DIR__ . '/lib/Notifier.php';
$gen = poagent_require_generator();
if (!(poagent_is_purchasing_manager($gen) || poagent_is_bou($gen))) {
    header('Location: main_menu.php');
    exit;
}
$src = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$date = fn($v, $def) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : $def;
$from = $date($src['from'] ?? null, date('Y-m-01'));
$to = $date($src['to'] ?? null, date('Y-m-d'));
if ($from > $to) [$from, $to] = [$to, $from];
$openOnly = !empty($src['open']);
$gapsOnly = !empty($src['gaps']);
$rep = poagent_report($from, $to, $openOnly, $gapsOnly);

$msg = $err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'mail') {
    $to_ = ($_POST['to_who'] ?? 'me') === 'pms' ? 'purchasing_managers' : [$gen];
    $subject = 'דוח סטטוס הזמנות ' . date('d/m/Y', strtotime($from)) . ' – ' . date('d/m/Y', strtotime($to)) . ' · ' . count($rep['rows']) . ' הזמנות';
    $link = 'http://localhost/website/POAgent/reports.php?' . http_build_query(array_filter(['from' => $from, 'to' => $to, 'open' => $openOnly ? 1 : null, 'gaps' => $gapsOnly ? 1 : null]));
    $r = poagent_notify($to_, $subject, poagent_report_text($rep), $link, ['type' => 'status_report', 'from' => $from, 'to' => $to], poagent_report_html($rep, $link));
    $emails = implode(', ', array_filter(array_column($r['to'], 'email')));
    if ($r['result'] === 'sent') $msg = "✉ הדוח נשלח במייל ל: {$emails}";
    elseif ($r['result'] === 'kept') $msg = 'הדוח נשמר בדף הנוטיפיקציות (שליחת מייל לא מופעלת).';
    else $err = 'הדוח לא נשלח: ' . ($r['error'] ?: $r['result']) . (is_array($to_) ? ' — אפשר להוסיף לך כתובת מייל בדף המשתמשים.' : '');
}
$myEmail = poagent_user_email($gen);
$hereIcon = fn($r) => ($r['here'] === 'closed' && $r['closure'] !== '' ? ' 🔒' : '') . ($r['sent'] ? ' 📤' : '') . ($r['priority_pending'] ? ' ⏳' : '');
$colors = POAGENT_REPORT_COLORS;
$qs = http_build_query(array_filter(['from' => $from, 'to' => $to, 'open' => $openOnly ? 1 : null, 'gaps' => $gapsOnly ? 1 : null]));

poagent_render_head('POAgent – דוחות', 1300);
?>
<style>
    .flt { display: flex; flex-wrap: wrap; gap: 10px 18px; align-items: flex-end; margin: 10px 0 16px; }
    .flt label { font-size: 14px; } .flt input[type=date] { width: auto; margin: 2px 0 0; }
    .flt .chk { display: flex; align-items: center; gap: 6px; } .flt .chk input { width: auto; margin: 0; }
    .flt button { width: auto; margin: 0; padding: 9px 18px; }
    .sum { display: flex; flex-wrap: wrap; gap: 8px; margin: 8px 0 14px; }
    .sum span { padding: 5px 10px; border-radius: 6px; font-size: 14px; }
    table.rep { width: 100%; border-collapse: collapse; font-size: 14px; }
    table.rep th, table.rep td { padding: 7px 6px; border-bottom: 1px solid #e3e3e3; text-align: right; vertical-align: top; }
    .lt { display: inline-block; min-width: 22px; text-align: center; font-weight: bold; border-radius: 5px; padding: 2px 6px; }
    .neg { color: #155724; } .pos { color: #a94400; }
    @media (max-width: 700px) { table.rep .wide { display: none; } }
</style>
<h2>📊 דוחות — סטטוס הזמנות</h2>
<?php poagent_render_nav(['חזרה לתפריט' => 'main_menu.php']); ?>

<form method="get" class="flt">
    <label>מתאריך<br><input type="date" name="from" value="<?= htmlspecialchars($from) ?>"></label>
    <label>עד תאריך<br><input type="date" name="to" value="<?= htmlspecialchars($to) ?>"></label>
    <label class="chk"><input type="checkbox" name="open" value="1" <?= $openOnly ? 'checked' : '' ?>> רק פתוחות</label>
    <label class="chk"><input type="checkbox" name="gaps" value="1" <?= $gapsOnly ? 'checked' : '' ?>> רק עם הפרשי מחיר</label>
    <button type="submit" class="btn">הצג</button>
</form>

<?php if ($msg): ?><p style="padding:8px 12px;border-radius:8px;background:#eef7ee"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
<?php if ($err): ?><p style="padding:8px 12px;border-radius:8px;background:#fdecea"><?= htmlspecialchars($err) ?></p><?php endif; ?>

<div class="sum">
    <span style="background:#eef2f7"><strong><?= count($rep['rows']) ?></strong> הזמנות</span>
    <?php foreach (POAGENT_REPORT_STATUS as $k => $t): $n = $rep['counts'][$k] ?? 0; ?>
        <span style="background:<?= $colors[$k] ?>;<?= $n ? '' : 'opacity:.55' ?>" title="<?= htmlspecialchars(POAGENT_REPORT_HELP[$k]) ?>"><strong><?= $k ?></strong> <?= htmlspecialchars($t) ?>: <strong><?= $n ?></strong></span>
    <?php endforeach; ?>
    <span style="background:#fff4e5">הפרשי מחיר: <?= $rep['gap_orders'] ? $rep['gap_orders'] . ' הזמנות · ' . poagent_report_money($rep['gap_total']) : 'אין' ?></span>
</div>

<form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:14px">
    <input type="hidden" name="act" value="mail">
    <input type="hidden" name="from" value="<?= htmlspecialchars($from) ?>"><input type="hidden" name="to" value="<?= htmlspecialchars($to) ?>">
    <?php if ($openOnly): ?><input type="hidden" name="open" value="1"><?php endif; ?>
    <?php if ($gapsOnly): ?><input type="hidden" name="gaps" value="1"><?php endif; ?>
    <select name="to_who" style="width:auto;margin:0">
        <option value="me">אליי<?= $myEmail !== '' ? ' (' . htmlspecialchars($myEmail) . ')' : ' — אין לך מייל בדף המשתמשים' ?></option>
        <option value="pms">למנהלי הרכש</option>
    </select>
    <button type="submit" class="btn secondary" style="width:auto;margin:0;padding:9px 18px" <?= $rep['rows'] ? '' : 'disabled' ?>>✉ שלח את הדוח במייל</button>
</form>

<?php if (!$rep['rows']): ?>
    <p class="muted">אין הזמנות בטווח ובסינון שנבחרו.</p>
<?php else: ?>
<div style="overflow-x:auto"><table class="rep">
    <tr><th>סטטוס</th><th>הזמנה</th><th>תאריך</th><th>ספק</th><th class="wide">מזמין</th><th>סה"כ</th><th>פער מחיר</th><th class="wide">פרטים</th></tr>
    <?php foreach ($rep['rows'] as $r): ?>
        <tr>
            <td><span class="lt" style="background:<?= $colors[$r['letter']] ?>" title="<?= htmlspecialchars($r['status_text']) ?>"><?= $r['letter'] ?></span>
                <span style="font-size:13px"><?= htmlspecialchars($r['status_text']) ?></span><?= $hereIcon($r) ?>
                <?php if ($r['status_sub'] !== ''): ?><br><span class="muted" style="font-size:12px"><?= htmlspecialchars($r['status_sub']) ?></span><?php endif; ?></td>
            <td><a href="po_view.php?core_name=<?= urlencode($r['core_name']) ?>"><?= htmlspecialchars($r['unique_id']) ?></a>
                <?php if ($r['priority'] !== ''): ?><br><span class="muted" style="font-size:12px"><?= htmlspecialchars($r['priority']) ?></span><?php endif; ?></td>
            <td><?= htmlspecialchars(date('d/m/Y', strtotime($r['date']))) ?></td>
            <td><?= htmlspecialchars($r['supplier']) ?></td>
            <td class="wide"><?= htmlspecialchars($r['by']) ?></td>
            <td style="white-space:nowrap"><?= poagent_report_money($r['total']) ?></td>
            <td style="white-space:nowrap"><?php if ($r['price_gap'] !== 0): ?>
                <strong class="<?= $r['price_gap'] > 0 ? 'pos' : 'neg' ?>">כן · <?= poagent_report_money($r['price_gap']) ?></strong>
                <br><span class="muted" style="font-size:12px"><?= $r['price_gap_lines'] ?> שורות</span>
            <?php else: ?><span class="muted">לא</span><?php endif; ?>
                <?php if ($r['best_note'] !== ''): ?><br><span style="color:#1d6fa5;font-size:12px"><?= htmlspecialchars($r['best_note']) ?></span><?php endif; ?></td>
            <td class="wide" style="font-size:13px">
                <?= $r['deliveries'] ? $r['deliveries'] . ' משלוחים' : '' ?>
                <?= $r['short_lines'] && $r['deliveries'] ? ' · ' . $r['short_lines'] . ' שורות חסרות' : '' ?>
                <?= $r['extra_items'] ? ' · ' . $r['extra_items'] . ' פריטים שלא הוזמנו' : '' ?>
                <?= $r['closure'] !== '' ? '<br>' . htmlspecialchars($r['closure']) : '' ?>
                <?= $r['priority_pending'] ? '<br><span style="color:#8a4b00">⏳ לסגור / לבטל בפריוריטי</span>' : '' ?>
            </td>
        </tr>
    <?php endforeach; ?>
</table></div>
<?php endif; ?>
<div style="margin-top:18px;padding:12px 14px;border:1px solid #e3e3e3;border-radius:8px;background:#fafbfc;font-size:14px">
    <strong>מקרא — זרימת ההזמנה</strong>
    <table style="width:100%;border-collapse:collapse;margin-top:8px">
        <?php foreach (POAGENT_REPORT_STATUS as $k => $t): ?>
            <tr><td style="width:34px;padding:5px 0;vertical-align:top"><span class="lt" style="background:<?= $colors[$k] ?>"><?= $k ?></span></td>
                <td style="padding:5px 6px;vertical-align:top;white-space:nowrap"><strong><?= htmlspecialchars($t) ?></strong></td>
                <td style="padding:5px 6px;vertical-align:top"><?= htmlspecialchars(POAGENT_REPORT_HELP[$k]) ?></td>
                <td style="padding:5px 0;vertical-align:top;white-space:nowrap;text-align:left"><?= $rep['counts'][$k] ?? 0 ?> הזמנות</td></tr>
        <?php endforeach; ?>
    </table>
    <details style="margin-top:10px"><summary style="cursor:pointer;font-weight:bold">🗺 עץ הזרימה — אישור, שליחה, קבלה, סגירה וביטול</summary>
        <div style="margin-top:10px;text-align:center"><?= poagent_flow_svg() ?></div>
    </details>
    <p class="muted" style="font-size:13px;margin:8px 0 0">
        מה שקורה בפריוריטי (נשלחה / נסגרה / תעודה סופית) מסומן כאן ידנית; בדיקת התאימות מוצאת איפה פריוריטי אומרת אחרת.
        פער מחיר = (מחיר בתעודה − מחיר בהזמנה) × כמות; שורה שהוזמנה ב"מיטבי" לא נחשבת. 🔒 נסגרה בהחלטה · 📤 נשלחה לספק · ⏳ לסגור / לבטל בפריוריטי.
    </p>
</div>
<?php poagent_render_foot(); ?>
