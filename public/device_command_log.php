<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}
$id = positiveId($_GET['id'] ?? null);
if ($id < 1) {
    http_response_code(400);
    exit;
}
session_write_close();
$device = $db->get('device', $id);
if (!$device) {
    http_response_code(404);
    exit;
}
$entries = json_decode((string) ($device['last_command_log'] ?? '[]'), true);
if (!is_array($entries) || !array_is_list($entries)) $entries = [];
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
echo json_encode([
    'updated_at' => $device['last_command_log_at'] ?? null,
    'entries' => array_slice($entries, 0, 80),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
