<?php
// FlowDiagram.php — the order flow as an SVG (A–E of lib/StatusReport.php): who decides what, when an order is
// cancelled (nothing came) or closed (part came), and what reopens. Shown on the reports page (reports.php).
require_once __DIR__ . '/StatusReport.php';

function poagent_flow_svg(): string
{
    $e = fn($s) => htmlspecialchars($s, ENT_QUOTES);
    $out = [];
    $text = function (float $x, float $y, string $s, int $size = 14, string $weight = 'normal', string $fill = '#222') use ($e) {
        return "<text x=\"$x\" y=\"$y\" font-size=\"$size\" font-weight=\"$weight\" fill=\"$fill\" text-anchor=\"middle\" direction=\"rtl\" dominant-baseline=\"middle\">" . $e($s) . '</text>';
    };
    $box = function (float $cx, float $cy, float $w, float $h, string $fill, array $lines) use ($text) {
        $s = '<rect x="' . ($cx - $w / 2) . '" y="' . ($cy - $h / 2) . "\" width=\"$w\" height=\"$h\" rx=\"10\" fill=\"$fill\" stroke=\"#7a8594\" stroke-width=\"1.2\"/>";
        $n = count($lines);
        foreach ($lines as $i => $l) {
            $y = $cy + ($i - ($n - 1) / 2) * 19;
            $s .= $text($cx, $y, $l, $i === 0 ? 15 : 13, $i === 0 ? 'bold' : 'normal', $i === 0 ? '#222' : '#444');
        }
        return $s;
    };
    $arrow = function (string $d, bool $dashed = false, string $color = '#4a5563') {
        return "<path d=\"$d\" fill=\"none\" stroke=\"$color\" stroke-width=\"1.8\"" . ($dashed ? ' stroke-dasharray="6 4"' : '') . ' marker-end="url(#ah)"/>';
    };
    $label = function (float $x, float $y, string $s, string $fill = '#1d3b6e') use ($text) {
        $w = mb_strlen($s) * 7.2 + 14;
        return '<rect x="' . ($x - $w / 2) . '" y="' . ($y - 11) . "\" width=\"$w\" height=\"22\" rx=\"5\" fill=\"#ffffff\" opacity=\".92\"/>" . $text($x, $y, $s, 12.5, 'normal', $fill);
    };
    $c = ['A' => '#fff3cd', 'B' => '#d1ecf1', 'C' => '#d4edda', 'D' => '#ffe0b2', 'E' => '#e2e3f3', 'X' => '#f8d7da'];
    $S = POAGENT_REPORT_STATUS;

    $out[] = '<defs><marker id="ah" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse"><path d="M0,0 L10,5 L0,10 z" fill="#4a5563"/></marker></defs>';
    // arrows first (under the boxes)
    $out[] = $arrow('M450,62 V99');
    $out[] = $arrow('M450,179 V238');
    $out[] = $arrow('M610,140 H775 V173');
    $out[] = $arrow('M610,270 H775 V237');
    $out[] = $arrow('M450,300 V343');
    $out[] = $arrow('M620,400 H760 V523');
    $out[] = $arrow('M450,455 V523');
    $out[] = $arrow('M325,560 H230 V400 H278');
    $out[] = $arrow('M450,595 V663');
    $out[] = $arrow('M325,700 H50 V40 H328', true, '#6b4fa0');
    $out[] = $arrow('M875,205 H890 V40 H572', true, '#6b4fa0');
    // boxes
    $out[] = $box(450, 40, 240, 44, '#eef2f7', ['➕ נוצרה הזמנה']);
    $out[] = $box(450, 140, 320, 78, $c['A'], ['A · ' . $S['A'], 'מחכה לאישור מנהל רכש, ואחרי אישור — לשליחה', '(הזמנה של מנהל רכש מאושרת מיד)']);
    $out[] = $box(775, 205, 200, 60, $c['X'], ['X · ' . $S['X'], 'סיבה חובה · סופי']);
    $out[] = $box(450, 270, 320, 60, $c['B'], ['B · ' . $S['B'], 'מחכים לסחורה']);
    $out[] = '<polygon points="450,345 620,400 450,455 280,400" fill="#ffffff" stroke="#7a8594" stroke-width="1.2"/>';
    $out[] = $text(450, 390, '📄 נקלטה תעודת משלוח', 14, 'bold');
    $out[] = $text(450, 411, 'מה הגיע עד עכשיו?', 13);
    $out[] = $box(760, 560, 230, 70, $c['C'], ['C · התקבלה לפי ההזמנה', 'נסגרת לבד · סופי', 'תעודה סופית בפריוריטי']);
    $out[] = $box(450, 560, 250, 70, $c['D'], ['D · התקבלה שונה — פתוחה', 'חסר / עודף / פריט שלא הוזמן', 'מחכים לסחורה או להחלטה']);
    $out[] = $box(450, 700, 250, 70, $c['E'], ['E · התקבלה שונה — סגורה', 'נסגרה בהחלטה · סופי', 'תעודה סופית בפריוריטי']);
    // labels on the arrows
    $out[] = $label(450, 80, 'שמירה');
    $out[] = $label(450, 209, '📤 סומנה: נשלחה לספק');
    $out[] = $label(712, 124, '✖ דחייה / ביטול (מנהל רכש)');
    $out[] = $label(712, 290, '✖ ביטול — לא הגיע כלום');
    $out[] = $label(450, 322, 'הגיעה סחורה');
    $out[] = $label(692, 384, 'הכול הגיע בדיוק כפי שהוזמן');
    $out[] = $label(450, 489, 'כל מצב אחר');
    $out[] = $label(230, 480, '📄 תעודה נוספת');
    $out[] = $label(450, 630, '🔒 סגירה בהחלטה — מנהל רכש + סיבה');
    // notes
    $notes = [
        'סגירה — רק כשהגיע חלק מהסחורה · ביטול — רק כשלא הגיע כלום · אין מחיקה ואין פתיחה מחדש',
        'הזמנה ב-C, ב-E או ב-X היא סופית. רוצים להמשיך הזמנה שנסגרה או בוטלה? — מתחילים הזמנה חדשה (הקו המקווקו)',
        '⏳ ביטול / סגירה של הזמנה שכבר בפריוריטי — תזכורת לבצע גם בפריוריטי (ידנית) ולסמן שבוצע',
        '🔍 בדיקת תאימות — משווה מול פריוריטי (נשלחה / סגורה / בוטלה / תעודה סופית) ומציעה לסמן כאן את מה שחסר',
    ];
    $top = 760;
    $out[] = "<rect x=\"20\" y=\"$top\" width=\"860\" height=\"" . (count($notes) * 24 + 16) . '" rx="8" fill="#fafbfc" stroke="#d6dbe1"/>';
    foreach ($notes as $i => $n) $out[] = $text(450, $top + 20 + $i * 24, $n, 13, 'normal', '#333');

    $h = $top + count($notes) * 24 + 16 + 10;
    return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 900 $h\" style=\"width:100%;max-width:900px;height:auto;font-family:Arial,Helvetica,sans-serif\" role=\"img\" aria-label=\"עץ הזרימה של הזמנה\">"
        . implode("\n", $out) . '</svg>';
}
