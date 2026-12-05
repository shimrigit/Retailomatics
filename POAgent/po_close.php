<?php
// Stage 6: a purchasing manager closes or cancels an order on purpose (lib/Closure.php; no reopening — Dec 5 2026). POST from po_view.php.
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/Closure.php';
$gen = poagent_require_generator();

$core = (string) ($_POST['core_name'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !preg_match('/^[A-Za-z0-9_-]+$/', $core)) {
    header('Location: po_list.php');
    exit;
}
$name = (string) ($_SESSION['poagent_display_name'] ?? $gen);
try {
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'sent' || $act === 'unsent') {
        poagent_po_mark_sent($core, $gen, $name, $act === 'sent');
        $msg = $act === 'sent' ? '📤 סומן: ההזמנה נשלחה לספק.' : 'הסימון "נשלחה" בוטל.';
    } elseif ($act === 'priority_closed') {
        $po = poagent_closure_mark_priority_closed($core, $gen, $name);
        $msg = '✔ סומן: ההזמנה ' . (($po['closure']['kind'] ?? '') === 'cancel' ? 'בוטלה' : 'נסגרה') . ' גם בפריוריטי.';
    } elseif ($act === 'close' || $act === 'cancel') {
        $po = poagent_po_end($act, $core, $gen, $name, (string) ($_POST['reason'] ?? ''), (string) ($_POST['note'] ?? ''));
        $msg = ($act === 'close' ? '🔒 ההזמנה נסגרה' : '✖ ההזמנה בוטלה') . (($po['generator_id'] ?? '') !== $gen ? ' — נשלחה הודעה למזמין.' : '.')
            . (poagent_closure_priority_pending($po) ? ' עכשיו ' . ($act === 'close' ? 'סגור' : 'בטל') . ' אותה גם בפריוריטי (ראה למטה).' : '');
    } else {
        throw new RuntimeException('פעולה לא מוכרת');
    }
    $_SESSION['poagent_close_flash'] = ['ok' => true, 'msg' => $msg];
} catch (Throwable $e) {
    $_SESSION['poagent_close_flash'] = ['ok' => false, 'msg' => '✖ ' . $e->getMessage()];
}
header('Location: po_view.php?core_name=' . urlencode($core));
exit;
