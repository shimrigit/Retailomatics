<?php
// StatusReport.php — stage 7 (§12): the order status report ("דוחות" page, reports.php; later a scheduled mail).
//
// Each order gets one letter A–E that follows the flow of the order (the customer's revision, Dec 5 2026):
//   A — open: waiting for the purchasing manager's approval and for sending to the supplier. Moves on only once it
//       is marked "נשלחה לספק" (later, with the Priority API, approval + sending happen together).
//   B — approved and sent to the supplier (in Priority); no goods yet.
//   C — received as ordered: every line came in the quantity ordered; closed (in Priority too), receipt final.
//   D — received differently (less, more, or items not ordered) and still open — waiting for goods / a decision.
//   E — received differently and closed by a purchasing manager's decision. Over-delivery / items not ordered never
//       close by themselves (Dec 5 2026). C, E and X are final (no reopening); going on = a new order.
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
    'C' => 'כל הפריטים התקבלו בדיוק בכמות שהוזמנה, בלי עודף — ההזמנה נסגרת לבד. סגורה בפריוריטי והתעודה סופית.',
    'D' => 'התקבלה סחורה אבל שונה מההזמנה (פחות / יותר / פריטים שלא הוזמנו). ההזמנה פתוחה בפריוריטי ומחכים לסחורה. התעודה סופית.',
    'E' => 'התקבלה סחורה שונה מההזמנה (חסר / עודף) וההזמנה נסגרה בהחלטת מנהל רכש. התעודה סופית. ההזמנה סופית — טיפול בחוסר או בעודף (הזמנה משלימה / זיכוי) נעשה כהזמנה חדשה.',
    'X' => 'ההזמנה בוטלה (לא הגיעה סחורה). סופי — כדי להמשיך, הזמנה חדשה.',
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
        'price_gap' => $gap, 'price_gap_lines' => $gapLines, 'best_note' => POStore::bestPriceNote($po),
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
        if ($r['best_note'] !== '') $more[] = $r['best_note'];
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

const POAGENT_REPORT_COLORS = ['A' => '#fff3cd', 'B' => '#d1ecf1', 'C' => '#d4edda', 'D' => '#ffe0b2', 'E' => '#e2e3f3', 'X' => '#f8d7da'];

/** The report as an HTML mail: a coloured summary, the table, the legend. Inline styles only (mail clients drop <style>). */
function poagent_report_html(array $rep, string $link = ''): string
{
    $h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
    $d = fn(string $ymd) => date('d/m/Y', strtotime($ymd));
    $C = POAGENT_REPORT_COLORS;
    $td = 'padding:7px 8px;border-bottom:1px solid #e3e3e3;text-align:right;vertical-align:top;font-size:13px';
    $th = 'padding:8px;background:#eef2f7;border-bottom:2px solid #cfd6df;text-align:right;font-size:13px;white-space:nowrap';
    $badge = fn($k) => "<span style=\"display:inline-block;min-width:20px;text-align:center;font-weight:bold;border-radius:5px;padding:2px 6px;background:{$C[$k]}\">{$k}</span>";

    $o = '<div dir="rtl" style="font-family:Arial,Helvetica,sans-serif;color:#222;text-align:right">';
    $o .= '<h2 style="margin:0 0 4px;font-size:20px">📊 דוח סטטוס הזמנות</h2>';
    $o .= '<div style="color:#555;font-size:14px;margin-bottom:12px">' . $h($d($rep['from']) . ' – ' . $d($rep['to']))
        . ($rep['open_only'] ? ' · רק פתוחות' : '') . ($rep['gaps_only'] ? ' · רק עם הפרשי מחיר' : '') . ' · ' . count($rep['rows']) . ' הזמנות</div>';
    // summary: one coloured cell per status, 0 too
    $o .= '<table cellpadding="0" cellspacing="6" style="border-collapse:separate;margin:0 0 6px -6px"><tr>';
    foreach (POAGENT_REPORT_STATUS as $k => $t) {
        $n = $rep['counts'][$k] ?? 0;
        $o .= "<td style=\"background:{$C[$k]};border-radius:6px;padding:6px 10px;font-size:13px;" . ($n ? '' : 'opacity:.55;') . "\"><b>{$k}</b> " . $h($t) . ": <b>{$n}</b></td>";
    }
    $o .= '</tr></table>';
    $o .= '<div style="background:#fff4e5;border-radius:6px;padding:6px 10px;font-size:13px;display:inline-block;margin-bottom:14px">הפרשי מחיר: '
        . ($rep['gap_orders'] ? "<b>{$rep['gap_orders']}</b> הזמנות · סה\"כ <b>" . $h(poagent_report_money($rep['gap_total'])) . '</b>' : 'אין') . '</div>';
    // the table
    $o .= '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:1100px">';
    $o .= "<tr><th style=\"$th\">סטטוס</th><th style=\"$th\">הזמנה</th><th style=\"$th\">תאריך</th><th style=\"$th\">ספק</th><th style=\"$th\">מזמין</th><th style=\"$th\">סה\"כ</th><th style=\"$th\">פער מחיר</th><th style=\"$th\">פרטים</th></tr>";
    foreach ($rep['rows'] as $r) {
        $k = $r['letter'];
        $st = $badge($k) . ' ' . $h($r['status_text']) . ($r['status_sub'] !== '' ? '<br><span style="color:#777;font-size:12px">' . $h($r['status_sub']) . '</span>' : '');
        $po = '<b>' . $h($r['unique_id']) . '</b>' . ($r['priority'] !== '' ? '<br><span style="color:#777;font-size:12px">' . $h($r['priority']) . '</span>' : '');
        $gap = $r['price_gap'] !== 0
            ? '<b style="color:' . ($r['price_gap'] > 0 ? '#a94400' : '#155724') . '">' . $h(poagent_report_money($r['price_gap'])) . "</b><br><span style=\"color:#777;font-size:12px\">{$r['price_gap_lines']} שורות</span>"
            : '<span style="color:#999">—</span>';
        if ($r['best_note'] !== '') $gap .= '<br><span style="color:#1d6fa5;font-size:12px">' . $h($r['best_note']) . '</span>';
        $more = [];
        if ($r['deliveries']) $more[] = "{$r['deliveries']} משלוחים";
        if ($r['short_lines'] && $r['deliveries']) $more[] = "{$r['short_lines']} שורות חסרות";
        if ($r['over_lines']) $more[] = "{$r['over_lines']} שורות בעודף";
        if ($r['extra_items']) $more[] = "{$r['extra_items']} פריטים שלא הוזמנו";
        if ($r['sent']) $more[] = '📤 נשלחה לספק';
        $det = $h(implode(' · ', $more));
        if ($r['closure'] !== '') $det .= ($det !== '' ? '<br>' : '') . '<span style="color:#555">' . $h($r['closure']) . '</span>';
        if ($r['priority_pending']) $det .= '<br><span style="color:#8a4b00">⏳ לסגור / לבטל בפריוריטי</span>';
        $o .= "<tr style=\"background:" . ($k === 'X' ? '#fdf5f6' : '#ffffff') . "\">"
            . "<td style=\"$td;white-space:nowrap;border-right:4px solid {$C[$k]}\">$st</td><td style=\"$td;white-space:nowrap\">$po</td>"
            . "<td style=\"$td;white-space:nowrap\">" . $h($d($r['date'])) . "</td><td style=\"$td\">" . $h($r['supplier']) . "</td><td style=\"$td\">" . $h($r['by']) . '</td>'
            . "<td style=\"$td;white-space:nowrap\">" . $h(poagent_report_money($r['total'])) . "</td><td style=\"$td;white-space:nowrap\">$gap</td><td style=\"$td\">$det</td></tr>";
    }
    $o .= '</table>';
    // legend
    $o .= '<div style="margin-top:16px;padding:10px 12px;border:1px solid #e3e3e3;border-radius:8px;background:#fafbfc;max-width:1100px">'
        . '<b>מקרא — זרימת ההזמנה</b><table cellpadding="0" cellspacing="0" style="margin-top:6px;border-collapse:collapse">';
    foreach (POAGENT_REPORT_STATUS as $k => $t) {
        $o .= '<tr><td style="padding:4px 0 4px 8px;vertical-align:top">' . $badge($k) . '</td><td style="padding:4px 8px;vertical-align:top;white-space:nowrap;font-size:13px"><b>' . $h($t)
            . '</b></td><td style="padding:4px 8px;vertical-align:top;font-size:13px;color:#444">' . $h(POAGENT_REPORT_HELP[$k]) . '</td></tr>';
    }
    $o .= '</table><div style="color:#777;font-size:12px;margin-top:6px">פער מחיר = (מחיר בתעודה − מחיר בהזמנה) × כמות; שורה שהוזמנה ב"מיטבי" לא נחשבת.</div></div>';
    if ($link !== '') $o .= '<p style="margin-top:14px"><a href="' . $h($link) . '" style="background:#2c6fbb;color:#fff;padding:8px 16px;border-radius:6px;text-decoration:none">פתח את הדוח ב-POAgent</a></p>';
    return $o . '</div>';
}
