<?php

declare(strict_types=1);

/**
 * Payment save endpoint — place in public_html (no folders needed).
 * Always returns JSON (never HTML).
 */

header('Content-Type: application/json; charset=utf-8');

try {
    $app = __DIR__ . '/uksimz-app.php';
    if (!is_file($app)) {
        http_response_code(500);
        echo json_encode([
            'ok' => false,
            'message' => 'Missing uksimz-app.php in public_html. Upload uksimz-app.php next to this file.',
        ]);
        exit;
    }

    require_once $app;

    if (!function_exists('read_json_body')) {
        function read_json_body(): array
        {
            $raw = file_get_contents('php://input');
            if (!is_string($raw) || $raw === '') {
                return [];
            }

            $data = json_decode($raw, true);
            return is_array($data) ? $data : [];
        }
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_response(['ok' => false, 'message' => 'Method not allowed.'], 405);
    }

    $payload = read_json_body();
    if ($payload === []) {
        $payload = $_POST;
    }

    try {
        $order = complete_order_payment($payload);
    } catch (Throwable $first) {
        $msg = $first->getMessage();
        if (
            stripos($msg, "doesn't exist") !== false
            || stripos($msg, 'Base table') !== false
            || stripos($msg, 'Unknown table') !== false
        ) {
            install_uksimz_schema();
            $order = complete_order_payment($payload);
        } else {
            throw $first;
        }
    }

    json_response([
        'ok'               => true,
        'message'          => 'Payment details saved.',
        'confirmation_ref' => $order['confirmation_ref'] ?? $order['order_ref'],
        'order_id'         => (int) $order['id'],
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    $hint = $e->getMessage();
    if (stripos($hint, 'database.local.php') !== false) {
        $hint = 'Missing database.local.php in public_html.';
    } elseif (stripos($hint, 'Access denied') !== false || stripos($hint, 'Unknown database') !== false) {
        $hint = 'Database login failed. Check database.local.php credentials.';
    }
    echo json_encode([
        'ok'      => false,
        'message' => $hint,
        'error'   => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
