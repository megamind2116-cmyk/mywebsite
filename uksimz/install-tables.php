<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

try {
    $app = __DIR__ . '/uksimz-app.php';
    if (!is_file($app)) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'Missing uksimz-app.php']);
        exit;
    }

    require_once $app;
    install_uksimz_schema();
    $pdo = db();
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    echo json_encode([
        'ok' => true,
        'message' => 'Tables installed successfully.',
        'database' => $pdo->query('SELECT DATABASE()')->fetchColumn(),
        'tables' => $tables,
        'next' => 'Delete install-tables.php after this works.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'message' => 'Install failed. Check database.local.php.',
        'error' => $e->getMessage(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
