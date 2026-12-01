<?php
/**
 * InvoiceSplit — sending the month's invoices to the customers who want them.
 *
 * The send list (managed on recipients.php): configDir/<shop>_invoice_recipients.json — git-ignored (phones, e-mails):
 *   {"<customer no>": {"name", "contact", "phone", "email", "channel": "email"|"whatsapp"|"none", "updated"}}
 * First filled once from the Excel list the user kept (IS_RECIPIENTS_XLSX).
 *
 * Mail: from shimri@retailomatics.com through Zoho's SMTP (smtp.zoho.com:465, an app password), config in
 * InvoiceSplit/mail_config.json (git-ignored; mail_config.example.json shows the shape). Every mail also goes
 * BCC to the sender, so the mailbox keeps a copy. Subject "חשבונית <mailName> - <name> <no> - <חודש> <שנה>",
 * the body as the user's October mail. WhatsApp: "prepare, you send" — the next stage.
 */
require_once __DIR__ . '/lib.php';

const IS_RECIPIENTS_XLSX = [
    'BernardYahud' => 'C:/Users/shimr/Dropbox/PC/Documents/LS Consulting/Business/Retailomatics/Customers/BernardYahud/רשימת לקוחות לשליחת חשבוניות מרכזות.xlsx',
];
const IS_CHANNELS = ['email' => 'מייל', 'whatsapp' => 'וואטסאפ', 'none' => 'לא לשלוח'];
const IS_MAIL_CONFIG = __DIR__ . '/mail_config.json';

function is_recipients_path(string $shop): string
{
    return __DIR__ . '/../configDir/' . basename($shop) . '_invoice_recipients.json';
}

function is_recipients_load(string $shop): array
{
    $d = json_decode((string) @file_get_contents(is_recipients_path($shop)), true);
    if (!is_array($d)) return [];
    uksort($d, fn($a, $b) => (int) $a <=> (int) $b);
    return $d;
}

function is_recipients_save(string $shop, array $list): void
{
    uksort($list, fn($a, $b) => (int) $a <=> (int) $b);
    $path = is_recipients_path($shop);
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n") === false || !rename($tmp, $path)) {
        throw new RuntimeException('שמירת רשימת השליחה נכשלה');
    }
}

/** 05X-XXXXXXX (any spacing) → "05X-XXXXXXX", or '' when it isn't an Israeli mobile number. */
function is_norm_phone(string $p): string
{
    $d = preg_replace('/\D/', '', $p);
    if (preg_match('/^9725\d{8}$/', $d)) $d = '0' . substr($d, 3);
    return preg_match('/^05\d{8}$/', $d) ? substr($d, 0, 3) . '-' . substr($d, 3) : '';
}

/** One customer, checked: [row, errors]. */
function is_recipient_clean(array $in): array
{
    $row = [
        'name' => trim(preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? ''))),
        'contact' => trim((string) ($in['contact'] ?? '')),
        'phone' => is_norm_phone((string) ($in['phone'] ?? '')),
        'email' => trim((string) ($in['email'] ?? '')),
        'channel' => array_key_exists($in['channel'] ?? '', IS_CHANNELS) ? $in['channel'] : 'none',
    ];
    $err = [];
    if ($row['name'] === '') $err[] = 'חסר שם לקוח';
    if (trim((string) ($in['phone'] ?? '')) !== '' && $row['phone'] === '') $err[] = 'טלפון לא תקין (05X-XXXXXXX)';
    if ($row['email'] !== '' && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) $err[] = 'מייל לא תקין';
    if ($row['channel'] === 'email' && $row['email'] === '') $err[] = 'נבחר מייל אבל אין כתובת';
    if ($row['channel'] === 'whatsapp' && $row['phone'] === '') $err[] = 'נבחר וואטסאפ אבל אין טלפון';
    return [$row, $err];
}

/** The Excel list (לקוח | שם לקוח | שם איש קשר | טלפון | מייל) → the send list; the channel is e-mail when there is an address. */
function is_recipients_import(string $shop): array
{
    require_once __DIR__ . '/../vendor/autoload.php';
    $path = IS_RECIPIENTS_XLSX[$shop] ?? '';
    if (!is_file($path)) throw new RuntimeException("קובץ הרשימה לא נמצא: $path");
    $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet()->toArray(null, false, false, false);
    $list = [];
    foreach (array_slice($rows, 1) as $r) {
        $no = trim((string) ($r[0] ?? ''));
        if (!preg_match('/^\d{3,}$/', $no)) continue;
        $email = trim((string) ($r[4] ?? ''));
        [$row] = is_recipient_clean(['name' => $r[1] ?? '', 'contact' => trim((string) ($r[2] ?? '') . (trim((string) ($r[5] ?? '')) !== '' ? ' / ' . trim($r[5]) : '')),
            'phone' => $r[3] ?? '', 'email' => $email, 'channel' => $email !== '' ? 'email' : 'whatsapp']);
        $row['updated'] = date('Y-m-d H:i:s') . ' (ייבוא מהאקסל)';
        $list[$no] = $row;
    }
    return $list;
}

// ── What goes out this month ─────────────────────────────────────────────────────────────────────────────────

/** The mail's subject and body (the user's October mail). */
function is_mail_text(string $shop, string $name, string $no, string $mHe, int $year, int $files): array
{
    $mailName = IS_SHOPS[$shop]['mailName'] ?? IS_SHOPS[$shop]['label'];
    return [
        'subject' => "חשבונית $mailName - $name $no - $mHe $year",
        'body' => "שלום רב,\n\n" . ($files > 1 ? "חשבוניות $mHe מצ\"ב" : "חשבונית $mHe מצ\"ב") . "\n\n\nבברכה\nשמרי\nריטיילומטיקס",
    ];
}

/**
 * The month's sends: e-mail = one per customer; WhatsApp = one per phone (all its customers' invoices together).
 * Each: {key, channel, to, customers: [no], names, files: [paths], subject, body, sent: last log time or null}.
 * Also the customers billed this month who aren't on the list, and those on the list with no invoice.
 */
function is_send_plan(string $shop, array $dirs, string $mHe, int $year, array $log): array
{
    $list = is_recipients_load($shop);
    $byCust = [];
    foreach (glob(($dirs['pull'] ?? '') . '/*.pdf') ?: [] as $f) if ($no = is_file_customer(basename($f))) $byCust[$no][] = $f;
    $sentAt = [];
    foreach ($log as $e) {
        if (!in_array($e['action'], ['שליחה במייל', 'הכנה בוואטסאפ'], true)) continue;
        foreach ($e['rows'] ?? [] as $r) if (in_array($r[3] ?? '', ['נשלח', 'הוכן'], true)) $sentAt[$r[1]] = $e['at'];
    }
    $sends = []; $noInvoice = [];
    foreach ($list as $no => $c) {
        if ($c['channel'] === 'none') continue;
        if (empty($byCust[$no])) { $noInvoice[] = "$no {$c['name']}"; continue; }
        if ($c['channel'] === 'email') {
            $t = is_mail_text($shop, $c['name'], (string) $no, $mHe, $year, count($byCust[$no]));
            $sends["email:$no"] = ['key' => "email:$no", 'channel' => 'email', 'to' => $c['email'], 'contact' => $c['contact'], 'customers' => [(string) $no],
                'names' => ["$no {$c['name']}"], 'files' => $byCust[$no], 'subject' => $t['subject'], 'body' => $t['body'], 'sent' => $sentAt[(string) $no] ?? null];
        } else {
            $k = "whatsapp:{$c['phone']}";
            $sends[$k] ??= ['key' => $k, 'channel' => 'whatsapp', 'to' => $c['phone'], 'contact' => $c['contact'], 'customers' => [], 'names' => [], 'files' => [], 'sent' => null];
            $sends[$k]['customers'][] = (string) $no;
            $sends[$k]['names'][] = "$no {$c['name']}";
            $sends[$k]['files'] = array_merge($sends[$k]['files'], $byCust[$no]);
            $sends[$k]['sent'] = $sentAt[(string) $no] ?? $sends[$k]['sent'];
        }
    }
    foreach ($sends as &$s) {
        if ($s['channel'] !== 'whatsapp') continue;
        $s['body'] = "שלום רב,\n\n" . (count($s['files']) > 1 ? "חשבוניות $mHe מצ\"ב" : "חשבונית $mHe מצ\"ב") . "\n\nבברכה\nשמרי\nריטיילומטיקס";
    }
    unset($s);
    $notListed = array_values(array_diff(array_keys($byCust), array_map('strval', array_keys($list))));
    sort($notListed);
    return ['sends' => array_values($sends), 'noInvoice' => $noInvoice, 'notListed' => $notListed, 'listCount' => count($list)];
}

// ── Mail (Zoho SMTP) ─────────────────────────────────────────────────────────────────────────────────────────

function is_mail_config(): array
{
    $c = json_decode((string) @file_get_contents(IS_MAIL_CONFIG), true);
    return is_array($c) ? $c : [];
}

function is_mail_ready(): bool
{
    $c = is_mail_config();
    return !empty($c['username']) && !empty($c['app_password']) && !str_contains((string) $c['app_password'], 'xxxx');
}

/** A mail with PDF attachments over SMTP with implicit TLS; BCC to the sender. Throws on a refusal. */
function is_mail_send(string $to, string $subject, string $body, array $files): void
{
    $c = is_mail_config();
    $host = $c['smtp_host'] ?? 'smtp.zoho.com';
    $port = (int) ($c['smtp_port'] ?? 465);
    $user = (string) $c['username'];
    $pass = (string) $c['app_password'];
    $fromName = (string) ($c['from_name'] ?? 'ריטיילומטיקס');
    $bcc = (string) ($c['bcc'] ?? $user);
    $enc = fn($s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
    $boundary = 'is_' . bin2hex(random_bytes(8));
    $msg = implode("\r\n", [
        'From: ' . $enc($fromName) . " <$user>", "To: <$to>", 'Subject: ' . $enc($subject), 'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . substr(strrchr($user, '@'), 1) . '>',
        'MIME-Version: 1.0', "Content-Type: multipart/mixed; boundary=\"$boundary\"", '',
        "--$boundary", 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', '',
        rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body))))),
    ]);
    foreach ($files as $f) {
        $name = basename($f);
        $msg .= "\r\n--$boundary\r\nContent-Type: application/pdf; name=\"" . $enc($name) . "\"\r\nContent-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name) . "\r\n\r\n"
            . rtrim(chunk_split(base64_encode((string) file_get_contents($f))));
    }
    $msg .= "\r\n--$boundary--";
    $msg = preg_replace('/^\./m', '..', $msg);   // dot-stuffing

    $fp = @stream_socket_client("ssl://$host:$port", $errno, $errstr, 25, STREAM_CLIENT_CONNECT,
        stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]));
    if (!$fp) throw new RuntimeException("אין חיבור לשרת המייל $host:$port ($errstr)");
    stream_set_timeout($fp, 60);
    $cmd = function (string $line, array $ok) use ($fp) {
        if ($line !== '') fwrite($fp, $line . "\r\n");
        $resp = '';
        while (($l = fgets($fp, 2048)) !== false) { $resp .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
        if (!in_array((int) substr($resp, 0, 3), $ok, true)) {
            $shown = preg_match('/^(AUTH|[A-Za-z0-9+\/=]{8,}$)/', $line) ? '(הזדהות)' : mb_substr($line, 0, 40);
            throw new RuntimeException("שרת המייל דחה את $shown: " . trim($resp));
        }
    };
    try {
        $cmd('', [220]);
        $cmd('EHLO retailomatics.local', [250]);
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode($user), [334]);
        $cmd(base64_encode($pass), [235]);
        $cmd("MAIL FROM:<$user>", [250]);
        $cmd("RCPT TO:<$to>", [250, 251]);
        if ($bcc !== '' && strcasecmp($bcc, $to) !== 0) $cmd("RCPT TO:<$bcc>", [250, 251]);
        $cmd('DATA', [354]);
        $cmd($msg . "\r\n.", [250]);
        $cmd('QUIT', [221]);
    } finally {
        fclose($fp);
    }
}
