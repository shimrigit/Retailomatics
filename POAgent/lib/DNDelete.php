<?php
// DNDelete.php — deleting a processed delivery note that was uploaded by mistake (wrong order / wrong supplier),
// user request Dec 5 2026. Before, only a photo still waiting for OCR could be deleted (dn_delete_pending.php).
//
// Rules:
//   - office users only (BOU / purchasing manager);
//   - only the order's LAST delivery (the next one takes its number again — no hole in "משלוח #");
//   - not once it was received in Priority (a goods receipt GR… exists) — that is fixed in Priority first;
//   - not on an order a PM closed / cancelled (final, Dec 5 2026).
// Nothing is erased: the DN record, its photo pages and its variance record move to DNdir/_deleted/. The order's
// status is computed again from the deliveries left, and the PO keeps a line in "deleted_deliveries".
// A gaps mail already sent for it is not taken back (the reply says so).
require_once __DIR__ . '/POStore.php';
require_once __DIR__ . '/DNStore.php';
require_once __DIR__ . '/VSStore.php';
require_once __DIR__ . '/DiffEngine.php';
require_once __DIR__ . '/UserRoles.php';
require_once __DIR__ . '/UserProfiles.php';

/** Why this delivery note can't be deleted ('' = it can). */
function poagent_dn_delete_blocker(array $po, string $dnCoreName, string $userId): string
{
    if (!(poagent_is_bou($userId) || poagent_is_purchasing_manager($userId))) return 'רק משתמש משרד יכול למחוק תעודה שעובדה';
    if (!empty($po['closure'])) return 'ההזמנה נסגרה / בוטלה בהחלטה — היא סופית';
    if (!in_array($po['status'] ?? '', ['open', 'prcv', 'closed'], true)) return 'ההזמנה במצב שלא מאפשר מחיקה (' . ($po['status'] ?? '') . ')';
    $dn = DNStore::loadByCoreName($dnCoreName);
    if (!$dn || ($dn['po_core_name'] ?? '') !== $po['core_name']) return 'התעודה לא נמצאה';
    if (!empty($dn['priority']['gr_number'])) return 'התעודה כבר נקלטה בפריוריטי (' . $dn['priority']['gr_number'] . ') — יש לבטל שם קודם';
    $vs = VSStore::listForPo((string) $po['core_name']);
    $last = end($vs);
    if (!$last || ($last['dn_reference'] ?? '') !== $dnCoreName) return 'אפשר למחוק רק את התעודה האחרונה של ההזמנה';
    return '';
}

/** Deletes (moves aside) the order's last delivery note. Returns the updated PO. Throws with a Hebrew reason. */
function poagent_dn_delete(string $poCoreName, string $dnCoreName, string $userId, string $userName, string $reason = ''): array
{
    $po = POStore::loadByCoreName($poCoreName);
    if (!$po) throw new RuntimeException('ההזמנה לא נמצאה');
    $why = poagent_dn_delete_blocker($po, $dnCoreName, $userId);
    if ($why !== '') throw new RuntimeException($why);

    $dn = DNStore::loadByCoreName($dnCoreName);
    $vsAll = VSStore::listForPo($poCoreName);
    $index = (int) (end($vsAll)['delivery_index'] ?? 0);
    $trash = POAGENT_DNDIR . '/_deleted';
    if (!is_dir($trash)) mkdir($trash, 0777, true);
    $stamp = date('dmy-His') . '_';
    $move = function (string $path) use ($trash, $stamp) {
        if (is_file($path) && !rename($path, $trash . '/' . $stamp . basename($path))) throw new RuntimeException('לא ניתן להעביר את ' . basename($path));
    };
    // the variance record of this delivery
    foreach (glob(POAGENT_DNDIR . "/{$poCoreName}_VS_*.json") ?: [] as $p) {
        $v = json_decode((string) file_get_contents($p), true);
        if (($v['dn_reference'] ?? '') === $dnCoreName) $move($p);
    }
    // its photo pages, then the record itself
    $img = (string) ($dn['image_filename'] ?? '');
    if ($img !== '') foreach (DNStore::pagePaths(POAGENT_DNDIR . '/' . basename($img)) as $page) $move($page);
    $move(POAGENT_DNDIR . "/{$dnCoreName}.json");

    // the next delivery takes this number again
    $counter = POAGENT_COUNTER_DIR . "/vs_{$poCoreName}.count";
    if ($index <= 0) @unlink($counter);
    else file_put_contents($counter, (string) ($index - 1));

    $list = $po['deleted_deliveries'] ?? [];
    $list[] = ['dn_core_name' => $dnCoreName, 'delivery_index' => $index, 'dn_number' => (string) ($dn['dn_number_ocr'] ?? ''),
               'by' => $userId, 'by_name' => $userName, 'at' => date('c'), 'reason' => trim($reason)];
    POStore::setDeletedDeliveries($poCoreName, $list);
    $status = DiffEngine::statusFromHistory($po, VSStore::listForPo($poCoreName));
    if ($status !== ($po['status'] ?? '')) POStore::setStatus($poCoreName, $status);
    return POStore::loadByCoreName($poCoreName);
}
