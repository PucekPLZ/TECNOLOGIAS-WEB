-- Migration 001: delivery information on orders (needed by the checkout).
-- Run once after optica.sql. Safe to run again (MariaDB / XAMPP).
USE `optica`;

ALTER TABLE `orders`
  ADD COLUMN IF NOT EXISTS `delivery_method` varchar(20) NOT NULL DEFAULT 'standard' AFTER `status`,
  ADD COLUMN IF NOT EXISTS `pickup_store_id` bigint(20) DEFAULT NULL AFTER `delivery_method`;
