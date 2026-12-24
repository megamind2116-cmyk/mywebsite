<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/orders.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

try {
    $payload = read_json_body();
    if ($payload === []) {
        $payload = $_POST;
    }

    try {
        $order = create_order_from_contract($payload);
    } catch (Throwable $first) {
        $msg = $first->getMessage();
        if (stripos($msg, "doesn't exist") !== false || stripos($msg, 'Base table') !== false || stripos($msg, 'Unknown table') !== false) {
            require_once dirname(__DIR__) . '/includes/install_schema.php';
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
    json_response(['ok' => false, 'message' => $e->getMessage()], 422);
} catch (Throwable $e) {
    json_response([
        'ok' => false,
        'message' => 'Could not save application. Check config/database.local.php and open /api/install-tables.php once.',
        'error' => $e->getMessage(),
    ], 500);
}
