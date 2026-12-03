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
foreach (['POdir', 'POcounter', 'DNdir'] as $d) mkdir(DNG_DIR . '/' . $d, 0777, true);

require_once __DIR__ . '/../lib/DNPipeline.php';
require_once __DIR__ . '/../lib/DNGaps.php';
require_once __DIR__ . '/../lib/SupplierStore.php';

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
// clean up
$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (in_array(basename($f), ['.', '..'], true)) continue; is_dir($f) ? $rm($f) : unlink($f); } rmdir($d); };
$rm(DNG_DIR);
echo $fails ? "\nFAILED: {$fails}\n" : "\nOK: all checks passed\n";
exit($fails ? 1 : 0);
