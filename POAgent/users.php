<?php
// users.php — manage POAgent's mobile users: Hebrew name, phone, role (FU / BOU).
// One screen over the two files that hold them, kept in step:
//   whatsapp_app/apps.json  poagent's allowed_senders — who the WhatsApp bot answers, and the name it greets
//   POAgent/user_roles.json phone → "fu" | "bou" (see lib/UserRoles.php)
// Also the desktop users' (user1/2/3) roles. This computer only — not via the
// mobile link (a forwarded request is refused).
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    http_response_code(403);
    exit('Available on this computer only.');
}
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/UserAccess.php';
require_once __DIR__ . '/lib/UserProfiles.php';
if (!empty($_SESSION['poagent_mobile'])) {
    http_response_code(403);
    exit('Available on the desktop only.');
}

define('POAGENT_APPS_FILE', __DIR__ . '/../whatsapp_app/apps.json');
define('POAGENT_ROLES_FILE', __DIR__ . '/user_roles.json');

function users_read_json(string $path): array
{
    $data = json_decode((string) @file_get_contents($path), true);
    if (!is_array($data)) throw new RuntimeException('לא ניתן לקרוא את ' . basename($path));
    return $data;
}

/** Write via a temp file + rename, so a reader never sees half a file. $indent: apps.json uses 2 spaces. */
function users_write_json(string $path, array $data, int $indent = 4): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($indent !== 4) {
        $json = preg_replace_callback('/^( +)/m', fn($m) => str_repeat(' ', intdiv(strlen($m[1]), 4) * $indent), $json);
        // Keep the hand-edited look: short lists and the sender rows on one line
        // (["972..."], { "number": "...", "name": "..." }); other objects as they are.
        $json = preg_replace_callback('/([\[{])\n\s*([^\[\]{}\n]*(?:\n\s*[^\[\]{}\n]+)*)\n\s*([\]}])/u', function ($m) {
            if ($m[1] === '{' && !str_starts_with($m[2], '"number"')) return $m[0];
            $inner = preg_replace('/,\n\s*/', ', ', $m[2]);
            $one = $m[1] === '{' ? "{ {$inner} }" : "[{$inner}]";
            return mb_strlen($one) <= 100 ? $one : $m[0];
        }, $json);
    }
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $json . "\n") === false || !rename($tmp, $path)) {
        throw new RuntimeException('שמירה נכשלה: ' . basename($path));
    }
}

/** 05X-XXXXXXX (dash / spaces optional, or already 9725…) → 9725XXXXXXXX, or null. */
function users_phone_to_id(string $phone): ?string
{
    $d = preg_replace('/\D/', '', $phone);
    if (preg_match('/^05\d{8}$/', $d)) return '972' . substr($d, 1);
    if (preg_match('/^9725\d{8}$/', $d)) return $d;
    return null;
}

function users_id_to_phone(string $id): string
{
    return preg_match('/^9725(\d)(\d{7})$/', $id, $m) ? "05{$m[1]}-{$m[2]}" : $id;
}

function users_valid_name(string $name): bool
{
    return mb_strlen($name) >= 2 && mb_strlen($name) <= 30 && preg_match('/^[\p{Hebrew}\s\'"׳״.\-]+$/u', $name)
        && preg_match('/\p{Hebrew}/u', $name);
}

/** The poagent app's index in apps.json. */
function users_app_index(array $apps): int
{
    foreach ($apps['apps'] ?? [] as $i => $app) {
        if (($app['id'] ?? '') === 'poagent') return $i;
    }
    throw new RuntimeException('האפליקציה poagent לא נמצאה ב-apps.json');
}

/** The row's מנהל רכש / מייל / רשימות (lib/UserProfiles.php), from the posted form. */
function users_save_profile(string $id): void
{
    poagent_profile_save($id, !empty($_POST['pm']), (string) ($_POST['email'] ?? ''), (array) ($_POST['lists'] ?? []));
}

function users_profile_note(string $id): string
{
    $p = poagent_profile($id);
    $bits = [];
    if (!empty($p['pm'])) $bits[] = poagent_is_bou($id) ? 'מנהל רכש' : 'מנהל רכש — לא פעיל: רק BOU יכול להיות מנהל רכש';
    if (!empty($p['email'])) $bits[] = $p['email'];
    return $bits ? ' · ' . implode(' · ', $bits) : '';
}

$message = $error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // One writer at a time (two tabs saving together).
    $lock = fopen(sys_get_temp_dir() . '/poagent_users.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        $apps  = users_read_json(POAGENT_APPS_FILE);
        $roles = users_read_json(POAGENT_ROLES_FILE);
        $ai    = users_app_index($apps);
        $senders = $apps['apps'][$ai]['allowed_senders'] ?? [];
        $action  = $_POST['action'] ?? '';
        $role    = ($_POST['role'] ?? '') === 'bou' ? 'bou' : 'fu';
        $name    = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['name'] ?? '')));

        if ($action === 'wa_mode') {
            // The WhatsApp ordering benchmark method for this phone. The open
            // conversation is closed, so the next message starts in the new method.
            $id = (string) ($_POST['id'] ?? '');
            if (!preg_match('/^9725\d{8}$/', $id)) throw new RuntimeException('משתמש לא מוכר');
            $mode = (string) ($_POST['wa_mode'] ?? '');
            poagent_access_set_wa_mode($id, $mode);
            require_once __DIR__ . '/whatsapp/bot.php';
            $session = WaSessionStore::get($id);
            if (!empty($session['data']['bench'])) poagent_bench_finish($id, $session['data']['bench'], 'abandoned');
            WaSessionStore::clear($id);
            $who = trim((string) ($_POST['who'] ?? '')) ?: users_id_to_phone($id);
            $message = "וואטסאפ של {$who}: " . POAGENT_WA_MODES[$mode] . ' — מההודעה הבאה שלו';
        } elseif (in_array($action, ['disconnect', 'block', 'unblock', 'clear_fails'], true)) {
            $id = (string) ($_POST['id'] ?? '');
            if (!in_array($id, POAGENT_USERS, true) && !preg_match('/^9725\d{8}$/', $id)) throw new RuntimeException('משתמש לא מוכר');
            $who = trim((string) ($_POST['who'] ?? '')) ?: users_id_to_phone($id);
            if ($action === 'clear_fails') {
                poagent_access_clear_fails($id);
                $message = "הנעילה של {$who} הוסרה — אפשר לשלוח קוד כניסה שוב";
            } elseif ($action === 'disconnect') {
                poagent_access_disconnect($id);
                $message = "{$who} נותק — יוכל להיכנס שוב עם קישור חדש";
            } else {
                poagent_access_set_blocked($id, $action === 'block');
                $message = $action === 'block' ? "{$who} נחסם — נותק, והבוט לא ישלח לו קישור כניסה" : "החסימה של {$who} בוטלה";
            }
        } elseif ($action === 'desktop_role') {
            $id = (string) ($_POST['id'] ?? '');
            if (!in_array($id, POAGENT_USERS, true)) throw new RuntimeException('משתמש לא מוכר');
            $roles[$id] = $role;
            users_write_json(POAGENT_ROLES_FILE, $roles);
            users_save_profile($id);
            $message = "{$id} עודכן: " . strtoupper($role) . users_profile_note($id);
        } else {
            $id = $action === 'add' ? users_phone_to_id((string) ($_POST['phone'] ?? '')) : (string) ($_POST['id'] ?? '');
            if (!$id || !preg_match('/^9725\d{8}$/', $id)) throw new RuntimeException('מספר טלפון לא תקין — בפורמט 05X-XXXXXXX');
            $pos = null;
            foreach ($senders as $i => $s) {
                if ((is_array($s) ? ($s['number'] ?? '') : (string) $s) === $id) $pos = $i;
            }

            if ($action === 'delete') {
                if ($pos !== null) array_splice($senders, $pos, 1);
                unset($roles[$id]);
                poagent_profile_save($id, false, '', []);
                $message = 'המשתמש ' . users_id_to_phone($id) . ' הוסר — הבוט לא יענה לו יותר';
            } else {
                if (!users_valid_name($name)) throw new RuntimeException('שם לא תקין — שם בעברית, 2–30 תווים');
                if ($action === 'add' && $pos !== null) throw new RuntimeException('המספר ' . users_id_to_phone($id) . ' כבר קיים ברשימה');
                $entry = ['number' => $id, 'name' => $name];
                if ($pos === null) $senders[] = $entry; else $senders[$pos] = $entry;
                $roles[$id] = $role;
                users_save_profile($id);
                $message = ($action === 'add' ? 'נוסף: ' : 'עודכן: ') . "{$name} · " . users_id_to_phone($id) . ' · ' . strtoupper($role) . users_profile_note($id);
            }
            $apps['apps'][$ai]['allowed_senders'] = array_values($senders);
            users_write_json(POAGENT_APPS_FILE, $apps, 2);
            users_write_json(POAGENT_ROLES_FILE, $roles);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// The list: everyone the bot answers, plus any phone that has a role but isn't answered.
$users = [];
$roles = [];
try {
    $apps  = users_read_json(POAGENT_APPS_FILE);
    $roles = users_read_json(POAGENT_ROLES_FILE);
    foreach ($apps['apps'][users_app_index($apps)]['allowed_senders'] ?? [] as $s) {
        $id = is_array($s) ? (string) ($s['number'] ?? '') : (string) $s;
        $users[$id] = ['name' => is_array($s) ? (string) ($s['name'] ?? '') : '', 'allowed' => true];
    }
    foreach ($roles as $id => $r) {
        if (preg_match('/^9725\d{8}$/', (string) $id) && !isset($users[$id])) $users[$id] = ['name' => '', 'allowed' => false];
    }
} catch (Throwable $e) {
    $error = $error ?: $e->getMessage();
}
$roleOf = fn($id) => strtolower((string) ($roles[$id] ?? '')) === 'bou' ? 'bou' : 'fu';
$roleSelect = fn($current, $form) => '<select form="' . htmlspecialchars($form) . '" name="role" style="margin:0;padding:8px;font-size:16px">'
    . '<option value="fu"' . ($current === 'fu' ? ' selected' : '') . '>FU – שטח</option>'
    . '<option value="bou"' . ($current === 'bou' ? ' selected' : '') . '>BOU – משרד</option></select>';

// מנהל רכש / מייל / רשימות תפוצה (lib/UserProfiles.php) — saved with the row's שמור.
$profileCells = function (string $id, string $form): string {
    $p = poagent_profile($id);
    $f = htmlspecialchars($form);
    // Ticking / unticking saves the row at once (people ticked it and left without "שמור"). Only a BOU can be a
    // purchasing manager: for an FU the row's role must be BOU too — asked before saving.
    $bou = poagent_is_bou($id);
    $onChange = $bou
        ? "document.getElementById('{$f}').requestSubmit()"
        : "if (this.checked && document.querySelector('select[form=&quot;{$f}&quot;][name=role]')?.value !== 'bou') { alert('מנהל רכש חייב להיות BOU — שנה קודם את התפקיד בשורה ל-BOU (ואז זה יישמר יחד).'); this.checked = false; return; } document.getElementById('{$f}').requestSubmit()";
    $html = '<td style="text-align:center"><input form="' . $f . '" type="checkbox" name="pm" value="1"' . (!empty($p['pm']) ? ' checked' : '')
        . ' onchange="' . $onChange . '"'
        . ' style="width:20px;height:20px;margin:0" title="' . ($bou ? 'מנהל רכש — נשמר מיד' : 'מנהל רכש — רק למשתמש BOU: שנה קודם את התפקיד ל-BOU') . '"></td>';
    $html .= '<td><input form="' . $f . '" type="email" name="email" value="' . htmlspecialchars((string) ($p['email'] ?? '')) . '" placeholder="מייל" style="margin:0;padding:8px;font-size:15px;direction:ltr;min-width:190px"></td>';
    $html .= '<td style="white-space:nowrap;font-size:14px">';
    foreach (POAGENT_NOTIFY_LISTS as $k => $label) {
        if ($k === 'purchasing_managers') continue;
        $html .= '<label style="display:block"><input form="' . $f . '" type="checkbox" name="lists[]" value="' . $k . '"' . (in_array($k, (array) ($p['lists'] ?? []), true) ? ' checked' : '') . ' style="width:auto;margin:0 0 0 4px">' . htmlspecialchars($label) . '</label>';
    }
    return $html . '</td>';
};

// Connection status (lib/UserAccess.php), in Israel time.
$access = poagent_access_read();
$ilTime = function (int $t): string {
    $d = (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Asia/Jerusalem'));
    $today = (new DateTime('now', new DateTimeZone('Asia/Jerusalem')))->format('Y-m-d');
    return $d->format('Y-m-d') === $today ? 'היום ' . $d->format('H:i') : $d->format('d/m H:i');
};
$statusCell = function (string $id) use ($access, $ilTime): string {
    $s = poagent_access_status($id, $access);
    $badge = [
        'blocked'   => ['⛔ חסום', '#f8d7da', '#721c24'],
        'active'    => ['🟢 פעיל עכשיו', '#d4edda', '#155724'],
        'connected' => ['🟡 מחובר', '#fff3cd', '#856404'],
        'off'       => ['⚪ לא מחובר', '#eef1f4', '#555'],
    ][$s['state']];
    $out = "<span style=\"background:{$badge[1]};color:{$badge[2]};padding:3px 8px;border-radius:10px;white-space:nowrap\">{$badge[0]}</span>";
    $lines = [];
    if ($s['state'] === 'blocked') $lines[] = 'מ-' . $ilTime((int) $s['blockedAt']);
    if ($s['seen']) $lines[] = 'פעילות אחרונה: ' . $ilTime($s['seen']) . ($s['device'] === 'mobile' ? ' · טלפון' : ' · מחשב');
    if ($s['sessions'] > 1) $lines[] = "{$s['sessions']} חיבורים פתוחים";
    if ($s['remembered']) $lines[] = 'נשאר מחובר במחשב' . ($s['remembered'] > 1 ? " ({$s['remembered']} דפדפנים)" : '') . ' — עד יציאה או 30 יום';
    if ($s['fails'] >= POAGENT_CODE_MAX_FAILS) {
        $lines[] = "<b style=\"color:#a94400\">🔒 נעול לכניסה במחשב — {$s['fails']} קודים שגויים ב-10 דקות (נפתח לבד אחרי 10 דקות)</b>";
    } elseif ($s['fails']) {
        $lines[] = "{$s['fails']} קודים שגויים ב-10 הדקות האחרונות";
    }
    if ($s['linkValid']) $lines[] = 'קישור כניסה בתוקף (נשלח ' . $ilTime($s['link']) . ')';
    elseif ($s['link'] && !$s['seen']) $lines[] = 'קישור אחרון נשלח ' . $ilTime($s['link']);
    if ($lines) $out .= '<div class="muted" style="font-size:13px;margin-top:4px">' . implode('<br>', $lines) . '</div>';
    return $out;
};
$accessButtons = function (string $id, string $who) use ($access): string {
    $s = poagent_access_status($id, $access);
    $form = 'a_' . preg_replace('/\W/', '', $id);
    $btn = 'display:inline-block;width:auto;padding:6px 10px;font-size:14px;margin:2px 0';
    $who = htmlspecialchars($who);
    $html = "<form id=\"{$form}\" method=\"post\"><input type=\"hidden\" name=\"id\" value=\"" . htmlspecialchars($id) . "\">"
        . "<input type=\"hidden\" name=\"who\" value=\"{$who}\"></form>";
    if ($s['state'] === 'blocked') {
        return $html . "<button form=\"{$form}\" name=\"action\" value=\"unblock\" style=\"{$btn};background:#2e7d32\">בטל חסימה</button>";
    }
    if ($s['fails'] >= POAGENT_CODE_MAX_FAILS) {
        $html .= "<button form=\"{$form}\" name=\"action\" value=\"clear_fails\" style=\"{$btn};background:#d68910\">🔓 שחרר נעילה</button> ";
    }
    if ($s['sessions'] || $s['linkValid'] || $s['remembered']) {
        $html .= "<button form=\"{$form}\" name=\"action\" value=\"disconnect\" style=\"{$btn};background:#7f8c8d\""
            . " onclick=\"return confirm('לנתק את {$who}? יוכל להיכנס שוב עם קישור חדש.')\">נתק</button> ";
    }
    return $html . "<button form=\"{$form}\" name=\"action\" value=\"block\" style=\"{$btn};background:#c0392b\""
        . " onclick=\"return confirm('לחסום את {$who}? הוא ינותק מיד, והבוט לא ישלח לו קישור כניסה עד שתבטל את החסימה.')\">חסום</button>";
};

// What the WhatsApp bot does for this phone: the login link, or a benchmark ordering method (saved on change).
$waModeSelect = function (string $id, string $who) use ($access): string {
    $current = (string) ($access['wa_mode'][$id] ?? '');
    $form = 'w_' . preg_replace('/\W/', '', $id);
    $html = "<form id=\"{$form}\" method=\"post\"><input type=\"hidden\" name=\"action\" value=\"wa_mode\">"
        . '<input type="hidden" name="id" value="' . htmlspecialchars($id) . '"><input type="hidden" name="who" value="' . htmlspecialchars($who) . '"></form>'
        . "<select form=\"{$form}\" name=\"wa_mode\" onchange=\"this.form.submit()\" style=\"margin:0;padding:6px;font-size:14px"
        . ($current !== '' ? ';background:#fff3cd' : '') . '">';
    foreach (POAGENT_WA_MODES as $k => $label) {
        $html .= '<option value="' . $k . '"' . ($k === $current ? ' selected' : '') . '>' . htmlspecialchars($label) . '</option>';
    }
    return $html . '</select>';
};

poagent_render_head('POAgent – משתמשים', 1640);
?>
<style>
    /* the users tables are wide: a wider card, less side padding, and a scroll inside the card (never past it) */
    .card { padding: 34px 20px; max-width: 98vw; }
    .utable table { font-size: 15px; }
    .utable td, .utable th { padding: 6px 7px; }
    .utable { overflow-x: auto; margin-bottom: 24px; }
    .utable table { margin-bottom: 0; }
    .utable td.conn { min-width: 150px; max-width: 200px; white-space: normal; }
    .utable input[name=name] { min-width: 110px; }
    .utable select[name=role] { min-width: 128px; }
    .utable input[name=email] { min-width: 180px; }
    .utable td label { white-space: nowrap; }
</style>
<h2>משתמשים</h2>
<div class="poagent-nav"><a class="btn secondary" href="main_menu.php">← תפריט ראשי</a></div>

<?php if ($message): ?><p style="background:#d4edda;color:#155724;padding:12px;border-radius:8px">✔ <?= htmlspecialchars($message) ?></p><?php endif; ?>
<?php if ($error): ?><p style="background:#f8d7da;color:#721c24;padding:12px;border-radius:8px">✖ <?= htmlspecialchars($error) ?></p><?php endif; ?>

<p class="muted">
    <b>FU</b> (שטח) — יוצר הזמנות ומצלם תעודות משלוח. <b>BOU</b> (משרד) — גם מריץ OCR, בודק וסוגר.<br>
    <b>מנהל רכש</b> (רק BOU) — מאשר הזמנות של אחרים; ההזמנות שלו מאושרות בעצמן. <b>מייל</b> ו<b>נוטיפיקציות</b> — לאן נשלחות ההודעות (<a href="notifications.php">נוטיפיקציות</a>).<br>
    משתמש בטלפון נכנס דרך וואטסאפ למספר של POAgent (052-2649555) — הבוט עונה רק למספרים ברשימה, ופונה אליהם בשם שכאן.
</p>

<h3>משתמשי טלפון</h3>
<div class="utable"><table>
    <tr><th>שם</th><th>טלפון</th><th>תפקיד</th><th title="רק BOU">מנהל רכש</th><th>מייל</th><th>נוטיפיקציות</th><th></th><th>חיבור</th><th></th><th title="מה הבוט עושה כשהמשתמש כותב לו">וואטסאפ</th></tr>
    <?php foreach (array_keys($users) as $n => $id): $u = $users[$id]; $fid = "u{$n}"; ?>
        <tr>
                <td><form id="<?= $fid ?>" method="post"><input type="hidden" name="id" value="<?= htmlspecialchars($id) ?>"></form>
                    <input form="<?= $fid ?>" type="text" name="name" value="<?= htmlspecialchars($u['name']) ?>" style="margin:0;padding:8px;font-size:16px" required>
                    <?php if (!$u['allowed']): ?><div class="muted">לא ברשימת הבוט — שמירה תוסיף אותו</div><?php endif; ?></td>
                <td style="direction:ltr;text-align:right;white-space:nowrap"><?= htmlspecialchars(users_id_to_phone($id)) ?></td>
                <td><?= $roleSelect($roleOf($id), $fid) ?></td>
                <?= $profileCells($id, $fid) ?>
                <td style="white-space:nowrap">
                    <button form="<?= $fid ?>" type="submit" name="action" value="save" style="display:inline-block;width:auto;padding:8px 14px;font-size:15px;margin:0">שמור</button>
                    <button form="<?= $fid ?>" type="submit" name="action" value="delete" formnovalidate style="display:inline-block;width:auto;padding:8px 14px;font-size:15px;margin:0;background:#c0392b"
                        onclick="return confirm('להסיר את <?= htmlspecialchars(addslashes($u['name'] ?: users_id_to_phone($id))) ?>? הבוט לא יענה לו יותר.')">הסר</button>
                </td>
                <td class="conn"><?= $statusCell($id) ?></td>
                <td style="white-space:nowrap"><?= $accessButtons($id, $u['name'] ?: users_id_to_phone($id)) ?></td>
                <td><?= $waModeSelect($id, $u['name'] ?: users_id_to_phone($id)) ?></td>
        </tr>
    <?php endforeach; ?>
    <tr style="background:#f6f9fc">
            <td><form id="uadd" method="post"></form><input form="uadd" type="text" name="name" placeholder="שם בעברית" style="margin:0;padding:8px;font-size:16px" required></td>
            <td><input form="uadd" type="text" name="phone" placeholder="05X-XXXXXXX" pattern="\s*05\d-?\s*\d{7}\s*" title="05X-XXXXXXX"
                style="margin:0;padding:8px;font-size:16px;direction:ltr;text-align:right" required></td>
            <td><?= $roleSelect('fu', 'uadd') ?></td>
            <?= $profileCells('', 'uadd') ?>
            <td><button form="uadd" type="submit" name="action" value="add" style="display:inline-block;width:auto;padding:8px 14px;font-size:15px;margin:0;background:#2e7d32">➕ הוסף</button></td>
            <td></td><td></td><td></td>
    </tr>
</table></div>

<h3>משתמשי מחשב</h3>
<div class="utable"><table>
    <tr><th>משתמש</th><th>תפקיד</th><th title="רק BOU">מנהל רכש</th><th>מייל</th><th>נוטיפיקציות</th><th></th><th>חיבור</th><th></th></tr>
    <?php foreach (POAGENT_USERS as $id): ?>
        <tr>
                <td><form id="d_<?= htmlspecialchars($id) ?>" method="post"><input type="hidden" name="action" value="desktop_role">
                    <input type="hidden" name="id" value="<?= htmlspecialchars($id) ?>"></form><?= htmlspecialchars($id) ?></td>
                <td><?= $roleSelect($roleOf($id), "d_$id") ?></td>
                <?= $profileCells($id, "d_$id") ?>
                <td><button form="d_<?= htmlspecialchars($id) ?>" type="submit" style="display:inline-block;width:auto;padding:8px 14px;font-size:15px;margin:0">שמור</button></td>
                <td class="conn"><?= $statusCell($id) ?></td>
                <td style="white-space:nowrap"><?= $accessButtons($id, $id) ?></td>
        </tr>
    <?php endforeach; ?>
</table></div>

<?php
// Recent logins — read from the login log (lib/UserAccess.php: poagent_login_log), last 7 days.
$logUser = (string) ($_GET['log_user'] ?? '');
$logUser = isset($users[$logUser]) || in_array($logUser, POAGENT_USERS, true) ? $logUser : '';
$logRows = poagent_login_log_recent(50, $logUser !== '' ? $logUser : null);
$whoName = fn($id) => ($users[$id]['name'] ?? '') !== '' ? $users[$id]['name'] : ($id === '' ? '—' : users_id_to_phone($id));
$kindHe = ['m_link' => 'קישור בטלפון', 'desktop_code' => 'קוד במחשב', 'desktop_fallback' => 'user1/2/3', 'remember' => 'מחשב זכור',
    'session' => 'חיבור', 'logout' => 'יציאה'];
$resultHe = [
    'ok' => ['✔ נכנס', '#155724'], 'code_ok' => ['✔ קוד התקבל', '#155724'], 'opened' => ['נפתח', '#555'], 'reopen' => ['✔ כבר מחובר', '#155724'],
    'preview' => ['סורק תצוגה מקדימה (נחסם)', '#888'], 'used' => ['✖ הקישור כבר שימש', '#a94400'],
    'expired_or_invalid' => ['✖ פג תוקף / לא תקין', '#a94400'], 'no_token' => ['✖ בלי קישור', '#a94400'],
    'code_invalid' => ['✖ קוד שגוי / פג תוקף', '#a94400'], 'code_limited' => ['🔒 יותר מדי קודים שגויים', '#a94400'],
    'blocked' => ['⛔ חסום', '#721c24'], 'refused' => ['⛔ נדחה', '#721c24'],
    'closed_blocked' => ['⛔ נותק — חסום', '#721c24'], 'closed_disconnected' => ['נותק (נתק)', '#a94400'],
];
$deviceOf = function (string $ua): string {
    if (preg_match('/facebookexternalhit|facebot|bot\b|crawler|spider|preview/i', $ua)) return 'סורק';
    if ($ua === '') return '—';
    $os = preg_match('/iPhone|iPad/i', $ua) ? 'iPhone' : (preg_match('/Android/i', $ua) ? 'Android' : (preg_match('/Windows/i', $ua) ? 'Windows' : (preg_match('/Mac OS/i', $ua) ? 'Mac' : '')));
    $br = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/Chrome\//', $ua) ? 'Chrome' : (preg_match('/Safari\//', $ua) ? 'Safari' : (preg_match('/Firefox\//', $ua) ? 'Firefox' : '')));
    return trim("{$os} {$br}") ?: mb_substr($ua, 0, 30);
};
$ilLog = function (string $ts) {
    $d = DateTime::createFromFormat('Y-m-d H:i:s', $ts, new DateTimeZone('Asia/Jerusalem'));
    if (!$d) return $ts;
    return $d->format('Y-m-d') === (new DateTime('now', new DateTimeZone('Asia/Jerusalem')))->format('Y-m-d') ? 'היום ' . $d->format('H:i:s') : $d->format('d/m H:i:s');
};
?>
<h3 id="log">כניסות אחרונות</h3>
<form method="get" action="users.php#log" style="display:flex;gap:8px;align-items:center;margin-bottom:8px">
    <select name="log_user" onchange="this.form.submit()" style="margin:0;padding:8px;font-size:15px;width:auto">
        <option value="">כל המשתמשים</option>
        <?php foreach (array_merge(array_keys($users), POAGENT_USERS) as $id): ?>
            <option value="<?= htmlspecialchars($id) ?>"<?= $logUser === (string) $id ? ' selected' : '' ?>><?= htmlspecialchars($whoName((string) $id)) ?></option>
        <?php endforeach; ?>
    </select>
    <span class="muted" style="font-size:14px">50 האחרונות, משבוע אחרון · מהיומן POAgent/logs/login_*.log</span>
</form>
<?php if (!$logRows): ?>
    <p class="muted">אין כניסות ביומן<?= $logUser !== '' ? ' למשתמש הזה' : '' ?> בשבוע האחרון.</p>
<?php else: ?>
<table style="font-size:14px">
    <tr><th>מתי</th><th>משתמש</th><th>דרך</th><th>תוצאה</th><th>מכשיר</th><th>IP</th></tr>
    <?php foreach ($logRows as $e): $r = $resultHe[$e['result'] ?? ''] ?? [(string) ($e['result'] ?? ''), '#333']; ?>
        <tr<?= ($e['result'] ?? '') === 'preview' ? ' style="opacity:.55"' : '' ?>>
            <td style="white-space:nowrap"><?= htmlspecialchars($ilLog((string) ($e['ts'] ?? ''))) ?></td>
            <td><?= htmlspecialchars($whoName((string) ($e['user'] ?? ''))) ?></td>
            <td><?= htmlspecialchars($kindHe[$e['kind'] ?? ''] ?? (string) ($e['kind'] ?? '')) ?></td>
            <td style="color:<?= $r[1] ?>"><?= htmlspecialchars($r[0]) ?></td>
            <td title="<?= htmlspecialchars((string) ($e['ua'] ?? '')) ?>"><?= htmlspecialchars($deviceOf((string) ($e['ua'] ?? ''))) ?></td>
            <td style="direction:ltr;text-align:right;font-size:12px" class="muted"><?= htmlspecialchars(in_array($e['ip'] ?? '', ['::1', '127.0.0.1'], true) ? 'המחשב הזה' : (string) ($e['ip'] ?? '')) ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>

<?php poagent_render_foot(); ?>
