<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
requireAdmin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo '{"error":"Diese Aktion ist nicht erlaubt."}';
    exit;
}
checkCsrf();
$admin = $db->siteUser((string) ($_SESSION['user'] ?? ''));
if (!$admin || ($admin['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo '{"error":"Du darfst diesen Scan nicht abbrechen."}';
    exit;
}
$rack = positiveId($_POST['rack'] ?? null);
$jobId = positiveId($_POST['job_id'] ?? null);
if ($rack < 1 || $rack > 3 || $jobId < 1) {
    http_response_code(400);
    echo '{"error":"Bitte einen gültigen Scan auswählen."}';
    exit;
}
session_write_close();
require_once __DIR__ . '/../app/Queue/ScanQueue.php';
try {
    $cancelled = (new ScanQueue())->cancel($rack, $jobId);
    if (!$cancelled) http_response_code(409);
    echo json_encode($cancelled
        ? ['ok' => true, 'message' => 'Der Scan wurde abgebrochen.']
        : ['ok' => false, 'error' => 'Dieser Scan ist bereits beendet.'],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    error_log('[NetLab Scan] Abbruch fehlgeschlagen: ' . get_class($error));
    http_response_code(503);
    echo '{"error":"Der Scan konnte nicht abgebrochen werden. Bitte erneut versuchen."}';
}
