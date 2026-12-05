<?php
// POPdf.php — the approved order as a PDF the purchasing manager forwards to the supplier (decision Dec 5 2026).
//
// When an order becomes approved — a PM approves it (lib/Approvals.php poagent_approval_decide), or a PM makes it
// (approved at once) — the PDF goes to that PM: by mail as an attachment (to forward), and on WhatsApp as a document
// when the PM's user id is a phone number. Sending never blocks the approval; the outcome is kept in the PO's
// "pdf_sent". WhatsApp: a document outside the 24-hour window is refused by Meta until message templates are
// verified — then only the mail arrives (the result says so).
//
// The PDF is what the supplier sees: no internal notes (approver, price gaps). Lines ordered at 0 = "מיטבי".
// Files: POAgent/POpdf/<core_name>.pdf (git-ignored).
require_once __DIR__ . '/POStore.php';
require_once __DIR__ . '/SupplierStore.php';
require_once __DIR__ . '/UserProfiles.php';
require_once __DIR__ . '/Notifier.php';

if (!defined('POAGENT_PDF_DIR')) define('POAGENT_PDF_DIR', __DIR__ . '/../POpdf');

/** The order's HTML for the PDF (Hebrew, right to left). */
function poagent_po_pdf_html(array $po): string
{
    $h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
    $money = fn(int $a) => '₪' . number_format($a / 100, 2);
    $cfg = function_exists('poagent_notify_config') ? poagent_notify_config() : [];
    $company = trim((string) ($cfg['company_name'] ?? ''));
    $supplier = (string) ($po['supplier_id'] ?? '');
    $supNum = '';
    try { $supNum = (string) (SupplierStore::getPrioritySupplierNumber($supplier) ?? ''); } catch (Throwable $e) {}
    $info = [
        ['ספק', $supplier . ($supNum !== '' ? " (מס' {$supNum})" : '')],
        ['תאריך הזמנה', date('d/m/Y', strtotime((string) ($po['date_generated'] ?? 'now')))],
    ];
    if (!empty($po['delivery_date'])) $info[] = ['תאריך אספקה מבוקש', date('d/m/Y', strtotime($po['delivery_date']))];
    $info[] = ['הוזמן ע"י', (string) ($po['generator_name'] ?? $po['generator_id'] ?? '')];
    if (!empty($po['priority']['po_number'])) $info[] = ['מספר הזמנה (פריוריטי)', (string) $po['priority']['po_number']];

    $rows = '';
    $total = 0;
    $best = 0;
    foreach (array_values($po['items'] ?? []) as $i => $it) {
        $p = (int) ($it['unit_price_agorot'] ?? 0);
        $q = (int) ($it['qty'] ?? 0);
        $line = $p * $q;
        $total += $line;
        if ($p === 0) $best++;
        $bg = $i % 2 ? '#f6f8fb' : '#ffffff';
        $rows .= "<tr style=\"background:$bg\"><td class=\"c\">" . ($i + 1) . '</td><td class="c">' . $h($it['barcode'] ?? '') . '</td><td>' . $h($it['name'] ?? '')
            . '</td><td class="c">' . $q . '</td><td class="n">' . ($p ? $money($p) : 'מיטבי') . '</td><td class="n">' . ($p ? $money($line) : '—') . '</td></tr>';
    }
    $infoRows = '';
    foreach ($info as [$k, $v]) $infoRows .= '<tr><td class="k">' . $h($k) . '</td><td>' . $h($v) . '</td></tr>';

    return '<html dir="rtl"><head><style>
        body { font-family: dejavusans; font-size: 11pt; color: #222; }
        h1 { font-size: 20pt; margin: 0; color: #1d3b6e; }
        .sub { color: #555; font-size: 11pt; margin: 2px 0 14px; }
        table { border-collapse: collapse; width: 100%; }
        .info td { padding: 4px 8px; border-bottom: 1px solid #e3e3e3; }
        .info td.k { width: 32%; color: #555; font-weight: bold; }
        .items th { background: #1d3b6e; color: #fff; padding: 7px 6px; font-size: 10.5pt; }
        .items td { padding: 6px; border-bottom: 1px solid #e3e3e3; }
        td.c { text-align: center; } td.n { text-align: left; white-space: nowrap; }
        .tot td { font-weight: bold; font-size: 12pt; border-top: 2px solid #1d3b6e; padding: 8px 6px; }
        .note { margin-top: 14px; padding: 8px 10px; background: #fff8e5; border: 1px solid #f0dca0; }
        .foot { margin-top: 24px; color: #888; font-size: 9pt; }
    </style></head><body>'
        . ($company !== '' ? '<div style="font-size:13pt;font-weight:bold;margin-bottom:6px">' . $h($company) . '</div>' : '')
        . '<h1>הזמנת רכש ' . $h($po['unique_id'] ?? '') . '</h1>'
        . '<div class="sub">' . $h($supplier) . '</div>'
        . '<table class="info">' . $infoRows . '</table><br>'
        . '<table class="items"><thead><tr><th style="width:6%">#</th><th style="width:17%">ברקוד</th><th>תיאור</th><th style="width:9%">כמות</th><th style="width:14%">מחיר יחידה</th><th style="width:14%">סה"כ</th></tr></thead><tbody>'
        . $rows
        . '<tr class="tot"><td colspan="5">סה"כ להזמנה (' . count($po['items'] ?? []) . ' שורות)</td><td class="n">' . $money($total) . '</td></tr>'
        . '</tbody></table>'
        . ($best ? '<div class="note">"מיטבי" — ' . $best . ' שורות ללא מחיר בהזמנה: לפי המחיר הטוב ביותר המוסכם.</div>' : '')
        . '<div class="foot">הופק ' . date('d/m/Y H:i') . '</div>'
        . '</body></html>';
}

/** Builds (or rebuilds) the order's PDF; returns its path. */
function poagent_po_pdf_build(array $po): string
{
    require_once __DIR__ . '/../../vendor/autoload.php';
    if (!is_dir(POAGENT_PDF_DIR)) mkdir(POAGENT_PDF_DIR, 0777, true);
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mpdf';
    if (!is_dir($tmp)) @mkdir($tmp, 0777, true);
    $mpdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $tmp, 'default_font' => 'dejavusans',
        'margin_top' => 14, 'margin_bottom' => 14, 'margin_left' => 12, 'margin_right' => 12]);
    $mpdf->SetDirectionality('rtl');
    $mpdf->autoScriptToLang = true;
    $mpdf->autoLangToFont = true;
    $mpdf->SetTitle('הזמנת רכש ' . ($po['unique_id'] ?? ''));
    $mpdf->WriteHTML(poagent_po_pdf_html($po));
    $path = POAGENT_PDF_DIR . '/' . $po['core_name'] . '.pdf';
    $mpdf->Output($path, \Mpdf\Output\Destination::FILE);
    return $path;
}

/** The PDF's file name as the supplier sees it: "הזמנת רכש PO00119.pdf". */
function poagent_po_pdf_name(array $po): string
{
    return 'הזמנת רכש ' . ($po['unique_id'] ?? '') . '.pdf';
}

/**
 * Sends the approved order's PDF to $userId (the purchasing manager): mail with the attachment + a WhatsApp document
 * when the id is a phone number. Never throws. Returns {at, to, to_name, email: sent|kept|failed|no_email, whatsapp:
 * sent|failed|no_phone, error}, also kept in the PO's "pdf_sent".
 */
function poagent_po_pdf_send(array $po, string $userId, string $userName = ''): array
{
    $res = ['at' => date('c'), 'to' => $userId, 'to_name' => $userName, 'email' => '', 'whatsapp' => '', 'error' => ''];
    try {
        $path = poagent_po_pdf_build($po);
        $name = poagent_po_pdf_name($po);
        $id = (string) ($po['unique_id'] ?? '');
        $sup = (string) ($po['supplier_id'] ?? '');
        $total = '₪' . number_format(POStore::totalAgorot($po) / 100, 2);
        // mail — the text is neutral so it can be forwarded to the supplier as is
        if (poagent_user_email($userId) === '') {
            $res['email'] = 'no_email';
        } else {
            $text = "שלום,\n\nמצורפת הזמנת רכש {$id} עבור {$sup}.\n" . count($po['items'] ?? []) . " שורות · סה\"כ {$total}"
                . (!empty($po['delivery_date']) ? "\nתאריך אספקה מבוקש: " . date('d/m/Y', strtotime($po['delivery_date'])) : '')
                . "\n\nתודה.";
            $r = poagent_notify([$userId], "הזמנת רכש {$id} · {$sup}", $text, '',
                ['type' => 'po_pdf', 'core_name' => $po['core_name']], '', [['path' => $path, 'name' => $name, 'mime' => 'application/pdf']]);
            $res['email'] = $r['result'];
            if ($r['error'] !== '') $res['error'] = $r['error'];
        }
        // WhatsApp — only for a user whose id is a phone number
        if (!preg_match('/^\d{9,15}$/', $userId)) {
            $res['whatsapp'] = 'no_phone';
        } else {
            require_once __DIR__ . '/../../whatsapp_app/lib/WaClient.php';
            $pnid = poagent_po_pdf_wa_number_id();
            $ok = $pnid !== '' && WaClient::document($pnid, $userId, $path, $name,
                "📄 הזמנת רכש {$id} · {$sup} · {$total}\nאושרה — אפשר להעביר לספק.");
            $res['whatsapp'] = $ok ? 'sent' : 'failed';
        }
    } catch (Throwable $e) {
        $res['error'] = $e->getMessage();
    }
    try { POStore::setPdfSent((string) $po['core_name'], $res); } catch (Throwable $e) {}
    return $res;
}

/** The POAgent WhatsApp business number id (whatsapp_app/apps.json), '' if not set up. */
function poagent_po_pdf_wa_number_id(): string
{
    $apps = json_decode((string) @file_get_contents(__DIR__ . '/../../whatsapp_app/apps.json'), true);
    foreach ($apps['apps'] ?? [] as $a) {
        if (($a['id'] ?? '') === 'poagent') return (string) ($a['match']['phone_number_id'][0] ?? '');
    }
    return '';
}

/** A short Hebrew line on the PDF sending (po_view / the reply after approving). */
function poagent_po_pdf_label(array $res): string
{
    $m = ['sent' => 'נשלח במייל', 'kept' => 'נשמר (מייל לא מופעל)', 'failed' => 'המייל נכשל', 'no_email' => 'אין מייל בדף המשתמשים', 'no_recipients' => 'אין נמען'];
    $w = ['sent' => 'נשלח בוואטסאפ', 'failed' => 'הוואטסאפ לא נשלח (מחוץ לחלון 24 השעות?)', 'no_phone' => ''];
    return implode(' · ', array_filter([$m[$res['email'] ?? ''] ?? '', $w[$res['whatsapp'] ?? ''] ?? '']));
}
