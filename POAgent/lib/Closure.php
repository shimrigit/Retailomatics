<?php
// Closure.php — stage 6 (§12): a purchasing manager ends an order on purpose, and the order's life in Priority.
//
// Two decisions, kept in the PO's "closure": {kind, by, by_name, at, reason, note, from_status, outstanding,
// priority_open, priority_done_at/by/by_name}:
//   close  — part of the goods came (prcv): "closed", what arrived is accepted, the rest is not waited for. Nothing
//            else is created — the delivery notes already record what came ("ordered A, got B, fine" = close).
//   cancel — nothing came (open): "cancelled" with a reason. Never deleted: the number may already be at the supplier
//            or in Priority, and the report (stage 7) shows it.
// An order closed by itself (everything arrived) has no "closure" — that stays as it was (decision Dec 3, 2026).
// The creator is told (not a PM ending their own order). A PM can reopen either one (back to open / prcv).
//
// Priority (decision Dec 3, 2026): POAgent never changes an existing Priority document. When the order is in
// Priority, ending it here leaves a reminder ("close / cancel it in Priority too") until a user marks it done —
// later a sync that reads Priority's screen (now and then; with Priority's API, continuously) will do it.
// "Sent to the supplier" is marked by hand the same way ("sent": {at, by, by_name}).
require_once __DIR__ . '/POStore.php';
require_once __DIR__ . '/VSStore.php';
require_once __DIR__ . '/DiffEngine.php';
require_once __DIR__ . '/UserProfiles.php';
require_once __DIR__ . '/Notifier.php';

const POAGENT_CLOSE_REASONS = [
    'enough'    => 'מה שהגיע מספיק',
    'no_supply' => 'הספק לא יספק את היתרה',
    'elsewhere' => 'הוזמן ממקום אחר',
    'other'     => 'אחר',
];
const POAGENT_CANCEL_REASONS = [
    'not_needed' => 'לא נחוצה יותר',
    'mistake'    => 'הוזמנה בטעות',
    'elsewhere'  => 'הוזמן ממקום אחר',
    'no_supply'  => 'הספק לא יכול לספק',
    'other'      => 'אחר',
];

/** The lines still owed on an order: [['barcode', 'name', 'ordered', 'received', 'missing']] (missing > 0 only). */
function poagent_close_outstanding(array $po): array
{
    $got = [];
    foreach (VSStore::listForPo((string) $po['core_name']) as $vs) {
        foreach ($vs['line_items'] ?? [] as $l) {
            if (empty($l['not_delivered'])) $got[(string) $l['barcode']] = ($got[(string) $l['barcode']] ?? 0) + (int) $l['dn_qty'];
        }
    }
    $out = [];
    foreach ($po['items'] ?? [] as $it) {
        $r = $got[(string) $it['barcode']] ?? 0;
        if ($r < (int) $it['qty']) {
            $out[] = ['barcode' => (string) $it['barcode'], 'name' => (string) ($it['name'] ?? ''), 'ordered' => (int) $it['qty'], 'received' => $r, 'missing' => (int) $it['qty'] - $r];
        }
    }
    return $out;
}

/** What a PM can do to end this order now: 'close' (part came), 'cancel' (nothing came), or a Hebrew reason why not. */
function poagent_end_action(array $po): string
{
    switch ((string) ($po['status'] ?? '')) {
        case 'prcv':   return 'close';
        case 'open':   return 'cancel';
        case 'preocr': return 'יש תעודת משלוח שממתינה לעיבוד — עבד אותה או מחק אותה קודם.';
        default:       return 'אפשר לסגור הזמנה שהתקבלה חלקית, או לבטל הזמנה שלא הגיע לה כלום.';
    }
}

/** Can this order be closed now? '' = yes, else why not (Hebrew). */
function poagent_close_blocker(array $po): string
{
    $a = poagent_end_action($po);
    return $a === 'close' ? '' : ($a === 'cancel' ? 'לא הגיע עדיין כלום להזמנה — בטל אותה במקום לסגור.' : $a);
}

/** Closes a partly received order by a PM's decision. Returns the updated PO. */
function poagent_po_close(string $coreName, string $pmId, string $pmName, string $reason, string $note = ''): array
{
    return poagent_po_end('close', $coreName, $pmId, $pmName, $reason, $note);
}

/** Cancels an order nothing arrived for, by a PM's decision. Returns the updated PO. */
function poagent_po_cancel(string $coreName, string $pmId, string $pmName, string $reason, string $note = ''): array
{
    return poagent_po_end('cancel', $coreName, $pmId, $pmName, $reason, $note);
}

function poagent_po_end(string $kind, string $coreName, string $pmId, string $pmName, string $reason, string $note): array
{
    $verb = $kind === 'close' ? 'לסגור' : 'לבטל';
    if (!poagent_is_purchasing_manager($pmId)) throw new RuntimeException("רק מנהל רכש יכול {$verb} הזמנה");
    $po = POStore::loadByCoreName($coreName);
    if (!$po) throw new RuntimeException('ההזמנה לא נמצאה');
    $can = poagent_end_action($po);
    if ($can !== $kind) {
        throw new RuntimeException(in_array($can, ['close', 'cancel'], true)
            ? ($can === 'close' ? 'כבר הגיעו פריטים להזמנה — סגור אותה במקום לבטל.' : 'לא הגיע עדיין כלום להזמנה — בטל אותה במקום לסגור.')
            : $can);
    }
    $reasons = $kind === 'close' ? POAGENT_CLOSE_REASONS : POAGENT_CANCEL_REASONS;
    if (!isset($reasons[$reason])) throw new RuntimeException('יש לבחור סיבה');
    $note = trim($note);
    if ($reason === 'other' && $note === '') throw new RuntimeException('בסיבה "אחר" יש לכתוב הסבר');

    $outstanding = poagent_close_outstanding($po);
    $inPriority = !empty($po['priority']['po_number']);
    POStore::setClosure($coreName, ['kind' => $kind, 'by' => $pmId, 'by_name' => $pmName, 'at' => date('c'), 'reason' => $reason,
                                    'note' => $note, 'from_status' => $po['status'], 'outstanding' => $outstanding,
                                    // still open in Priority → has to be ended there by hand; a reminder until it is marked done
                                    'priority_open' => $inPriority && ($kind === 'cancel' || $outstanding)]);
    POStore::setStatus($coreName, $kind === 'close' ? 'closed' : 'cancelled');
    $po = POStore::loadByCoreName($coreName);

    $id = (string) ($po['unique_id'] ?? '');
    $done = $kind === 'close' ? 'נסגרה' : 'בוטלה';
    $lines = ["הזמנה {$id} לספק " . ($po['supplier_id'] ?? '') . " {$done} ע\"י {$pmName}.",
              'סיבה: ' . $reasons[$reason] . ($note !== '' ? " — {$note}" : '')];
    if ($kind === 'close' && $outstanding) {
        $lines[] = '';
        $lines[] = 'לא סופקו (ולא יחכו להם):';
        foreach ($outstanding as $o) $lines[] = "• {$o['name']} ({$o['barcode']}): הוזמנו {$o['ordered']}, הגיעו {$o['received']}";
    }
    $creator = (string) ($po['generator_id'] ?? '');
    if ($creator !== '' && $creator !== $pmId) {
        poagent_notify([$creator], "הזמנה {$done}: {$id}", implode("\n", $lines), '',
            ['type' => $kind === 'close' ? 'po_closed' : 'po_cancelled', 'core_name' => $coreName, 'reason' => $reason]);
    }
    return $po;
}

/** Reopens an order a PM closed or cancelled: back to what its deliveries say (open / prcv). Returns the updated PO. */
function poagent_po_reopen(string $coreName, string $pmId, string $pmName): array
{
    if (!poagent_is_purchasing_manager($pmId)) throw new RuntimeException('רק מנהל רכש יכול לפתוח הזמנה מחדש');
    $po = POStore::loadByCoreName($coreName);
    if (!$po) throw new RuntimeException('ההזמנה לא נמצאה');
    if (!in_array($po['status'] ?? '', ['closed', 'cancelled'], true) || empty($po['closure'])) throw new RuntimeException('ההזמנה לא נסגרה או בוטלה בהחלטה');
    $status = DiffEngine::statusFromHistory($po, VSStore::listForPo($coreName));
    if ($status === 'closed') throw new RuntimeException('כל הפריטים כבר התקבלו — אין מה לפתוח');
    $history = $po['closure_history'] ?? [];
    $history[] = $po['closure'] + ['reopened_by' => $pmId, 'reopened_by_name' => $pmName, 'reopened_at' => date('c')];
    POStore::setClosureHistory($coreName, $history);
    POStore::setClosure($coreName, null);
    POStore::setStatus($coreName, $status);
    return POStore::loadByCoreName($coreName);
}

/** Is this order ended here but still open in Priority (waiting for someone to end it there by hand)? */
function poagent_closure_priority_pending(array $po): bool
{
    $c = $po['closure'] ?? null;
    return $c && !empty($c['priority_open']) && empty($c['priority_closed_at']);
}

/** Someone closed / cancelled the order in Priority by hand → the reminder goes away. Any POAgent user may mark it. */
function poagent_closure_mark_priority_closed(string $coreName, string $userId, string $userName): array
{
    $po = POStore::loadByCoreName($coreName);
    if (!$po || empty($po['closure'])) throw new RuntimeException('ההזמנה לא נסגרה או בוטלה בהחלטה');
    $c = $po['closure'];
    $c['priority_closed_at'] = date('c');
    $c['priority_closed_by'] = $userId;
    $c['priority_closed_by_name'] = $userName;
    POStore::setClosure($coreName, $c);
    return POStore::loadByCoreName($coreName);
}

/** Marks (or, $sent false, unmarks) the order as sent to the supplier — done in Priority, recorded here by hand. */
function poagent_po_mark_sent(string $coreName, string $userId, string $userName, bool $sent = true): array
{
    $po = POStore::loadByCoreName($coreName);
    if (!$po) throw new RuntimeException('ההזמנה לא נמצאה');
    if (in_array($po['status'] ?? '', ['pending', 'cancelled'], true)) throw new RuntimeException('אפשר לסמן כנשלחה רק הזמנה מאושרת ופעילה');
    POStore::setSent($coreName, $sent ? ['at' => date('c'), 'by' => $userId, 'by_name' => $userName] : null);
    return POStore::loadByCoreName($coreName);
}

/** "🔒 נסגרה בהחלטה ע"י X · date · reason — note" / "✖ בוטלה ע"י …", or '' */
function poagent_closure_label(array $po): string
{
    $c = $po['closure'] ?? null;
    if (!$c) return '';
    $cancel = ($c['kind'] ?? 'close') === 'cancel';
    return ($cancel ? '✖ בוטלה ע"י ' : '🔒 נסגרה בהחלטה ע"י ') . ($c['by_name'] ?? '') . ' · ' . date('d/m/Y H:i', strtotime((string) $c['at']))
        . ' · ' . (($c['reason'] ?? '') === 'priority' ? 'לפי פריוריטי' : (($cancel ? POAGENT_CANCEL_REASONS : POAGENT_CLOSE_REASONS)[$c['reason'] ?? ''] ?? ''))
        . (($c['note'] ?? '') !== '' ? ' — ' . $c['note'] : '');
}

/** "📤 נשלחה לספק · date · by X", or '' */
function poagent_sent_label(array $po): string
{
    $s = $po['sent'] ?? null;
    return $s ? '📤 נשלחה לספק · ' . date('d/m/Y H:i', strtotime((string) $s['at'])) . ' · סומן ע"י ' . ($s['by_name'] ?? '') : '';
}
