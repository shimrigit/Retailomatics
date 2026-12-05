<?php
// StatusReport.php — stage 7 (§12): the order status report ("דוחות" page, reports.php; later a scheduled mail).
//
// Each order gets one letter A–E that follows the flow of the order (the customer's revision, Dec 5 2026):
//   A — open: waiting for the purchasing manager's approval and for sending to the supplier. Moves on only once it
//       is marked "נשלחה לספק" (later, with the Priority API, approval + sending happen together).
//   B — approved and sent to the supplier (in Priority); no goods yet.
//   C — received as ordered: every line came in the quantity ordered; closed (in Priority too), receipt final.
//   D — received differently (less, more, or items not ordered) and still open — waiting for goods / a decision.
//   E — received differently and closed — closed by a decision (or closed by itself when everything came with
//       extras; extras are handled, if at all, as a new order: complementary / credit).
// The Priority side (sent / closed / receipt "סופית") is what the user marks here; the compliance check finds where
// Priority says otherwise. Outside A–E: "בוטלה" (X).
// Price gap: per delivered line, (delivery-note price − order price) × quantity, summed; a line ordered at 0 /
// "מיטבי" never counts (spec). Items not ordered are "עודף", not a price gap.
require_once __DIR__ . '/POStore.php';
require_once __DIR__ . '/VSStore.php';
require_once __DIR__ . '/DNStore.php';
require_once __DIR__ . '/Closure.php';

const POAGENT_REPORT_STATUS = [
    'A' => 'פתוחה — ממתינה לאישור ולשליחה',
    'B' => 'אושרה ונשלחה לספק',
    'C' => 'התקבלה לפי ההזמנה — סגורה',
    'D' => 'התקבלה שונה — פתוחה, מחכים לסחורה',
    'E' => 'התקבלה שונה — סגורה בהחלטה',
    'X' => 'בוטלה',
];
/** What each letter means, for the legend on the reports page and in the mail. */
const POAGENT_REPORT_HELP = [
    'A' => 'ההזמנה נוצרה ומחכה לאישור מנהל הרכש ולשליחה לספק. עוברת ל-B רק אחרי שסומנה "נשלחה לספק".',
    'B' => 'ההזמנה אושרה ונשלחה לספק (בפריוריטי). עוד לא התקבלה סחורה. אם בפריוריטי לא סומנה כנשלחה — בדיקת התאימות תגלה.',
    'C' => 'כל הפריטים התקבלו בכמות שהוזמנה. ההזמנה סגורה בפריוריטי והתעודה סופית.',
    'D' => 'התקבלה סחורה אבל שונה מההזמנה (פחות / יותר / פריטים שלא הוזמנו). ההזמנה פתוחה בפריוריטי ומחכים לסחורה. התעודה סופית.',
    'E' => 'התקבלה סחורה שונה מההזמנה וההזמנה נסגרה בהחלטה (או נסגרה מעצמה כשהכול הגיע עם עודף). התעודה סופית. טיפול בעודף — הזמנה משלימה או זיכוי — כהזמנה חדשה.',
    'X' => 'ההזמנה בוטלה (לא הגיעה סחורה).',
];
const POAGENT_REPORT_OPEN = ['A', 'B', 'D'];   // "רק פתוחות"
/** One order's line of the report. */
function poagent_report_row(array $po): array
{
    $ordered = [];
    foreach ($po['items'] ?? [] as $it) $ordered[(string) $it['barcode']] = ($ordered[(string) $it['barcode']] ?? 0) + (int) $it['qty'];
    $got = [];
    $extraItems = 0;
    $gap = 0;
    $gapLines = 0;
    $deliveries = 0;
    foreach (VSStore::listForPo((string) $po['core_name']) as $vs) {
        $deliveries++;
        foreach ($vs['line_items'] ?? [] as $l) {
            if (!empty($l['not_delivered'])) continue;
            $b = (string) $l['barcode'];
            $got[$b] = ($got[$b] ?? 0) + (int) $l['dn_qty'];
            if (!empty($l['price_flagged']) && (int) $l['po_price_agorot'] > 0) {
                $gap += (int) $l['price_diff_agorot'] * (int) $l['dn_qty'];
                $gapLines++;
            }
        }
        $extraItems += count($vs['unmatched_dn_items'] ?? []);
    }
    $short = $over = 0;
    foreach ($ordered as $b => $q) {
        $r = $got[$b] ?? 0;
        if ($r < $q) $short++;
        if ($r > $q) $over++;
    }
    $any = array_sum($got) > 0 || $extraItems > 0;
    $status = (string) ($po['status'] ?? '');
    $exact = $short === 0 && $over === 0 && $extraItems === 0;
    if ($status === 'cancelled') $letter = 'X';
    elseif ($status === 'pending') $letter = 'A';
    elseif (!$any) $letter = $status === 'closed' ? 'E' : (!empty($po['sent']) ? 'B' : 'A');   // closed with nothing taken in here (e.g. closed in Priority) → E
    elseif ($exact) $letter = 'C';
    else $letter = $status === 'closed' ? 'E' : 'D';
    // Why it is A: still waiting for approval, or approved and not marked sent yet.
    $sub = $letter === 'A' ? ($status === 'pending' ? 'ממתינה לאישור מנהל רכש' : 'אושרה — עוד לא סומנה "נשלחה לספק"') : '';
    $c = $po['closure'] ?? null;
    return [
        'core_name' => (string) $po['core_name'], 'unique_id' => (string) ($po['unique_id'] ?? ''), 'date' => (string) ($po['date_generated'] ?? ''),
        'supplier' => (string) ($po['supplier_id'] ?? ''), 'by' => (string) ($po['generator_name'] ?? $po['generator_id'] ?? ''),
        'letter' => $letter, 'status_text' => POAGENT_REPORT_STATUS[$letter], 'status_sub' => $sub, 'here' => $status,
        'total' => POStore::totalAgorot($po), 'deliveries' => $deliveries, 'short_lines' => $short, 'over_lines' => $over, 'extra_items' => $extraItems,
        'price_gap' => $gap, 'price_gap_lines' => $gapLines,
        'priority' => (string) ($po['priority']['po_number'] ?? ''), 'sent' => !empty($po['sent']),
        'closure' => $c ? poagent_closure_label($po) : '', 'priority_pending' => poagent_closure_priority_pending($po),
    ];
}

/**
 * The report: orders made between $from and $to (Y-m-d, both included), optionally only open ones / only with a
 * price gap. Newest first. ['rows', 'counts' => [letter => n], 'gap_total', 'gap_orders', 'from', 'to', 'open_only', 'gaps_only'].
 */
function poagent_report(string $from, string $to, bool $openOnly = false, bool $gapsOnly = false): array
{
    $fromTs = strtotime($from . ' 00:00:00');
    $toTs = strtotime($to . ' 23:59:59');
    $rows = [];
    foreach (POStore::listPOs() as $po) {
        $ts = strtotime((string) ($po['date_generated'] ?? ''));
        if ($ts === false || $ts < $fromTs || $ts > $toTs) continue;
        $r = poagent_report_row($po);
        if ($openOnly && !in_array($r['letter'], POAGENT_REPORT_OPEN, true)) continue;
        if ($gapsOnly && $r['price_gap'] === 0) continue;
        $rows[] = $r;
    }
    usort($rows, fn($a, $b) => strcmp($b['date'], $a['date']) ?: strcmp($b['unique_id'], $a['unique_id']));
    $counts = array_count_values(array_column($rows, 'letter'));
    return ['rows' => $rows, 'counts' => $counts, 'gap_total' => array_sum(array_column($rows, 'price_gap')),
            'gap_orders' => count(array_filter($rows, fn($r) => $r['price_gap'] !== 0)),
            'from' => $from, 'to' => $to, 'open_only' => $openOnly, 'gaps_only' => $gapsOnly];
}

/** "₪1,234.50" / "−₪3.00" */
function poagent_report_money(int $agorot): string
{
    return ($agorot < 0 ? '−' : '') . '₪' . number_format(abs($agorot) / 100, 2);
}

/** The report as mail text (plain text, one block per order). */
function poagent_report_text(array $rep): string
{
    $d = fn(string $ymd) => date('d/m/Y', strtotime($ymd));
    $lines = ['דוח סטטוס הזמנות · ' . $d($rep['from']) . ' – ' . $d($rep['to'])
        . ($rep['open_only'] ? ' · רק פתוחות' : '') . ($rep['gaps_only'] ? ' · רק עם הפרשי מחיר' : '')];
    $lines[] = count($rep['rows']) . ' הזמנות. ' . implode(' · ', array_map(fn($k) => "{$k}: " . ($rep['counts'][$k] ?? 0), array_keys(POAGENT_REPORT_STATUS)));
    $lines[] = 'הפרשי מחיר: ' . ($rep['gap_orders'] ? "{$rep['gap_orders']} הזמנות, סה\"כ " . poagent_report_money($rep['gap_total']) : 'אין');
    $lines[] = '';
    foreach ($rep['rows'] as $r) {
        $bits = [$r['unique_id'] . ($r['priority'] !== '' ? " ({$r['priority']})" : ''), date('d/m/Y', strtotime($r['date'])), $r['supplier'], $r['by'],
                 poagent_report_money($r['total'])];
        $lines[] = "{$r['letter']} — " . implode(' · ', $bits);
        $more = [$r['status_text'] . ($r['status_sub'] !== '' ? " ({$r['status_sub']})" : '')];
        if ($r['price_gap'] !== 0) $more[] = 'פער מחיר: ' . poagent_report_money($r['price_gap']) . " ({$r['price_gap_lines']} שורות)";
        if ($r['extra_items']) $more[] = "{$r['extra_items']} פריטים שלא הוזמנו";
        if ($r['sent']) $more[] = 'נשלחה לספק';
        if ($r['priority_pending']) $more[] = 'לסגור / לבטל בפריוריטי';
        $lines[] = '    ' . implode(' · ', $more);
    }
    $lines[] = '';
    $lines[] = 'מקרא — זרימת ההזמנה A → B → C / D → E:';
    foreach (POAGENT_REPORT_STATUS as $k => $v) $lines[] = "{$k} — {$v}: " . POAGENT_REPORT_HELP[$k];
    return implode("\n", $lines);
}
