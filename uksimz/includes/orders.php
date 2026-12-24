<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/payments.php';

function create_order_from_contract(array $payload): array
{
    $pdo = db();

    $planType = str_val($payload, 'plan_type', 80);
    $applicationRef = str_val($payload, 'application_ref', 32);
    $fullName = str_val($payload, 'full_name', 120);
    $email = str_val($payload, 'email', 180);
    $phone = str_val($payload, 'current_mobile_number', 32);
    if ($phone === '') {
        $phone = str_val($payload, 'previous_or_current_mobile_number', 32);
    }
    $postcode = str_val($payload, 'postcode', 16);

    if ($planType === '' || $applicationRef === '' || $fullName === '' || $email === '') {
        throw new InvalidArgumentException('Missing required contract fields.');
    }

    $monthlyPrice = null;
    $billAmount = str_val($payload, 'usual_monthly_bill_amount', 20);
    if ($billAmount !== '' && is_numeric(str_replace(',', '', $billAmount))) {
        $monthlyPrice = (float) str_replace(',', '', $billAmount);
    }

    $formData = strip_sensitive_payment_fields($payload);
    unset($formData['plan_type'], $formData['application_ref']);

    $existing = find_order_by_application_ref($applicationRef);
    if ($existing) {
        $stmt = $pdo->prepare(
            'UPDATE orders SET
                plan_type = :plan_type,
                customer_name = :customer_name,
                customer_email = :customer_email,
                customer_phone = :customer_phone,
                postcode = :postcode,
                monthly_price = :monthly_price,
                form_data = :form_data,
                status = :status,
                updated_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([
            ':plan_type'       => $planType,
            ':customer_name'   => $fullName,
            ':customer_email'  => $email,
            ':customer_phone'  => $phone !== '' ? $phone : '—',
            ':postcode'        => $postcode !== '' ? $postcode : null,
            ':monthly_price'   => $monthlyPrice,
            ':form_data'       => json_encode($formData, JSON_UNESCAPED_UNICODE),
            ':status'          => 'pending',
            ':id'              => $existing['id'],
        ]);

        return find_order_by_id((int) $existing['id']);
    }

    $orderRef = $applicationRef;

    $stmt = $pdo->prepare(
        'INSERT INTO orders (
            order_ref, application_ref, plan_type, customer_name, customer_email,
            customer_phone, postcode, monthly_price, status, payment_status, form_data
        ) VALUES (
            :order_ref, :application_ref, :plan_type, :customer_name, :customer_email,
            :customer_phone, :postcode, :monthly_price, :status, :payment_status, :form_data
        )'
    );
    $stmt->execute([
        ':order_ref'        => $orderRef,
        ':application_ref'  => $applicationRef,
        ':plan_type'        => $planType,
        ':customer_name'    => $fullName,
        ':customer_email'   => $email,
        ':customer_phone'   => $phone !== '' ? $phone : '—',
        ':postcode'         => $postcode !== '' ? $postcode : null,
        ':monthly_price'    => $monthlyPrice,
        ':status'           => 'pending',
        ':payment_status'   => 'unpaid',
        ':form_data'        => json_encode($formData, JSON_UNESCAPED_UNICODE),
    ]);

    return find_order_by_id((int) $pdo->lastInsertId());
}

function complete_order_payment(array $payload): array
{
    $pdo = db();

    $applicationRef = str_val($payload, 'application_ref', 32);
    $confirmationRef = str_val($payload, 'confirmation_ref', 32);
    $planType = str_val($payload, 'plan_type', 80);

    if ($confirmationRef === '') {
        throw new InvalidArgumentException('Missing confirmation reference.');
    }

    $order = $applicationRef !== '' ? find_order_by_application_ref($applicationRef) : null;

    $cardNumber = str_val($payload, 'card_number', 32);
    $paymentData = [
        'cardholder_name' => str_val($payload, 'cardholder_name', 120),
        'card_last_four'  => card_last_four($cardNumber),
        'card_masked'     => mask_card_number($cardNumber),
        'expiry_date'     => str_val($payload, 'expiry_date', 10),
        'payment_agreed'  => !empty($payload['payment_agree']),
        'submitted_at'    => str_val($payload, 'submitted_at', 40),
    ];
    // Never keep the raw PAN in memory/payload after masking.
    unset($payload['card_number'], $payload['cvv'], $payload['cvc'], $payload['security_code']);
    $cardNumber = '';

    if ($order) {
        $formData = json_decode((string) ($order['form_data'] ?? '{}'), true);
        if (!is_array($formData)) {
            $formData = [];
        }
        $formData = strip_sensitive_payment_fields($formData);
        $formData['payment'] = $paymentData;

        // Resolve plan_type in PHP — avoids MySQL collation clash on NULLIF().
        $resolvedPlanType = $planType !== ''
            ? $planType
            : (string) ($order['plan_type'] ?? 'unknown');

        $stmt = $pdo->prepare(
            'UPDATE orders SET
                order_ref = :order_ref,
                confirmation_ref = :confirmation_ref,
                plan_type = :plan_type,
                status = :status,
                payment_status = :payment_status,
                form_data = :form_data,
                updated_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([
            ':order_ref'         => $confirmationRef,
            ':confirmation_ref'  => $confirmationRef,
            ':plan_type'         => $resolvedPlanType,
            ':status'            => 'processing',
            ':payment_status'    => 'paid',
            ':form_data'         => json_encode($formData, JSON_UNESCAPED_UNICODE),
            ':id'                => $order['id'],
        ]);

        $saved = find_order_by_id((int) $order['id']);
        try {
            save_payment_details((int) $order['id'], $payload, $paymentData);
        } catch (Throwable $e) {
            require_once __DIR__ . '/install_schema.php';
            install_uksimz_schema();
            save_payment_details((int) $order['id'], $payload, $paymentData);
        }
        return $saved;
    }

    $fullName = str_val($payload, 'cardholder_name', 120);

    $stmt = $pdo->prepare(
        'INSERT INTO orders (
            order_ref, application_ref, confirmation_ref, plan_type, customer_name,
            customer_email, customer_phone, status, payment_status, form_data
        ) VALUES (
            :order_ref, :application_ref, :confirmation_ref, :plan_type, :customer_name,
            :customer_email, :customer_phone, :status, :payment_status, :form_data
        )'
    );
    $stmt->execute([
        ':order_ref'        => $confirmationRef,
        ':application_ref'  => $applicationRef !== '' ? $applicationRef : null,
        ':confirmation_ref' => $confirmationRef,
        ':plan_type'        => $planType !== '' ? $planType : 'unknown',
        ':customer_name'    => $fullName !== '' ? $fullName : 'Unknown',
        ':customer_email'   => '—',
        ':customer_phone'   => '—',
        ':status'           => 'processing',
        ':payment_status'   => 'paid',
        ':form_data'        => json_encode(['payment' => $paymentData], JSON_UNESCAPED_UNICODE),
    ]);

    $orderId = (int) $pdo->lastInsertId();
    try {
        save_payment_details($orderId, $payload, $paymentData);
    } catch (Throwable $e) {
        require_once __DIR__ . '/install_schema.php';
        install_uksimz_schema();
        save_payment_details($orderId, $payload, $paymentData);
    }

    return find_order_by_id($orderId);
}

function find_order_by_id(int $id): ?array
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function find_order_by_application_ref(string $ref): ?array
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE application_ref = :ref LIMIT 1');
    $stmt->execute([':ref' => $ref]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function list_orders(?string $status = null, int $limit = 100): array
{
    $pdo = db();
    $limit = max(1, min($limit, 500));

    if ($status !== null && $status !== '') {
        $stmt = $pdo->prepare(
            'SELECT * FROM orders WHERE status = :status ORDER BY created_at DESC LIMIT ' . $limit
        );
        $stmt->execute([':status' => $status]);
        return $stmt->fetchAll();
    }

    return $pdo->query(
        'SELECT * FROM orders ORDER BY created_at DESC LIMIT ' . $limit
    )->fetchAll();
}

function count_orders_by_status(): array
{
    $pdo = db();
    $rows = $pdo->query(
        'SELECT status, COUNT(*) AS total FROM orders GROUP BY status'
    )->fetchAll();

    $counts = [
        'pending'    => 0,
        'processing' => 0,
        'completed'  => 0,
        'cancelled'  => 0,
        'total'      => 0,
    ];

    foreach ($rows as $row) {
        $counts[$row['status']] = (int) $row['total'];
        $counts['total'] += (int) $row['total'];
    }

    return $counts;
}

function update_order_status(int $id, string $status): bool
{
    $allowed = ['pending', 'processing', 'completed', 'cancelled'];
    if (!in_array($status, $allowed, true)) {
        return false;
    }

    $pdo = db();
    $stmt = $pdo->prepare('UPDATE orders SET status = :status, updated_at = NOW() WHERE id = :id');
    return $stmt->execute([':status' => $status, ':id' => $id]);
}

function search_orders(string $query, int $limit = 100): array
{
    $pdo = db();
    $limit = max(1, min($limit, 500));
    $term = '%' . trim($query) . '%';

    $stmt = $pdo->prepare(
        'SELECT * FROM orders
         WHERE customer_name LIKE :q
            OR customer_email LIKE :q
            OR customer_phone LIKE :q
            OR order_ref LIKE :q
            OR application_ref LIKE :q
            OR confirmation_ref LIKE :q
            OR postcode LIKE :q
         ORDER BY created_at DESC
         LIMIT ' . $limit
    );
    $stmt->execute([':q' => $term]);
    return $stmt->fetchAll();
}

function delete_order(int $id): bool
{
    $pdo = db();
    $stmt = $pdo->prepare('DELETE FROM orders WHERE id = :id');
    return $stmt->execute([':id' => $id]);
}
