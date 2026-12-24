<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once dirname(__DIR__) . '/includes/install_schema.php';

try {
    install_uksimz_schema();
    $pdo = db();
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    echo json_encode([
        'ok' => true,
        'message' => 'Tables installed successfully. You can now submit payment details.',
        'database' => $pdo->query('SELECT DATABASE()')->fetchColumn(),
        'tables' => $tables,
        'next' => 'Delete this file: api/install-tables.php',
    ], JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'message' => 'Install failed. Check config/database.local.php username, password, and database name.',
        'error' => $e->getMessage(),
    ], JSON_PRETTY_PRINT);
}
