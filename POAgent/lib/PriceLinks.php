<?php
// PriceLinks.php — "קישור מחירונים": which items of different suppliers are the same product.
// In Priority every item (מק"ט) has ONE preferred supplier, so a product bought from two suppliers is two items
// with two מק"טים (e.g. "סטרוגנוף עגל חלק": פנזה 100005 at 32.90, נע-לי 330589 at 19.30). A purchasing manager
// links them; the links give each order line its alternatives ("יש זול יותר", duplicating an order).
//
// An item is "<supplier>|<מק"ט>" (the demo supplier האחים לוי shares אחים כהן's מק"טים — the same מק"ט at two
// suppliers is the same product without any link). Links are groups; a rejected suggestion is kept so it isn't
// suggested again. Store: SuppliersDB/Priority/links.json (git-ignored with SuppliersDB):
//   {"groups": {"g<id>": {"items": ["<sup>|<sku>", ...], "at", "by"}}, "rejected": {"<a>#<b>": {"at", "by"}}}
//
// Suggestions (never linked automatically — a different size / pack is a different product, user's rule):
//   exact    — the same name (letters, digits, % only; case and punctuation ignored)
//   similar  — same first word, the same numbers (sizes), ≥ 60% of the words shared
require_once __DIR__ . '/SupplierStore.php';

define('POAGENT_LINKS_FILE', POAGENT_SUPPLIERS_DIR . '/Priority/links.json');
// the price lists as last seen + what the last update changed (git-ignored with SuppliersDB):
//   {"current": {"stamp", "at", "items": {key: [agorot, name]}}, "previous": {"at"}, "delta": {"at", "since", "added": [key],
//    "removed": [{key, name, agorot}], "price": [{key, old, new}]}}
define('POAGENT_LINKS_VERSIONS_FILE', POAGENT_SUPPLIERS_DIR . '/Priority/links_versions.json');

/** A fingerprint of the catalogs' state (file names + modification times). */
function poagent_links_stamp(): string
{
    $stamp = [];
    foreach (glob(POAGENT_SUPPLIERS_DIR . '/*.xlsx') ?: [] as $f) $stamp[] = basename($f) . filemtime($f);
    $prio = POAGENT_SUPPLIERS_DIR . '/Priority/items.xlsx';
    if (is_file($prio)) $stamp[] = 'prio' . filemtime($prio);
    return md5(implode('|', $stamp));
}

/**
 * The last update of the price lists: when the catalogs changed since last seen, the change (new items, removed items,
 * price changes) is computed against the previous state and kept until the next real change. The first time there is
 * nothing to compare with — the delta starts at the next update. Returns the delta, or null.
 */
function poagent_links_delta(): ?array
{
    static $delta = false;
    if ($delta !== false) return $delta;
    $v = json_decode((string) @file_get_contents(POAGENT_LINKS_VERSIONS_FILE), true) ?: [];
    $stamp = poagent_links_stamp();
    if (($v['current']['stamp'] ?? null) !== $stamp) {
        $now = [];
        foreach (poagent_links_items() as $k => $it) $now[$k] = [$it['agorot'], $it['name']];
        $old = $v['current']['items'] ?? null;
        if ($old !== null) {
            $d = ['at' => date('c'), 'since' => $v['current']['at'] ?? null, 'added' => [], 'removed' => [], 'price' => []];
            foreach ($now as $k => [$p]) {
                if (!isset($old[$k])) $d['added'][] = $k;
                elseif ($old[$k][0] !== $p) $d['price'][] = ['key' => $k, 'old' => $old[$k][0], 'new' => $p];
            }
            foreach ($old as $k => [$p, $name]) if (!isset($now[$k])) $d['removed'][] = ['key' => $k, 'name' => $name, 'agorot' => $p];
            // a file saved again without a real change keeps the delta of the last real update
            if ($d['added'] || $d['removed'] || $d['price']) { $v['delta'] = $d; $v['previous'] = ['at' => $v['current']['at'] ?? null]; }
        }
        $v['current'] = ['stamp' => $stamp, 'at' => date('c'), 'items' => $now];
        if (!is_dir(dirname(POAGENT_LINKS_VERSIONS_FILE))) mkdir(dirname(POAGENT_LINKS_VERSIONS_FILE), 0777, true);
        $tmp = POAGENT_LINKS_VERSIONS_FILE . '.tmp';
        if (file_put_contents($tmp, json_encode($v, JSON_UNESCAPED_UNICODE)) !== false) rename($tmp, POAGENT_LINKS_VERSIONS_FILE);
    }
    return $delta = ($v['delta'] ?? null);
}

/** Every catalog item: [key => ['key', 'sku', 'name', 'supplier', 'agorot']], cached in the temp folder per catalogs' state. */
function poagent_links_items(): array
{
    static $items = null;
    if ($items !== null) return $items;
    $cache = sys_get_temp_dir() . '/poagent_links_items_' . poagent_links_stamp() . '.json';
    if (is_file($cache)) return $items = (json_decode((string) file_get_contents($cache), true) ?: []);
    $items = [];
    foreach (SupplierStore::listSuppliers() as $sup) {
        foreach (SupplierStore::getCatalog($sup) as $it) {
            if ($it['barcode'] === '') continue;
            $k = $sup . '|' . $it['barcode'];
            $items[$k] = ['key' => $k, 'sku' => $it['barcode'], 'name' => $it['name'], 'supplier' => $sup, 'agorot' => $it['price_agorot']];
        }
    }
    file_put_contents($cache, json_encode($items, JSON_UNESCAPED_UNICODE));
    return $items;
}

function poagent_links_norm(string $name): string
{
    $s = mb_strtolower(str_replace(['״', '"', "'", '׳', '`'], '', $name));
    return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}%.\s]/u', ' ', $s)));
}

function poagent_links_words(string $norm): array
{
    return array_values(array_unique(array_filter(explode(' ', $norm), fn($w) => mb_strlen($w) >= 2 || ctype_digit($w))));
}

function poagent_links_numbers(string $norm): array
{
    // numbers and garment-style sizes (eggs M / L, "סיגר בשר M"): another size is another product
    preg_match_all('/\d+(?:\.\d+)?|(?<![\p{L}])(?:xxl|xl|xs|s|m|l)(?![\p{L}])/u', $norm, $m);
    $n = $m[0];
    sort($n);
    return $n;
}

function poagent_links_load(): array
{
    $d = json_decode((string) @file_get_contents(POAGENT_LINKS_FILE), true);
    return ['groups' => $d['groups'] ?? [], 'rejected' => $d['rejected'] ?? []];
}

function poagent_links_save(array $d): void
{
    if (!is_dir(dirname(POAGENT_LINKS_FILE))) mkdir(dirname(POAGENT_LINKS_FILE), 0777, true);
    $tmp = POAGENT_LINKS_FILE . '.tmp';
    if (file_put_contents($tmp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false || !rename($tmp, POAGENT_LINKS_FILE)) {
        throw new RuntimeException('שמירת הקישורים נכשלה');
    }
}

/** The group an item is in, or null. */
function poagent_links_group_of(array $d, string $key): ?string
{
    foreach ($d['groups'] as $gid => $g) if (in_array($key, $g['items'], true)) return $gid;
    return null;
}

function poagent_links_pair_key(string $a, string $b): string
{
    return strcmp($a, $b) < 0 ? "$a#$b" : "$b#$a";
}

/** Links two items (their groups merge). */
function poagent_links_link(string $a, string $b, string $by): void
{
    $items = poagent_links_items();
    if (!isset($items[$a], $items[$b])) throw new RuntimeException('פריט לא נמצא במחירונים');
    if ($items[$a]['supplier'] === $items[$b]['supplier']) throw new RuntimeException('שני הפריטים אצל אותו ספק');
    $d = poagent_links_load();
    $ga = poagent_links_group_of($d, $a);
    $gb = poagent_links_group_of($d, $b);
    if ($ga && $ga === $gb) return;
    $now = (new DateTime('now', new DateTimeZone('Asia/Jerusalem')))->format('Y-m-d H:i:s');
    if ($ga && $gb) {
        $d['groups'][$ga]['items'] = array_values(array_unique(array_merge($d['groups'][$ga]['items'], $d['groups'][$gb]['items'])));
        unset($d['groups'][$gb]);
    } elseif ($ga || $gb) {
        $g = $ga ?: $gb;
        $d['groups'][$g]['items'][] = $ga ? $b : $a;
    } else {
        $d['groups']['g' . substr(md5($a . $b . microtime()), 0, 8)] = ['items' => [$a, $b], 'at' => $now, 'by' => $by];
    }
    unset($d['rejected'][poagent_links_pair_key($a, $b)]);
    poagent_links_save($d);
}

function poagent_links_reject(string $a, string $b, string $by): void
{
    $d = poagent_links_load();
    $d['rejected'][poagent_links_pair_key($a, $b)] = ['at' => (new DateTime('now', new DateTimeZone('Asia/Jerusalem')))->format('Y-m-d H:i:s'), 'by' => $by];
    poagent_links_save($d);
}

/** A rejected pair ("<a>#<b>") back to the suggestions. */
function poagent_links_unreject(string $pairKey): void
{
    $d = poagent_links_load();
    if (!isset($d['rejected'][$pairKey])) throw new RuntimeException('הזוג לא נמצא ברשימת הדחויים');
    unset($d['rejected'][$pairKey]);
    poagent_links_save($d);
}

/** Takes one item out of its group (a group of one is removed). */
function poagent_links_unlink(string $key): void
{
    $d = poagent_links_load();
    $gid = poagent_links_group_of($d, $key);
    if (!$gid) return;
    $d['groups'][$gid]['items'] = array_values(array_diff($d['groups'][$gid]['items'], [$key]));
    if (count($d['groups'][$gid]['items']) < 2) unset($d['groups'][$gid]);
    poagent_links_save($d);
}

/**
 * The suggestions not yet decided: [['a' => key, 'b' => key, 'score' => 0..1, 'reason' => 'exact'|'similar']],
 * the likeliest first, then the biggest price difference. Pairs already in one group or rejected are left out.
 */
function poagent_links_suggestions(int $limit = 300): array
{
    $items = poagent_links_items();
    $d = poagent_links_load();
    $grouped = [];
    foreach ($d['groups'] as $gid => $g) foreach ($g['items'] as $k) $grouped[$k] = $gid;
    $skuGroup = [];   // מק"ט → group (a twin of a linked item counts as linked)
    foreach ($grouped as $k => $gid) if (isset($items[$k])) $skuGroup[$items[$k]['sku']] = $gid;
    $byFirst = [];
    foreach ($items as $k => $it) {
        $n = poagent_links_norm($it['name']);
        if ($n === '' || mb_strlen($n) < 3) continue;
        $w = poagent_links_words($n);
        if (!$w) continue;
        $byFirst[$w[0]][] = ['k' => $k, 'n' => $n, 'w' => $w, 'num' => poagent_links_numbers($n)];
    }
    $out = [];
    foreach ($byFirst as $list) {
        $c = count($list);
        if ($c < 2 || $c > 400) continue;   // a very common first word: too many pairs to be useful
        for ($i = 0; $i < $c; $i++) for ($j = $i + 1; $j < $c; $j++) {
            $x = $list[$i]; $y = $list[$j];
            if ($items[$x['k']]['supplier'] === $items[$y['k']]['supplier']) continue;
            if ($items[$x['k']]['sku'] === $items[$y['k']]['sku']) continue;   // same מק"ט: the same product already
            if (isset($grouped[$x['k']], $grouped[$y['k']]) && $grouped[$x['k']] === $grouped[$y['k']]) continue;
            $gx = $skuGroup[$items[$x['k']]['sku']] ?? null; $gy = $skuGroup[$items[$y['k']]['sku']] ?? null;
            if ($gx && $gx === $gy) continue;
            if (isset($d['rejected'][poagent_links_pair_key($x['k'], $y['k'])])) continue;
            if ($x['n'] === $y['n']) { $score = 1.0; $reason = 'exact'; }
            else {
                if ($x['num'] !== $y['num']) continue;   // another size / pack: another product
                $common = count(array_intersect($x['w'], $y['w']));
                $score = $common / count(array_unique(array_merge($x['w'], $y['w'])));
                if ($score < 0.6) continue;
                $reason = 'similar';
            }
            $pa = $items[$x['k']]['agorot']; $pb = $items[$y['k']]['agorot'];
            // both priced and within 2x of each other: likely the same pack (a far bigger gap is usually another pack size)
            $plausible = $pa > 0 && $pb > 0 && max($pa, $pb) / min($pa, $pb) <= 2 ? 1 : 0;
            $out[] = ['a' => $x['k'], 'b' => $y['k'], 'score' => round($score, 2), 'reason' => $reason, 'plausible' => $plausible,
                'diff' => abs($pa - $pb)];
        }
    }
    // the likeliest first: an identical name, then a plausible price gap, then the biggest saving
    usort($out, fn($p, $q) => [$q['score'], $q['plausible'], $q['diff']] <=> [$p['score'], $p['plausible'], $p['diff']]);
    $seen = [];
    $out = array_values(array_filter($out, function ($p) use ($items, &$seen) {
        $sa = $items[$p['a']]['sku']; $sb = $items[$p['b']]['sku'];
        $key = strcmp($sa, $sb) < 0 ? "$sa#$sb" : "$sb#$sa";
        if (isset($seen[$key])) return false;
        return $seen[$key] = true;
    }));
    return array_slice($out, 0, $limit);
}

/**
 * An item's alternatives at other suppliers: the same מק"ט elsewhere (no link needed) and the items linked
 * with it. [['key', 'sku', 'name', 'supplier', 'agorot', 'via' => 'sku'|'link']], cheapest first.
 */
function poagent_links_alternatives(string $supplier, string $sku): array
{
    $items = poagent_links_items();
    $me = "$supplier|$sku";
    $bySku = [];
    foreach ($items as $k => $it) $bySku[$it['sku']][] = $k;
    $out = [];
    // the same מק"ט at another supplier is the same product (the demo supplier shares אחים כהן's מק"טים)
    foreach ($bySku[$sku] ?? [] as $k) if ($k !== $me) $out[$k] = $items[$k] + ['via' => 'sku'];
    // linked: the group of this item or of an item with the same מק"ט — and with each member, its מק"ט twins
    $d = poagent_links_load();
    $gids = [];
    foreach (array_merge([$me], $bySku[$sku] ?? []) as $k) if ($g = poagent_links_group_of($d, $k)) $gids[$g] = true;
    foreach (array_keys($gids) as $gid) {
        foreach ($d['groups'][$gid]['items'] as $m) {
            if (!isset($items[$m])) continue;
            foreach ($bySku[$items[$m]['sku']] ?? [] as $k) {
                if ($k === $me || $items[$k]['supplier'] === $supplier) continue;
                $out[$k] ??= $items[$k] + ['via' => 'link'];
            }
        }
    }
    $out = array_values($out);
    usort($out, fn($a, $b) => $a['agorot'] <=> $b['agorot']);
    return $out;
}

/** The מק"טים sold by more than one supplier — the same product with no link needed: [sku => [items, cheapest first]]. */
function poagent_links_same_sku(): array
{
    $by = [];
    foreach (poagent_links_items() as $it) $by[$it['sku']][] = $it;
    $by = array_filter($by, fn($l) => count(array_unique(array_column($l, 'supplier'))) > 1);
    foreach ($by as &$l) usort($l, fn($a, $b) => ($a['agorot'] ?: PHP_INT_MAX) <=> ($b['agorot'] ?: PHP_INT_MAX));
    unset($l);
    ksort($by);
    return $by;
}