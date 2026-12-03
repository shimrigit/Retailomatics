<?php
// "🔍 בדיקת תאימות מול פריוריטי" (lib/Compliance.php): reads Priority (read only) and lists where POAgent and
// Priority disagree, with a button each to mark POAgent accordingly. Office computer only (it drives the Priority
// Chrome on this machine); purchasing managers and BOU users.
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/Compliance.php';
require_once __DIR__ . '/lib/UserRoles.php';
$gen = poagent_require_generator();
if (!empty($_SESSION['poagent_mobile']) || !(poagent_is_purchasing_manager($gen) || poagent_is_bou($gen))) {
    header('Location: main_menu.php');
    exit;
}
$name = (string) ($_SESSION['poagent_display_name'] ?? $gen);
$msg = $err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['act'] ?? '') === 'run') {
            $r = poagent_compliance_run($name);
            $codes = ['BUSY' => 'סקריפט פריוריטי אחר רץ עכשיו — נסה שוב בעוד דקה', 'CHROME_NOT_RUNNING' => 'ה-Chrome של פריוריטי לא פתוח (קיצור הדרך "Priority Chrome")',
                      'PRIORITY_NOT_OPEN' => 'אין לשונית פריוריטי ב-Chrome של פריוריטי', 'PRIORITY_NOT_LOGGED_IN' => 'פריוריטי פתוח אבל לא מחובר — התחבר ונסה שוב',
                      'PRIORITY_MANY_TABS' => 'יש כמה לשוניות פריוריטי — השאר אחת', 'TIMEOUT' => 'הבדיקה לקחה יותר מדי זמן ונעצרה'];
            if ($r['ok']) $msg = 'הבדיקה הסתיימה — נבדקו ' . $r['checked'] . ' מסמכים.';
            else $err = 'הבדיקה לא הושלמה: ' . ($codes[$r['code']] ?? ($r['code'] . ' ' . $r['message'])) . ($r['checked'] ? ' (חלק מהמסמכים נבדקו — מוצג למטה)' : '');
        } else {
            $core = (string) ($_POST['core_name'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $core)) throw new RuntimeException('הזמנה לא תקינה');
            $po = poagent_compliance_apply($core, (string) ($_POST['act'] ?? ''), $gen, $name, (string) ($_POST['pst'] ?? ''));
            $msg = '✔ ' . ($po['unique_id'] ?? '') . ' סומנה. (תופיע מעודכנת בבדיקה הבאה)';
            $last = poagent_compliance_last();   // drop the issue that was just handled from the shown result
            if ($last) {
                foreach ($last['orders'] as &$o) if ($o['core_name'] === $core) {
                    $o['issues'] = array_values(array_filter($o['issues'], fn($i) => $i['action'] !== ($_POST['act'] ?? '')));
                    $o['here'] = $po['status'] ?? $o['here'];
                }
                unset($o);
                poagent_write_json_atomic(POAGENT_COMPLIANCE_FILE, $last);
            }
        }
    } catch (Throwable $e) {
        $err = '✖ ' . $e->getMessage();
    }
}
$last = poagent_compliance_last();
$targets = poagent_compliance_targets();
$labels = ['sent' => '📤 סמן כנשלחה', 'close' => '🔒 סמן כסגורה', 'cancel' => '✖ סמן כמבוטלת', 'done' => '✔ סמן: בוצע בפריוריטי'];
$hereHe = ['open' => 'פתוחה', 'prcv' => 'נקלטה חלקית', 'preocr' => 'תעודה ממתינה', 'closed' => 'סגורה', 'cancelled' => 'בוטלה', 'pending' => 'ממתינה לאישור'];

poagent_render_head('POAgent – בדיקת תאימות מול פריוריטי', 1100);
?>
<style>
    .cmp td, .cmp th { padding: 8px; border-bottom: 1px solid #e3e3e3; text-align: right; vertical-align: top; }
    .cmp { width: 100%; border-collapse: collapse; font-size: 15px; }
    .iss { margin: 3px 0; }
    .iss.warn { color: #8a4b00; } .iss.info { color: #555; }
    .iss form { display: inline; } .iss button { display: inline-block; width: auto; padding: 4px 10px; font-size: 13px; margin: 0 6px; }
    .ok { color: #155724; }
</style>
<h2>🔍 בדיקת תאימות מול פריוריטי</h2>
<?php poagent_render_nav(['חזרה לתפריט' => 'main_menu.php']); ?>
<p class="muted">
    הבדיקה קוראת את הסטטוס בפריוריטי (בלי לשנות שם כלום) של ההזמנות שנפתחו בפריוריטי וקבלות הסחורה שלהן, ומראה איפה
    POAgent ופריוריטי לא תואמים — למשל הזמנה שנשלחה בפריוריטי ולא סומנה כאן, או קבלת סחורה שנשארה בטיוטא.
    הבדיקה לא מתקנת לבד: ליד כל אי-התאמה יש כפתור לסמן כאן.
</p>
<?php if ($msg): ?><p style="padding:8px 12px;border-radius:8px;background:#eef7ee"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
<?php if ($err): ?><p style="padding:8px 12px;border-radius:8px;background:#fdecea"><?= htmlspecialchars($err) ?></p><?php endif; ?>

<form method="post" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='⏳ בודק בפריוריטי… (אל תיגע ב-Chrome של פריוריטי)';">
    <input type="hidden" name="act" value="run">
    <p style="background:#fff4e5;padding:8px 12px;border-radius:8px;font-size:14px">
        ⚠ לפני הבדיקה: <strong>שמור וסגור</strong> את מה שפתוח בפריוריטי. הבדיקה סוגרת את המסך הפתוח ועוברת בין "הזמנות רכש"
        ו"קבלות סחורה מספק". כ-20 שניות לכל מסמך — עכשיו <?= count($targets) ?> מסמכים (≈<?= max(1, (int) ceil(count($targets) * 20 / 60)) ?> דק').
    </p>
    <button type="submit" class="btn" <?= $targets ? '' : 'disabled' ?>>🔍 הרץ בדיקה עכשיו</button>
</form>

<?php if ($last): ?>
    <h3>תוצאות — <?= htmlspecialchars(date('d/m/Y H:i', strtotime($last['at']))) ?> (<?= htmlspecialchars($last['by']) ?>)</h3>
    <?php $withIssues = array_filter($last['orders'], fn($o) => $o['issues']); ?>
    <?php if (!$last['orders']): ?>
        <p class="muted">לא היו הזמנות לבדוק.</p>
    <?php elseif (!$withIssues): ?>
        <p class="ok">✔ הכל תואם (<?= count($last['orders']) ?> הזמנות).</p>
    <?php endif; ?>
    <div style="overflow-x:auto"><table class="cmp">
        <tr><th>הזמנה</th><th>ספק</th><th>ב-POAgent</th><th>בפריוריטי</th><th>קבלות סחורה</th><th>אי-התאמות</th></tr>
        <?php usort($last['orders'], fn($a, $b) => [count($b['issues']), $b['unique_id']] <=> [count($a['issues']), $a['unique_id']]);
        foreach ($last['orders'] as $o): ?>
            <tr>
                <td><a href="po_view.php?core_name=<?= urlencode($o['core_name']) ?>"><?= htmlspecialchars($o['unique_id']) ?></a><br><span class="muted"><?= htmlspecialchars($o['po_number']) ?></span></td>
                <td><?= htmlspecialchars($o['supplier']) ?></td>
                <td><?= htmlspecialchars($hereHe[$o['here']] ?? $o['here']) ?></td>
                <td><?= $o['priority'] === null ? '<span class="muted">לא נקרא</span>' : htmlspecialchars($o['priority'] !== '' ? $o['priority'] : 'לא נמצאה') ?></td>
                <td><?php foreach ($o['receipts'] as $gr => $st): ?><?= htmlspecialchars("{$gr}: " . ($st !== '' ? $st : 'לא נמצאה')) ?><br><?php endforeach; ?></td>
                <td>
                    <?php if (!$o['issues']): ?><span class="ok"><?= $o['priority'] === null ? '' : '✔ תואם' ?></span><?php endif; ?>
                    <?php foreach ($o['issues'] as $i): ?>
                        <div class="iss <?= $i['level'] ?>">⚠ <?= htmlspecialchars($i['text']) ?>
                            <?php if ($i['action'] !== ''): ?>
                                <form method="post"><input type="hidden" name="core_name" value="<?= htmlspecialchars($o['core_name']) ?>">
                                    <input type="hidden" name="act" value="<?= $i['action'] ?>"><input type="hidden" name="pst" value="<?= htmlspecialchars((string) $o['priority']) ?>">
                                    <button type="submit" class="btn secondary"><?= $labels[$i['action']] ?></button></form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table></div>
<?php endif; ?>
<?php poagent_render_foot(); ?>
