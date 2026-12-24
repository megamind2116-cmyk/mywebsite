-- UK SIM Deal – import in phpMyAdmin (database: u708157613_sim1)
-- Hostinger: hPanel → Databases → phpMyAdmin → select DB → Import → choose this file

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Customer orders from contract / payment pages
CREATE TABLE IF NOT EXISTS `orders` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_ref` VARCHAR(32) NOT NULL,
  `application_ref` VARCHAR(32) DEFAULT NULL,
  `confirmation_ref` VARCHAR(32) DEFAULT NULL,
  `plan_type` VARCHAR(80) NOT NULL COMMENT 'e.g. phone-sim, sim-current, payg, new-sim',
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Contact / callback requests
CREATE TABLE IF NOT EXISTS `contact_messages` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payment details saved from payment pages (masked card + last 4 only)
CREATE TABLE IF NOT EXISTS `payment_details` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Newsletter / marketing sign-ups (optional)
CREATE TABLE IF NOT EXISTS `newsletter_subscribers` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(180) NOT NULL,
  `subscribed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_newsletter_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- If you already imported an older schema, run these once in phpMyAdmin:
-- ALTER TABLE orders ADD COLUMN application_ref VARCHAR(32) DEFAULT NULL AFTER order_ref;
-- ALTER TABLE orders ADD COLUMN confirmation_ref VARCHAR(32) DEFAULT NULL AFTER application_ref;
-- ALTER TABLE orders ADD KEY idx_orders_application_ref (application_ref);
-- ALTER TABLE orders ADD KEY idx_orders_confirmation_ref (confirmation_ref);
-- Then import/create the payment_details table above.