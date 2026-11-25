<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
requireAdmin();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}
// Die AJAX-Abfrage darf keine PHP-Session-Sperre halten, während ein Worker läuft.
session_write_close();
require_once __DIR__ . '/../app/Queue/ScanQueue.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
try {
    echo json_encode((new ScanQueue())->overview(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    error_log('[NetLab Scan] Statusabfrage gescheitert: ' . get_class($error));
    http_response_code(503);
    echo '{"error":"Die Scan-Warteschlange ist nicht erreichbar."}';
}
