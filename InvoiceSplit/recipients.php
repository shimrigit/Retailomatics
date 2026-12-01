<?php
// The customers who get their monthly invoice, and how (מייל / וואטסאפ / לא לשלוח) — the send list of InvoiceSplit.
// Stored in configDir/<shop>_invoice_recipients.json (git-ignored). This computer only.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    http_response_code(403);
    exit('Available on this computer only.');
}
require_once __DIR__ . '/send_lib.php';

$shop = array_key_exists($_REQUEST['shop'] ?? '', IS_SHOPS) ? $_REQUEST['shop'] : array_key_first(IS_SHOPS);
$back = (string) ($_REQUEST['back'] ?? '');
$message = $error = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        $list = is_recipients_load($shop);
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'import') {
            if ($list) throw new RuntimeException('הרשימה כבר קיימת — הייבוא מהאקסל הוא רק לפעם הראשונה');
            $list = is_recipients_import($shop);
            is_recipients_save($shop, $list);
            $message = count($list) . ' לקוחות יובאו מהאקסל';
        } elseif (in_array($action, ['save', 'add'], true)) {
            $no = trim((string) ($_POST['no'] ?? ''));
            if (!preg_match('/^\d{3,}$/', $no)) throw new RuntimeException('מספר לקוח לא תקין');
            if ($action === 'add' && isset($list[$no])) throw new RuntimeException("לקוח $no כבר ברשימה");
            [$row, $err] = is_recipient_clean($_POST);
            if ($err) throw new RuntimeException("לקוח $no: " . implode(' · ', $err));
            $row['updated'] = date('Y-m-d H:i:s');
            $list[$no] = $row;
            is_recipients_save($shop, $list);
            $message = ($action === 'add' ? 'נוסף' : 'עודכן') . ": $no {$row['name']} — " . IS_CHANNELS[$row['channel']];
        } elseif ($action === 'delete') {
            $no = (string) ($_POST['no'] ?? '');
            if (!isset($list[$no])) throw new RuntimeException('הלקוח לא ברשימה');
            $name = $list[$no]['name'];
            unset($list[$no]);
            is_recipients_save($shop, $list);
            $message = "הוסר מהרשימה: $no $name";
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
$list = is_recipients_load($shop);
$folders = is_customer_folders(IS_ARCHIVE . "/$shop/Collection/" . date('Y') . '/ShopCustomersCollection');
$counts = array_count_values(array_column($list, 'channel'));
?>
<!DOCTYPE html>
<html lang="he" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>רשימת שליחת חשבוניות</title>
<link href="https://fonts.googleapis.com/css2?family=Heebo:wght@400;500;700;800&display=swap" rel="stylesheet">
<style>
    :root { --navy: #0B1F3A; --gold: #C8922A; --light: #F4F6FA; --border: #D8DDE7; --gray: #6B7A8D; --ok: #1f7a4a; --bad: #b3261e; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: "Heebo", Arial, sans-serif; background: var(--light); color: var(--navy); }
    header { background: linear-gradient(160deg, #0B1F3A, #112244 55%, #0D2A52); color: #fff; padding: 22px clamp(16px, 4vw, 48px); border-right: 5px solid var(--gold); }
    header h1 { margin: 0; font-size: 26px; font-weight: 800; }
    header a { color: #E0A93A; font-size: 14px; text-decoration: none; margin-left: 14px; }
    main { max-width: 1400px; margin: 0 auto; padding: 22px clamp(16px, 4vw, 48px) 60px; }
    section { background: #fff; border: 1px solid var(--border); border-radius: 4px; padding: 18px 20px; margin-bottom: 18px; overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font-size: 15px; }
    th, td { border-bottom: 1px solid var(--border); padding: 6px; text-align: right; vertical-align: middle; }
    th { background: var(--light); }
    input, select { font: inherit; font-size: 15px; padding: 6px 8px; border: 1px solid var(--border); border-radius: 4px; width: 100%; }
    input.ltr { direction: ltr; text-align: right; }
    button { font: inherit; font-size: 14px; padding: 6px 12px; border: 0; border-radius: 4px; cursor: pointer; background: var(--navy); color: #fff; white-space: nowrap; }
    button.del { background: #fff; color: var(--bad); border: 1px solid #e3b4b0; }
    button.add { background: var(--gold); }
    .muted { color: var(--gray); font-size: 13px; }
    .msg { padding: 10px 14px; border-radius: 4px; margin-bottom: 14px; }
    .msg.ok { background: #e5f6ec; color: var(--ok); } .msg.bad { background: #fdecea; color: var(--bad); }
    tr.none td { opacity: .55; }
    .warn { color: #a15c00; font-size: 12px; }
</style>
</head>
<body>
<header>
    <h1>רשימת שליחת חשבוניות — <?= is_h(IS_SHOPS[$shop]['label']) ?></h1>
    <a href="<?= is_h($back !== '' ? $back : 'index.php') ?>">← חלוקת חשבוניות</a><a href="../Portal/">פורטל</a>
</header>
<main>
<?php if ($message): ?><div class="msg ok">✔ <?= is_h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="msg bad">✘ <?= is_h($error) ?></div><?php endif; ?>

<section>
    <p style="margin-top:0">רק הלקוחות כאן מקבלים את החשבונית החודשית — כל אחד בערוץ שנבחר לו. <span class="muted"><?= count($list) ?> לקוחות · <?= (int) ($counts['email'] ?? 0) ?> במייל · <?= (int) ($counts['whatsapp'] ?? 0) ?> בוואטסאפ · <?= (int) ($counts['none'] ?? 0) ?> לא לשלוח</span></p>
    <?php if (!$list): ?>
        <form method="post"><input type="hidden" name="shop" value="<?= is_h($shop) ?>"><button name="action" value="import">ייבוא ראשוני מהאקסל</button></form>
        <p class="muted" style="direction:ltr;text-align:right"><?= is_h(IS_RECIPIENTS_XLSX[$shop] ?? '') ?></p>
    <?php endif; ?>
    <table>
        <tr><th style="width:80px">לקוח</th><th>שם (כפי שיופיע בנושא המייל)</th><th>איש קשר</th><th style="width:140px">טלפון</th><th>מייל</th><th style="width:130px">ערוץ</th><th style="width:150px"></th></tr>
        <?php foreach ($list as $no => $c): $f = 'r' . $no; ?>
        <tr class="<?= $c['channel'] === 'none' ? 'none' : '' ?>">
            <td><b><?= is_h($no) ?></b><form id="<?= $f ?>" method="post"><input type="hidden" name="shop" value="<?= is_h($shop) ?>"><input type="hidden" name="no" value="<?= is_h($no) ?>"><input type="hidden" name="back" value="<?= is_h($back) ?>"></form>
                <?php if (!isset($folders[$no])): ?><div class="warn">אין תיקיית לקוח</div><?php endif; ?></td>
            <td><input form="<?= $f ?>" name="name" value="<?= is_h($c['name']) ?>" required>
                <?php if (isset($folders[$no]) && is_safe_name($folders[$no]) !== is_safe_name($c['name'])): ?><div class="muted">בתיקייה: <?= is_h($folders[$no]) ?></div><?php endif; ?></td>
            <td><input form="<?= $f ?>" name="contact" value="<?= is_h($c['contact']) ?>"></td>
            <td><input form="<?= $f ?>" name="phone" class="ltr" value="<?= is_h($c['phone']) ?>" placeholder="05X-XXXXXXX"></td>
            <td><input form="<?= $f ?>" name="email" class="ltr" type="email" value="<?= is_h($c['email']) ?>"></td>
            <td><select form="<?= $f ?>" name="channel"><?php foreach (IS_CHANNELS as $k => $l): ?><option value="<?= $k ?>"<?= $k === $c['channel'] ? ' selected' : '' ?>><?= is_h($l) ?></option><?php endforeach; ?></select></td>
            <td><button form="<?= $f ?>" name="action" value="save">שמור</button>
                <button form="<?= $f ?>" class="del" name="action" value="delete" formnovalidate onclick="return confirm('להסיר את <?= is_h(addslashes($no . ' ' . $c['name'])) ?> מרשימת השליחה?')">הסר</button></td>
        </tr>
        <?php endforeach; ?>
        <tr style="background:#fbf7ee">
            <td><form id="radd" method="post"><input type="hidden" name="shop" value="<?= is_h($shop) ?>"><input type="hidden" name="back" value="<?= is_h($back) ?>"></form>
                <input form="radd" name="no" class="ltr" placeholder="מספר" required pattern="\d{3,}"></td>
            <td><input form="radd" name="name" placeholder="שם הלקוח" required></td>
            <td><input form="radd" name="contact" placeholder="איש קשר"></td>
            <td><input form="radd" name="phone" class="ltr" placeholder="05X-XXXXXXX"></td>
            <td><input form="radd" name="email" class="ltr" type="email" placeholder="מייל"></td>
            <td><select form="radd" name="channel"><?php foreach (IS_CHANNELS as $k => $l): ?><option value="<?= $k ?>"><?= is_h($l) ?></option><?php endforeach; ?></select></td>
            <td><button form="radd" class="add" name="action" value="add">➕ הוסף לקוח</button></td>
        </tr>
    </table>
</section>
</main>
</body>
</html>
