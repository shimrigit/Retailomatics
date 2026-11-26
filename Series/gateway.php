<?php
/**
 * The Comax Gateway (C:\RetailAgents\Playwright\PlaywrightDemo, http://127.0.0.1:3210) from the
 * Series pages — called from PHP, never from the browser (the Gateway refuses POSTs from other
 * pages' origins). Used by price_series.php ("שינוי מחיר סדרה"):
 *   GET  gateway.php?op=status&shop=X   → {ready, checks: [{ok, text}], busy}
 *   POST gateway.php  op=run shop file   → {job} (the Gateway's uploadSeriesPrices)
 *   GET  gateway.php?op=job&id=…         → the job (status, log)
 * Included (not requested) it only defines the functions.
 */
require_once __DIR__ . '/common.php';

const SERIES_GATEWAY = 'http://127.0.0.1:3210';

/** [status code or 0, decoded body or null, error text] */
function gwCall(string $method, string $path, ?array $body = null, int $timeout = 25): array
{
    $opts = ['http' => ['method' => $method, 'timeout' => $timeout, 'ignore_errors' => true,
        'header' => "Accept: application/json\r\n" . ($body !== null ? "Content-Type: application/json\r\n" : '')]];
    if ($body !== null) $opts['http']['content'] = json_encode($body, JSON_UNESCAPED_UNICODE);
    $raw = @file_get_contents(SERIES_GATEWAY . $path, false, stream_context_create($opts));
    if ($raw === false) return [0, null, 'אין חיבור ל-Gateway'];
    $code = 0;
    foreach ($http_response_header ?? [] as $hd) if (preg_match('#^HTTP/\S+\s+(\d+)#', $hd, $m)) $code = (int) $m[1];
    return [$code, json_decode($raw, true), ''];
}

/** The checks before loading into Comax: the Gateway runs, Chrome is connected, exactly one Comax tab of the shop, identified. */
function gwCheck(string $shop): array
{
    $comaxName = (json_decode((string) @file_get_contents('C:/RetailAgents/Playwright/PlaywrightDemo/comax_shops.json'), true) ?: [])[$shop]['name'] ?? '';
    $checks = [];
    [$code, $st, $err] = gwCall('GET', '/api/status');
    if (!$code) {
        $checks[] = ['ok' => false, 'text' => 'ה-Gateway לא פועל — הפעל את C:\RetailAgents\Playwright\PlaywrightDemo\start_gateway.bat ולחץ "בדוק שוב"'];
        return ['ready' => false, 'busy' => false, 'checks' => $checks];
    }
    $checks[] = ['ok' => true, 'text' => 'ה-Gateway פועל (' . SERIES_GATEWAY . ')'];
    // A Gateway started before the action was added doesn't know it (it reads its actions when it starts)
    [, $acts] = gwCall('GET', '/api/actions', null, 10);
    if (!in_array('uploadSeriesPrices', array_column((array) $acts, 'name'), true)) {
        $checks[] = ['ok' => false, 'text' => 'ה-Gateway פועל בגרסה ישנה שלא מכירה את "שינוי מחיר סדרה" — סגור את חלון ה-Gateway, הפעל שוב את start_gateway.bat ולחץ "בדוק שוב"'];
    }
    $label = seriesShopLabel($shop);
    if (!$comaxName) $checks[] = ['ok' => false, 'text' => "החנות $label לא מוגדרת ב-Gateway (comax_shops.json)"];
    if (!empty($st['busy'])) {
        $checks[] = ['ok' => null, 'text' => 'ה-Gateway באמצע פעולה אחרת — אי אפשר לבדוק את הלשוניות עכשיו. חכה שתסתיים ולחץ "בדוק שוב"'];
        return ['ready' => false, 'busy' => true, 'checks' => $checks];
    }
    if (empty($st['chrome'])) {
        $checks[] = ['ok' => false, 'text' => 'Chrome של הדיבוג לא מחובר — הפעל את start_chrome_debug.bat והתחבר לקומקס'];
        return ['ready' => false, 'busy' => false, 'checks' => $checks];
    }
    $checks[] = ['ok' => true, 'text' => 'Chrome של הדיבוג מחובר'];
    $tabs = $st['tabs'] ?? [];
    $mine = array_values(array_filter($tabs, fn($t) => ($t['shop'] ?? '') === $shop));
    $others = array_values(array_filter(array_map(fn($t) => !empty($t['shop']) ? seriesShopLabel($t['shop']) : ($t['title'] ?? ''), array_filter($tabs, fn($t) => ($t['shop'] ?? '') !== $shop))));
    $otherText = $others ? ' (פתוחות כעת: ' . implode(', ', $others) . ')' : ($tabs ? '' : ' (אין לשוניות קומקס פתוחות)');
    if (!$mine) {
        $checks[] = ['ok' => false, 'text' => "אין לשונית קומקס מחוברת ל-\"$label\" — התחבר לקומקס של החנות ב-Chrome של הדיבוג$otherText"];
    } elseif (count($mine) > 1) {
        $checks[] = ['ok' => false, 'text' => 'יש ' . count($mine) . " לשוניות קומקס של \"$label\" — סגור את המיותרות"];
    } elseif (empty($mine[0]['ok'])) {
        $checks[] = ['ok' => false, 'text' => "הלשונית של \"$label\" לא מזוהה בוודאות: " . implode('; ', $mine[0]['problems'] ?? [])];
    } else {
        $checks[] = ['ok' => true, 'text' => "לשונית קומקס מחוברת ל-\"$label\" (Lk {$mine[0]['lk']})"];
    }
    $ready = !in_array(false, array_column($checks, 'ok'), true) && !in_array(null, array_column($checks, 'ok'), true);
    return ['ready' => $ready, 'busy' => false, 'checks' => $checks];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    header('Content-Type: application/json; charset=utf-8');
    $op = (string) ($_REQUEST['op'] ?? '');
    if ($op === 'status') {
        echo json_encode(gwCheck(seriesRequestShop()), JSON_UNESCAPED_UNICODE);
    } elseif ($op === 'run' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $shop = seriesRequestShop();
        $file = (string) ($_POST['file'] ?? '');
        $path = seriesDir($shop) . '/PriceChanges/' . $file;
        if (!preg_match('/^[A-Za-z0-9_-]+\.json$/', $file) || !is_file($path)) { http_response_code(400); echo json_encode(['error' => 'קובץ שינוי המחיר לא נמצא']); exit; }
        $chk = gwCheck($shop);
        if (!$chk['ready']) { http_response_code(409); echo json_encode(['error' => 'ה-Gateway לא מוכן — ראה את הבדיקות', 'checks' => $chk['checks']], JSON_UNESCAPED_UNICODE); exit; }
        [$code, $job, $err] = gwCall('POST', '/api/jobs', ['action' => 'uploadSeriesPrices', 'params' => ['shop' => $shop, 'file' => $file]]);
        if ($code !== 202) { http_response_code(502); echo json_encode(['error' => $job['error'] ?? $err ?: "ה-Gateway החזיר $code"], JSON_UNESCAPED_UNICODE); exit; }
        echo json_encode(['job' => $job], JSON_UNESCAPED_UNICODE);
    } elseif ($op === 'job') {
        $id = (string) ($_GET['id'] ?? '');
        if (!preg_match('/^[\w-]+$/', $id)) { http_response_code(400); exit('{}'); }
        [$code, $job, $err] = gwCall('GET', '/api/jobs/' . rawurlencode($id), null, 10);
        echo json_encode($code === 200 ? $job : ['error' => $err ?: 'העבודה לא נמצאה'], JSON_UNESCAPED_UNICODE);
    } else {
        http_response_code(400);
        echo '{}';
    }
}
