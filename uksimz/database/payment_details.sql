-- Run this in phpMyAdmin on database: u708157613_sim1
-- Creates payment_details without a foreign key (safer on Hostinger).
-- App stores masked card + last 4 only (no full PAN / CVV).

SET NAMES utf8mb4;
SET time_zone = '+00:00';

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
