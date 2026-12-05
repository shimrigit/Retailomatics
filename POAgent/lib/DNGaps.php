<?php
// DNGaps.php — stage 5 (§12): a delivery note that differs from its order → a mail to the "פערים בתעודות" list.
//
// Called by DNPipeline::finalizeDelivery() for every confirmed delivery. The gaps come from the Variance Statement
// (DiffEngine::compare) of that one delivery, per line:
//   short     — fewer than still owed (חוסר), or an ordered item not on the note at all
//   over      — more than still owed (עודף)
//   unordered — on the note but not in the order (לא הוזמן)
//   price     — a unit price other than the order's (= the price list's at ordering time); the current price list
//               is quoted too when it differs. An order line at 0 / "מיטבי" that arrives with a price is NOT a gap
//               (decision Nov 30).
// Totals (the note's printed total against the order / its own rows) are added to the mail when it goes anyway;
// they never send one on their own — OCR totals are the least reliable field.
require_once __DIR__ . '/Notifier.php';
require_once __DIR__ . '/SupplierStore.php';
require_once __DIR__ . '/POStore.php';

/** The gaps of one delivery: [['type', 'barcode', 'name', 'owed', 'got', 'po_price', 'dn_price', 'list_price', 'value' (agorot, + = we pay more / get more)]] */
function poagent_dn_gaps(array $po, array $dn, array $vs): array
{
    $names = $poPrice = [];
    foreach ($po['items'] ?? [] as $it) {
        $names[(string) $it['barcode']] = (string) ($it['name'] ?? '');
        $poPrice[(string) $it['barcode']] = (int) ($it['unit_price_agorot'] ?? 0);
    }
    $dnPrice = [];
    foreach ($dn['items'] ?? [] as $it) {
        $b = (string) ($it['barcode'] ?? '');
        if (!isset($names[$b]) || $names[$b] === '') $names[$b] = (string) ($it['name'] ?? '');
        $dnPrice[$b] = (int) round(((float) ($it['unit_price'] ?? 0)) * 100);
    }
    $list = [];
    try {
        foreach (SupplierStore::getCatalog((string) ($po['supplier_id'] ?? '')) as $c) $list[ltrim((string) $c['barcode'], '0')] = (int) $c['price_agorot'];
    } catch (Throwable $e) {
        // no price list for this supplier — the order's price is the reference
    }
    $gaps = [];
    foreach ($vs['line_items'] ?? [] as $l) {
        $b = (string) $l['barcode'];
        $row = ['barcode' => $b, 'name' => $names[$b] ?? '', 'owed' => (int) $l['po_qty_remaining_before'], 'got' => (int) $l['dn_qty'],
                'po_price' => (int) $l['po_price_agorot'], 'dn_price' => (int) $l['dn_price_agorot'], 'list_price' => $list[ltrim($b, '0')] ?? null];
        if (!empty($l['qty_flagged'])) {
            $d = (int) $l['qty_diff'];
            $gaps[] = $row + ['type' => $d < 0 ? 'short' : 'over', 'value' => $d * (int) $l['po_price_agorot']];
        }
        if (!empty($l['price_flagged']) && (int) $l['po_price_agorot'] > 0) {
            $gaps[] = $row + ['type' => 'price', 'value' => (int) $l['price_diff_agorot'] * (int) $l['dn_qty']];
        }
    }
    foreach ($vs['unmatched_dn_items'] ?? [] as $u) {
        $b = (string) ($u['barcode'] ?? '');
        $p = $dnPrice[$b] ?? 0;
        $gaps[] = ['type' => 'unordered', 'barcode' => $b, 'name' => $names[$b] ?? '', 'owed' => 0, 'got' => (int) ($u['dn_qty'] ?? 0),
                   'po_price' => 0, 'dn_price' => $p, 'list_price' => $list[ltrim($b, '0')] ?? null, 'value' => $p * (int) ($u['dn_qty'] ?? 0)];
    }
    return $gaps;
}

/** One gap as a line of the mail. */
function poagent_dn_gap_line(array $g): string
{
    $m = fn(int $a) => '₪' . number_format($a / 100, 2);
    $what = trim($g['name'] . ' (' . $g['barcode'] . ')');
    switch ($g['type']) {
        case 'short':
            return "• חוסר — {$what}: הוזמנו {$g['owed']}, הגיעו {$g['got']}" . ($g['got'] === 0 ? ' (לא סופק בכלל)' : '') . ' · ' . $m(-$g['value']);
        case 'over':
            return "• עודף — {$what}: הוזמנו {$g['owed']}, הגיעו {$g['got']} · " . $m($g['value']);
        case 'unordered':
            return "• לא הוזמן — {$what}: הגיעו {$g['got']}" . ($g['dn_price'] > 0 ? ' × ' . $m($g['dn_price']) . ' = ' . $m($g['value']) : '');
        default:
            return "• מחיר — {$what}: בהזמנה " . $m($g['po_price']) . ', בתעודה ' . $m($g['dn_price'])
                . ($g['list_price'] !== null && $g['list_price'] !== $g['po_price'] ? ' (במחירון היום ' . $m($g['list_price']) . ')' : '')
                . ' · ' . ($g['value'] >= 0 ? 'יקר ב-' . $m($g['value']) : 'זול ב-' . $m(-$g['value'])) . " על {$g['got']} יח'";
    }
}

/**
 * Mails the "פערים בתעודות" list when the delivery has gaps. Returns the notification record, or null when the note
 * matches the order. $by: the user who confirmed the note.
 */
function poagent_dn_gaps_notify(array $po, array $dn, array $vs, string $by = ''): ?array
{
    $gaps = poagent_dn_gaps($po, $dn, $vs);
    if (!$gaps) return null;
    $m = fn(int $a) => '₪' . number_format($a / 100, 2);
    $id = (string) ($po['unique_id'] ?? '');
    $sup = (string) ($po['supplier_id'] ?? '');
    $count = array_count_values(array_column($gaps, 'type'));
    $labels = ['short' => 'חוסר', 'over' => 'עודף', 'unordered' => 'לא הוזמן', 'price' => 'מחיר'];
    $kinds = [];
    foreach ($labels as $k => $t) if (!empty($count[$k])) $kinds[] = $t . ($count[$k] > 1 ? " ×{$count[$k]}" : '');
    $priceSum = array_sum(array_map(fn($g) => $g['type'] === 'price' ? $g['value'] : 0, $gaps));

    $lines = ["תעודת משלוח מ{$sup} להזמנה {$id} (משלוח #" . ((int) ($vs['delivery_index'] ?? 0) + 1) . ') לא תואמת להזמנה.'];
    $docInfo = array_filter([
        !empty($dn['dn_number_ocr']) ? 'מס\' תעודה: ' . $dn['dn_number_ocr'] : '',
        !empty($dn['dn_date_ocr']) ? 'תאריך: ' . $dn['dn_date_ocr'] : '',
        $by !== '' ? 'נקלטה ע"י: ' . $by : '',
    ]);
    if ($docInfo) $lines[] = implode(' · ', $docInfo);
    $lines[] = '';
    $lines[] = 'פערים (' . count($gaps) . '):';
    foreach ($gaps as $g) $lines[] = poagent_dn_gap_line($g);
    if ($priceSum !== 0) {
        $lines[] = '';
        $lines[] = 'סה"כ פער מחיר: ' . ($priceSum > 0 ? 'חיוב יתר של ' . $m($priceSum) : 'חיוב חסר של ' . $m(-$priceSum));
    }
    $bestNote = POStore::bestPriceNote($po);   // lines ordered at "מיטבי" — their price is not a gap
    if ($bestNote !== '') {
        if ($priceSum === 0) $lines[] = '';
        $lines[] = 'הערת מחיר: ' . $bestNote . ' — המחיר שבתעודה בשורות האלה לא נחשב פער.';
    }
    $t = $vs['total_check'] ?? [];
    if (!empty($t['po_vs_declared_flagged']) || !empty($t['declared_vs_computed_flagged'])) {
        $lines[] = '';
        $lines[] = 'סכומים: לפי ההזמנה ' . $m((int) $t['po_expected_total_agorot']) . ' · מודפס בתעודה ' . $m((int) $t['dn_declared_total_agorot'])
            . ' · סכום שורות התעודה ' . $m((int) $t['dn_computed_total_agorot']);
    }
    return poagent_notify('dn_variance',
        "פערים בתעודה: {$sup} · הזמנה {$id} · " . implode(', ', $kinds),
        implode("\n", $lines),
        'http://localhost/website/POAgent/po_view.php?core_name=' . urlencode((string) ($po['core_name'] ?? '')),
        ['type' => 'dn_variance', 'core_name' => $po['core_name'] ?? '', 'dn' => $dn['dn_core_name'] ?? '', 'gaps' => count($gaps)]);
}
