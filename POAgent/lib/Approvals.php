<?php
// Approvals.php — purchasing-manager approval of orders (POAgentNotes.md §12, stage 3).
//
// An order made by someone who is not a purchasing manager starts as "pending" (POdir/<core>_pending.json):
// it is not sent to Priority, and delivery notes can't be attached to it, until a purchasing manager approves it
// (→ "open") or rejects it (→ "cancelled"). A PM's own orders are approved at once (status "open").
// No PM defined at all → no approval (everything "open", as before). Orders open before approval started stay open.
//
// The decision is kept in the PO's JSON: "approval": {state: pending|approved|rejected|self, by, by_name, at, note}.
// Notifications (lib/Notifier.php): a new pending order → the "purchasing_managers" list; a decision → the creator.
// Next (stage 3b/4): approve inside the WhatsApp conversation, edit the order, compose new orders (several suppliers).
require_once __DIR__ . '/POStore.php';
require_once __DIR__ . '/UserProfiles.php';
require_once __DIR__ . '/Notifier.php';
require_once __DIR__ . '/SupplierStore.php';
require_once __DIR__ . '/POPdf.php';

/** Does an order made by $generatorId need a purchasing manager's approval? */
function poagent_approval_needed(string $generatorId): bool
{
    if (poagent_is_purchasing_manager($generatorId)) return false;
    return poagent_list_members('purchasing_managers') !== [];
}

/**
 * Creates a PO with the approval rule applied — every place that creates an order calls this, not
 * POStore::createPO() directly. Same arguments as POStore::createPO().
 */
function poagent_create_po(string $generatorId, string $supplierId, array $items, ?string $generatorName = null, ?string $deliveryDate = null, array $extra = []): array
{
    $needed = poagent_approval_needed($generatorId);
    $approval = $needed
        ? ['state' => 'pending']
        : (poagent_is_purchasing_manager($generatorId) ? ['state' => 'self', 'at' => date('c')] : null);
    if ($approval) $extra['approval'] = $approval;
    $po = POStore::createPO($generatorId, $supplierId, $items, $generatorName, $deliveryDate, $extra, $needed ? 'pending' : 'open');
    if ($needed) poagent_approval_notify_pms($po);
    // a PM's own order is approved at once → its PDF to forward to the supplier (lib/POPdf.php)
    if (($approval['state'] ?? '') === 'self') {
        poagent_po_pdf_send($po, $generatorId, (string) ($generatorName ?? $generatorId));
        $po = POStore::loadByCoreName($po['core_name']) ?? $po;
    }
    return $po;
}

/** "₪1,234.50" */
function poagent_approval_money(int $agorot): string
{
    return '₪' . number_format($agorot / 100, 2);
}

/** Tells the purchasing managers an order waits for them. */
function poagent_approval_notify_pms(array $po): void
{
    $total = POStore::totalAgorot($po);
    $lines = [
        'הזמנה ' . ($po['unique_id'] ?? '') . ' ממתינה לאישורך.',
        'ספק: ' . ($po['supplier_id'] ?? ''),
        'הוזמנה ע"י: ' . ($po['generator_name'] ?? $po['generator_id'] ?? ''),
        'פריטים: ' . count($po['items'] ?? []) . ' · סה"כ ' . poagent_approval_money($total),
    ];
    if (!empty($po['delivery_date'])) $lines[] = 'תאריך אספקה: ' . date('d/m/Y', strtotime($po['delivery_date']));
    poagent_notify('purchasing_managers',
        'הזמנה ממתינה לאישור: ' . ($po['unique_id'] ?? '') . ' · ' . ($po['supplier_id'] ?? '') . ' · ' . poagent_approval_money($total),
        implode("\n", $lines),
        poagent_approval_link($po['core_name'] ?? ''),
        ['type' => 'approval_request', 'core_name' => $po['core_name'] ?? '']);
}

/** The approval page of one order (the office computer; the WhatsApp login link comes with stage 3b). */
function poagent_approval_link(string $coreName): string
{
    return 'http://localhost/website/POAgent/approvals.php' . ($coreName !== '' ? '?core_name=' . urlencode($coreName) : '');
}

/** The orders waiting for approval, oldest first (first come, first served). */
function poagent_pending_approvals(): array
{
    return array_reverse(POStore::listPOs(null, 'pending'));
}

/** The latest decisions (approved / rejected by a PM), newest first. */
function poagent_recent_approvals(int $limit = 15): array
{
    $out = [];
    foreach (POStore::listPOs() as $po) {
        if (in_array($po['approval']['state'] ?? '', ['approved', 'rejected'], true)) $out[] = $po;
    }
    usort($out, fn($a, $b) => strcmp($b['approval']['at'] ?? '', $a['approval']['at'] ?? ''));
    return array_slice($out, 0, $limit);
}

/**
 * A purchasing manager's decision on a pending order: 'approve' → open, 'reject' → cancelled (a reason is required).
 * Returns the updated PO. Throws when the order isn't pending any more (e.g. another PM decided first).
 */
function poagent_approval_decide(string $coreName, string $decision, string $pmId, string $pmName, string $note = ''): array
{
    if (!poagent_is_purchasing_manager($pmId)) throw new RuntimeException('רק מנהל רכש יכול לאשר או לדחות הזמנה');
    $po = POStore::loadByCoreName($coreName);
    if (!$po) throw new RuntimeException('ההזמנה לא נמצאה');
    if (($po['status'] ?? '') !== 'pending') throw new RuntimeException('ההזמנה כבר לא ממתינה לאישור (' . ($po['status'] ?? '') . ')');
    $note = trim($note);
    if ($decision === 'reject' && $note === '') throw new RuntimeException('יש לכתוב סיבה לדחייה');
    if (!in_array($decision, ['approve', 'reject'], true)) throw new RuntimeException('החלטה לא מוכרת');

    $approval = ['state' => $decision === 'approve' ? 'approved' : 'rejected', 'by' => $pmId, 'by_name' => $pmName,
                 'at' => date('c'), 'note' => $note];
    POStore::setApproval($coreName, $approval);
    POStore::setStatus($coreName, $decision === 'approve' ? 'open' : 'cancelled');
    $po = POStore::loadByCoreName($coreName);

    $id = $po['unique_id'] ?? '';
    $text = $decision === 'approve'
        ? "הזמנה {$id} לספק " . ($po['supplier_id'] ?? '') . " אושרה ע\"י {$pmName}." . ($note !== '' ? "\nהערה: {$note}" : '')
        : "הזמנה {$id} לספק " . ($po['supplier_id'] ?? '') . " נדחתה ע\"י {$pmName}.\nסיבה: {$note}";
    poagent_notify([(string) ($po['generator_id'] ?? '')],
        ($decision === 'approve' ? 'הזמנה אושרה: ' : 'הזמנה נדחתה: ') . $id, $text, '',
        ['type' => 'approval_decision', 'core_name' => $coreName, 'decision' => $approval['state']]);
    // approved → the PDF to the approving PM, to forward to the supplier (mail + WhatsApp; lib/POPdf.php)
    if ($decision === 'approve') {
        poagent_po_pdf_send($po, $pmId, $pmName);
        $po = POStore::loadByCoreName($coreName) ?? $po;
    }
    return $po;
}

/** A short Hebrew line for the PO's approval state (po_view / history), or '' when there is nothing to say. */
function poagent_approval_label(array $po): string
{
    $a = $po['approval'] ?? null;
    if (!$a) return '';
    $at = !empty($a['at']) ? date('d/m/Y H:i', strtotime($a['at'])) : '';
    switch ($a['state'] ?? '') {
        case 'pending':  return '⏳ ממתינה לאישור מנהל רכש' . (!empty($a['duplicated_by_name']) ? ' (שוכפלה ע"י ' . $a['duplicated_by_name'] . ')' : '');
        case 'self':     return '✔ הוזמנה ע"י מנהל רכש — ללא צורך באישור';
        case 'approved': return "✔ אושרה ע\"י " . ($a['by_name'] ?? '') . " · {$at}" . (($a['note'] ?? '') !== '' ? ' · ' . $a['note'] : '');
        case 'rejected': return "✖ נדחתה ע\"י " . ($a['by_name'] ?? '') . " · {$at} · סיבה: " . ($a['note'] ?? '');
    }
    return '';
}

/**
 * The other suppliers of each line of an order ("קישור מחירונים" + the same מק"ט), all of them — cheaper, the
 * same and dearer: the PM may move a line to another supplier for reasons other than price.
 * ['rows' => [[line, alts]], 'saving' => agorot if every line went to its cheapest, 'cheaperLines',
 *  'bySupplier' => [supplier => saving], 'carriers' => [supplier => how many of the order's lines it has]].
 * Each alt: the alternative item + 'diff' (its price − the line's price, agorot; null when either is 0 = "מיטבי").
 */
function poagent_approval_alternatives(array $po): array
{
    require_once __DIR__ . '/PriceLinks.php';
    $out = ['rows' => [], 'saving' => 0, 'cheaperLines' => 0, 'bySupplier' => [], 'carriers' => []];
    foreach ($po['items'] ?? [] as $line) {
        $price = (int) ($line['unit_price_agorot'] ?? 0);
        $alts = [];
        foreach (poagent_links_alternatives((string) ($po['supplier_id'] ?? ''), (string) ($line['barcode'] ?? '')) as $a) {
            $a['diff'] = ($price > 0 && $a['agorot'] > 0) ? $a['agorot'] - $price : null;
            $alts[] = $a;
            $out['carriers'][$a['supplier']] = ($out['carriers'][$a['supplier']] ?? 0) + 1;
        }
        $cheapest = null;
        foreach ($alts as $a) if ($a['diff'] !== null && $a['diff'] < 0 && ($cheapest === null || $a['diff'] < $cheapest['diff'])) $cheapest = $a;
        if ($cheapest) {
            $s = -$cheapest['diff'] * (int) ($line['qty'] ?? 0);
            $out['saving'] += $s;
            $out['cheaperLines']++;
            $out['bySupplier'][$cheapest['supplier']] = ($out['bySupplier'][$cheapest['supplier']] ?? 0) + $s;
        }
        $out['rows'][] = [$line, $alts];
    }
    arsort($out['bySupplier']);
    arsort($out['carriers']);
    return $out;
}

/**
 * "שכפל לספק אחר": a purchasing manager copies lines of a pending order to other suppliers — any supplier that
 * carries the product ("קישור מחירונים" / the same מק"ט), cheaper or dearer (there may be reasons beyond price).
 * $choice: [line index => supplier name] ('' / missing = the line is not duplicated). One new order per chosen
 * supplier, at that supplier's מק"ט, name and price, same quantity and delivery date; the new orders belong to the
 * original creator and are drafts: pending, waiting on the approval page for the PM to edit and approve (decision
 * Nov 30 — "each copy is a separate order the PM edits, sends or cancels"); no notification to the PMs (he made
 * them). The original order is recorded with its duplicates and either stays pending or, with $rejectOriginal, is
 * rejected.
 * Returns the new POs. Nothing is created when a choice is not a real alternative of its line.
 */
function poagent_approval_duplicate(string $coreName, array $choice, string $pmId, string $pmName, $original = 'keep', string $note = ''): array
{
    // $original: 'keep' — the original stays as it is (pending); 'move' — the duplicated lines are taken off it
    // (all of them → it is rejected, "הועברה לספק אחר"); 'reject' (or true, as before) — it is rejected.
    $original = $original === true ? 'reject' : ($original === false ? 'keep' : (string) $original);
    if (!in_array($original, ['keep', 'move', 'reject'], true)) throw new InvalidArgumentException("original: $original");
    $rejectOriginal = $original === 'reject';
    if (!poagent_is_purchasing_manager($pmId)) throw new RuntimeException('רק מנהל רכש יכול לשכפל הזמנה');
    $po = POStore::loadByCoreName($coreName);
    if (!$po) throw new RuntimeException('ההזמנה לא נמצאה');
    if (($po['status'] ?? '') !== 'pending') throw new RuntimeException('ההזמנה כבר לא ממתינה לאישור (' . ($po['status'] ?? '') . ')');

    $bySupplier = [];
    foreach (poagent_approval_alternatives($po)['rows'] as $i => [$line, $alts]) {
        $want = trim((string) ($choice[$i] ?? ''));
        if ($want === '') continue;
        $alt = null;
        foreach ($alts as $a) if ($a['supplier'] === $want) { $alt = $a; break; }
        if (!$alt) throw new RuntimeException("הספק {$want} לא מחזיק את " . ($line['name'] ?? ''));
        $bySupplier[$want][] = ['barcode' => $alt['sku'], 'name' => $alt['name'], 'qty' => (int) $line['qty'],
                                'unit_price_agorot' => (int) $alt['agorot']];
    }
    if (!$bySupplier) throw new RuntimeException('לא נבחר ספק לאף שורה');

    $id = (string) ($po['unique_id'] ?? '');
    $new = [];
    foreach ($bySupplier as $supplier => $items) {
        $new[] = POStore::createPO((string) $po['generator_id'], $supplier, $items, $po['generator_name'] ?? null, $po['delivery_date'] ?? null, [
            'approval'        => ['state' => 'pending', 'duplicated_by' => $pmId, 'duplicated_by_name' => $pmName, 'at' => date('c')],
            'duplicated_from' => ['unique_id' => $id, 'core_name' => $coreName, 'supplier_id' => $po['supplier_id'] ?? ''],
        ], 'pending');
    }
    $dups = array_merge($po['duplicates'] ?? [], array_map(fn($p) => ['unique_id' => $p['unique_id'], 'core_name' => $p['core_name'], 'supplier_id' => $p['supplier_id']], $new));
    POStore::setDuplicates($coreName, $dups);

    $list = implode(', ', array_map(fn($p) => $p['unique_id'] . ' (' . $p['supplier_id'] . ' · ' . poagent_approval_money(POStore::totalAgorot($p)) . ')', $new));
    $moved = array_keys(array_filter($choice, fn($v) => trim((string) $v) !== ''));
    if ($original === 'move' && count($moved) >= count($po['items'] ?? [])) $rejectOriginal = true;
    if ($rejectOriginal) {
        poagent_approval_decide($coreName, 'reject', $pmId, $pmName, trim(($original === 'move' ? 'הועברה לספק אחר: ' : 'שוכפלה לספק אחר: ') . "{$list}. " . trim($note)));
    } elseif ($original === 'move') {
        poagent_approval_edit($coreName, array_fill_keys($moved, '0'), [], $pmId, $pmName);   // tells the creator what was taken off
        poagent_notify([(string) ($po['generator_id'] ?? '')], "שורות מהזמנה {$id} הועברו לספק אחר",
            "{$pmName} העביר/ה " . count($moved) . " שורות מהזמנה {$id} (" . ($po['supplier_id'] ?? '') . ") להזמנות: {$list} (ממתינות לאישור סופי)." . (trim($note) !== '' ? "\nהערה: " . trim($note) : ''),
            '', ['type' => 'approval_duplicate', 'core_name' => $coreName]);
    } else {
        poagent_notify([(string) ($po['generator_id'] ?? '')], "הזמנה {$id} שוכפלה לספק אחר",
            "{$pmName} שכפל/ה את הזמנה {$id} לספק " . ($po['supplier_id'] ?? '') . " להזמנות: {$list} (ממתינות לאישור סופי).\nההזמנה המקורית עדיין ממתינה לאישור." . (trim($note) !== '' ? "\nהערה: " . trim($note) : ''),
            '', ['type' => 'approval_duplicate', 'core_name' => $coreName]);
    }
    return $new;
}

/**
 * A purchasing manager edits a pending order (approvals.php): $qty [line index => new quantity] (0 = remove the
 * line; a missing index = unchanged), $add [[barcode, qty]] new lines from the same supplier's price list (an item
 * already in the order adds to its quantity). Prices are never typed: a new line takes the price-list price.
 * At least one line must remain (to drop everything — reject). The change is kept in the PO's "edits" and the
 * creator is told. Returns the updated PO.
 */
function poagent_approval_edit(string $coreName, array $qty, array $add, string $pmId, string $pmName): array
{
    if (!poagent_is_purchasing_manager($pmId)) throw new RuntimeException('רק מנהל רכש יכול לערוך הזמנה ממתינה');
    $po = POStore::loadByCoreName($coreName);
    if (!$po) throw new RuntimeException('ההזמנה לא נמצאה');
    if (($po['status'] ?? '') !== 'pending') throw new RuntimeException('ההזמנה כבר לא ממתינה לאישור (' . ($po['status'] ?? '') . ')');

    $items = [];
    $changes = [];
    foreach (array_values($po['items'] ?? []) as $i => $line) {
        $old = (int) ($line['qty'] ?? 0);
        $raw = $qty[$i] ?? null;
        if ($raw === null || trim((string) $raw) === '') { $items[] = $line; continue; }
        if (!preg_match('/^\d{1,6}$/', trim((string) $raw))) throw new RuntimeException('כמות לא תקינה בשורה ' . ($line['name'] ?? ''));
        $new = (int) $raw;
        if ($new === 0) { $changes[] = 'הוסרה: ' . ($line['name'] ?? '') . " (×{$old})"; continue; }
        if ($new !== $old) $changes[] = ($line['name'] ?? '') . ": כמות {$old} ← {$new}";
        $line['qty'] = $new;
        $items[] = $line;
    }
    $catalog = null;
    foreach ($add as $a) {
        $bc = trim((string) ($a['barcode'] ?? ''));
        $q = trim((string) ($a['qty'] ?? ''));
        if ($bc === '' && $q === '') continue;
        if ($bc === '') continue;
        if (!preg_match('/^[1-9]\d{0,5}$/', $q)) throw new RuntimeException("כמות לא תקינה לפריט החדש {$bc}");
        if ($catalog === null) {
            $catalog = [];
            foreach (SupplierStore::getCatalog((string) $po['supplier_id']) as $c) $catalog[(string) $c['barcode']] = $c;
        }
        $c = $catalog[$bc] ?? null;
        if (!$c) throw new RuntimeException("מק\"ט {$bc} לא נמצא במחירון של " . $po['supplier_id']);
        $found = false;
        foreach ($items as &$it) {
            if ((string) $it['barcode'] === $bc) { $it['qty'] += (int) $q; $found = true; $changes[] = $it['name'] . ": נוספו {$q} (סה\"כ {$it['qty']})"; break; }
        }
        unset($it);
        if (!$found) {
            $items[] = ['barcode' => $bc, 'name' => $c['name'], 'qty' => (int) $q, 'unit_price_agorot' => (int) $c['price_agorot']];
            $changes[] = "נוספה: {$c['name']} ×{$q}";
        }
    }
    if (!$changes) throw new RuntimeException('לא שונה דבר בהזמנה');
    if (!$items) throw new RuntimeException('לא ניתן להסיר את כל השורות — כדי לבטל את ההזמנה, דחה אותה');

    $before = POStore::totalAgorot($po);
    POStore::setItems($coreName, $items);
    $edits = $po['edits'] ?? [];
    $edits[] = ['at' => date('c'), 'by' => $pmId, 'by_name' => $pmName, 'changes' => $changes];
    POStore::setEdits($coreName, $edits);
    $po = POStore::loadByCoreName($coreName);

    $id = $po['unique_id'] ?? '';
    poagent_notify([(string) ($po['generator_id'] ?? '')], "הזמנה {$id} עודכנה ע\"י מנהל רכש",
        "{$pmName} עדכן/ה את הזמנה {$id} לספק " . ($po['supplier_id'] ?? '') . ":\n• " . implode("\n• ", $changes)
        . "\nסה\"כ: " . poagent_approval_money($before) . ' ← ' . poagent_approval_money(POStore::totalAgorot($po))
        . "\nההזמנה עדיין ממתינה לאישור.",
        '', ['type' => 'approval_edit', 'core_name' => $coreName]);
    return $po;
}

/**
 * The other suppliers an order can be duplicated to, for a menu (WhatsApp): each with how many of the order's lines
 * it carries and what those lines would cost there. [['supplier', 'lines', 'of', 'total' (agorot at that supplier),
 * 'orig' (the same lines in this order), 'zero' (a line at "מיטבי" on either side)]] — most lines first, then cheapest.
 */
function poagent_approval_supplier_options(array $po): array
{
    $rows = poagent_approval_alternatives($po)['rows'];
    $out = [];
    foreach ($rows as [$line, $alts]) {
        $seen = [];
        foreach ($alts as $a) {
            if (isset($seen[$a['supplier']])) continue;   // the first (cheapest) item of that supplier for the line
            $seen[$a['supplier']] = true;
            $o = &$out[$a['supplier']];
            $o ??= ['supplier' => $a['supplier'], 'lines' => 0, 'of' => count($rows), 'total' => 0, 'orig' => 0, 'zero' => false];
            $o['lines']++;
            $o['total'] += (int) $a['agorot'] * (int) $line['qty'];
            $o['orig'] += (int) ($line['unit_price_agorot'] ?? 0) * (int) $line['qty'];
            if ((int) $a['agorot'] === 0 || (int) ($line['unit_price_agorot'] ?? 0) === 0) $o['zero'] = true;
            unset($o);
        }
    }
    $out = array_values($out);
    usort($out, fn($a, $b) => [$b['lines'], $a['total'] - $a['orig']] <=> [$a['lines'], $b['total'] - $b['orig']]);
    return $out;
}

/** The choice for poagent_approval_duplicate(): every line of the order that $supplier carries → $supplier. */
function poagent_approval_choice_for(array $po, string $supplier): array
{
    $choice = [];
    foreach (poagent_approval_alternatives($po)['rows'] as $i => [$line, $alts]) {
        foreach ($alts as $a) if ($a['supplier'] === $supplier) { $choice[$i] = $supplier; break; }
    }
    return $choice;
}
