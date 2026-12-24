<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

/**
 * Creates / updates UKSIMDEAL tables.
 * Aligned with database/schema.sql (safe columns only — no full PAN / CVV writes).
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

    // Masked card fields only — app never stores full card number or CVV.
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
