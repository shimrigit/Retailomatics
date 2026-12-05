<?php
// dn_gaps_tests.php — stage 5: a delivery note that differs from its order → "פערים בתעודות".
// Runs DNPipeline::finalizeDelivery() end to end in a temp folder (orders, notes, counters, profiles, outbox);
// the supplier price lists are the real ones, read only. Never sends mail (no mail config).
//   php POAgent/tests/dn_gaps_tests.php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

define('DNG_DIR', sys_get_temp_dir() . '/poagent_dngaps_test_' . getmypid());
define('POAGENT_PODIR', DNG_DIR . '/POdir');
define('POAGENT_COUNTER_DIR', DNG_DIR . '/POcounter');
define('POAGENT_DNDIR', DNG_DIR . '/DNdir');
define('POAGENT_USER_PROFILES_FILE', DNG_DIR . '/user_profiles.json');
define('POAGENT_NOTIFY_OUTBOX', DNG_DIR . '/NotifyOutbox');
define('POAGENT_NOTIFY_CONFIG', DNG_DIR . '/no_notify_config.json');
define('POAGENT_PDF_DIR', DNG_DIR . '/POpdf');
define('POAGENT_USER_ROLES_FILE', DNG_DIR . '/user_roles.json');
foreach (['POdir', 'POcounter', 'DNdir'] as $d) mkdir(DNG_DIR . '/' . $d, 0777, true);
file_put_contents(DNG_DIR . '/user_roles.json', json_encode(['מנהל' => 'bou']));

require_once __DIR__ . '/../lib/DNPipeline.php';
require_once __DIR__ . '/../lib/DNGaps.php';
require_once __DIR__ . '/../lib/SupplierStore.php';
require_once __DIR__ . '/../lib/Closure.php';
require_once __DIR__ . '/../lib/StatusReport.php';

$fails = 0;
function t_check(bool $ok, string $what, string $detail = ''): void
{
    global $fails;
    if (!$ok) $fails++;
    echo ($ok ? '  ✔ ' : '  ✘ ') . $what . (!$ok && $detail !== '' ? "\n      → " . str_replace("\n", "\n        ", $detail) : '') . "\n";
}

$sup = 'אחים כהן ד.א. יבוא ושווק מזון';
$cat = array_values(array_filter(SupplierStore::getCatalog($sup), fn($c) => $c['price_agorot'] > 0));
$it = fn(int $i, int $q) => ['barcode' => $cat[$i]['barcode'], 'name' => $cat[$i]['name'], 'qty' => $q, 'unit_price_agorot' => $cat[$i]['price_agorot']];
$dnItem = fn(int $i, int $q, ?int $ag = null) => ['barcode' => $cat[$i]['barcode'], 'name' => $cat[$i]['name'], 'qty' => $q, 'unit_price' => ($ag ?? $cat[$i]['price_agorot']) / 100];
$n = 0;
$deliver = function (array $po, array $items, ?float $total = null) use (&$n): array {
    $n++;
    return DNPipeline::finalizeDelivery($po, ['dn_core_name' => 'DNTEST' . $n, 'po_core_name' => $po['core_name'], 'image_filename' => '',
        'dn_number_ocr' => '5550' . $n, 'dn_date_ocr' => '03/12/2026', 'dn_total' => $total, 'items' => $items, 'sanity_ok' => true], 'בודק');
};
$outbox = fn() => count(glob(POAGENT_NOTIFY_OUTBOX . '/*.json') ?: []);

echo "\nStage 5 — gaps in delivery notes\n";
poagent_profile_save('בודק', false, 'gaps@example.com', ['dn_variance']);

// 1. a note exactly like the order → no mail
$po = POStore::createPO('בודק', $sup, [$it(0, 3), $it(1, 2)], 'בודק');
$r = $deliver($po, [$dnItem(0, 3), $dnItem(1, 2)]);
t_check($r['gaps_notice'] === null && $outbox() === 0, 'a note that matches the order → no mail');

// 2. short, over, a price above the order, an item not ordered
$po = POStore::createPO('בודק', $sup, [$it(0, 5), $it(1, 4), $it(2, 2), $it(3, 1)], 'בודק');
$r = $deliver($po, [$dnItem(0, 3), $dnItem(1, 6), $dnItem(2, 2, $cat[2]['price_agorot'] + 150), $dnItem(5, 1)]);
$g = $r['gaps_notice'];
$types = array_count_values(array_column(poagent_dn_gaps($po, $r['dn'], $r['vs']), 'type'));
t_check($types == ['short' => 2, 'over' => 1, 'price' => 1, 'unordered' => 1], 'gaps: 2 short (one not delivered at all), 1 over, 1 price, 1 not ordered', json_encode($types));
t_check($g && $g['list'] === 'dn_variance' && $g['result'] === 'kept' && ($g['to'][0]['email'] ?? '') === 'gaps@example.com',
    'a notification to "פערים בתעודות" (kept: no mail config in the test)', json_encode($g, JSON_UNESCAPED_UNICODE));
$text = $g['text'] ?? '';
t_check(str_contains($text, 'חוסר — ' . $cat[0]['name']) && str_contains($text, 'הוזמנו 5, הגיעו 3') && str_contains($text, 'לא סופק בכלל')
    && str_contains($text, 'עודף — ') && str_contains($text, 'לא הוזמן — ') && str_contains($text, 'יקר ב-₪3.00 על 2 יח\'')
    && str_contains($text, 'חיוב יתר של ₪3.00') && str_contains($text, 'מס\' תעודה: 55502') && str_contains($text, 'נקלטה ע"י: בודק'),
    'the mail: each gap in words, the price overcharge, the note number and who took it in', $text);
t_check(str_contains($g['subject'] ?? '', $sup) && str_contains($g['subject'] ?? '', 'חוסר ×2') && str_contains($g['link'] ?? '', 'po_view.php?core_name='),
    'subject: supplier, order, kinds; a link to the order', $g['subject'] ?? '');

// 3. the second delivery of the same order: what is still owed counts, not the whole order
$r2 = $deliver(POStore::loadByCoreName($po['core_name']), [$dnItem(0, 2), $dnItem(3, 1)]);
$gaps2 = poagent_dn_gaps($po, $r2['dn'], $r2['vs']);
t_check(!array_filter($gaps2, fn($x) => in_array($x['barcode'], [$cat[0]['barcode'], $cat[3]['barcode']], true)),
    'second delivery: the rest of a short line (2 of the 5) is not a gap', json_encode($gaps2, JSON_UNESCAPED_UNICODE));

// 4. an order line at "מיטבי" (0) that arrives with a price → not a gap
$z = $it(0, 2);
$z['unit_price_agorot'] = 0;
$po0 = POStore::createPO('בודק', $sup, [$z], 'בודק');
$before = $outbox();
$r = $deliver($po0, [$dnItem(0, 2, 990)]);
t_check($r['gaps_notice'] === null && $outbox() === $before, 'an order line at "מיטבי" that arrives with a price → no gap, no mail');

// 5. a cheaper price is a gap too (the other way)
$po = POStore::createPO('בודק', $sup, [$it(0, 4)], 'בודק');
$r = $deliver($po, [$dnItem(0, 4, $cat[0]['price_agorot'] - 100)]);
t_check(str_contains($r['gaps_notice']['text'] ?? '', 'זול ב-₪4.00') && str_contains($r['gaps_notice']['text'] ?? '', 'חיוב חסר של ₪4.00'), 'a lower price → "זול ב-", "חיוב חסר"', $r['gaps_notice']['text'] ?? '');

// 6. nobody on the list → the delivery still goes through, the notice says why
poagent_profile_save('בודק', false, 'gaps@example.com', []);
$po = POStore::createPO('בודק', $sup, [$it(0, 4)], 'בודק');
$r = $deliver($po, [$dnItem(0, 1)]);
t_check(($r['gaps_notice']['result'] ?? '') === 'no_recipients' && $r['new_status'] === 'prcv', 'nobody on "פערים בתעודות" → recorded as no recipients, the delivery itself saved');

// 7. a new photo replaces the one still pending; a finalized DN is never touched
$img = DNG_DIR . '/x.png';
file_put_contents($img, base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="));
$pp = POStore::createPO('בודק', $sup, [$it(0, 1)], 'בודק');
$first = DNStore::importImage($pp['core_name'], $img);
sleep(1);
$second = DNStore::importImage($pp['core_name'], $img);
$pend = DNStore::findPendingImage($pp['core_name']);
t_check(!is_file($first['image_path']) && is_file($second['image_path']) && ($pend['dn_core_name'] ?? '') === $second['dn_core_name'],
    'uploading again replaces the pending photo (one pending, the newest)');
$pf = POStore::createPO('בודק', $sup, [$it(0, 2)], 'בודק');
$conf = DNStore::importImage($pf['core_name'], $img);   // a photo that went through OCR and was confirmed
DNStore::finalize($conf['dn_core_name'], ['dn_core_name' => $conf['dn_core_name'], 'po_core_name' => $pf['core_name'], 'extracted_at' => date('c'), 'items' => []]);
sleep(1);
$third = DNStore::importPages($pf['core_name'], [['bytes' => file_get_contents($img), 'ext' => 'png']]);
t_check(is_file($conf['image_path']) && count(DNStore::listForPo($pf['core_name'])) === 1 && is_file($third['image_path']),
    'a PO with a confirmed DN: a new photo leaves the confirmed one (photo + record) alone');
t_check(DNStore::discardPendingExcept($pp['core_name']) === 1 && DNStore::findPendingImage($pp['core_name']) === null, '"מחק ותעלה מחדש" removes the pending photo');
echo "\nStage 6 — a purchasing manager closes an order on purpose\n";
poagent_profile_save('מנהל', true, 'pm@example.com', []);
poagent_profile_save('בודק', false, 'gaps@example.com', []);
$pc = POStore::createPO('בודק', $sup, [$it(0, 5), $it(1, 2)], 'בודק');
$deliver($pc, [$dnItem(0, 3), $dnItem(1, 2), $dnItem(5, 1)]);   // part of line 1, all of line 2, plus an item not ordered
$pc = POStore::loadByCoreName($pc['core_name']);
t_check($pc['status'] === 'prcv', 'a part delivery → prcv');
$err = '';
try { poagent_po_close($pc['core_name'], 'בודק', 'בודק', 'enough'); } catch (Throwable $e) { $err = $e->getMessage(); }
t_check(str_contains($err, 'רק מנהל רכש'), 'not a PM → may not close', $err);
$err = '';
try { poagent_po_close($pc['core_name'], 'מנהל', 'מנהל', 'other', ' '); } catch (Throwable $e) { $err = $e->getMessage(); }
t_check(str_contains($err, 'יש לכתוב הסבר'), '"אחר" needs a note', $err);
$before = $outbox();
$closed = poagent_po_close($pc['core_name'], 'מנהל', 'מנהל', 'no_supply', 'אזל אצל הספק');
$note = [];
foreach (glob(POAGENT_NOTIFY_OUTBOX . '/*.json') as $nf) { $j = json_decode((string) file_get_contents($nf), true); if (($j['meta']['core_name'] ?? '') === $pc['core_name'] && ($j['meta']['type'] ?? '') === 'po_closed') $note = $j; }
t_check($closed['status'] === 'closed' && ($closed['closure']['reason'] ?? '') === 'no_supply' && ($closed['closure']['outstanding'][0]['missing'] ?? 0) === 2
    && count($closed['closure']['outstanding']) === 1 && count(VSStore::listForPo($pc['core_name'])) === 1,
    'closed: status closed, the reason, what was not delivered (2 of line 1); the delivery note kept', json_encode($closed['closure'] ?? null, JSON_UNESCAPED_UNICODE));
t_check($outbox() === $before + 1 && ($note['to'][0]['user'] ?? '') === 'בודק' && str_contains($note['text'], 'הספק לא יספק את היתרה — אזל אצל הספק')
    && str_contains($note['text'], 'הוזמנו 5, הגיעו 3'), 'the creator is told: who, why, what will not come', $note['text'] ?? '');
t_check(str_contains(poagent_closure_label($closed), 'נסגרה בהחלטה ע"י מנהל') && poagent_close_blocker($closed) !== '', 'the label; a closed order can not be closed again');
t_check(!poagent_closure_priority_pending($closed), 'not opened in Priority → no "close it in Priority" reminder');
$pq = POStore::createPO('בודק', $sup, [$it(0, 4)], 'בודק');
POStore::setPriorityInfo($pq['core_name'], ['po_number' => 'PO26009999', 'complete' => true]);
$deliver(POStore::loadByCoreName($pq['core_name']), [$dnItem(0, 1)]);
$cq = poagent_po_close($pq['core_name'], 'מנהל', 'מנהל', 'enough');
t_check(poagent_closure_priority_pending($cq), 'opened in Priority + lines not delivered → the reminder: close it in Priority by hand');
$mq = poagent_closure_mark_priority_closed($pq['core_name'], 'user1', 'משרד');
t_check(!poagent_closure_priority_pending($mq) && ($mq['closure']['priority_closed_by_name'] ?? '') === 'משרד' && $mq['status'] === 'closed',
    '[סגרתי בפריוריטי] → the reminder goes away, who marked it is kept');
$err = '';
try { poagent_po_reopen($pc['core_name'], 'מנהל', 'מנהל'); } catch (Throwable $e) { $err = $e->getMessage(); }
t_check(str_contains($err, 'סופית') && POStore::loadByCoreName($pc['core_name'])['status'] === 'closed', 'no reopening: a closed order is final (a new order instead)', $err);
$po0 = POStore::createPO('מנהל', $sup, [$it(0, 1)], 'מנהל');
$err = '';
try { poagent_po_close($po0['core_name'], 'מנהל', 'מנהל', 'enough'); } catch (Throwable $e) { $err = $e->getMessage(); }
t_check(str_contains($err, 'בטל אותה במקום לסגור'), 'nothing arrived → not "close" but "cancel"', $err);
$before = $outbox();
$c0 = poagent_po_cancel($po0['core_name'], 'מנהל', 'מנהל', 'mistake');
t_check($c0['status'] === 'cancelled' && ($c0['closure']['kind'] ?? '') === 'cancel' && str_contains(poagent_closure_label($c0), 'בוטלה ע"י מנהל · ') && str_contains(poagent_closure_label($c0), 'הוזמנה בטעות')
    && $outbox() === $before && !poagent_closure_priority_pending($c0),
    "cancel: status cancelled, the reason; the PM's own order → no notification to themself; not in Priority → no reminder");
$err = '';
try { poagent_po_reopen($po0['core_name'], 'מנהל', 'מנהל'); } catch (Throwable $e) { $err = $e->getMessage(); }
t_check(str_contains($err, 'סופית'), 'no reopening: a cancelled order is final too', $err);
$pc2 = POStore::createPO('בודק', $sup, [$it(0, 4)], 'בודק');
$deliver(POStore::loadByCoreName($pc2['core_name']), [$dnItem(0, 1)]);
$err = '';
try { poagent_po_cancel($pc2['core_name'], 'מנהל', 'מנהל', 'mistake'); } catch (Throwable $e) { $err = $e->getMessage(); }
t_check(str_contains($err, 'סגור אותה במקום לבטל'), 'something already arrived → not "cancel" but "close"', $err);
$px = POStore::createPO('בודק', $sup, [$it(0, 3)], 'בודק');
POStore::setPriorityInfo($px['core_name'], ['po_number' => 'PO26009998', 'complete' => true]);
$sx = poagent_po_mark_sent($px['core_name'], 'user1', 'משרד');
t_check(str_contains(poagent_sent_label($sx), 'נשלחה לספק') && str_contains(poagent_sent_label($sx), 'משרד'), '[נשלחה לספק] → marked, by whom');
$cx = poagent_po_cancel($px['core_name'], 'מנהל', 'מנהל', 'other', 'הספק סגור החודש');
$nx = [];
foreach (glob(POAGENT_NOTIFY_OUTBOX . '/*.json') as $nf) { $j = json_decode((string) file_get_contents($nf), true); if (($j['meta']['core_name'] ?? '') === $px['core_name'] && ($j['meta']['type'] ?? '') === 'po_cancelled') $nx = $j; }
t_check(poagent_closure_priority_pending($cx) && ($nx['subject'] ?? '') === 'הזמנה בוטלה: ' . $px['unique_id'] && str_contains($nx['text'] ?? '', 'אחר — הספק סגור החודש')
    && !str_contains($nx['text'] ?? '', 'פריוריטי'),
    'cancelling an order that is in Priority → the reminder "cancel it in Priority"; the creator told (no Priority line in the mail)', $nx['text'] ?? '');
DNStore::importImage($pc2['core_name'], $img);
POStore::setStatus($pc2['core_name'], 'preocr');
$err = '';
try { poagent_po_close($pc2['core_name'], 'מנהל', 'מנהל', 'enough'); } catch (Throwable $e) { $err = $e->getMessage(); }
t_check(str_contains($err, 'ממתינה לעיבוד'), 'a delivery note waiting for OCR → close it after (or delete it)', $err);
echo "\nStage 7 — the status report (A–E, price gap)\n";
$L = fn($po) => poagent_report_row(POStore::loadByCoreName($po['core_name']))['letter'];
$ra = POStore::createPO('בודק', $sup, [$it(0, 2), $it(1, 2)], 'בודק');
t_check($L($ra) === 'A', 'approved, not sent, nothing came → A');
poagent_po_mark_sent($ra['core_name'], 'מנהל', 'מנהל');
t_check($L($ra) === 'B', 'marked sent → B');
$deliver(POStore::loadByCoreName($ra['core_name']), [$dnItem(0, 2)]);
t_check($L($ra) === 'D', 'part came, open → D');
poagent_po_close($ra['core_name'], 'מנהל', 'מנהל', 'enough');
t_check($L($ra) === 'E', 'part came, closed by decision → E');
$rb = POStore::createPO('בודק', $sup, [$it(0, 2)], 'בודק');
$deliver(POStore::loadByCoreName($rb['core_name']), [$dnItem(0, 2, $cat[0]['price_agorot'] + 50)]);
$row = poagent_report_row(POStore::loadByCoreName($rb['core_name']));
t_check($row['letter'] === 'C' && $row['price_gap'] === 100 && $row['price_gap_lines'] === 1, 'everything came → C; +₪0.50 × 2 = a ₪1.00 price gap', json_encode($row, JSON_UNESCAPED_UNICODE));
$rg = POStore::createPO('בודק', $sup, [$it(0, 1)], 'בודק');
$deliver(POStore::loadByCoreName($rg['core_name']), [$dnItem(0, 1), $dnItem(5, 1)]);
t_check($L($rg) === 'D' && POStore::loadByCoreName($rg['core_name'])['status'] === 'prcv', 'everything + an item not ordered → stays open for a decision → D');
poagent_po_close($rg['core_name'], 'מנהל', 'מנהל', 'enough');
t_check($L($rg) === 'E', '… the PM closes it → E');
$ro = POStore::createPO('בודק', $sup, [$it(0, 1)], 'בודק');
$deliver(POStore::loadByCoreName($ro['core_name']), [$dnItem(0, 2)]);
t_check($L($ro) === 'D', 'more than ordered → not closed by itself → D');
require_once __DIR__ . '/../lib/Compliance.php';
$acts = fn($po, $st) => array_column(poagent_compliance_issues(POStore::loadByCoreName($po['core_name']), $st, []), 'action');
$rn = POStore::createPO('בודק', $sup, [$it(0, 1)], 'בודק');
t_check(in_array('cancel', $acts($rn, 'סגורה'), true) && in_array('close', $acts($ro, 'סגורה'), true), 'compliance: closed in Priority → cancel here if no goods came, close if some did');
$z = $it(0, 2); $z['unit_price_agorot'] = 0;
$rz = POStore::createPO('בודק', $sup, [$z], 'בודק');
$deliver(POStore::loadByCoreName($rz['core_name']), [$dnItem(0, 2, 990)]);
t_check(poagent_report_row(POStore::loadByCoreName($rz['core_name']))['price_gap'] === 0, 'a line ordered at "מיטבי" that came with a price → no price gap');
$vz = VSStore::listForPo($rz['core_name'])[0]['line_items'][0] ?? [];
t_check(empty($vz['price_flagged']) && !empty($vz['po_price_best']), '"מיטבי" line: the delivery comparison does not flag its price', json_encode($vz, JSON_UNESCAPED_UNICODE));
$sz = DiffEngine::summarizeForPo(POStore::loadByCoreName($rz['core_name']), VSStore::listForPo($rz['core_name']));
t_check(!in_array('price_mismatch', array_column($sz['findings'], 'type'), true), '"מיטבי" line: no "price mismatch" in the summary');
t_check(POStore::bestPriceNote(POStore::loadByCoreName($rz['core_name'])) === 'מחיר מיטבי לכל השורות'
    && poagent_report_row(POStore::loadByCoreName($rz['core_name']))['best_note'] === 'מחיר מיטבי לכל השורות', 'every line at "מיטבי" → "מחיר מיטבי לכל השורות" (report)');
$rm = POStore::createPO('בודק', $sup, [$z, $it(1, 1)], 'בודק');
t_check(POStore::bestPriceNote($rm) === 'מחיר מיטבי לחלק מהשורות' && POStore::bestPriceNote($rb) === '', 'some lines at "מיטבי" → "מחיר מיטבי לחלק מהשורות"; none → no note');
poagent_profile_save('בודק', false, 'gaps@example.com', ['dn_variance']);
$res = $deliver(POStore::loadByCoreName($rm['core_name']), [$dnItem(0, 1, 990)]);
$gm = null;
foreach (glob(POAGENT_NOTIFY_OUTBOX . '/*.json') as $nf) { $j = json_decode((string) file_get_contents($nf), true); if (($j['meta']['core_name'] ?? '') === $rm['core_name']) $gm = $j; }
t_check($gm && str_contains($gm['text'], 'הערת מחיר: מחיר מיטבי לחלק מהשורות') && !str_contains($gm['text'], '• מחיר'), 'gaps mail: the "מיטבי" note, its price not listed as a gap', $gm['text'] ?? 'no mail');
poagent_profile_save('בודק', false, 'gaps@example.com', []);
t_check(str_contains(poagent_report_html(poagent_report(date('Y-m-d'), date('Y-m-d'))), 'מחיר מיטבי לחלק מהשורות'), 'the report mail shows the "מיטבי" note in the price column');
$rx = POStore::createPO('מנהל', $sup, [$it(0, 1)], 'מנהל');
poagent_po_cancel($rx['core_name'], 'מנהל', 'מנהל', 'mistake');
t_check($L($rx) === 'X', 'cancelled → X');
$rep = poagent_report(date('Y-m-d'), date('Y-m-d'), true);
t_check(!array_filter($rep['rows'], fn($r) => !in_array($r['letter'], POAGENT_REPORT_OPEN, true)), '"רק פתוחות" → only A / B / D');
$rep = poagent_report(date('Y-m-d'), date('Y-m-d'), false, true);
t_check($rep['rows'] && !array_filter($rep['rows'], fn($r) => $r['price_gap'] === 0) && str_contains(poagent_report_text($rep), 'פער מחיר:'), '"רק עם הפרשי מחיר" → only orders with a gap; the mail text lists it');
$txt = poagent_report_text(poagent_report(date('Y-m-d'), date('Y-m-d')));
t_check(str_contains($txt, 'C: ') && str_contains($txt, 'מקרא') && str_contains($txt, POAGENT_REPORT_HELP['B']), 'the mail text counts every letter (0 too) and explains them');
$html = poagent_report_html(poagent_report(date('Y-m-d'), date('Y-m-d')), 'http://x/r');
t_check(str_contains($html, '<table') && str_contains($html, POAGENT_REPORT_COLORS['C']) && str_contains($html, htmlspecialchars(POAGENT_REPORT_HELP['E'], ENT_QUOTES)) && str_contains($html, 'http://x/r'), 'the mail as HTML: a coloured table + the legend + the link');
t_check(poagent_report('2000-01-01', '2000-01-31')['rows'] === [], 'dates outside → nothing');
echo "\nThe approved order as a PDF (lib/POPdf.php)\n";
require_once __DIR__ . '/../lib/Approvals.php';
$pp = poagent_create_po('מנהל', $sup, [$it(0, 2), $z], 'מנהל');
$pp = POStore::loadByCoreName($pp['core_name']);
$pdfFile = POAGENT_PDF_DIR . '/' . $pp['core_name'] . '.pdf';
$nr = null;
foreach (glob(POAGENT_NOTIFY_OUTBOX . '/*.json') as $nf) { $j = json_decode((string) file_get_contents($nf), true); if (($j['meta']['core_name'] ?? '') === $pp['core_name'] && ($j['meta']['type'] ?? '') === 'po_pdf') $nr = $j; }
t_check(is_file($pdfFile) && str_starts_with((string) file_get_contents($pdfFile, false, null, 0, 5), '%PDF') && ($pp['pdf_sent']['to'] ?? '') === 'מנהל'
    && ($pp['pdf_sent']['whatsapp'] ?? '') === 'no_phone' && ($nr['attachments'] ?? []) === ['הזמנת רכש ' . $pp['unique_id'] . '.pdf'],
    "a PM's own order (approved at once) → its PDF by mail to the PM; not a phone → no WhatsApp", json_encode($pp['pdf_sent'] ?? null, JSON_UNESCAPED_UNICODE));
t_check(str_contains(poagent_po_pdf_html($pp), 'מיטבי') && !str_contains(poagent_po_pdf_html($pp), 'אושר'), 'the PDF: a line at 0 shows "מיטבי"; no internal approval details');
$pw = poagent_create_po('בודק', $sup, [$it(0, 1)], 'בודק');
t_check(($pw['status'] ?? '') === 'pending' && empty(POStore::loadByCoreName($pw['core_name'])['pdf_sent']), 'an order waiting for approval → no PDF yet');
$pw = poagent_approval_decide($pw['core_name'], 'approve', 'מנהל', 'מנהל');
t_check(($pw['pdf_sent']['to'] ?? '') === 'מנהל' && is_file(POAGENT_PDF_DIR . '/' . $pw['core_name'] . '.pdf'), 'approved → the PDF to the approving PM');
echo "\nDeleting a delivery note uploaded by mistake (lib/DNDelete.php)\n";
require_once __DIR__ . '/../lib/DNDelete.php';
$dd = POStore::createPO('בודק', $sup, [$it(0, 4)], 'בודק');
$mk = function (array $po, array $items) use (&$n) {   // like dn_confirm: the DN record, then the delivery
    $n++;
    $rec = ['dn_core_name' => $po['core_name'] . '_DN_T' . $n, 'po_core_name' => $po['core_name'], 'image_filename' => '', 'dn_number_ocr' => '7770' . $n,
            'dn_date_ocr' => '05/12/2026', 'dn_total' => null, 'items' => $items, 'sanity_ok' => true, 'extracted_at' => date('c') . $n];
    DNStore::finalize($rec['dn_core_name'], $rec);
    DNPipeline::finalizeDelivery(POStore::loadByCoreName($po['core_name']), $rec, 'בודק');
    return $rec['dn_core_name'];
};
$d1 = $mk($dd, [$dnItem(0, 1)]);
$d2 = $mk($dd, [$dnItem(3, 2)]);   // the wrong one: an item not ordered
t_check(poagent_dn_delete_blocker(POStore::loadByCoreName($dd['core_name']), $d1, 'מנהל') !== '', 'only the last delivery note can be deleted');
t_check(poagent_dn_delete_blocker(POStore::loadByCoreName($dd['core_name']), $d2, 'בודק') !== '', 'a field user can not delete a processed delivery note');
$after = poagent_dn_delete($dd['core_name'], $d2, 'מנהל', 'מנהל', 'ספק אחר');
$vsLeft = VSStore::listForPo($dd['core_name']);
t_check(count($vsLeft) === 1 && DNStore::loadByCoreName($d2) === null && count(DNStore::listForPo($dd['core_name'])) === 1
    && ($after['deleted_deliveries'][0]['reason'] ?? '') === 'ספק אחר' && glob(POAGENT_DNDIR . '/_deleted/*' . $d2 . '*'),
    'deleted: the note and its variance record moved aside, the reason kept on the order');
$d3 = $mk($dd, [$dnItem(0, 3)]);
$vs3 = VSStore::listForPo($dd['core_name']);
t_check(($vs3[1]['delivery_index'] ?? -1) === 1 && POStore::loadByCoreName($dd['core_name'])['status'] === 'closed', 'the right note next takes the same number (#2); everything came → closed');
poagent_dn_delete($dd['core_name'], $d3, 'מנהל', 'מנהל');
poagent_dn_delete($dd['core_name'], $d1, 'מנהל', 'מנהל');
t_check(POStore::loadByCoreName($dd['core_name'])['status'] === 'open' && VSStore::listForPo($dd['core_name']) === [], 'deleting every note → back to open');
$d4 = $mk($dd, [$dnItem(0, 1)]);
DNStore::setPriorityInfo($d4, ['gr_number' => 'GR26009999', 'complete' => true]);
t_check(str_contains(poagent_dn_delete_blocker(POStore::loadByCoreName($dd['core_name']), $d4, 'מנהל'), 'GR26009999'), 'received in Priority already → not deleted here');
// clean up
$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (in_array(basename($f), ['.', '..'], true)) continue; is_dir($f) ? $rm($f) : unlink($f); } rmdir($d); };
$rm(DNG_DIR);
echo $fails ? "\nFAILED: {$fails}\n" : "\nOK: all checks passed\n";
exit($fails ? 1 : 0);
