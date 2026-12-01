<?php
// notifications.php — POAgent's notifications (lib/Notifier.php): who is on each distribution list, a test
// send per list, and the latest notifications with what happened to each (kept / sent / failed).
// This computer only, like users.php.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    http_response_code(403);
    exit('Available on this computer only.');
}
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/Notifier.php';
if (!empty($_SESSION['poagent_mobile'])) {
    http_response_code(403);
    exit('Available on the desktop only.');
}

$apps = json_decode((string) @file_get_contents(__DIR__ . '/../whatsapp_app/apps.json'), true) ?: [];
$names = [];
foreach ($apps['apps'] ?? [] as $a) {
    if (($a['id'] ?? '') !== 'poagent') continue;
    foreach ($a['allowed_senders'] ?? [] as $s) if (is_array($s)) $names[(string) $s['number']] = (string) ($s['name'] ?? '');
}
$who = fn(string $id) => ($names[$id] ?? '') !== '' ? $names[$id] : (preg_match('/^9725(\d)(\d{7})$/', $id, $m) ? "05{$m[1]}-{$m[2]}" : $id);

$message = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'test') {
    $list = (string) ($_POST['list'] ?? '');
    if (isset(POAGENT_NOTIFY_LISTS[$list])) {
        $r = poagent_notify($list, 'POAgent – הודעת בדיקה (' . POAGENT_NOTIFY_LISTS[$list] . ')',
            "זוהי הודעת בדיקה מ-POAgent לרשימה \"" . POAGENT_NOTIFY_LISTS[$list] . "\".\nאם קיבלת אותה — הנוטיפיקציות מגיעות אליך.");
        $message = ['sent' => '✔ נשלחה', 'kept' => '✔ נשמרה בדואר היוצא (המייל עוד לא מחובר)', 'failed' => '✖ נכשלה: ' . $r['error'],
            'no_recipients' => '✖ ' . $r['error']][$r['result']] ?? $r['result'];
    }
}

$channel = poagent_notify_channel();
$recent = poagent_notify_recent(40);
poagent_render_head('POAgent – נוטיפיקציות', 1100);
?>
<h2>נוטיפיקציות</h2>
<div class="poagent-nav"><a class="btn secondary" href="main_menu.php">← תפריט ראשי</a> <a class="btn secondary" href="users.php">👥 משתמשים והרשאות</a></div>
<?php if ($message): ?><p style="background:<?= str_starts_with($message, '✔') ? '#d4edda;color:#155724' : '#f8d7da;color:#721c24' ?>;padding:12px;border-radius:8px"><?= htmlspecialchars($message) ?></p><?php endif; ?>

<p style="background:<?= $channel === 'email' ? '#d4edda' : '#fff3cd' ?>;padding:12px;border-radius:8px">
    <?php if ($channel === 'email'): ?>
        📧 ההודעות נשלחות במייל מ-<b style="direction:ltr;display:inline-block"><?= htmlspecialchars(poagent_notify_config()['username']) ?></b>.
    <?php else: ?>
        📥 המייל עוד לא מחובר — ההודעות <b>נשמרות כאן בלבד</b> (בדואר היוצא למטה). לחיבור: קובץ <code>POAgent/notify_config.json</code> עם חשבון Gmail וסיסמת אפליקציה.
    <?php endif; ?>
    בעתיד: וואטסאפ, כשמטא תאשר.
</p>

<h3>רשימות תפוצה</h3>
<table>
    <tr><th>רשימה</th><th>מי ברשימה</th><th></th></tr>
    <?php foreach (POAGENT_NOTIFY_LISTS as $k => $label): $members = poagent_list_members($k); ?>
    <tr>
        <td><b><?= htmlspecialchars($label) ?></b><div class="muted" style="font-size:13px"><?= $k === 'purchasing_managers' ? 'כל מי שמסומן "מנהל רכש" (BOU)' : 'מסומנים ידנית במסך המשתמשים' ?></div></td>
        <td><?php if (!$members): ?><span class="muted">אין אף אחד — סמן במסך המשתמשים</span>
            <?php else: foreach ($members as $m): $e = poagent_user_email($m); ?>
                <div><?= htmlspecialchars($who($m)) ?> · <?= $e !== '' ? '<span style="direction:ltr;display:inline-block">' . htmlspecialchars($e) . '</span>' : '<span style="color:#a94400">אין מייל</span>' ?></div>
            <?php endforeach; endif; ?></td>
        <td><form method="post"><input type="hidden" name="action" value="test"><input type="hidden" name="list" value="<?= $k ?>">
            <button style="display:inline-block;width:auto;padding:8px 14px;font-size:15px;margin:0">שלח הודעת בדיקה</button></form></td>
    </tr>
    <?php endforeach; ?>
</table>

<h3>הודעות אחרונות</h3>
<?php if (!$recent): ?><p class="muted">עוד לא נשלחו הודעות.</p><?php else: ?>
<table style="font-size:14px">
    <tr><th>מתי</th><th>רשימה</th><th>נושא</th><th>נמענים</th><th>מה קרה</th></tr>
    <?php foreach ($recent as $r):
        $res = ['sent' => ['📧 נשלח במייל', '#155724'], 'kept' => ['📥 נשמר (מייל לא מחובר)', '#856404'], 'failed' => ['✖ נכשל', '#721c24'], 'no_recipients' => ['✖ אין נמענים', '#721c24']][$r['result']] ?? [$r['result'], '#333']; ?>
    <tr>
        <td style="white-space:nowrap"><?= htmlspecialchars($r['created']) ?></td>
        <td><?= htmlspecialchars(POAGENT_NOTIFY_LISTS[$r['list']] ?? ($r['list'] ?: '—')) ?></td>
        <td><details><summary><?= htmlspecialchars($r['subject']) ?></summary><div style="white-space:pre-wrap;margin-top:6px"><?= htmlspecialchars($r['text']) ?><?= $r['link'] !== '' ? "\n" . htmlspecialchars($r['link']) : '' ?></div></details></td>
        <td><?php foreach ($r['to'] as $t): ?><div><?= htmlspecialchars($who($t['user'])) ?><?= $t['email'] !== '' ? ' · <span style="direction:ltr;display:inline-block">' . htmlspecialchars($t['email']) . '</span>' : ' · <span style="color:#a94400">אין מייל</span>' ?></div><?php endforeach; ?></td>
        <td style="color:<?= $res[1] ?>"><?= htmlspecialchars($res[0]) ?><?= $r['error'] !== '' && $r['result'] !== 'no_recipients' ? '<div style="font-size:12px">' . htmlspecialchars($r['error']) . '</div>' : '' ?></td>
    </tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>
<?php poagent_render_foot(); ?>
