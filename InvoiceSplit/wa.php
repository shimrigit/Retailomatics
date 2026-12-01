<?php
// WhatsApp from InvoiceSplit's section 4, through the Comax Gateway (http://127.0.0.1:3210 — it owns the debug Chrome,
// where WhatsApp Web is logged in). Called from PHP only (the Gateway refuses POSTs from other pages' origins).
//   GET  wa.php?op=status                                   → {ready, checks: [{ok, text}]}
//   POST wa.php op=prepare shop year month key              → {job}   (key = "whatsapp:<phone>" of is_send_plan)
//   GET  wa.php?op=job&id=…&shop&year&month&key             → the job; when done, logged once ("הכנה בוואטסאפ")
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    http_response_code(403);
    exit('{}');
}
require_once __DIR__ . '/send_lib.php';
header('Content-Type: application/json; charset=utf-8');

const IS_GATEWAY = 'http://127.0.0.1:3210';

function is_gw(string $method, string $path, ?array $body = null, int $timeout = 20): array
{
    $opts = ['http' => ['method' => $method, 'timeout' => $timeout, 'ignore_errors' => true,
        'header' => "Accept: application/json\r\n" . ($body !== null ? "Content-Type: application/json\r\n" : '')]];
    if ($body !== null) $opts['http']['content'] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $raw = @file_get_contents(IS_GATEWAY . $path, false, stream_context_create($opts));
    if ($raw === false) return [0, null];
    $code = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int) $m[1];
    return [$code, json_decode($raw, true)];
}

function is_month_from_request(): array
{
    $shop = array_key_exists($_REQUEST['shop'] ?? '', IS_SHOPS) ? $_REQUEST['shop'] : array_key_first(IS_SHOPS);
    $year = (int) ($_REQUEST['year'] ?? 0); $month = (int) ($_REQUEST['month'] ?? 0);
    if ($month < 1 || $month > 12 || $year < 2024) { http_response_code(400); exit('{"error":"חודש לא תקין"}'); }
    $dirs = is_month_dirs($shop, $year, $month);
    if (!$dirs['invoices']) { http_response_code(400); exit('{"error":"אין תיקיית חשבוניות לחודש"}'); }
    $mHe = IS_MONTHS[$month][1];
    return [$shop, $year, $month, $dirs, $mHe, is_log_paths($dirs, $mHe, $year)];
}

$op = (string) ($_REQUEST['op'] ?? '');
if ($op === 'status') {
    $checks = [];
    [$code, $acts] = is_gw('GET', '/api/actions', null, 8);
    if (!$code) {
        echo json_encode(['ready' => false, 'checks' => [['ok' => false, 'text' => 'ה-Gateway לא פועל — הפעל את C:\RetailAgents\Playwright\PlaywrightDemo\start_gateway.bat']]], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $checks[] = ['ok' => true, 'text' => 'ה-Gateway פועל'];
    $known = in_array('whatsappPrepare', array_column((array) $acts, 'name'), true);
    $checks[] = $known ? ['ok' => true, 'text' => 'ה-Gateway מכיר את הכנת הוואטסאפ']
        : ['ok' => false, 'text' => 'ה-Gateway בגרסה ישנה — סגור את חלונו והפעל שוב את start_gateway.bat'];
    [, $st] = is_gw('GET', '/api/status', null, 15);
    if (!empty($st['busy'])) $checks[] = ['ok' => null, 'text' => 'ה-Gateway באמצע פעולה אחרת — הבקשה תחכה בתור'];
    elseif (empty($st['chrome'])) $checks[] = ['ok' => false, 'text' => 'Chrome של הדיבוג לא מחובר — הפעל את start_chrome_debug.bat'];
    else $checks[] = ['ok' => true, 'text' => 'Chrome של הדיבוג מחובר (החיבור לוואטסאפ ווב נבדק בהכנה עצמה)'];
    echo json_encode(['ready' => !in_array(false, array_column($checks, 'ok'), true), 'checks' => $checks], JSON_UNESCAPED_UNICODE);
} elseif ($op === 'prepare' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    [$shop, $year, $month, $dirs, $mHe, $logPaths] = is_month_from_request();
    $plan = is_send_plan($shop, $dirs, $mHe, $year, is_log_read($logPaths));
    $x = array_values(array_filter($plan['sends'], fn($s) => $s['key'] === (string) ($_POST['key'] ?? '')))[0] ?? null;
    if (!$x || $x['channel'] !== 'whatsapp') { http_response_code(400); echo '{"error":"השליחה לא נמצאה"}'; exit; }
    [$code, $job] = is_gw('POST', '/api/jobs', ['action' => 'whatsappPrepare', 'params' => ['phone' => $x['to'], 'files' => $x['files'], 'text' => $x['body']]]);
    if ($code !== 202) { http_response_code(502); echo json_encode(['error' => $job['error'] ?? ($code ? "ה-Gateway החזיר $code" : 'אין חיבור ל-Gateway')], JSON_UNESCAPED_UNICODE); exit; }
    echo json_encode(['job' => $job], JSON_UNESCAPED_UNICODE);
} elseif ($op === 'job') {
    $id = (string) ($_GET['id'] ?? '');
    if (!preg_match('/^[\w-]+$/', $id)) { http_response_code(400); exit('{}'); }
    [$code, $job] = is_gw('GET', '/api/jobs/' . rawurlencode($id), null, 10);
    if ($code !== 200) { echo json_encode(['error' => 'העבודה לא נמצאה'], JSON_UNESCAPED_UNICODE); exit; }
    if (($job['status'] ?? '') === 'done') {
        // logged once per job: "הוכן" per customer of this chat
        [$shop, $year, $month, $dirs, $mHe, $logPaths] = is_month_from_request();
        $log = is_log_read($logPaths);
        if (!array_filter($log, fn($e) => $e['action'] === 'הכנה בוואטסאפ' && str_contains($e['summary'], $id))) {
            $plan = is_send_plan($shop, $dirs, $mHe, $year, $log);
            $x = array_values(array_filter($plan['sends'], fn($s) => $s['key'] === (string) ($_GET['key'] ?? '')))[0] ?? null;
            if ($x) {
                $rows = [];
                foreach ($x['customers'] as $no) {
                    $files = array_filter($x['files'], fn($f) => is_file_customer(basename($f)) === $no);
                    $rows[] = [implode(', ', array_map('basename', $files)), $no, $x['to'], 'הוכן'];
                }
                is_log_add($logPaths, 'הכנה בוואטסאפ', "הוכן בוואטסאפ ווב ל-{$x['to']} ({$x['contact']}): " . count($x['files']) . ' קבצים · ' . implode(', ', $x['names']) . " — נשלח בלחיצה שלך · עבודה $id", [], $rows);
            }
        }
    }
    echo json_encode($job, JSON_UNESCAPED_UNICODE);
} else {
    http_response_code(400);
    echo '{}';
}
