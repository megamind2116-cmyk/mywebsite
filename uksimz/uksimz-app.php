<?php
declare(strict_types=1);

/**
 * Self-contained UKSIMDEAL backend for Hostinger (no folders required).
 * Place this file in public_html next to database.local.php.
 */

function uksimz_find_config(): string
{
    $candidates = [
        __DIR__ . '/database.local.php',
        __DIR__ . '/config/database.local.php',
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) {
            return $path;
        }
    }
    throw new RuntimeException('Missing database.local.php in public_html. Upload database.local.php next to submit-payment.php.');
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!function_exists('read_json_body')) {
    function read_json_body(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            return [];
        }

        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
}

function str_val(array $data, string $key, int $maxLen = 500): string
{
    if (!isset($data[$key])) {
        return '';
    }

    $value = trim((string) $data[$key]);
    if ($value === '') {
        return '';
    }

    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $maxLen);
    }

    return substr($value, 0, $maxLen);
}

function mask_card_number(string $number): string
{
    $digits = preg_replace('/\D/', '', $number) ?? '';
    if (strlen($digits) < 4) {
        return '';
    }

    return '**** **** **** ' . substr($digits, -4);
}

/**
 * Remove full card numbers / CVV before anything is written to MySQL.
 *
 * @param array<string, mixed> $data
 * @return array<string, mixed>
 */
function strip_sensitive_payment_fields(array $data): array
{
    $blocked = ['card_number', 'cvv', 'cvc', 'security_code', 'card_cvv', 'card_cvc'];
    foreach ($blocked as $key) {
        unset($data[$key]);
    }

    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $data[$key] = strip_sensitive_payment_fields($value);
        }
    }

    return $data;
}

function card_last_four(string $number): string
{
    $digits = preg_replace('/\D/', '', $number) ?? '';
    return strlen($digits) >= 4 ? substr($digits, -4) : '';
}

function plan_label(string $planType): string
{
    $labels = [
        'phone-sim'   => 'Phone & SIM Contract',
        'sim-current' => 'Only SIM Current Contract',
        'payg'        => 'Pay As You Go to Contract',
        'new-sim'     => 'New SIM Contract',
    ];

    return $labels[$planType] ?? $planType;
}

function status_badge_class(string $status): string
{
    return match ($status) {
        'completed'  => 'badge--green',
        'processing' => 'badge--blue',
        'paid'       => 'badge--blue',
        'cancelled'  => 'badge--red',
        default      => 'badge--amber',
    };
}

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function format_uk_datetime(?string $datetime): string
{
    if ($datetime === null || $datetime === '') {
        return 'â€”';
    }

    $ts = strtotime($datetime);
    if ($ts === false) {
        return h($datetime);
    }

    return date('d M Y, H:i', $ts);
}


function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $config = require uksimz_find_config();
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $config['host'],
        $config['database'],
        $config['charset'] ?? 'utf8mb4'
    );
    $pdo = new PDO($dsn, $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    return $pdo;
}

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
 * Relax legacy NOT NULL sensitive columns so masked payment rows can save.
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
        // Continue with safe placeholders if ALTER is blocked.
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

        $stmt = $pdo->prepare('UPDATE payment_details SET ' . implode(', ', $sets) . ' WHERE order_id = :order_id');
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

    $stmt = $pdo->prepare(
        'INSERT INTO payment_details (' . implode(', ', $insertCols) . ') VALUES (' . implode(', ', $placeholders) . ')'
    );

    try {
        $stmt->execute($params);
    } catch (Throwable $e) {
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
            ':customer_phone'  => $phone !== '' ? $phone : 'â€”',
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
        ':customer_phone'   => $phone !== '' ? $phone : 'â€”',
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

        // Resolve plan_type in PHP â€” avoids MySQL collation clash on NULLIF().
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
        ':customer_email'   => '-',
        ':customer_phone'   => '-',
        ':status'           => 'processing',
        ':payment_status'   => 'paid',
        ':form_data'        => json_encode(['payment' => $paymentData], JSON_UNESCAPED_UNICODE),
    ]);

    $orderId = (int) $pdo->lastInsertId();
    try {
        save_payment_details($orderId, $payload, $paymentData);
    } catch (Throwable $e) {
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

/**
 * Creates / updates UKSIMDEAL tables.
 * Aligned with database/schema.sql (safe columns only â€” no full PAN / CVV writes).
 */
function install_uksimz_schema(): void
{
    $pdo = db();

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `orders` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `order_ref` VARCHAR(32) NOT NULL,
          `application_ref` VARCHAR(32) DEFAULT NULL,
          `confirmation_ref` VARCHAR(32) DEFAULT NULL,
          `plan_type` VARCHAR(80) NOT NULL,
          `customer_name` VARCHAR(120) NOT NULL,
          `customer_email` VARCHAR(180) NOT NULL,
          `customer_phone` VARCHAR(32) NOT NULL,
          `postcode` VARCHAR(16) DEFAULT NULL,
          `monthly_price` DECIMAL(8,2) DEFAULT NULL,
          `status` ENUM('pending','processing','completed','cancelled') NOT NULL DEFAULT 'pending',
          `payment_status` ENUM('unpaid','paid','refunded') NOT NULL DEFAULT 'unpaid',
          `form_data` JSON DEFAULT NULL,
          `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uk_orders_ref` (`order_ref`),
          KEY `idx_orders_application_ref` (`application_ref`),
          KEY `idx_orders_confirmation_ref` (`confirmation_ref`),
          KEY `idx_orders_email` (`customer_email`),
          KEY `idx_orders_status` (`status`),
          KEY `idx_orders_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Masked card fields only â€” app never stores full card number or CVV.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `payment_details` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `order_id` INT UNSIGNED NOT NULL,
          `order_ref` VARCHAR(32) NOT NULL,
          `application_ref` VARCHAR(32) DEFAULT NULL,
          `confirmation_ref` VARCHAR(32) NOT NULL,
          `plan_type` VARCHAR(80) DEFAULT NULL,
          `cardholder_name` VARCHAR(120) NOT NULL,
          `card_last_four` CHAR(4) NOT NULL,
          `card_masked` VARCHAR(32) NOT NULL,
          `expiry_date` VARCHAR(10) NOT NULL,
          `payment_agreed` TINYINT(1) NOT NULL DEFAULT 0,
          `payment_status` ENUM('unpaid','paid','refunded') NOT NULL DEFAULT 'paid',
          `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uk_payment_order_id` (`order_id`),
          KEY `idx_payment_order_ref` (`order_ref`),
          KEY `idx_payment_confirmation_ref` (`confirmation_ref`),
          KEY `idx_payment_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `contact_messages` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `name` VARCHAR(120) NOT NULL,
          `email` VARCHAR(180) NOT NULL,
          `phone` VARCHAR(32) DEFAULT NULL,
          `subject` VARCHAR(200) DEFAULT NULL,
          `message` TEXT NOT NULL,
          `is_read` TINYINT(1) NOT NULL DEFAULT 0,
          `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_contact_created` (`created_at`),
          KEY `idx_contact_read` (`is_read`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `newsletter_subscribers` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `email` VARCHAR(180) NOT NULL,
          `subscribed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uk_newsletter_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    try {
        $columns = $pdo->query('SHOW COLUMNS FROM orders')->fetchAll(PDO::FETCH_COLUMN);
        $alters = [
            'application_ref'  => 'ALTER TABLE orders ADD COLUMN application_ref VARCHAR(32) DEFAULT NULL',
            'confirmation_ref' => 'ALTER TABLE orders ADD COLUMN confirmation_ref VARCHAR(32) DEFAULT NULL',
            'form_data'        => 'ALTER TABLE orders ADD COLUMN form_data JSON DEFAULT NULL',
            'payment_status'   => "ALTER TABLE orders ADD COLUMN payment_status ENUM('unpaid','paid','refunded') NOT NULL DEFAULT 'unpaid'",
            'status'           => "ALTER TABLE orders ADD COLUMN status ENUM('pending','processing','completed','cancelled') NOT NULL DEFAULT 'pending'",
        ];
        foreach ($alters as $col => $sql) {
            if (!in_array($col, $columns, true)) {
                $pdo->exec($sql);
            }
        }
    } catch (Throwable $e) {
        // ignore alter failures on older MySQL variants
    }

    foreach (['orders', 'payment_details', 'contact_messages', 'newsletter_subscribers'] as $table) {
        try {
            $pdo->exec(
                "ALTER TABLE `{$table}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            // table may not exist yet
        }
    }
}
