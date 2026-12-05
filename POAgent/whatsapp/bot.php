<?php
/**
 * POAgent — WhatsApp bot handler (mobile web launcher).
 *
 * Registered in whatsapp_app/apps.json for the POAgent business line
 * (052-2649555 / 972522649555). WaRouter matches the number, enforces the
 * sender allowlist, normalizes the payload, and calls
 * poagent_whatsapp_handle_event() once per inbound message.
 *
 * The phone user does NOT run the PO flow inside WhatsApp. Any inbound
 * message gets a short greeting plus a one-tap link into the real PO web
 * pages — POAgent/m/?t=<token> — already authenticated as the sender's phone
 * number. Token issue/verify + link building: mobile_link.php. Landing
 * script: POAgent/m/index.php.
 *
 * Parked, not wired in: po_flow.php (the earlier in-chat supplier/search/
 * confirm conversation). The idle-session sweep below
 * (poagent_whatsapp_sweep_idle_sessions, still invoked by session_sweeper.php)
 * is dormant too — there is no multi-step chat state to time out now. Both
 * are kept for a future chat flow, if one is wanted again.
 *
 * Identity: the token — and every PO created through the link — is keyed on
 * the sender's phone number. The apps.json allowlist name is a display nick
 * only. allowlist_mode "enforced" still decides who gets a link at all.
 *
 * The WhatsApp ordering benchmark: a phone set in users.php to method A / B / C
 * orders inside WhatsApp instead (bench_common.php poagent_bench_handle());
 * everyone else gets the link as above. The idle sweep below runs for those
 * conversations.
 */

require_once __DIR__ . '/../../whatsapp_app/lib/WaClient.php';
require_once __DIR__ . '/../../whatsapp_app/lib/WaSessionStore.php';
require_once __DIR__ . '/mobile_link.php';
require_once __DIR__ . '/../lib/UserAccess.php';
require_once __DIR__ . '/bench_common.php';

const POAGENT_WA_APP_ID  = 'poagent';
if (!defined('POAGENT_WA_LOG_DIR')) define('POAGENT_WA_LOG_DIR', __DIR__ . '/logs');   // tests point it elsewhere

// Message types that count as "the user said something" → send a link.
// Anything else (reactions, location, system, unsupported…) is logged and ignored.
// 'order' = a WhatsApp catalog cart (benchmark method C). image / document = a
// delivery note photo — only for a phone on a benchmark method (dn_chat.php);
// for everyone else they're ignored, as before.
const POAGENT_WA_ACTIONABLE_TYPES = ['text', 'interactive', 'button', 'order', 'image', 'document', 'audio'];

// Idle sweep defaults; a benchmark conversation uses bench_common.php's longer ones.
const POAGENT_WA_IDLE_REMINDER_AFTER_SECONDS = 300; // 5 minutes
const POAGENT_WA_IDLE_CLOSE_AFTER_SECONDS    = 60;  // +1 minute after the reminder

/**
 * Registry handler. $event is WaRouter's normalized event. Must not throw
 * (the router catches, but keep it clean).
 *
 * Behaviour: greet + send a fresh tokenized login link. No session is
 * written — the link is self-contained and short-lived, so a new message
 * simply yields a new link.
 */
function poagent_whatsapp_handle_event(array $event): void
{
    $from = (string) ($event['from'] ?? '');
    $type = (string) ($event['type'] ?? '');
    if ($from === '') {
        return;
    }

    if (!in_array($type, POAGENT_WA_ACTIONABLE_TYPES, true)) {
        poagent_whatsapp_log([
            'ts'      => date('c'),
            'event'   => 'ignored_type',
            'from'    => $from,
            'in_type' => $type,
        ]);
        return;
    }

    $phoneNumberId = (string) ($event['business_phone_number_id'] ?? '');
    $name = poagent_whatsapp_resolve_display_name($event);

    // Blocked in users.php: no login link.
    if (poagent_access_is_blocked($from)) {
        $sent = WaClient::text($phoneNumberId, $from, 'הגישה שלך ל-POAgent חסומה. לפרטים פנה/י למשרד.');
        poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'blocked', 'from' => $from, 'reply_sent' => $sent]);
        return;
    }

    // A 6-digit number is a desktop login code (index.php shows it): log that
    // computer in as this sender. Anything else gets the phone login link —
    // or, for a phone set to a benchmark method, goes to that method. While a
    // method waits for a search / quantity, digits are that, not a code
    // (unless sent as "כניסה 123456", like the QR code does).
    $mode = poagent_access_wa_mode($from);
    // (audio = a dictated order: only a phone on method E.)
    if (($mode === '' && in_array($type, ['image', 'document'], true)) || ($type === 'audio' && $mode !== 'e')) {
        poagent_whatsapp_log(['ts' => date('c'), 'event' => 'ignored_type', 'from' => $from, 'in_type' => $type]);
        return;
    }
    $text = (string) ($event['text'] ?? '');
    // A purchasing manager's "אישורים": the orders waiting for him + a login link straight to the approval page.
    // Any method; he writes first, so the reply is inside WhatsApp's 24-hour window (no template needed).
    // A tap on an order's [אשר] / [דחה] / [ערוך] (sent by "אישורים").
    $replyId = (string) ($event['reply_id'] ?? '');
    if (str_starts_with($replyId, 'appr:')) {
        poagent_whatsapp_approval_tap($phoneNumberId, $from, $name, $replyId);
        return;
    }
    if (preg_match('/^\s*(אישורים|אישור הזמנות)\s*$/u', $text)) {
        poagent_whatsapp_reject_reason_clear($from);
        poagent_whatsapp_edit_clear($from);
        poagent_whatsapp_send_approvals($phoneNumberId, $from, $name);
        return;
    }
    // After [דחה]: the next text is the reason (or "ביטול").
    if ($type === 'text' && poagent_whatsapp_reject_reason_pending($from)) {
        poagent_whatsapp_reject_with_reason($phoneNumberId, $from, $name, $text);
        return;
    }
    // After [ערוך]: the PM's text is changes to that order ("חלב 5", "בלי לחם") — like method D's list.
    if ($type === 'text' && poagent_whatsapp_edit_pending($from)) {
        poagent_whatsapp_edit_text($phoneNumberId, $from, $name, $text);
        return;
    }
    $isCode = $mode === '' || !poagent_bench_takes_digits($event['session'] ?? null)
        ? preg_match('/(?<!\d)(\d{6})(?!\d)/', $text, $m)
        : preg_match('/^\s*כניסה\s*(\d{6})\s*$/u', $text, $m);
    if ($isCode) {
        $result = poagent_access_claim_code($m[1], $from, $name);
        poagent_login_log('desktop_code', $from, "code_{$result}");
        $reply = [
            'ok'      => '✅ נכנסת למערכת במחשב' . ($name !== '' ? " בשם {$name}" : '') . '.',
            'invalid' => 'הקוד לא תקף או שפג תוקפו. רענן/י את דף הכניסה במחשב ושלח/י את הקוד החדש.',
            'limited' => 'יותר מדי ניסיונות עם קוד שגוי. נסה/י שוב בעוד כמה דקות.',
        ][$result];
        $sent = WaClient::text($phoneNumberId, $from, $reply);
        poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'desktop_code', 'from' => $from, 'result' => $result, 'reply_sent' => $sent]);
        return;
    }

    if ($mode !== '') {
        poagent_bench_handle($event, $mode, $name);
        return;
    }
    poagent_whatsapp_send_login_link($phoneNumberId, $from, $name);
}

/** The greeting with the one-tap login link into the PO web pages. */
function poagent_whatsapp_send_login_link(string $phoneNumberId, string $from, string $name): void
{
    $link   = poagent_wa_mobile_link($from, $name);
    $ttlMin = max(1, (int) round(POAGENT_WA_LINK_TTL / 60));
    $body   = 'שלום' . ($name !== '' ? " $name" : '') . " 👋\n"
            . "מערכת ההזמנות של POAgent.\n\n"
            . "לחצו על הכפתור למטה כדי להיכנס למערכת.";
    $footer = "הקישור בתוקף ל-{$ttlMin} דקות";

    // cta_url (not text()) — keeps the actual tokenized URL off the chat
    // bubble entirely, behind a plain button label, instead of a raw link
    // wrapped across several lines (see the screenshot that prompted this).
    $sent = WaClient::ctaUrl($phoneNumberId, $from, $body, 'כניסה למערכת', $link, $footer);
    if ($sent) poagent_access_note_link($from);

    poagent_whatsapp_log([
        'ts'         => date('c'),
        'direction'  => 'mobile_link_sent',
        'from'       => $from,
        'display'    => $name,
        'reply_sent' => $sent,
    ]);
}

/**
 * The mobile user's DISPLAY nickname (never the identity — that's the phone
 * number). apps.json allowlist name → WhatsApp profile name → bare number.
 */
function poagent_whatsapp_resolve_display_name(array $event): string
{
    foreach ([$event['allowlist_name'] ?? '', $event['contact_name'] ?? ''] as $candidate) {
        $candidate = trim((string) $candidate);
        if ($candidate !== '') {
            return $candidate;
        }
    }
    return (string) ($event['from'] ?? '');
}

/** First idle nudge; $closeAfter = seconds until the close. */
function poagent_whatsapp_idle_reminder_text(int $closeAfter = POAGENT_WA_IDLE_CLOSE_AFTER_SECONDS): string
{
    $minutes = max(1, (int) round($closeAfter / 60));
    return 'עדיין שם/ה? אם לא נמשיך את השיחה, היא תיסגר בעוד ' . ($minutes === 1 ? 'דקה' : "{$minutes} דקות") . '.';
}

/** Idle close message. */
function poagent_whatsapp_idle_closed_text(): string
{
    return 'השיחה הסתיימה. כדי להתחיל שיחה חדשה, פשוט שלח/י לנו הודעה.';
}

/**
 * Idle-timeout sweep (session_sweeper.php). The link itself writes no session;
 * the benchmark conversations do — they get longer times (bench_common.php),
 * and one closed half-way is logged as an abandoned attempt.
 *
 * @return array{reminders_sent:int, sessions_closed:int}
 */
function poagent_whatsapp_sweep_idle_sessions(): array
{
    $remindersSent  = 0;
    $sessionsClosed = 0;

    foreach (WaSessionStore::allForApp(POAGENT_WA_APP_ID) as $session) {
        $waId           = (string) ($session['wa_id'] ?? '');
        $data           = $session['data'] ?? [];
        $phoneNumberId  = (string) ($data['business_phone_number_id'] ?? '');
        $lastInboundAt  = (string) ($data['last_inbound_at'] ?? $session['updated_at'] ?? '');
        $reminderSentAt = $data['reminder_sent_at'] ?? null;

        if ($waId === '' || $lastInboundAt === '' || !empty($data['idle'])) {
            continue;   // idle = a benchmark conversation parked between orders
        }
        $bench = $data['bench'] ?? null;
        $dn = str_starts_with((string) ($session['state'] ?? ''), 'd_');   // a delivery note being photographed
        [$remindAfter, $closeAfter] = $bench || $dn
            ? [POAGENT_BENCH_IDLE_REMINDER_AFTER_SECONDS, POAGENT_BENCH_IDLE_CLOSE_AFTER_SECONDS]
            : [POAGENT_WA_IDLE_REMINDER_AFTER_SECONDS, POAGENT_WA_IDLE_CLOSE_AFTER_SECONDS];

        if ($reminderSentAt) {
            $idleSinceReminder = time() - strtotime((string) $reminderSentAt);
            if ($idleSinceReminder >= $closeAfter) {
                $sent = WaClient::text($phoneNumberId, $waId, poagent_whatsapp_idle_closed_text());
                if ($bench) poagent_bench_finish($waId, $bench, 'abandoned');
                foreach ($data['dn_pages'] ?? [] as $page) @unlink($page);   // a delivery note never finished
                WaSessionStore::clear($waId);
                $sessionsClosed++;
                poagent_whatsapp_log([
                    'ts' => date('c'), 'event' => 'session_closed_idle', 'from' => $waId, 'reply_sent' => $sent,
                ]);
            }
            continue;
        }

        $idleSinceInbound = time() - strtotime($lastInboundAt);
        if ($idleSinceInbound >= $remindAfter) {
            $sent = WaClient::text($phoneNumberId, $waId, poagent_whatsapp_idle_reminder_text($closeAfter));
            WaSessionStore::patchData($waId, ['reminder_sent_at' => date('c')]);
            $remindersSent++;
            poagent_whatsapp_log([
                'ts' => date('c'), 'event' => 'idle_reminder_sent', 'from' => $waId, 'reply_sent' => $sent,
            ]);
        }
    }

    return ['reminders_sent' => $remindersSent, 'sessions_closed' => $sessionsClosed];
}

/** One JSON object per line, one file per day. */
function poagent_whatsapp_log(array $entry): void
{
    if (!is_dir(POAGENT_WA_LOG_DIR)) {
        @mkdir(POAGENT_WA_LOG_DIR, 0775, true);
    }
    @file_put_contents(
        POAGENT_WA_LOG_DIR . '/bot_' . date('Y-m-d') . '.log',
        json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

/**
 * "אישורים" (lib/Approvals.php): to a purchasing manager — each order waiting for approval as its own message (supplier,
 * who, the lines, total, the possible saving at another supplier) with [✔ אשר] [✖ דחה] [✏ ערוך / ספקים] — approve /
 * reject right in the chat; editing, duplicating to another supplier and the per-line alternatives are on the
 * approval page, reached by [ערוך] (a login link). Up to 5 orders; more → a button to the page with all of them.
 * To anyone else — that the command is for purchasing managers.
 */
function poagent_whatsapp_send_approvals(string $phoneNumberId, string $from, string $name): void
{
    require_once __DIR__ . '/../lib/Approvals.php';
    if (!poagent_is_purchasing_manager($from)) {
        $sent = WaClient::text($phoneNumberId, $from, 'הפקודה "אישורים" מיועדת למנהלי רכש. כדי להיכנס למערכת כתבו: אתר');
        poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'approvals_not_pm', 'from' => $from, 'reply_sent' => $sent]);
        return;
    }
    $pending = poagent_pending_approvals();
    if (!$pending) {
        $sent = WaClient::text($phoneNumberId, $from, '👍 אין הזמנות שממתינות לאישור.');
        poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'approvals_none', 'from' => $from, 'reply_sent' => $sent]);
        return;
    }
    $shown = array_slice($pending, 0, 5);
    if (count($pending) > 1) {
        WaClient::text($phoneNumberId, $from, '⏳ ' . count($pending) . ' הזמנות ממתינות לאישורך' . (count($pending) > 5 ? ' (5 הראשונות כאן)' : '') . ':');
    }
    $sent = true;
    foreach ($shown as $po) {
        $sent = WaClient::buttons($phoneNumberId, $from, poagent_whatsapp_approval_card($po), [
            ['id' => 'appr:ok:' . $po['core_name'], 'title' => '✔ אשר'],
            ['id' => 'appr:no:' . $po['core_name'], 'title' => '✖ דחה'],
            ['id' => 'appr:menu:' . $po['core_name'], 'title' => '🔁 שכפל / ערוך'],
        ]) && $sent;
    }
    if (count($pending) > count($shown)) {
        $ttlMin = max(1, (int) round(POAGENT_WA_LINK_TTL / 60));
        $ok = WaClient::ctaUrl($phoneNumberId, $from, '…ועוד ' . (count($pending) - count($shown)) . ' הזמנות ממתינות. כולן בדף האישורים:',
            'כל ההזמנות', poagent_wa_mobile_link($from, $name, 'approvals'), "הקישור בתוקף ל-{$ttlMin} דקות");
        if ($ok) poagent_access_note_link($from);
    }
    poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'approvals_sent', 'from' => $from, 'pending' => count($pending), 'reply_sent' => $sent]);
}

/** One pending order as a WhatsApp message body (≤ 1024 characters). */
function poagent_whatsapp_approval_card(array $po): string
{
    $ils = fn(int $ag) => '₪' . number_format($ag / 100, 2);
    $alt = poagent_approval_alternatives($po);
    $out = ['⏳ *' . ($po['unique_id'] ?? '') . '* · ' . ($po['supplier_id'] ?? ''),
            'הוזמנה ע"י ' . ($po['generator_name'] ?? $po['generator_id'] ?? '')
            . (!empty($po['delivery_date']) ? ' · אספקה ' . date('d/m', strtotime($po['delivery_date'])) : '')];
    if (!empty($po['duplicated_from'])) $out[] = '🔁 שוכפלה מהזמנה ' . $po['duplicated_from']['unique_id'];
    $out[] = '';
    $items = array_values($po['items'] ?? []);
    foreach (array_slice($items, 0, 10) as $l) {
        $p = (int) ($l['unit_price_agorot'] ?? 0);
        $out[] = '• ' . mb_substr((string) ($l['name'] ?? ''), 0, 40) . ' × ' . (int) $l['qty'] . ' · ' . ($p > 0 ? $ils($p * (int) $l['qty']) : 'מיטבי');
    }
    if (count($items) > 10) $out[] = '…ועוד ' . (count($items) - 10) . ' שורות';
    $out[] = '*סה"כ ' . $ils(POStore::totalAgorot($po)) . '*';
    if ($alt['saving'] > 0) {
        $out[] = '💡 ' . $alt['cheaperLines'] . ' שורות זולות יותר אצל ' . implode(', ', array_keys($alt['bySupplier'])) . ' — חיסכון אפשרי ' . $ils($alt['saving']);
    }
    if (!empty($po['edits'])) $out[] = '✏ נערכה ע"י ' . (end($po['edits'])['by_name'] ?? '');
    $text = implode("\n", $out);
    return mb_strlen($text) > 1000 ? mb_substr($text, 0, 997) . '…' : $text;
}

/** [✔ אשר] / [✖ דחה] / [✏ ערוך] on an order — reply id "appr:ok|no|ed:<core_name>". */
function poagent_whatsapp_approval_tap(string $phoneNumberId, string $from, string $name, string $replyId): void
{
    require_once __DIR__ . '/../lib/Approvals.php';
    if (!poagent_is_purchasing_manager($from)) {
        WaClient::text($phoneNumberId, $from, 'רק מנהל רכש יכול לאשר או לדחות הזמנות.');
        return;
    }
    if (!preg_match('/^appr:(ok|no|ed|web|done|menu|dup|dupk|dupm|dupx):([A-Za-z0-9_-]+)(?:\|(.+))?$/u', $replyId, $m)) return;
    $act = $m[1];
    $core = $m[2];
    $sup = (string) ($m[3] ?? '');
    $po = POStore::loadByCoreName($core);
    $id = (string) ($po['unique_id'] ?? '');
    if (!$po || ($po['status'] ?? '') !== 'pending') {
        WaClient::text($phoneNumberId, $from, 'ההזמנה ' . $id . ' כבר לא ממתינה לאישור' . ($po ? ' — ' . poagent_approval_label($po) : '') . '.');
        return;
    }
    if (in_array($act, ['menu', 'dup', 'dupk', 'dupm', 'dupx'], true)) {
        poagent_whatsapp_duplicate_tap($phoneNumberId, $from, $name, $act, $po, $sup);
        return;
    }
    if ($act === 'ed') {
        poagent_write_json_atomic(poagent_whatsapp_edit_file($from), ['core_name' => $core, 'at' => time()]);
        WaClient::text($phoneNumberId, $from, "✏ עריכת הזמנה {$id} · " . ($po['supplier_id'] ?? '') . "\n"
            . "כתבו את השינויים, שורה לכל פריט:\n"
            . "• *חלב 5* — כמות חדשה לפריט שבהזמנה, או פריט חדש מהמחירון\n"
            . "• *בלי לחם* (או *לחם 0*) — הסרת שורה\n"
            . "אפשר כמה שורות בהודעה אחת. המחירים לפי המחירון. לסיום כתבו: סיום");
        WaClient::buttons($phoneNumberId, $from, poagent_whatsapp_approval_card($po), poagent_whatsapp_edit_buttons($core));
        poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'approval_edit_chat', 'from' => $from, 'core' => $core]);
        return;
    }
    if ($act === 'done') {
        poagent_whatsapp_edit_clear($from);
        WaClient::text($phoneNumberId, $from, "סיימתם לערוך את {$id} — היא עדיין ממתינה לאישור. כתבו \"אישורים\" כדי לראות את הממתינות.");
        return;
    }
    if ($act === 'web') {
        $ttlMin = max(1, (int) round(POAGENT_WA_LINK_TTL / 60));
        $ok = WaClient::ctaUrl($phoneNumberId, $from,
            "הזמנה {$id} בדף האישורים: כל הספקים האחרים של כל מוצר, שכפול לספק אחר, ועריכה.",
            'פתח בדף', poagent_wa_mobile_link($from, $name, 'approvals:' . $core), "הקישור בתוקף ל-{$ttlMin} דקות");
        if ($ok) poagent_access_note_link($from);
        poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'approval_edit_link', 'from' => $from, 'core' => $core, 'reply_sent' => $ok]);
        return;
    }
    if ($act === 'no') {
        poagent_whatsapp_edit_clear($from);
        poagent_write_json_atomic(poagent_whatsapp_reject_reason_file($from), ['core_name' => $core, 'at' => time()]);
        WaClient::text($phoneNumberId, $from, "✖ דחיית הזמנה {$id} · " . ($po['supplier_id'] ?? '') . "\nכתבו את סיבת הדחייה (היא תישלח למזמין), או \"ביטול\".");
        return;
    }
    poagent_whatsapp_edit_clear($from);
    try {
        $po = poagent_approval_decide($core, 'approve', $from, $name !== '' ? $name : $from);
        $left = count(poagent_pending_approvals());
        $pdfNote = poagent_po_pdf_label($po['pdf_sent'] ?? []);
        $reply = "✔ הזמנה {$id} · " . ($po['supplier_id'] ?? '') . ' אושרה. המזמין קיבל הודעה.'
            . ($pdfNote !== '' ? "
📄 PDF להעברה לספק: {$pdfNote}" : '')
            . ($left ? "\nממתינות עוד {$left} — כתבו: אישורים" : '');
    } catch (Throwable $e) {
        $reply = '✖ ' . $e->getMessage();
    }
    WaClient::text($phoneNumberId, $from, $reply);
    poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'approval_chat', 'from' => $from, 'core' => $core, 'decision' => 'approve']);
}

/** Where the order waiting for a rejection reason is kept between the [דחה] tap and the reason (15 minutes). */
function poagent_whatsapp_reject_reason_file(string $from): string
{
    return WA_SESSION_DIR . '/poagent_reject_' . preg_replace('/\D/', '', $from) . '.json';
}

function poagent_whatsapp_reject_reason_pending(string $from): ?array
{
    $f = poagent_whatsapp_reject_reason_file($from);
    $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    if (!$d) return null;
    if (time() - (int) ($d['at'] ?? 0) > 900) { @unlink($f); return null; }
    return $d;
}

function poagent_whatsapp_reject_reason_clear(string $from): void
{
    @unlink(poagent_whatsapp_reject_reason_file($from));
}

function poagent_whatsapp_reject_with_reason(string $phoneNumberId, string $from, string $name, string $text): void
{
    require_once __DIR__ . '/../lib/Approvals.php';
    $d = poagent_whatsapp_reject_reason_pending($from);
    poagent_whatsapp_reject_reason_clear($from);
    $text = trim($text);
    if (preg_match('/^(ביטול|בטל)$/u', $text)) {
        WaClient::text($phoneNumberId, $from, 'הדחייה בוטלה — ההזמנה עדיין ממתינה לאישור.');
        return;
    }
    try {
        $po = poagent_approval_decide((string) $d['core_name'], 'reject', $from, $name !== '' ? $name : $from, mb_substr($text, 0, 300));
        $left = count(poagent_pending_approvals());
        $reply = '✖ הזמנה ' . ($po['unique_id'] ?? '') . ' · ' . ($po['supplier_id'] ?? '') . " נדחתה. המזמין קיבל הודעה עם הסיבה."
            . ($left ? "\nממתינות עוד {$left} — כתבו: אישורים" : '');
    } catch (Throwable $e) {
        $reply = '✖ ' . $e->getMessage();
    }
    WaClient::text($phoneNumberId, $from, $reply);
    poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'approval_chat', 'from' => $from, 'core' => $d['core_name'] ?? '', 'decision' => 'reject']);
}

/** The buttons under an order while it is edited in the chat. */
function poagent_whatsapp_edit_buttons(string $core): array
{
    return [
        ['id' => 'appr:ok:' . $core, 'title' => '✔ אשר'],
        ['id' => 'appr:no:' . $core, 'title' => '✖ דחה'],
        ['id' => 'appr:menu:' . $core, 'title' => '🔁 שכפל / ערוך'],
    ];
}

/** The order a PM is editing in the chat (after [ערוך]), 30 minutes from the last change. */
function poagent_whatsapp_edit_file(string $from): string
{
    return WA_SESSION_DIR . '/poagent_edit_' . preg_replace('/\D/', '', $from) . '.json';
}

function poagent_whatsapp_edit_pending(string $from): ?array
{
    $f = poagent_whatsapp_edit_file($from);
    $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    if (!$d) return null;
    if (time() - (int) ($d['at'] ?? 0) > 1800) { @unlink($f); return null; }
    return $d;
}

function poagent_whatsapp_edit_clear(string $from): void
{
    @unlink(poagent_whatsapp_edit_file($from));
}

/**
 * The lines of an edit message: [['text', 'qty' (0 = remove) | null]]. Method D's reading ("חלב 5", "חלב x5"),
 * plus removal: "בלי לחם", "הסר / הורד / מחק / בטל לחם", "לחם 0".
 */
function poagent_whatsapp_edit_parse(string $text): array
{
    $out = [];
    foreach (preg_split('/\R/u', $text) as $line) {
        $line = trim(preg_replace('/^\s*(?:[-•*·]+|\d{1,2}[.)])\s+/u', '', $line));
        if ($line === '') continue;
        if (preg_match('/^(?:בלי|ללא|הסר|להסיר|הורד|להוריד|מחק|למחוק|בטל|לבטל)\s+(.+)$/u', $line, $m)) {
            $out[] = ['text' => trim($m[1]), 'qty' => 0];
        } elseif (preg_match('/^(.+?)(?:\s+[xX×*]?\s*|\s*[-–:,*×]\s*)0$/u', $line, $m)) {
            $out[] = ['text' => trim($m[1], " \t-–:,"), 'qty' => 0];
        } else {
            $out = array_merge($out, poagent_bench_d_parse($line));
        }
    }
    return $out;
}

/** A PM's changes to the order being edited: each line → its order line (new quantity / removed) or a new item. */
function poagent_whatsapp_edit_text(string $phoneNumberId, string $from, string $name, string $text): void
{
    require_once __DIR__ . '/../lib/Approvals.php';
    $d = poagent_whatsapp_edit_pending($from);
    $core = (string) $d['core_name'];
    $po = POStore::loadByCoreName($core);
    if (!$po || ($po['status'] ?? '') !== 'pending') {
        poagent_whatsapp_edit_clear($from);
        WaClient::text($phoneNumberId, $from, 'ההזמנה כבר לא ממתינה לאישור — העריכה הסתיימה.');
        return;
    }
    if (preg_match('/^\s*(סיום|סיימתי|יציאה)\s*$/u', $text)) {
        poagent_whatsapp_edit_clear($from);
        WaClient::text($phoneNumberId, $from, 'העריכה הסתיימה — ההזמנה עדיין ממתינה לאישור.');
        return;
    }
    $items = array_values($po['items'] ?? []);
    $inOrder = [];
    foreach ($items as $i => $l) $inOrder[ltrim((string) $l['barcode'], '0')] = $i;
    $qty = $add = $problems = [];
    foreach (array_slice(poagent_whatsapp_edit_parse($text), 0, 40) as $l) {
        if ($l['qty'] === null) { $problems[] = "⚠️ חסרה כמות: {$l['text']}"; continue; }
        $found = poagent_bench_d_match((string) $po['supplier_id'], $l['text']);
        // a line of the order first: "חלב" means the milk already ordered even if the list has several milks
        $hits = array_values(array_filter($found, fn($it) => isset($inOrder[ltrim((string) $it['barcode'], '0')])));
        if (!$hits) {   // a word of an order line's name ("לחם" for "לחם אחיד פרוס")
            $qn = CatalogIndex::normalize($l['text']);
            foreach ($items as $it) if ($qn !== '' && str_contains(CatalogIndex::normalize((string) $it['name']), $qn)) $hits[] = $it;
        }
        if (count($hits) === 1) { $qty[$inOrder[ltrim((string) $hits[0]['barcode'], '0')]] = (string) $l['qty']; continue; }
        if (count($hits) > 1) { $problems[] = "❓ כמה שורות בהזמנה מתאימות ל\"{$l['text']}\" — כתבו את השם המלא:\n   " . implode(' / ', array_map(fn($h) => $h['name'], $hits)); continue; }
        if ($l['qty'] === 0) { $problems[] = "🚫 \"{$l['text']}\" לא בהזמנה"; continue; }
        if (count($found) === 1) { $add[] = ['barcode' => $found[0]['barcode'], 'qty' => (string) $l['qty']]; continue; }
        $problems[] = $found
            ? "❓ לא ברור איזה מוצר — כתבו את השם המלא או המק\"ט:\n   " . implode(' / ', array_map(fn($h) => $h['name'], array_slice($found, 0, 5))) . (count($found) > 5 ? ' …' : '')
            : "🚫 אין במחירון של " . $po['supplier_id'] . " מוצר כזה: {$l['text']}";
    }
    $report = [];
    if ($qty || $add) {
        try {
            $po = poagent_approval_edit($core, $qty, $add, $from, $name !== '' ? $name : $from);
            $report[] = "✓ עודכן:\n• " . implode("\n• ", end($po['edits'])['changes']);
        } catch (Throwable $e) {
            $report[] = '✖ ' . $e->getMessage();
        }
    }
    if ($problems) $report[] = implode("\n", $problems);
    if (!$report) $report[] = 'לא הבנתי שינוי. כתבו למשל: חלב 5 / בלי לחם';
    poagent_write_json_atomic(poagent_whatsapp_edit_file($from), ['core_name' => $core, 'at' => time()]);
    WaClient::text($phoneNumberId, $from, mb_substr(implode("\n\n", $report), 0, 3800));
    WaClient::buttons($phoneNumberId, $from, poagent_whatsapp_approval_card($po), poagent_whatsapp_edit_buttons($core));
    poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'approval_edit_text', 'from' => $from, 'core' => $core, 'changed' => (bool) ($qty || $add), 'problems' => count($problems)]);
}

/**
 * [🔁 שכפל / ערוך] and what follows, all in the chat:
 *   menu        → a list: ✏ edit here, up to 8 suppliers that carry the order's products (n/N lines, the total
 *                 there, cheaper / dearer), 🌐 the page (all suppliers per line, a supplier per line)
 *   dup|<sup>   → "what about the original?" [העבר לספק] [שכפל, השאר מקור] [ביטול]
 *   dupm / dupk → the copy is made (a draft, pending) and opened for editing in the chat right away
 */
function poagent_whatsapp_duplicate_tap(string $phoneNumberId, string $from, string $name, string $act, array $po, string $sup): void
{
    $core = (string) $po['core_name'];
    $id = (string) ($po['unique_id'] ?? '');
    $ils = fn(int $ag) => '₪' . number_format($ag / 100, 2);
    $opts = poagent_approval_supplier_options($po);
    $diff = function (array $o) use ($ils): string {
        if ($o['zero']) return 'יש מחיר מיטבי';
        $d = $o['total'] - $o['orig'];
        return $d < 0 ? 'חיסכון ' . $ils(-$d) : ($d > 0 ? 'יקר ב-' . $ils($d) : 'אותו מחיר');
    };
    if ($act === 'menu') {
        $rows = [['id' => 'appr:ed:' . $core, 'title' => '✏ ערוך את ההזמנה', 'description' => 'כמויות, הסרה והוספה של פריטים — בכתיבה כאן']];
        foreach (array_slice($opts, 0, 8) as $o) {
            $rows[] = ['id' => 'appr:dup:' . $core . '|' . $o['supplier'], 'title' => '🔁 ' . $o['supplier'],
                       'description' => "{$o['lines']}/{$o['of']} שורות · " . $ils($o['total']) . ' · ' . $diff($o)];
        }
        $rows[] = ['id' => 'appr:web:' . $core, 'title' => '🌐 פתח בדף', 'description' => 'כל הספקים לכל שורה, ספק אחר לכל שורה'];
        $body = "הזמנה {$id} · " . ($po['supplier_id'] ?? '') . ' · ' . $ils(POStore::totalAgorot($po)) . "\n"
            . ($opts ? 'לשכפול — בחרו ספק (n/N = כמה משורות ההזמנה יש לו, והמחיר שלהן אצלו)' . (count($opts) > 8 ? '. עוד ' . (count($opts) - 8) . ' ספקים בדף.' : '.')
                     : 'אין ספקים אחרים שמחזיקים מוצרים מההזמנה — אפשר לערוך אותה.');
        WaClient::list($phoneNumberId, $from, $body, $rows, 'בחירה', 'שכפול / עריכה');
        return;
    }
    if ($act === 'dupx') {
        WaClient::text($phoneNumberId, $from, "השכפול בוטל — הזמנה {$id} לא השתנתה.");
        return;
    }
    $o = null;
    foreach ($opts as $x) if ($x['supplier'] === $sup) { $o = $x; break; }
    if (!$o) {
        WaClient::text($phoneNumberId, $from, "הספק {$sup} לא מחזיק מוצרים מהזמנה {$id}.");
        return;
    }
    if ($act === 'dup') {
        $all = $o['lines'] >= $o['of'];
        WaClient::buttons($phoneNumberId, $from,
            "🔁 שכפול הזמנה {$id} ל*{$sup}*\n{$o['lines']} מתוך {$o['of']} שורות · " . $ils($o['total']) . ' · ' . $diff($o)
            . ($all ? '' : "\n(" . ($o['of'] - $o['lines']) . ' שורות אין לו — הן נשארות רק בהזמנה המקורית)')
            . "\n\nמה לעשות עם ההזמנה המקורית ({$id})?\n"
            . '• *שמור הזמנה מקורית* — היא נשארת כמו שהיא, ממתינה לאישור' . "\n"
            . ($all ? '• *בטל הזמנה מקורית* — היא מבוטלת, נשארת רק ההזמנה החדשה'
                    : '• *הסר שורות מהמקורית* — השורות ששוכפלו יוסרו מהמקורית, השאר נשארות בה'),
            [['id' => 'appr:dupk:' . $core . '|' . $sup, 'title' => '✔ שמור הזמנה מקורית'],
             ['id' => 'appr:dupm:' . $core . '|' . $sup, 'title' => $all ? '✖ בטל הזמנה מקורית' : '✖ הסר שורות מהמקורית']]);
        return;
    }
    try {
        $new = poagent_approval_duplicate($core, poagent_approval_choice_for($po, $sup), $from, $name !== '' ? $name : $from, $act === 'dupm' ? 'move' : 'keep');
    } catch (Throwable $e) {
        WaClient::text($phoneNumberId, $from, '✖ ' . $e->getMessage());
        return;
    }
    $copy = $new[0];
    $after = POStore::loadByCoreName($core);
    $origLine = ($after['status'] ?? '') === 'cancelled' ? "הזמנה {$id} בוטלה (הועברה כולה)."
        : ($act === 'dupm' ? "מהזמנה {$id} הוסרו השורות שהועברו — היא עדיין ממתינה (" . $ils(POStore::totalAgorot($after)) . ")." : "הזמנה {$id} נשארה כמו שהיא, ממתינה לאישור.");
    poagent_write_json_atomic(poagent_whatsapp_edit_file($from), ['core_name' => $copy['core_name'], 'at' => time()]);
    WaClient::text($phoneNumberId, $from, "🔁 נוצרה טיוטה *{$copy['unique_id']}* ל{$sup} · " . $ils(POStore::totalAgorot($copy)) . "\n{$origLine}\n\n"
        . "✏ הטיוטה פתוחה לעריכה — כתבו שינויים (למשל: חלב 5 / בלי לחם), ואז אשרו.");
    WaClient::buttons($phoneNumberId, $from, poagent_whatsapp_approval_card($copy), poagent_whatsapp_edit_buttons($copy['core_name']));
    poagent_whatsapp_log(['ts' => date('c'), 'direction' => 'approval_duplicate_chat', 'from' => $from, 'core' => $core, 'to' => $sup, 'copy' => $copy['unique_id'], 'mode' => $act]);
}
