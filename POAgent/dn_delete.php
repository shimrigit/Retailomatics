<?php
// Deletes the order's last processed delivery note, uploaded by mistake (lib/DNDelete.php). POST from po_view.php.
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/DNDelete.php';
$gen = poagent_require_generator();

$po = (string) ($_POST['po_core_name'] ?? '');
$dn = (string) ($_POST['dn_core_name'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !preg_match('/^[A-Za-z0-9_-]+$/', $po) || !preg_match('/^[A-Za-z0-9_-]+$/', $dn)) {
    header('Location: po_list.php');
    exit;
}
try {
    $after = poagent_dn_delete($po, $dn, $gen, (string) ($_SESSION['poagent_display_name'] ?? $gen), (string) ($_POST['reason'] ?? ''));
    $_SESSION['poagent_close_flash'] = ['ok' => true, 'msg' => '🗑 התעודה נמחקה (נשמרה בצד). סטטוס ההזמנה: ' . $after['status']
        . '. מייל פערים שכבר נשלח עליה לא מבוטל. אפשר להעלות את התעודה הנכונה.'];
} catch (Throwable $e) {
    $_SESSION['poagent_close_flash'] = ['ok' => false, 'msg' => 'התעודה לא נמחקה: ' . $e->getMessage()];
}
header('Location: po_view.php?core_name=' . urlencode($po));
exit;
