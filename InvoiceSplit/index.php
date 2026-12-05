<?php
// חלוקת חשבוניות — the month's draft check (מהלך סרק: who is over 5,000, the ranges for the real run) and the
// real run's split into InvoicePull, with every check. Reads/writes Z: — this computer only.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    http_response_code(403);
    exit('Available on this computer only.');
}
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/send_lib.php';
set_time_limit(600);
ini_set('memory_limit', '1G');

$shop = array_key_exists($_REQUEST['shop'] ?? '', IS_SHOPS) ? $_REQUEST['shop'] : array_key_first(IS_SHOPS);
$prev = new DateTime('first day of last month');
$year = (int) ($_REQUEST['year'] ?? $prev->format('Y'));
$month = (int) ($_REQUEST['month'] ?? $prev->format('n'));
if ($month < 1 || $month > 12 || $year < 2024 || $year > 2100) { $year = (int) $prev->format('Y'); $month = (int) $prev->format('n'); }
$dirs = is_month_dirs($shop, $year, $month);
$excluded = IS_SHOPS[$shop]['noRealInvoice'] ?? [];
$mHe = IS_MONTHS[$month][1];

$error = null; $files = []; $plan = null; $written = null; $summaryFile = null; $made = null; $logWarn = null;
// Step 0: the month's folder — <MM>_<Month>\Invoices_<Month> (as the earlier months)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'mkdir' && !$dirs['invoices']) {
    $new = $dirs['month'] . '/Invoices_' . IS_MONTHS[$month][0];
    if (!is_dir(dirname($dirs['month'])) ) $error = 'תיקיית השנה לא קיימת: ' . dirname($dirs['month']);
    elseif (!is_dir($new) && !mkdir($new, 0777, true)) $error = "לא ניתן ליצור את $new";
    else {
        $made = $new; $dirs = is_month_dirs($shop, $year, $month);
        $logWarn = is_log_add(is_log_paths($dirs, $mHe, $year), 'יצירת תיקיית חודש', "נוצרה התיקייה $new");
    }
}
try {
    if ($dirs['invoices']) {
        foreach (glob($dirs['invoices'] . '/*.pdf') ?: [] as $p) $files[] = is_read_pdf($p);
        usort($files, fn($a, $b) => [$a['kind'] !== 'draft', $a['name']] <=> [$b['kind'] !== 'draft', $b['name']]);
        $plan = is_plan($shop, $year, $month, $files, is_customer_folders($dirs['customers']));
    }
    if ($plan && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'write') {
        $written = is_write_pull($plan['invoices'], $dirs['pull']);
        // check every file written against the invoice it should hold
        $byFile = array_column($plan['invoices'], null, 'file');
        foreach ($written as &$w) {
            if (!$w['ok']) continue;
            $o = is_read_pdf($w['out']);
            $inv = $byFile[$w['file']];
            $w['verified'] = $o['pageCount'] === count($inv['pages']) && count($o['invoices']) === 1
                && $o['invoices'][0]['invoice'] === $inv['invoice'] && abs((float) $o['invoices'][0]['total'] - (float) $inv['total']) < 0.005;
        }
        unset($w);
        $summaryFile = $dirs['invoices'] . "/סיכום חשבוניות $mHe $year.xlsx";
        if (is_file($summaryFile)) $summaryFile = $dirs['invoices'] . "/סיכום חשבוניות $mHe $year " . date('dmy_His') . '.xlsx';
        is_summary_xlsx($plan['invoices'], $summaryFile);
        $byFile2 = array_column($plan['invoices'], null, 'file');
        $okW = count(array_filter($written, fn($w) => $w['ok'] && !empty($w['verified'])));
        $skip = count($written) - $okW;
        $logWarn = is_log_add(is_log_paths($dirs, $mHe, $year), 'יצירת חשבוניות',
            "$okW קבצים נוצרו ב-InvoicePull ונבדקו (עמודים, מספר חשבונית, סה\"כ)" . ($skip ? " · $skip לא נוצרו" : '')
            . ' · ' . count($plan['invoices']) . ' חשבוניות · לפני מע"מ ₪' . is_money(array_sum(array_column($plan['invoices'], 'beforeVat')))
            . ' · כולל ₪' . is_money(array_sum(array_column($plan['invoices'], 'total'))) . ' · טבלת סיכום: ' . basename($summaryFile),
            $plan['checks'],
            array_map(fn($w) => [$w['file'], $byFile2[$w['file']]['cust'] ?? '', 'InvoicePull',
                $w['ok'] ? (!empty($w['verified']) ? 'נוצר ונבדק' : 'נוצר — לא עבר בדיקה') : ($w['error'] === 'the file already exists' ? 'כבר קיים — לא נדרס' : $w['error'])], $written));
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}
$pullExisting = $dirs['pull'] && is_dir($dirs['pull']) ? array_map('basename', glob($dirs['pull'] . '/*.pdf') ?: []) : [];
$draft = $plan['draft'] ?? null;

// Step 5: InvoicePull → the customers' folders (new customer → a new folder; never overwrite), counted before and after
$dist = null; $distDone = null; $countBefore = $countAfter = null;
if ($pullExisting && is_dir($dirs['customers'])) {
    $names = [];
    foreach ($plan['invoices'] ?? [] as $i) $names[$i['cust']] = $i['name'];
    $dist = is_distribution_plan($dirs['pull'], $dirs['customers'], $names);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'distribute') {
        $countBefore = is_count_customers($dirs['customers'], $mHe, $year);
        $distDone = is_distribute($dist, $dirs['customers']);
        $countAfter = is_count_customers($dirs['customers'], $mHe, $year);
        $cp = array_filter($distDone, fn($r) => !empty($r['done']));
        $nf = array_values(array_unique(array_column(array_filter($distDone, fn($r) => $r['action'] === 'new' && !empty($r['done'])), 'folder')));
        $added = $countAfter['all'] - $countBefore['all'];
        $resultHe = ['same' => 'כבר בתיקייה', 'conflict' => 'קובץ אחר באותו שם — לא נדרס', 'nocustomer' => 'אין מספר לקוח', 'duplicate' => 'שתי תיקיות לאותו מספר'];
        $logWarn = is_log_add(is_log_paths($dirs, $mHe, $year), 'חלוקה לתיקיות הלקוחות',
            'הועתקו ' . count($cp) . ' קבצים · כל תיקיות הלקוחות: ' . $countBefore['all'] . ' → ' . $countAfter['all']
            . " · חשבוניות $mHe $year בתיקיות: " . $countAfter['month'] . ($nf ? ' · תיקיות חדשות: ' . implode(', ', $nf) : ''),
            [[$added === count($cp), "התוספת בתיקיות ($added) = הקבצים שהועתקו (" . count($cp) . ')'],
             [$countAfter['month'] === count($pullExisting), "חשבוניות $mHe $year בתיקיות הלקוחות ({$countAfter['month']}) = ב-InvoicePull (" . count($pullExisting) . ')']],
            array_map(fn($r) => [$r['file'], $r['cust'] ?? '', $r['folder'] ?? '',
                !empty($r['done']) ? ($r['action'] === 'new' ? 'תיקייה חדשה + הועתק' : 'הועתק') : ($r['error'] ?? ($resultHe[$r['action']] ?? $r['action']))], $distDone));
        $dist = is_distribution_plan($dirs['pull'], $dirs['customers'], $names);
    }
}
// The log: a month done before the log existed gets one line for what is there; the draft check is logged once per draft file
$log = []; $logPaths = null;
if ($dirs['invoices']) {
    $logPaths = is_log_paths($dirs, $mHe, $year);
    $log = is_log_read($logPaths);
    if (!$log && $pullExisting) {
        $sums = array_map('basename', glob($dirs['invoices'] . '/סיכום חשבוניות*.xlsx') ?: []);
        $logWarn = is_log_add($logPaths, 'מצב לפני היומן', count($pullExisting) . ' קבצים כבר היו ב-InvoicePull לפני שהיה יומן' . ($sums ? ' · טבלת סיכום: ' . implode(', ', $sums) : ''));
        $log = is_log_read($logPaths);
    }
    if ($draft) {
        $sig = $draft['name'] . ' · ' . date('d/m/Y H:i', filemtime($draft['path']));
        if (!array_filter($log, fn($e) => $e['action'] === 'בדיקת סרק' && str_contains($e['summary'], $sig))) {
            $ov = array_filter($draft['invoices'], fn($i) => ($i['beforeVat'] ?? $i['total'] ?? 0) > IS_LIMIT && !isset($excluded[$i['cust']]));
            $exI = $ov ? is_exempt_items($shop) : null;
            $splits = array_map(function ($o) use ($draft, $year, $month, $exI) {
                $sp = is_split_plan($draft['path'], $o, $year, $month, $exI);
                return "{$o['cust']} {$o['name']}: " . ($sp['parts'] ? implode(', ', array_map(fn($p) => "{$p['from']}-{$p['to']} (" . is_money($p['before']) . ')', $sp['parts'])) : 'יום אחד מעל 5,000');
            }, $ov);
            $logWarn = is_log_add($logPaths, 'בדיקת סרק', "$sig · " . count($draft['invoices']) . ' לקוחות · לפני מע"מ ₪' . is_money(array_sum(array_column($draft['invoices'], 'beforeVat')))
                . ' · כולל ₪' . is_money(array_sum(array_column($draft['invoices'], 'total')))
                . ' · טווחים להרצת האמת: ' . implode(' · ', is_run_ranges(array_column($draft['invoices'], 'cust'), array_merge(array_keys($excluded), array_column($ov, 'cust'))))
                . ($splits ? ' · לפצל (לפני מע"מ): ' . implode(' | ', $splits) : '') . ' · לא מוציאים: ' . implode(', ', array_keys($excluded)));
            $log = is_log_read($logPaths);
        }
    }
}
// Step 6: sending — the month's mails (WhatsApp: the next stage)
$send = null; $sentNow = null;
if ($dirs['invoices'] && $pullExisting) {
    $send = is_send_plan($shop, $dirs, $mHe, $year, $log);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'send_email') {
        $pick = array_map('strval', (array) ($_POST['pick'] ?? []));
        $sentNow = [];
        foreach ($send['sends'] as $x) {
            if ($x['channel'] !== 'email' || !in_array($x['key'], $pick, true)) continue;
            try {
                if (!is_mail_ready()) throw new RuntimeException('המייל לא מוגדר (mail_config.json)');
                is_mail_send($x['to'], $x['subject'], $x['body'], $x['files']);
                $sentNow[] = [implode(', ', array_map('basename', $x['files'])), $x['customers'][0], $x['to'], 'נשלח'];
            } catch (Throwable $e) {
                $sentNow[] = [implode(', ', array_map('basename', $x['files'])), $x['customers'][0], $x['to'], 'נכשל: ' . $e->getMessage()];
            }
        }
        if ($sentNow) {
            $okN = count(array_filter($sentNow, fn($r) => $r[3] === 'נשלח'));
            $logWarn = is_log_add($logPaths, 'שליחה במייל', "$okN מתוך " . count($sentNow) . ' מיילים נשלחו (מ-' . (is_mail_config()['username'] ?? '') . ', עותק נסתר לשולח)', [], $sentNow);
            $log = is_log_read($logPaths);
            $send = is_send_plan($shop, $dirs, $mHe, $year, $log);
        }
    }
}
$distributed = $dist && !array_filter($dist, fn($r) => in_array($r['action'], ['copy', 'new'], true));
$hardFail = $plan ? array_filter($plan['checks'], fn($c) => $c[0] === false && preg_match('/עמודים|מופיעה גם|שני קבצים|אין בתיקייה קובצי/u', $c[1])) : [];

// Where the month stands — the step to do now (the guide at the top of the page)
$missingReal = $plan ? array_filter($plan['checks'], fn($c) => $c[0] === false && str_starts_with($c[1], 'לקוחות מהסרק בלי חשבונית אמת')) : [];
$pullDone = $plan && $plan['invoices'] && !array_diff(array_column($plan['invoices'], 'file'), $pullExisting);
$step = !$dirs['invoices'] ? 0 : (!$draft ? 1 : ((!$plan['real'] || $missingReal) ? 2 : ($written === null && !$pullDone ? 3 : (!$distributed ? 4 : 5))));
$steps = [
    ['צור תיקיית חודש', "תיקיית $mHe עם Invoices_" . IS_MONTHS[$month][0] . ' — לשם נשמרים כל קובצי החודש.'],
    ['שמור את מהלך הסרק', 'בקומקס: הדפסת מהלך סרק ל-PDF ושמירה בתיקיית החשבוניות, ואז "הצג".'],
    ['הרץ אמת בקומקס', 'לפי הטווחים ולפי הפיצולים שבסעיף 1 (תאריך: סוף החודש). שמירה לאותה תיקייה, ואז "הצג" — עד שכל הלקוחות מסומנים.'],
    ['צור את החשבוניות', 'כשהבדיקות בסעיף 2 ירוקות — "צור את קובצי החשבוניות ב-InvoicePull" (קובץ לכל חשבונית + טבלת סיכום).'],
    ['חלק לתיקיות הלקוחות', '"חלק לתיקיות הלקוחות" בסעיף 3 — לקוח חדש מקבל תיקייה, קובץ קיים לא נדרס, ספירה לפני ואחרי.'],
    ['שליחה', 'סעיף 4: מייל לכל לקוח שבחר במייל (וואטסאפ — בקרוב). רשימת השליחה מנוהלת ב"רשימת שליחה".'],
];
?>
<!DOCTYPE html>
<html lang="he" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>חלוקת חשבוניות</title>
<link href="https://fonts.googleapis.com/css2?family=Heebo:wght@400;500;700;800&display=swap" rel="stylesheet">
<style>
    :root { --navy: #0B1F3A; --gold: #C8922A; --blue: #1A4FA0; --light: #F4F6FA; --border: #D8DDE7; --gray: #6B7A8D; --ok: #1f7a4a; --bad: #b3261e; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: "Heebo", Arial, sans-serif; background: var(--light); color: var(--navy); }
    header { background: linear-gradient(160deg, #0B1F3A, #112244 55%, #0D2A52); color: #fff; padding: 22px clamp(16px, 4vw, 48px); border-right: 5px solid var(--gold); }
    header h1 { margin: 0; font-size: 28px; font-weight: 800; }
    header a { color: #E0A93A; font-size: 14px; text-decoration: none; }
    main { max-width: 1300px; margin: 0 auto; padding: 22px clamp(16px, 4vw, 48px) 60px; }
    section { background: #fff; border: 1px solid var(--border); border-radius: 4px; padding: 20px 22px; margin-bottom: 20px; box-shadow: 0 4px 20px rgba(11,31,58,.06); }
    h2 { margin: 0 0 12px; font-size: 21px; }
    .muted { color: var(--gray); font-size: 14px; }
    form.pick { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
    label { font-size: 14px; color: var(--gray); display: block; margin-bottom: 4px; }
    select, button { font: inherit; font-size: 16px; padding: 8px 12px; border: 1px solid var(--border); border-radius: 4px; background: #fff; }
    button.go { background: var(--navy); color: #fff; border: 0; padding: 10px 22px; cursor: pointer; }
    button.gold { background: var(--gold); color: #fff; border: 0; padding: 12px 26px; font-weight: 700; cursor: pointer; }
    button:disabled { background: #aab3bf; cursor: not-allowed; }
    table { width: 100%; border-collapse: collapse; font-size: 15px; }
    th, td { border-bottom: 1px solid var(--border); padding: 7px 8px; text-align: right; vertical-align: top; }
    th { background: var(--light); font-weight: 700; position: sticky; top: 0; }
    td.n { text-align: left; direction: ltr; white-space: nowrap; }
    tr.over td { background: #fdecea; } tr.ex td { background: #f1f1f1; color: var(--gray); } tr.prob td { background: #fff4d6; }
    .checks div { padding: 4px 0; font-size: 16px; }
    .ok { color: var(--ok); font-weight: 700; } .bad { color: var(--bad); font-weight: 700; } .info { color: var(--gray); }
    .pill { display: inline-block; padding: 1px 9px; border-radius: 12px; font-size: 13px; }
    .pill.draft { background: #e8eefb; color: var(--blue); } .pill.real { background: #e5f6ec; color: var(--ok); } .pill.other { background: #f1f1f1; color: var(--gray); }
    .ranges { font-size: 20px; font-weight: 700; direction: ltr; text-align: right; letter-spacing: .3px; }
    .err { background: #fdecea; border: 1px solid #f3b9b4; color: var(--bad); padding: 12px 16px; border-radius: 4px; margin-bottom: 16px; }
    .scroll { max-height: 560px; overflow: auto; border: 1px solid var(--border); }
    .steps { display: grid; grid-template-columns: repeat(6, 1fr); gap: 10px; }
    .step { border: 1px solid var(--border); border-radius: 4px; padding: 10px 12px; background: #fff; font-size: 14px; color: var(--gray); }
    .step b { display: block; font-size: 15px; color: var(--navy); margin-bottom: 3px; }
    .step .num { display: inline-grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; background: var(--light); border: 1px solid var(--border); font-size: 12px; font-weight: 700; margin-left: 6px; color: var(--navy); }
    .step.done { opacity: .6; } .step.done .num { background: #e5f6ec; border-color: #b9e3c8; color: var(--ok); }
    .step.now { border: 2px solid var(--gold); box-shadow: 0 4px 16px rgba(200,146,42,.18); color: var(--navy); }
    .step.now .num { background: var(--gold); border-color: var(--gold); color: #fff; }
    @media (max-width: 900px) { .steps { grid-template-columns: 1fr; } }
    .rcpt-btn { display: inline-block; background: var(--gold); color: #fff !important; font-size: 18px !important; font-weight: 700; padding: 12px 22px; border-radius: 4px; text-decoration: none; box-shadow: 0 4px 14px rgba(0,0,0,.25); }
    .rcpt-btn span { display: block; font-size: 13px; font-weight: 400; opacity: .9; margin-top: 2px; }
    .rcpt-btn:hover { background: #E0A93A; }
</style>
</head>
<body>
<?php $rcpt = is_recipients_load($shop); $rcptBy = array_count_values(array_column($rcpt, 'channel'));
      $rcptUrl = 'recipients.php?shop=' . urlencode($shop) . '&back=' . urlencode('index.php?shop=' . $shop . '&year=' . $year . '&month=' . $month); ?>
<header style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap">
    <div>
        <h1>חלוקת חשבוניות</h1>
        <a href="../Portal/">← פורטל</a>
    </div>
    <a class="rcpt-btn" href="<?= is_h($rcptUrl) ?>">
        📋 רשימת שליחה
        <span><?= count($rcpt) ?> לקוחות · <?= (int) ($rcptBy['email'] ?? 0) ?> במייל · <?= (int) ($rcptBy['whatsapp'] ?? 0) ?> בוואטסאפ — הוסף / ערוך</span>
    </a>
</header>
<main>
<?php if ($error): ?><div class="err">✘ <?= is_h($error) ?></div><?php endif; ?>

<section>
    <form class="pick" method="get">
        <div><label>חנות</label><select name="shop"><?php foreach (IS_SHOPS as $k => $s): ?><option value="<?= is_h($k) ?>"<?= $k === $shop ? ' selected' : '' ?>><?= is_h($s['label']) ?></option><?php endforeach; ?></select></div>
        <div><label>חודש</label><select name="month"><?php foreach (IS_MONTHS as $n => $m): ?><option value="<?= $n ?>"<?= $n === $month ? ' selected' : '' ?>><?= is_h($m[1]) ?></option><?php endforeach; ?></select></div>
        <div><label>שנה</label><select name="year"><?php for ($y = (int) date('Y') - 1; $y <= (int) date('Y'); $y++): ?><option<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></div>
        <button class="go">הצג</button>
    </form>
    <div class="steps" style="margin-top:16px">
        <?php foreach ($steps as $k => [$title, $text]): ?>
        <div class="step<?= $k < $step ? ' done' : ($k === $step ? ' now' : '') ?>"><b><span class="num"><?= $k < $step ? '✓' : $k + 1 ?></span><?= is_h($title) ?></b><?= is_h($text) ?></div>
        <?php endforeach; ?>
    </div>
    <p class="muted" style="margin:12px 0 0;direction:ltr;text-align:right"><?= is_h($dirs['invoices'] ?? $dirs['month'] . '/Invoices_' . IS_MONTHS[$month][0]) ?></p>
    <?php if ($made): ?><p class="ok">✔ נוצרה התיקייה <?= is_h($made) ?> — עכשיו שמור לשם את מהלך הסרק מקומקס.</p><?php endif; ?>
    <?php if (!$dirs['invoices']): ?>
        <form method="post" style="margin-top:12px">
            <input type="hidden" name="shop" value="<?= is_h($shop) ?>"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="month" value="<?= $month ?>">
            <button class="gold" name="action" value="mkdir">צור תיקיית חודש — <?= is_h($mHe) ?> <?= $year ?></button>
            <span class="muted" style="margin-right:10px;direction:ltr;display:inline-block"><?= is_h(basename($dirs['month']) . '\\Invoices_' . IS_MONTHS[$month][0]) ?></span>
        </form>
    <?php else: ?>
        <table style="margin-top:10px">
            <tr><th>קובץ</th><th>סוג</th><th class="n">עמודים</th><th class="n">חשבוניות</th></tr>
            <?php foreach ($files as $f): ?>
            <tr><td><?= is_h($f['name']) ?><?php foreach ($f['problems'] as $p): ?><div class="bad" style="font-size:13px"><?= is_h($p) ?></div><?php endforeach; ?></td>
                <td><span class="pill <?= is_h($f['kind']) ?>"><?= ['draft' => 'מהלך סרק', 'real' => 'חשבוניות אמת', 'other' => 'לא מזוהה', 'mixed' => 'מעורב'][$f['kind']] ?? $f['kind'] ?></span></td>
                <td class="n"><?= $f['pageCount'] ?></td><td class="n"><?= count($f['invoices']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$files): ?><tr><td colspan="4" class="muted">אין קובצי PDF בתיקייה.</td></tr><?php endif; ?>
        </table>
    <?php endif; ?>
</section>

<?php if ($draft):
    $dTotal = array_sum(array_column($draft['invoices'], 'total'));
    $over = array_filter($draft['invoices'], fn($i) => ($i['beforeVat'] ?? $i['total'] ?? 0) > IS_LIMIT && !isset($excluded[$i['cust']]));
    $exemptItems = $over ? is_exempt_items($shop) : null;
    $ranges = is_run_ranges(array_column($draft['invoices'], 'cust'), array_merge(array_keys($excluded), array_column($over, 'cust')));
    $dInv = $draft['invoices'];
    usort($dInv, fn($a, $b) => (int) $a['cust'] <=> (int) $b['cust']);
?>
<section>
    <h2>1 · בדיקת מהלך הסרק — <?= is_h($draft['name']) ?></h2>
    <p class="muted"><?= count($dInv) ?> לקוחות · <?= $draft['pageCount'] ?> עמודים · סה"כ ₪<?= is_money($dTotal) ?></p>
    <p style="margin:14px 0 4px"><b>טווחי לקוחות להרצת האמת</b> (בלי מי שמעל 5,000 לפני מע"מ ובלי <?= is_h(implode(', ', array_keys($excluded))) ?>):</p>
    <div class="ranges"><?= is_h(implode(' · ', $ranges)) ?></div>
    <?php if ($over): ?>
    <p style="margin:16px 0 4px"><b>לפצל לפי תאריכים</b> — חשבונית נפרדת לכל חלק, כל אחת עד 5,000 לפני מע"מ. הטווחים מחושבים מהקניות של הלקוח לפי יום (חצאים אם מתאים, אחרת שלישים, אחרת לפי ימי הקנייה):</p>
    <?php foreach ($over as $o): $sp = is_split_plan($draft['path'], $o, $year, $month, $exemptItems); ?>
    <div style="margin:10px 0 14px">
        <b><?= is_h($o['name']) ?> (<?= is_h($o['cust']) ?>)</b> — לפני מע"מ ₪<?= is_money($o['beforeVat']) ?> · כולל מע"מ ₪<?= is_money($o['total']) ?>
        · <span class="muted"><?= ['halves' => 'חצאים', 'thirds' => 'שלישים (החצאים עוברים 5,000)', 'days' => 'לפי ימי הקנייה (חצאים ושלישים עוברים 5,000)', 'impossible' => ''][$sp['rule']] ?></span>
        <?php if ($sp['rule'] === 'impossible'): ?><div class="bad">ביום <?= (int) $sp['bigDay'] ?> לבדו יש מעל 5,000 לפני מע"מ — אי אפשר לפצל לפי תאריכים; צריך לפצל לפי תעודות.</div>
        <?php else: ?>
        <table style="width:auto;margin-top:6px"><tr><th>חשבונית</th><th>ימים</th><th class="n">ימי קנייה</th><th class="n">לפני מע"מ</th><th class="n">כולל מע"מ</th></tr>
            <?php foreach ($sp['parts'] as $k => $p): ?><tr><td><?= $k + 1 ?></td><td><b><?= $p['from'] ?>–<?= $p['to'] ?></b> ל<?= is_h($mHe) ?></td><td class="n"><?= $p['days'] ?></td><td class="n"><?= is_money($p['before']) ?></td><td class="n"><?= is_money($p['incl']) ?></td></tr><?php endforeach; ?>
        </table>
        <?php endif; ?>
        <?php if ($sp['note']): ?><div class="muted">⚠ <?= is_h($sp['note']) ?></div><?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
    <?php foreach ($excluded as $no => $why): ?><div class="muted" style="padding:3px 0">• לא מוציאים: <?= is_h($no) ?> — <?= is_h($why) ?></div><?php endforeach; ?>
    <details style="margin-top:14px"><summary>כל הלקוחות בסרק (<?= count($dInv) ?>)</summary>
        <div class="scroll" style="margin-top:8px"><table>
            <tr><th class="n">מספר</th><th>לקוח</th><th class="n">עמודים</th><th class="n">לפני מע"מ</th><th class="n">כולל מע"מ</th><th>הערה</th></tr>
            <?php foreach ($dInv as $i): $isEx = isset($excluded[$i['cust']]); $isOver = !$isEx && ($i['beforeVat'] ?? $i['total'] ?? 0) > IS_LIMIT; ?>
            <tr class="<?= $isEx ? 'ex' : ($isOver ? 'over' : ($i['problems'] ? 'prob' : '')) ?>">
                <td class="n"><?= is_h($i['cust']) ?></td><td><?= is_h($i['name']) ?></td><td class="n"><?= count($i['pages']) ?></td>
                <td class="n"><?= $i['beforeVat'] !== null ? is_money($i['beforeVat']) : '—' ?></td>
                <td class="n"><?= $i['total'] !== null ? is_money($i['total']) : '—' ?></td>
                <td><?= $isEx ? 'לא מוציאים חשבונית אמת' : ($isOver ? 'מעל 5,000 — לפצל' : '') ?><?= $i['problems'] ? '<span class="bad">' . is_h(implode('; ', $i['problems'])) . '</span>' : '' ?></td></tr>
            <?php endforeach; ?>
        </table></div>
    </details>
</section>
<?php endif; ?>

<?php if ($plan && $plan['real']): ?>
<section>
    <h2>2 · פיצול חשבוניות האמת ל-InvoicePull</h2>
    <div class="checks">
        <?php foreach ($plan['checks'] as [$ok, $text]): ?>
            <div><?= $ok === true ? '<span class="ok">✔</span>' : ($ok === false ? '<span class="bad">✘</span>' : '<span class="info">ℹ</span>') ?> <?= is_h($text) ?></div>
        <?php endforeach; ?>
    </div>
    <p class="muted" style="margin-top:12px">
        <?= count($plan['invoices']) ?> חשבוניות · ₪<?= is_money(array_sum(array_column($plan['invoices'], 'total'))) ?>
        <?php if ($pullExisting): ?> · ב-InvoicePull כבר יש <?= count($pullExisting) ?> קבצים — קובץ קיים לא נדרס<?php endif; ?>
    </p>

    <?php if ($written !== null):
        $okN = count(array_filter($written, fn($w) => $w['ok'] && !empty($w['verified'])));
        $skipped = array_filter($written, fn($w) => !$w['ok']);
        $unverified = array_filter($written, fn($w) => $w['ok'] && empty($w['verified'])); ?>
        <div style="background:<?= $skipped || $unverified ? '#fff4d6' : '#e5f6ec' ?>;padding:12px 16px;border-radius:4px;margin:10px 0">
            <b><?= $okN ?> קבצים נוצרו ונבדקו</b> (בכל קובץ: מספר העמודים, מספר החשבונית והסה"כ — זהים למקור).
            <?php if ($skipped): ?><div class="bad">לא נוצרו <?= count($skipped) ?>: <?= is_h(implode(' · ', array_map(fn($w) => $w['file'] . ' — ' . ($w['error'] === 'the file already exists' ? 'כבר קיים' : $w['error']), $skipped))) ?></div><?php endif; ?>
            <?php if ($unverified): ?><div class="bad">נוצרו אבל לא עברו בדיקה: <?= is_h(implode(' · ', array_column($unverified, 'file'))) ?></div><?php endif; ?>
            <div class="muted">טבלת סיכום: <?= is_h(basename($summaryFile)) ?> (בתיקיית החשבוניות)</div>
        </div>
    <?php else: ?>
        <form method="post" onsubmit="<?= array_filter($plan['checks'], fn($c) => $c[0] === false) ? "return confirm('יש בדיקות שלא עברו (✘). ליצור את הקבצים בכל זאת?')" : '' ?>">
            <input type="hidden" name="shop" value="<?= is_h($shop) ?>"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="month" value="<?= $month ?>">
            <button class="gold" name="action" value="write"<?= $hardFail ? ' disabled title="יש בעיה בעמודים או בחשבוניות — תקן לפני הפיצול"' : '' ?>>צור את קובצי החשבוניות ב-InvoicePull</button>
        </form>
    <?php endif; ?>

    <div class="scroll" style="margin-top:14px"><table>
        <tr><th class="n">#</th><th class="n">לקוח</th><th>שם</th><th class="n">חשבונית</th><th class="n">תאריך</th><th class="n">דפים</th><th class="n">לפני מע"מ</th><th class="n">כולל מע"מ</th><th>קובץ</th></tr>
        <?php foreach ($plan['invoices'] as $k => $i): $isOver = ($i['beforeVat'] ?? $i['total'] ?? 0) > IS_LIMIT; $exists = in_array($i['file'], $pullExisting, true); ?>
        <tr class="<?= $i['problems'] ? 'prob' : ($isOver ? 'over' : '') ?>">
            <td class="n"><?= $k + 1 ?></td><td class="n"><?= is_h($i['cust']) ?></td><td><?= is_h($i['name']) ?></td>
            <td class="n"><?= is_h($i['invoice']) ?></td><td class="n"><?= $i['date'] ? date('d/m/Y', strtotime($i['date'])) : '' ?></td>
            <td class="n"><?= count($i['pages']) ?></td><td class="n"><?= $i['beforeVat'] !== null ? is_money($i['beforeVat']) : '—' ?></td><td class="n"><?= $i['total'] !== null ? is_money($i['total']) : '—' ?></td>
            <td><?= is_h($i['file']) ?><?= $exists ? ' <span class="pill other">קיים</span>' : '' ?><?= !empty($i['copy']) ? ' <span class="pill draft">העתק נאמן למקור</span>' : '' ?><?= $i['problems'] ? '<div class="bad" style="font-size:13px">' . is_h(implode('; ', $i['problems'])) . '</div>' : '' ?></td></tr>
        <?php endforeach; ?>
    </table></div>
</section>
<?php elseif ($dirs['invoices'] && $draft): ?>
<section><h2>2 · פיצול חשבוניות האמת</h2><p class="muted">עוד אין בתיקייה קובצי חשבוניות אמת. אחרי הרצת האמת בקומקס — שמור אותם לתיקייה ולחץ "הצג".</p></section>
<?php endif; ?>
<?php if ($logWarn): ?><div class="err" style="background:#fff4d6;border-color:#f0d58a;color:#8a6100">⚠ <?= is_h($logWarn) ?></div><?php endif; ?>
<?php if ($log): ?>
<section>
    <h2>יומן החודש</h2>
    <p class="muted" style="margin-top:0">נשמר בתיקיית החשבוניות: <?= is_h(basename($logPaths['xlsx'])) ?> — גיליון "יומן" (שורה לכל פעולה) וגיליון "פירוט" (שורה לכל קובץ)</p>
    <table>
        <tr><th class="n">מתי</th><th>פעולה</th><th>מה קרה</th></tr>
        <?php foreach (array_reverse($log) as $e): $bad = array_filter($e['checks'] ?? [], fn($c) => $c[0] === false); ?>
        <tr><td class="n"><?= is_h(date('d/m/Y H:i', strtotime($e['at']))) ?></td><td><b><?= is_h($e['action']) ?></b></td>
            <td><?= is_h($e['summary']) ?>
                <?php if (!empty($e['checks'])): ?><div class="<?= $bad ? 'bad' : 'ok' ?>" style="font-size:13px"><?= $bad ? '✘ ' . is_h(implode(' · ', array_column($bad, 1))) : '✔ כל הבדיקות עברו (' . count($e['checks']) . ')' ?></div><?php endif; ?>
                <?php if (!empty($e['rows'])): ?><div class="muted" style="font-size:13px"><?= count($e['rows']) ?> קבצים — בגיליון "פירוט"</div><?php endif; ?></td></tr>
        <?php endforeach; ?>
    </table>
</section>
<?php endif; ?>
<?php if ($dist !== null):
    $act = array_count_values(array_column($dist, 'action'));
    $newFolders = array_unique(array_column(array_filter($dist, fn($r) => $r['action'] === 'new'), 'folder'));
    $label = ['copy' => 'להעתקה', 'new' => 'תיקייה חדשה + העתקה', 'same' => 'כבר בתיקייה', 'conflict' => 'קובץ אחר באותו שם — לא נדרס', 'nocustomer' => 'אין מספר לקוח בשם הקובץ', 'duplicate' => 'שתי תיקיות לאותו מספר'];
?>
<section>
    <h2>3 · חלוקה לתיקיות הלקוחות</h2>
    <p class="muted" style="direction:ltr;text-align:right;margin-top:0"><?= is_h($dirs['customers']) ?></p>
    <?php if ($distDone !== null):
        $copied = count(array_filter($distDone, fn($r) => !empty($r['done'])));
        $errs = array_filter($distDone, fn($r) => !empty($r['error']));
        $okCount = $countAfter['all'] - $countBefore['all'] === $copied;
        $monthOk = $countAfter['month'] === count($pullExisting); ?>
        <div style="background:<?= $errs || !$okCount || !$monthOk ? '#fff4d6' : '#e5f6ec' ?>;padding:12px 16px;border-radius:4px;margin-bottom:12px">
            <div><?= $okCount ? '<span class="ok">✔</span>' : '<span class="bad">✘</span>' ?> <b>הועתקו <?= $copied ?> קבצים</b> — בכל התיקיות: <?= $countBefore['all'] ?> לפני, <?= $countAfter['all'] ?> אחרי (תוספת <?= $countAfter['all'] - $countBefore['all'] ?>)</div>
            <div><?= $monthOk ? '<span class="ok">✔</span>' : '<span class="bad">✘</span>' ?> חשבוניות <?= is_h("$mHe $year") ?> בתיקיות הלקוחות: <?= $countAfter['month'] ?> · ב-InvoicePull: <?= count($pullExisting) ?></div>
            <?php if ($newFolders): ?><div>נפתחו <?= count($newFolders) ?> תיקיות ללקוחות חדשים</div><?php endif; ?>
            <?php foreach ($errs as $e): ?><div class="bad"><?= is_h($e['file'] . ' — ' . $e['error']) ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>
    <div class="checks">
        <?php foreach ($act as $a => $c): ?><div><?= in_array($a, ['conflict', 'nocustomer', 'duplicate'], true) ? '<span class="bad">✘</span>' : ($a === 'same' ? '<span class="ok">✔</span>' : '<span class="info">→</span>') ?> <?= $c ?> — <?= is_h($label[$a]) ?></div><?php endforeach; ?>
        <?php if ($newFolders && $distDone === null): ?><div class="info">תיקיות חדשות שייפתחו: <?= is_h(implode(' · ', $newFolders)) ?></div><?php endif; ?>
    </div>
    <?php if (!$distributed): $before = is_count_customers($dirs['customers'], $mHe, $year); ?>
        <p class="muted">לפני החלוקה: <?= $before['all'] ?> קבצים בכל תיקיות הלקוחות, מתוכם <?= $before['month'] ?> של <?= is_h("$mHe $year") ?>.</p>
        <form method="post" onsubmit="return confirm('להעתיק <?= ($act['copy'] ?? 0) + ($act['new'] ?? 0) ?> חשבוניות לתיקיות הלקוחות<?= $newFolders ? ' ולפתוח ' . count($newFolders) . ' תיקיות חדשות' : '' ?>?')">
            <input type="hidden" name="shop" value="<?= is_h($shop) ?>"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="month" value="<?= $month ?>">
            <button class="gold" name="action" value="distribute">חלק לתיקיות הלקוחות</button>
        </form>
    <?php elseif ($distDone === null): ?>
        <p class="ok">✔ כל החשבוניות של InvoicePull כבר בתיקיות הלקוחות.</p>
    <?php endif; ?>
    <details style="margin-top:12px"><summary>פירוט לכל קובץ (<?= count($dist) ?>)</summary>
        <div class="scroll" style="margin-top:8px"><table>
            <tr><th>קובץ</th><th>תיקייה</th><th>מצב</th></tr>
            <?php foreach ($dist as $r): ?><tr><td><?= is_h($r['file']) ?></td><td><?= is_h($r['folder'] ?? '—') ?></td><td><?= is_h($label[$r['action']]) ?></td></tr><?php endforeach; ?>
        </table></div>
    </details>
</section>
<?php endif; ?>
<?php if ($send !== null): $mailReady = is_mail_ready(); $emails = array_filter($send['sends'], fn($x) => $x['channel'] === 'email'); $was = array_filter($send['sends'], fn($x) => $x['channel'] === 'whatsapp'); ?>
<section>
    <h2>4 · שליחת החשבוניות</h2>
    <p class="muted" style="margin-top:0">
        <a class="rcpt-btn" style="font-size:15px !important;padding:8px 16px;margin-left:10px;box-shadow:none" href="<?= is_h($rcptUrl) ?>">📋 עריכת רשימת השליחה</a>
        לפי רשימת השליחה (<?= (int) $send['listCount'] ?> לקוחות) —
        <?= count($emails) ?> מיילים · <?= count($was) ?> שיחות וואטסאפ
        <?php if ($send['noInvoice']): ?> · ברשימה בלי חשבונית החודש: <?= is_h(implode(', ', $send['noInvoice'])) ?><?php endif; ?>
    </p>
    <?php if ($sentNow): ?>
        <div style="background:#e5f6ec;padding:10px 14px;border-radius:4px;margin-bottom:12px">
            <?php foreach ($sentNow as $r): ?><div class="<?= $r[3] === 'נשלח' ? 'ok' : 'bad' ?>"><?= $r[3] === 'נשלח' ? '✔' : '✘' ?> <?= is_h($r[1] . ' → ' . $r[2] . ' — ' . $r[3]) ?></div><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <h3 style="margin:14px 0 6px">מייל<?= $mailReady ? '' : ' — <span class="bad" style="font-size:15px">לא מוגדר עדיין: חסרה סיסמת האפליקציה של Zoho בקובץ InvoiceSplit/mail_config.json</span>' ?></h3>
    <?php if ($emails): ?>
    <form method="post" onsubmit="const n=this.querySelectorAll('input[name=&quot;pick[]&quot;]:checked').length; return n>0 && confirm('לשלוח ' + n + ' מיילים מ-shimri@retailomatics.com?')">
        <input type="hidden" name="shop" value="<?= is_h($shop) ?>"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="month" value="<?= $month ?>">
        <table>
            <tr><th style="width:30px"></th><th>לקוח</th><th>אל</th><th>נושא</th><th>קבצים</th><th>נשלח</th></tr>
            <?php foreach ($emails as $x): ?>
            <tr><td><input type="checkbox" name="pick[]" value="<?= is_h($x['key']) ?>"<?= $x['sent'] ? '' : ' checked' ?>></td>
                <td><?= is_h(implode(', ', $x['names'])) ?><div class="muted"><?= is_h($x['contact']) ?></div></td>
                <td style="direction:ltr;text-align:right"><?= is_h($x['to']) ?></td>
                <td><?= is_h($x['subject']) ?><details><summary class="muted">תוכן</summary><div style="white-space:pre-wrap;font-size:14px"><?= is_h($x['body']) ?></div></details></td>
                <td style="font-size:13px"><?= is_h(implode(' · ', array_map('basename', $x['files']))) ?></td>
                <td><?= $x['sent'] ? '<span class="ok">✔ ' . is_h(date('d/m H:i', strtotime($x['sent']))) . '</span>' : '<span class="muted">—</span>' ?></td></tr>
            <?php endforeach; ?>
        </table>
        <button class="gold" name="action" value="send_email" style="margin-top:12px"<?= $mailReady ? '' : ' disabled' ?>>שלח את המיילים המסומנים</button>
        <span class="muted">עותק נסתר של כל מייל נשלח גם ל-shimri@retailomatics.com</span>
    </form>
    <?php else: ?><p class="muted">אין החודש לקוחות במייל.</p><?php endif; ?>

    <h3 style="margin:18px 0 6px">וואטסאפ <span class="muted" style="font-size:14px">— "הכן בוואטסאפ" פותח את הצ'אט בוואטסאפ ווב (ב-Chrome של הדיבוג), מצרף את החשבוניות וכותב את ההודעה, ועוצר. אתה לוחץ שלח.</span></h3>
    <div class="checks" id="waChecks" style="font-size:14px"><div class="muted">בודק את ה-Gateway…</div></div>
    <?php if ($was): ?>
    <table>
        <tr><th>אל</th><th>לקוחות</th><th>הודעה</th><th>קבצים</th><th>הוכן</th><th></th></tr>
        <?php foreach ($was as $x): ?>
        <tr><td style="direction:ltr;text-align:right;white-space:nowrap"><?= is_h($x['to']) ?><div class="muted" style="direction:rtl"><?= is_h($x['contact']) ?></div></td>
            <td><?= is_h(implode(' · ', $x['names'])) ?></td>
            <td style="white-space:pre-wrap;font-size:13px"><?= is_h($x['body']) ?></td>
            <td style="font-size:13px"><?= is_h(implode(' · ', array_map('basename', $x['files']))) ?></td>
            <td class="waState"><?= $x['sent'] ? '<span class="ok">✔ ' . is_h(date('d/m H:i', strtotime($x['sent']))) . '</span>' : '<span class="muted">—</span>' ?></td>
            <td><button type="button" class="go waBtn" data-key="<?= is_h($x['key']) ?>" style="padding:6px 12px;font-size:14px" disabled><?= $x['sent'] ? 'הכן שוב' : 'הכן בוואטסאפ' ?></button>
                <div class="waLog muted" style="font-size:12px;white-space:pre-wrap;max-width:260px"></div></td></tr>
        <?php endforeach; ?>
    </table>
    <script>
    (function () {
        const Q = { shop: <?= json_encode($shop) ?>, year: <?= $year ?>, month: <?= $month ?> };
        const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
        const btns = [...document.querySelectorAll('.waBtn')];
        let busy = false;
        fetch('wa.php?op=status').then(r => r.json()).then(r => {
            document.getElementById('waChecks').innerHTML = r.checks.map(c => `<div>${c.ok === true ? '<span class="ok">✔</span>' : c.ok === false ? '<span class="bad">✘</span>' : '<span class="info">ℹ</span>'} ${esc(c.text)}</div>`).join('');
            btns.forEach(b => b.disabled = !r.ready);
        }).catch(e => { document.getElementById('waChecks').innerHTML = '<div class="bad">✘ ' + esc(e.message) + '</div>'; });
        btns.forEach(b => b.addEventListener('click', async () => {
            if (busy) return;
            busy = true; btns.forEach(x => x.disabled = true);
            const row = b.closest('tr'), log = row.querySelector('.waLog'), state = row.querySelector('.waState');
            log.textContent = 'שולח ל-Gateway…';
            const res = await fetch('wa.php', { method: 'POST', body: new URLSearchParams({ op: 'prepare', key: b.dataset.key, ...Q }) });
            const r = await res.json();
            if (!res.ok) { log.innerHTML = '<span class="bad">✘ ' + esc(r.error || 'נכשל') + '</span>'; busy = false; btns.forEach(x => x.disabled = false); return; }
            const poll = async () => {
                const j = await (await fetch('wa.php?' + new URLSearchParams({ op: 'job', id: r.job.id, key: b.dataset.key, ...Q }))).json();
                const last = (j.log || []).slice(-1)[0];
                if (j.status === 'queued' || j.status === 'running') { log.textContent = last ? last.msg : 'ממתין…'; return setTimeout(poll, 1500); }
                if (j.status === 'done') {
                    log.innerHTML = '<span class="ok">✔ מוכן בוואטסאפ ווב — עבור ל-Chrome של הדיבוג ולחץ שלח</span>';
                    state.innerHTML = '<span class="ok">✔ עכשיו</span>';
                    b.textContent = 'הכן שוב';
                } else {
                    log.innerHTML = '<span class="bad">✘ ' + esc(j.error || j.status || 'נכשל') + '</span>';
                }
                busy = false; btns.forEach(x => x.disabled = false);
            };
            poll();
        }));
    })();
    </script>
    <?php else: ?><p class="muted">אין החודש לקוחות בוואטסאפ.</p><?php endif; ?>
    <?php if ($send['notListed']): ?><p class="muted" style="margin-top:12px">לא ברשימת השליחה (לא מקבלים חשבונית): <?= count($send['notListed']) ?> לקוחות</p><?php endif; ?>
</section>
<?php endif; ?>
</main>
</body>
</html>
