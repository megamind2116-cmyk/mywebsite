<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$checks = [
    'uksimz_app' => is_file(__DIR__ . '/uksimz-app.php'),
    'database_local' => is_file(__DIR__ . '/database.local.php') || is_file(__DIR__ . '/config/database.local.php'),
    'submit_payment' => is_file(__DIR__ . '/submit-payment.php'),
    'submit_contract' => is_file(__DIR__ . '/submit-contract.php'),
    'form_flow_js' => is_file(__DIR__ . '/form-flow.js') || is_file(__DIR__ . '/js/form-flow.js'),
];

$dbOk = false;
$dbError = null;
$tables = [];

if ($checks['uksimz_app'] && $checks['database_local']) {
    try {
        require_once __DIR__ . '/uksimz-app.php';
        $pdo = db();
        $pdo->query('SELECT 1');
        $dbOk = true;
        try {
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $tables = [];
        }
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }
}

$allFiles = !in_array(false, $checks, true);
echo json_encode([
    'ok' => $allFiles && $dbOk,
    'message' => $allFiles && $dbOk
        ? 'Ready. Open /install-tables.php once, then test payment.'
        : 'Upload these into public_html: uksimz-app.php, database.local.php, submit-payment.php, form-flow.js',
    'files' => $checks,
    'database' => $dbOk,
    'database_error' => $dbError,
    'tables' => $tables,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
