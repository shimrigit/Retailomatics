<?php
// Notifier.php — every POAgent notification goes through poagent_notify(), so the channel can change
// in one place: today e-mail (Gmail SMTP with an app password), later WhatsApp (once Meta allows it).
//
// Each notification is kept in POAgent/NotifyOutbox/<time>_<id>.json (git-ignored):
//   {id, created, list, subject, text, link, to: [{user, email}], channel, result, error, meta}
// channel "outbox" = kept only (no mail config yet, or it is turned off) — the notifications page shows it;
// "email" = sent. A user on the list with no e-mail address is listed with an empty email (not reached).
//
// Mail config: POAgent/notify_config.json (git-ignored — the password never goes into git):
//   {"enabled": true, "smtp_host": "smtp.gmail.com", "smtp_port": 465,
//    "username": "...@gmail.com", "app_password": "xxxx xxxx xxxx xxxx", "from_name": "POAgent – ריטיילומטיקס"}
require_once __DIR__ . '/UserProfiles.php';
require_once __DIR__ . '/filename_utils.php';

if (!defined('POAGENT_NOTIFY_OUTBOX')) define('POAGENT_NOTIFY_OUTBOX', __DIR__ . '/../NotifyOutbox');   // tests use their own
if (!defined('POAGENT_NOTIFY_CONFIG')) define('POAGENT_NOTIFY_CONFIG', __DIR__ . '/../notify_config.json');   // tests: none (no real mail)

function poagent_notify_config(): array
{
    $c = json_decode((string) @file_get_contents(POAGENT_NOTIFY_CONFIG), true);
    return is_array($c) ? $c : [];
}

/** The channel notifications go out on now: 'email' when the mail config is complete and enabled, else 'outbox'. */
function poagent_notify_channel(): string
{
    $c = poagent_notify_config();
    return !empty($c['enabled']) && !empty($c['username']) && !empty($c['app_password']) ? 'email' : 'outbox';
}

/**
 * Notifies a distribution list (lib/UserProfiles.php POAGENT_NOTIFY_LISTS) or given user ids.
 * $text: plain text (lines); $link: an optional URL to open (e.g. the order waiting for approval).
 * $html: optional HTML version of the mail (e.g. the status report as a coloured table); $text stays the fallback.
 * $attachments: [['path', 'name', 'mime']] files attached to the mail (e.g. the approved order's PDF).
 * Returns the stored record. Never throws for a delivery problem — it is recorded in 'error'.
 */
function poagent_notify($listOrUsers, string $subject, string $text, string $link = '', array $meta = [], string $html = '', array $attachments = []): array
{
    $list = is_string($listOrUsers) ? $listOrUsers : '';
    $users = is_string($listOrUsers) ? poagent_list_members($listOrUsers) : array_values(array_map('strval', $listOrUsers));
    $to = array_map(fn($u) => ['user' => $u, 'email' => poagent_user_email($u)], $users);
    $rec = [
        'id' => bin2hex(random_bytes(4)), 'created' => (new DateTime('now', new DateTimeZone('Asia/Jerusalem')))->format('Y-m-d H:i:s'),
        'list' => $list, 'subject' => $subject, 'text' => $text, 'link' => $link, 'to' => $to,
        'channel' => poagent_notify_channel(), 'result' => 'kept', 'error' => '', 'meta' => $meta, 'html' => $html !== '', 'attachments' => array_column($attachments, 'name'),
    ];
    $emails = array_values(array_unique(array_filter(array_column($to, 'email'))));
    if (!$to) {
        $rec['result'] = 'no_recipients';
        $rec['error'] = $list !== '' ? 'אין אף אחד ברשימה "' . (POAGENT_NOTIFY_LISTS[$list] ?? $list) . '"' : 'אין נמענים';
    } elseif ($rec['channel'] === 'email') {
        if (!$emails) {
            $rec['result'] = 'failed';
            $rec['error'] = 'לאף נמען אין כתובת מייל';
        } else {
            try {
                poagent_smtp_send($emails, $subject, $text . ($link !== '' ? "\n\n" . $link : ''), $html, $attachments);
                $rec['result'] = 'sent';
            } catch (Throwable $e) {
                $rec['result'] = 'failed';
                $rec['error'] = $e->getMessage();
            }
        }
    }
    if (!is_dir(POAGENT_NOTIFY_OUTBOX)) mkdir(POAGENT_NOTIFY_OUTBOX, 0777, true);
    poagent_write_json_atomic(POAGENT_NOTIFY_OUTBOX . '/' . str_replace([' ', ':'], ['_', ''], $rec['created']) . '_' . $rec['id'] . '.json', $rec);
    return $rec;
}

/** The newest notifications, newest first. */
function poagent_notify_recent(int $limit = 50): array
{
    $files = glob(POAGENT_NOTIFY_OUTBOX . '/*.json') ?: [];
    rsort($files);
    $out = [];
    foreach (array_slice($files, 0, $limit) as $f) {
        $r = json_decode((string) file_get_contents($f), true);
        if (is_array($r)) $out[] = $r;
    }
    return $out;
}

/** A mail over SMTP with implicit TLS (Gmail: smtp.gmail.com:465 + an app password): plain text, or text + HTML (multipart/alternative). */
function poagent_smtp_send(array $to, string $subject, string $text, string $html = '', array $attachments = []): void
{
    $c = poagent_notify_config();
    $host = $c['smtp_host'] ?? 'smtp.gmail.com';
    $port = (int) ($c['smtp_port'] ?? 465);
    $user = (string) $c['username'];
    $pass = str_replace(' ', '', (string) $c['app_password']);
    $fromName = (string) ($c['from_name'] ?? 'POAgent');

    $fp = @stream_socket_client("ssl://{$host}:{$port}", $errno, $errstr, 20, STREAM_CLIENT_CONNECT,
        stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]));
    if (!$fp) throw new RuntimeException("אין חיבור לשרת המייל {$host}:{$port} ({$errstr})");
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): string {
        $resp = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return $resp;
    };
    $cmd = function (string $line, array $ok) use ($fp, $read): string {
        if ($line !== '') fwrite($fp, $line . "\r\n");
        $resp = $read();
        if (!in_array((int) substr($resp, 0, 3), $ok, true)) {
            $shown = str_starts_with($line, 'AUTH') || preg_match('/^[A-Za-z0-9+\/=]+$/', $line) ? '(הזדהות)' : $line;
            throw new RuntimeException("שרת המייל דחה את {$shown}: " . trim($resp));
        }
        return $resp;
    };
    try {
        $cmd('', [220]);
        $cmd('EHLO poagent.local', [250]);
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode($user), [334]);
        $cmd(base64_encode($pass), [235]);
        $cmd("MAIL FROM:<{$user}>", [250]);
        foreach ($to as $addr) $cmd("RCPT TO:<{$addr}>", [250, 251]);
        $cmd('DATA', [354]);
        $enc = fn($s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $headers = [
            'From: ' . $enc($fromName) . " <{$user}>",
            'To: ' . implode(', ', array_map(fn($a) => "<{$a}>", $to)),
            'Subject: ' . $enc($subject),
            'Date: ' . date('r'),
            'MIME-Version: 1.0',
        ];
        $b64 = fn(string $s) => chunk_split(base64_encode(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $s))));
        // the readable part: plain text, or text + HTML (multipart/alternative)
        if ($html === '') {
            $inner = ["Content-Type: text/plain; charset=UTF-8", "Content-Transfer-Encoding: base64"];
            $innerBody = $b64($text);
        } else {
            $bd = 'poa_' . bin2hex(random_bytes(8));
            $inner = ["Content-Type: multipart/alternative; boundary=\"{$bd}\""];
            $part = fn(string $type, string $s) => "--{$bd}\r\nContent-Type: {$type}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($s);
            $innerBody = $part('text/plain', $text) . $part('text/html', $html) . "--{$bd}--";
        }
        if (!$attachments) {
            array_push($headers, ...$inner);
            $body = $innerBody;
        } else {   // multipart/mixed: the readable part, then the files
            $mx = 'poam_' . bin2hex(random_bytes(8));
            $headers[] = "Content-Type: multipart/mixed; boundary=\"{$mx}\"";
            $body = "--{$mx}\r\n" . implode("\r\n", $inner) . "\r\n\r\n" . $innerBody . "\r\n";
            foreach ($attachments as $at) {
                $bytes = @file_get_contents((string) $at['path']);
                if ($bytes === false) throw new RuntimeException('קובץ מצורף חסר: ' . ($at['name'] ?? ''));
                $fn = $enc((string) ($at['name'] ?? basename((string) $at['path'])));
                $mime = (string) ($at['mime'] ?? 'application/octet-stream');
                $body .= "--{$mx}\r\nContent-Type: {$mime}; name=\"{$fn}\"\r\nContent-Disposition: attachment; filename=\"{$fn}\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode($bytes));
            }
            $body .= "--{$mx}--";
        }
        $cmd(implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.", [250]);
        $cmd('QUIT', [221]);
    } finally {
        fclose($fp);
    }
}
