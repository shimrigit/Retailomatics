<?php
// A report made by run.php: ?f=<run folder>/<file name> under PriceCompare/output.
require_once __DIR__ . '/lib.php';
$rel = str_replace('\\', '/', (string) ($_GET['f'] ?? ''));
$path = realpath(PC_OUT_DIR . '/' . $rel);
$root = realpath(PC_OUT_DIR);
if (!$path || !$root || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xlsx') {
    http_response_code(404);
    exit('הקובץ לא נמצא');
}
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($path)));
header('Content-Length: ' . filesize($path));
readfile($path);
