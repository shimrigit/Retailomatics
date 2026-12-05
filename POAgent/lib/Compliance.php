<?php
// Compliance.php — "בדיקת תאימות מול פריוריטי" (§12, Dec 3 2026): Priority is the source of truth for sent /
// closed / cancelled; users mark those in POAgent by hand. This check reads Priority (read only —
// C:\RetailAgents\Priority\read-status.js through PriorityTasks::readStatus) and lists where the two disagree, each
// with a button to mark POAgent accordingly. It changes nothing by itself. With Priority's REST API the same
// comparison will run continuously and carry the actions out.
require_once __DIR__ . '/POStore.php';
require_once __DIR__ . '/DNStore.php';
require_once __DIR__ . '/Closure.php';
require_once __DIR__ . '/PriorityTasks.php';

// Priority's purchase-order statuses (the customer's list, Dec 3 2026), grouped
const POAGENT_PRI_PO_NOT_SENT = ['טיוטא', 'מחכה לאישור', 'אושרה', 'פתיחה חוזרת'];
const POAGENT_PRI_PO_SENT = ['נשלחה', 'באוניה', 'אישור משלוח', 'פרופורמה'];
const POAGENT_PRI_PO_CLOSED = ['סגורה'];
const POAGENT_PRI_PO_CANCELLED = ['מבוטלת', 'נדחתה'];
// goods receipts
const POAGENT_PRI_GR_DRAFT = 'טיוטא';
const POAGENT_PRI_GR_FINAL = 'סופית';
const POAGENT_PRI_GR_CANCELLED = 'מבוטלת';

if (!defined('POAGENT_COMPLIANCE_FILE')) define('POAGENT_COMPLIANCE_FILE', POAGENT_PRIORITY_OUTBOX . '/compliance_last.json');

/**
 * What to read: every order that is in Priority and still matters — active here (open / prcv / preocr), ended here
 * but not yet confirmed done in Priority, or made in the last $days days — and the goods receipts of its notes.
 * Returns [['type' => po|gr, 'number', 'core_name', 'dn_core_name'?]].
 */
function poagent_compliance_targets(int $days = 7): array
{
    $since = time() - $days * 86400;
    $settled = poagent_compliance_settled();
    $out = [];
    foreach (POStore::listPOs() as $po) {
        if (isset($settled[$po['core_name']]) && in_array($po['status'] ?? '', ['closed', 'cancelled'], true)) continue;   // already the same in both, ended
        $num = (string) ($po['priority']['po_number'] ?? '');
        if ($num === '' || ($po['status'] ?? '') === 'pending') continue;
        $active = in_array($po['status'] ?? '', ['open', 'prcv', 'preocr'], true) || poagent_closure_priority_pending($po);
        $recent = strtotime((string) ($po['date_generated'] ?? '')) >= $since;
        if (!$active && !$recent) continue;
        $out[] = ['type' => 'po', 'number' => $num, 'core_name' => $po['core_name']];
        foreach (DNStore::listForPo((string) $po['core_name']) as $dn) {
            $gr = (string) ($dn['priority']['gr_number'] ?? '');
            if ($gr !== '') $out[] = ['type' => 'gr', 'number' => $gr, 'core_name' => $po['core_name'], 'dn_core_name' => $dn['dn_core_name'] ?? ''];
        }
    }
    return $out;
}

/**
 * The disagreements for one order, given what Priority says. $poStatus: Priority's status of the order ('' = not
 * found); $receipts: [gr_number => status]. Returns [['level' => warn|info, 'text', 'action' => ''|sent|close|cancel|done]].
 */
function poagent_compliance_issues(array $po, string $poStatus, array $receipts): array
{
    $issues = [];
    $num = (string) ($po['priority']['po_number'] ?? '');
    $here = (string) ($po['status'] ?? '');
    $c = $po['closure'] ?? null;
    $activeHere = in_array($here, ['open', 'prcv', 'preocr'], true);
    $gotHere = DiffEngine::statusFromHistory($po, VSStore::listForPo((string) $po['core_name'])) !== 'open';   // goods taken in here → close, none → cancel
    $endAct = $gotHere ? 'close' : 'cancel';
    $hereHe = ['open' => 'פתוחה', 'prcv' => 'נקלטה חלקית', 'preocr' => 'עם תעודה שממתינה לעיבוד'][$here] ?? $here;
    if ($poStatus === '') {
        $issues[] = ['level' => 'warn', 'text' => "ההזמנה {$num} לא נמצאה בפריוריטי", 'action' => ''];
    } elseif (in_array($poStatus, POAGENT_PRI_PO_CLOSED, true)) {
        if ($activeHere) $issues[] = ['level' => 'warn', 'text' => "סגורה בפריוריטי — ב-POAgent עדיין {$hereHe}" . ($gotHere ? '' : ' (לא נקלטה סחורה → מבוטלת)'), 'action' => $endAct];
        elseif (poagent_closure_priority_pending($po)) $issues[] = ['level' => 'info', 'text' => 'בוצע בפריוריטי (סגורה) — לא סומן כאן', 'action' => 'done'];
    } elseif (in_array($poStatus, POAGENT_PRI_PO_CANCELLED, true)) {
        if ($activeHere) $issues[] = ['level' => 'warn', 'text' => "{$poStatus} בפריוריטי — ב-POAgent עדיין {$hereHe}" . ($gotHere ? ' (נקלטה סחורה → סגורה)' : ''), 'action' => $endAct];
        elseif (poagent_closure_priority_pending($po)) $issues[] = ['level' => 'info', 'text' => "בוצע בפריוריטי ({$poStatus}) — לא סומן כאן", 'action' => 'done'];
    } else {   // still active in Priority
        if (in_array($poStatus, POAGENT_PRI_PO_SENT, true) && empty($po['sent']) && $here !== 'cancelled') {
            $issues[] = ['level' => 'warn', 'text' => "{$poStatus} בפריוריטי — לא סומנה כנשלחה ב-POAgent", 'action' => 'sent'];
        }
        if (in_array($poStatus, POAGENT_PRI_PO_NOT_SENT, true) && !empty($po['sent'])) {
            $issues[] = ['level' => 'warn', 'text' => "סומנה כנשלחה ב-POAgent, אבל בפריוריטי היא {$poStatus}", 'action' => ''];
        }
        if ($c && in_array($here, ['closed', 'cancelled'], true)) {
            $what = ($c['kind'] ?? '') === 'cancel' ? 'בוטלה' : 'נסגרה';
            $issues[] = ['level' => 'warn', 'action' => '',
                'text' => "{$what} ב-POAgent, אבל בפריוריטי היא עדיין {$poStatus}" . (!empty($c['priority_closed_at']) ? ' (סומן "בוצע בפריוריטי" — ולא בוצע)' : ' — צריך לעשות שם')];
        } elseif ($here === 'closed' && !$c) {
            $issues[] = ['level' => 'info', 'text' => "כל הסחורה התקבלה ב-POAgent, אבל בפריוריטי היא עדיין {$poStatus}", 'action' => ''];
        }
    }
    foreach ($receipts as $gr => $st) {
        if ($st === '') $issues[] = ['level' => 'warn', 'text' => "קבלת הסחורה {$gr} לא נמצאה בפריוריטי", 'action' => ''];
        elseif ($st === POAGENT_PRI_GR_DRAFT) $issues[] = ['level' => 'warn', 'text' => "קבלת הסחורה {$gr} עדיין בטיוטא — להפוך לסופית בפריוריטי", 'action' => ''];
        elseif ($st === POAGENT_PRI_GR_CANCELLED) $issues[] = ['level' => 'warn', 'text' => "קבלת הסחורה {$gr} מבוטלת בפריוריטי — התעודה עדיין נספרת ב-POAgent", 'action' => ''];
    }
    return $issues;
}

/** Runs the check: reads Priority, evaluates, saves the result (POAGENT_COMPLIANCE_FILE). Returns it. */
function poagent_compliance_run(string $by): array
{
    $targets = poagent_compliance_targets();
    $rec = ['at' => date('c'), 'by' => $by, 'ok' => true, 'code' => 'OK', 'message' => '', 'checked' => 0, 'orders' => []];
    if (!$targets) {
        poagent_write_json_atomic(POAGENT_COMPLIANCE_FILE, $rec);
        return $rec;
    }
    $run = PriorityTasks::readStatus(array_map(fn($t) => ['type' => $t['type'], 'number' => $t['number']], $targets));
    $read = [];
    foreach ($run['result']['docs'] ?? [] as $d) $read[$d['type'] . ':' . $d['number']] = $d;
    $rec['ok'] = $run['ok'];
    $rec['code'] = $run['code'];
    $rec['message'] = $run['message'];
    $rec['checked'] = count($read);
    $byPo = [];
    foreach ($targets as $t) $byPo[$t['core_name']][] = $t;
    foreach ($byPo as $core => $ts) {
        $po = POStore::loadByCoreName($core);
        if (!$po) continue;
        $poDoc = null;
        $receipts = [];
        $missingRead = false;
        foreach ($ts as $t) {
            $d = $read[$t['type'] . ':' . $t['number']] ?? null;
            if (!$d || !empty($d['error'])) { $missingRead = true; continue; }
            if ($t['type'] === 'po') $poDoc = $d; else $receipts[$t['number']] = $d['found'] ? (string) $d['status'] : '';
        }
        if (!$poDoc) {   // not read (the run stopped, or an error on it) — not a disagreement
            $rec['orders'][] = ['core_name' => $core, 'unique_id' => $po['unique_id'] ?? '', 'supplier' => $po['supplier_id'] ?? '',
                'po_number' => $po['priority']['po_number'] ?? '', 'here' => $po['status'] ?? '', 'priority' => null, 'receipts' => $receipts, 'issues' => [], 'unread' => true];
            continue;
        }
        $pst = $poDoc['found'] ? (string) $poDoc['status'] : '';
        $rec['orders'][] = ['core_name' => $core, 'unique_id' => $po['unique_id'] ?? '', 'supplier' => $po['supplier_id'] ?? '',
            'po_number' => $po['priority']['po_number'] ?? '', 'here' => $po['status'] ?? '', 'priority' => $pst, 'receipts' => $receipts,
            'issues' => poagent_compliance_issues($po, $pst, $receipts), 'unread' => $missingRead];
    }
    $rec['settled'] = array_keys(poagent_compliance_settled() + poagent_compliance_settled_in($rec));
    poagent_write_json_atomic(POAGENT_COMPLIANCE_FILE, $rec);
    return $rec;
}

/** The orders of a check's result that are ended in both systems with nothing open (receipts final). [core => true] */
function poagent_compliance_settled_in(array $rec): array
{
    $out = [];
    foreach ($rec['orders'] ?? [] as $o) {
        $ended = in_array($o['priority'] ?? '', array_merge(POAGENT_PRI_PO_CLOSED, POAGENT_PRI_PO_CANCELLED), true) && in_array($o['here'] ?? '', ['closed', 'cancelled'], true);
        if ($ended && !$o['issues'] && empty($o['unread'])) $out[$o['core_name']] = true;
    }
    return $out;
}

/** Orders earlier checks found settled — not read again (kept across runs). [core => true] */
function poagent_compliance_settled(): array
{
    $last = poagent_compliance_last() ?? [];
    return array_fill_keys($last['settled'] ?? [], true) + poagent_compliance_settled_in($last);
}

function poagent_compliance_last(): ?array
{
    $d = json_decode((string) @file_get_contents(POAGENT_COMPLIANCE_FILE), true);
    return is_array($d) ? $d : null;
}

/**
 * A button of the check: marks POAgent as Priority says. sent → "נשלחה לספק"; close / cancel → the order ends here
 * with the reason "לפי פריוריטי" (no PM decision needed — it already happened in Priority; nobody is notified);
 * done → the "do it in Priority too" reminder is marked done. Returns the updated PO.
 */
function poagent_compliance_apply(string $coreName, string $action, string $userId, string $userName, string $priorityStatus = ''): array
{
    $po = POStore::loadByCoreName($coreName);
    if (!$po) throw new RuntimeException('ההזמנה לא נמצאה');
    switch ($action) {
        case 'sent':
            return poagent_po_mark_sent($coreName, $userId, $userName . ' (לפי פריוריטי)');
        case 'done':
            return poagent_closure_mark_priority_closed($coreName, $userId, $userName . ' (לפי פריוריטי)');
        case 'close':
        case 'cancel':
            if (!in_array($po['status'] ?? '', ['open', 'prcv', 'preocr'], true)) throw new RuntimeException('ההזמנה כבר לא פעילה ב-POAgent');
            if (($po['status'] ?? '') === 'preocr') throw new RuntimeException('יש תעודת משלוח שממתינה לעיבוד — עבד אותה או מחק אותה קודם');
            POStore::setClosure($coreName, ['kind' => $action, 'by' => $userId, 'by_name' => $userName, 'at' => date('c'), 'reason' => 'priority',
                'note' => $priorityStatus !== '' ? "בפריוריטי: {$priorityStatus}" : '', 'from_status' => $po['status'],
                'outstanding' => poagent_close_outstanding($po), 'priority_open' => false]);
            POStore::setStatus($coreName, $action === 'close' ? 'closed' : 'cancelled');
            return POStore::loadByCoreName($coreName);
    }
    throw new RuntimeException('פעולה לא מוכרת');
}
