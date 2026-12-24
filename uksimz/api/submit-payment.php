<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/orders.php';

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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

try {
    $payload = read_json_body();
    if ($payload === []) {
        $payload = $_POST;
    }

    try {
        $order = complete_order_payment($payload);
    } catch (Throwable $first) {
        // If tables are missing, create them once then retry.
        $msg = $first->getMessage();
        if (
            stripos($msg, "doesn't exist") !== false
            || stripos($msg, 'Base table') !== false
            || stripos($msg, 'Unknown table') !== false
        ) {
            require_once dirname(__DIR__) . '/includes/install_schema.php';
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
    json_response(['ok' => false, 'message' => $e->getMessage()], 422);
} catch (Throwable $e) {
    $hint = $e->getMessage();
    if (stripos($hint, 'Access denied') !== false || stripos($hint, 'Unknown database') !== false) {
        $hint = 'Database login failed. Re-upload config/database.local.php (database u708157613_sim1 / user u708157613_sim2).';
    } elseif (
        stripos($hint, 'orders') !== false
        || stripos($hint, "doesn't exist") !== false
        || stripos($hint, 'Base table') !== false
    ) {
        $hint = 'Tables missing. Open /install-tables.php once, then try again.';
    }
    json_response([
        'ok'      => false,
        'message' => $hint,
        'error'   => $e->getMessage(),
    ], 500);
}
