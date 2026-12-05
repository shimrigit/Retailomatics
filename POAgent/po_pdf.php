<?php
// The approved order as a PDF (lib/POPdf.php): GET ?core_name= → opens it; POST core_name → sends it to the logged-in
// user (mail + WhatsApp when the user id is a phone) and goes back to po_view.php.
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/POPdf.php';
$gen = poagent_require_generator();

$core = (string) ($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['core_name'] ?? '') : ($_GET['core_name'] ?? ''));
$po = preg_match('/^[A-Za-z0-9_-]+$/', $core) ? POStore::loadByCoreName($core) : null;
if (!$po || !in_array($po['status'] ?? '', ['open', 'prcv', 'preocr', 'closed'], true)) {
    header('Location: po_list.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $r = poagent_po_pdf_send($po, $gen, (string) ($_SESSION['poagent_display_name'] ?? $gen));
    $label = poagent_po_pdf_label($r);
    $_SESSION['poagent_close_flash'] = ['ok' => $label !== '' && $r['error'] === '',
        'msg' => '📄 PDF של ההזמנה: ' . ($label !== '' ? $label : 'לא נשלח') . ($r['error'] !== '' ? ' — ' . $r['error'] : '')];
    header('Location: po_view.php?core_name=' . urlencode($core));
    exit;
}

try {
    $path = poagent_po_pdf_build($po);
} catch (Throwable $e) {
    http_response_code(500);
    echo 'לא ניתן להפיק PDF: ' . htmlspecialchars($e->getMessage());
    exit;
}
header('Content-Type: application/pdf');
header("Content-Disposition: inline; filename=\"" . $po['unique_id'] . ".pdf\"; filename*=UTF-8''" . rawurlencode(poagent_po_pdf_name($po)));
header('Content-Length: ' . filesize($path));
readfile($path);
