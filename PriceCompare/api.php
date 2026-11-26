<?php
// The branches of a chain, for the second dropdown: GET ?chain=<key> → [{id, name, city}]
require_once __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
try {
    echo json_encode(pc_stores((string) ($_GET['chain'] ?? '')), JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
