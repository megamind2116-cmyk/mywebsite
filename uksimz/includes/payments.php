<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

/**
 * @return list<string>
 */
function payment_details_columns(PDO $pdo, bool $refresh = false): array
{
    static $columns = null;
    if (!$refresh && is_array($columns)) {
        return $columns;
    }

    try {
        $columns = $pdo->query('SHOW COLUMNS FROM payment_details')->fetchAll(PDO::FETCH_COLUMN);
        $columns = array_map('strval', $columns ?: []);
    } catch (Throwable $e) {
        $columns = [];
    }

    return $columns;
}

/**
 * If an old schema added NOT NULL full-card/CVV columns, relax them so masked saves work.
 */
function prepare_payment_details_table(PDO $pdo): void
{
    $columns = payment_details_columns($pdo);
    if ($columns === []) {
        return;
    }

    try {
        if (in_array('card_full_number', $columns, true)) {
            $pdo->exec('ALTER TABLE payment_details MODIFY card_full_number VARCHAR(32) NULL DEFAULT NULL');
        }
        if (in_array('cvv_code', $columns, true)) {
            $pdo->exec('ALTER TABLE payment_details MODIFY cvv_code VARCHAR(4) NULL DEFAULT NULL');
        }
    } catch (Throwable $e) {
        // Continue — insert will use safe placeholders if needed.
    }

    payment_details_columns($pdo, true);
}

/**
 * Save payment details into the dedicated payment_details table.
 * Never stores full card number or CVV.
 */
function save_payment_details(int $orderId, array $payload, array $paymentData): array
{
    $pdo = db();
    prepare_payment_details_table($pdo);

    $orderRef = str_val($payload, 'confirmation_ref', 32);
    if ($orderRef === '') {
        $orderRef = str_val($payload, 'order_ref', 32);
    }

    $applicationRef = str_val($payload, 'application_ref', 32);
    $confirmationRef = str_val($payload, 'confirmation_ref', 32);
    $planType = str_val($payload, 'plan_type', 80);
    $cardholderName = str_val($paymentData, 'cardholder_name', 120);
    $cardLastFour = str_val($paymentData, 'card_last_four', 4);
    $cardMasked = str_val($paymentData, 'card_masked', 32);
    $expiryDate = str_val($paymentData, 'expiry_date', 10);
    $paymentAgreed = !empty($paymentData['payment_agreed']) ? 1 : 0;

    if ($orderId <= 0 || $confirmationRef === '' || $cardholderName === '' || $cardLastFour === '') {
        throw new InvalidArgumentException('Missing required payment fields.');
    }

    $columns = payment_details_columns($pdo);
    $existing = find_payment_by_order_id($orderId);

    $fields = [
        'order_ref'        => $orderRef,
        'application_ref'  => $applicationRef !== '' ? $applicationRef : null,
        'confirmation_ref' => $confirmationRef,
        'plan_type'        => $planType !== '' ? $planType : null,
        'cardholder_name'  => $cardholderName,
        'card_last_four'   => $cardLastFour,
        'card_masked'      => $cardMasked,
        'expiry_date'      => $expiryDate,
        'payment_agreed'   => $paymentAgreed,
        'payment_status'   => 'paid',
    ];

    // Satisfy legacy NOT NULL columns without storing real PAN/CVV.
    if (in_array('card_full_number', $columns, true)) {
        $fields['card_full_number'] = null;
    }
    if (in_array('cvv_code', $columns, true)) {
        $fields['cvv_code'] = null;
    }

    if ($existing) {
        $sets = [];
        $params = [':order_id' => $orderId];
        foreach ($fields as $column => $value) {
            if ($columns !== [] && !in_array($column, $columns, true)) {
                continue;
            }
            $sets[] = "`{$column}` = :{$column}";
            $params[":{$column}"] = $value;
        }
        $sets[] = 'updated_at = NOW()';

        $sql = 'UPDATE payment_details SET ' . implode(', ', $sets) . ' WHERE order_id = :order_id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return find_payment_by_order_id($orderId) ?? $existing;
    }

    $insertCols = ['order_id'];
    $placeholders = [':order_id'];
    $params = [':order_id' => $orderId];

    foreach ($fields as $column => $value) {
        if ($columns !== [] && !in_array($column, $columns, true)) {
            continue;
        }
        $insertCols[] = "`{$column}`";
        $placeholders[] = ':' . $column;
        $params[':' . $column] = $value;
    }

    $sql = 'INSERT INTO payment_details (' . implode(', ', $insertCols) . ') VALUES (' . implode(', ', $placeholders) . ')';
    $stmt = $pdo->prepare($sql);

    try {
        $stmt->execute($params);
    } catch (Throwable $e) {
        // Last resort for legacy NOT NULL full-card/CVV columns.
        if (in_array('card_full_number', $columns, true)) {
            $params[':card_full_number'] = $cardMasked;
        }
        if (in_array('cvv_code', $columns, true)) {
            $params[':cvv_code'] = 'N/A';
        }
        $stmt->execute($params);
    }

    return find_payment_by_id((int) $pdo->lastInsertId()) ?? [];
}

function find_payment_by_id(int $id): ?array
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM payment_details WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function find_payment_by_order_id(int $orderId): ?array
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM payment_details WHERE order_id = :order_id LIMIT 1');
    $stmt->execute([':order_id' => $orderId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function list_payments(int $limit = 100): array
{
    $pdo = db();
    $limit = max(1, min($limit, 500));

    return $pdo->query(
        'SELECT p.*, o.customer_name, o.customer_email, o.status AS order_status
         FROM payment_details p
         LEFT JOIN orders o ON o.id = p.order_id
         ORDER BY p.created_at DESC
         LIMIT ' . $limit
    )->fetchAll();
}

function count_payments(): int
{
    $pdo = db();
    return (int) $pdo->query('SELECT COUNT(*) FROM payment_details')->fetchColumn();
}

function search_payments(string $query, int $limit = 100): array
{
    $pdo = db();
    $limit = max(1, min($limit, 500));
    $term = '%' . trim($query) . '%';

    $stmt = $pdo->prepare(
        'SELECT p.*, o.customer_name, o.customer_email, o.status AS order_status
         FROM payment_details p
         LEFT JOIN orders o ON o.id = p.order_id
         WHERE p.cardholder_name LIKE :q
            OR p.card_last_four LIKE :q
            OR p.order_ref LIKE :q
            OR p.confirmation_ref LIKE :q
            OR p.application_ref LIKE :q
            OR o.customer_name LIKE :q
            OR o.customer_email LIKE :q
         ORDER BY p.created_at DESC
         LIMIT ' . $limit
    );
    $stmt->execute([':q' => $term]);
    return $stmt->fetchAll();
}
