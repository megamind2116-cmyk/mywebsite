<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

try {
    $app = __DIR__ . '/uksimz-app.php';
    if (!is_file($app)) {
        http_response_code(500);
        echo json_encode([
            'ok' => false,
            'message' => 'Missing uksimz-app.php in public_html.',
        ]);
        exit;
    }

    require_once $app;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_response(['ok' => false, 'message' => 'Method not allowed.'], 405);
    }

    $payload = read_json_body();
    if ($payload === []) {
        $payload = $_POST;
    }

    try {
        $order = create_order_from_contract($payload);
    } catch (Throwable $first) {
        $msg = $first->getMessage();
        if (
            stripos($msg, "doesn't exist") !== false
            || stripos($msg, 'Base table') !== false
            || stripos($msg, 'Unknown table') !== false
        ) {
            install_uksimz_schema();
            $order = create_order_from_contract($payload);
        } else {
            throw $first;
        }
    }

    json_response([
        'ok'              => true,
        'message'         => 'Application saved.',
        'application_ref' => $order['application_ref'],
        'order_id'        => (int) $order['id'],
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok'      => false,
        'message' => $e->getMessage(),
        'error'   => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
