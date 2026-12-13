-- Migration 003: Person 3 features (guest appointment booking & customer preferences).
-- Run after 002. Safe to run again (MariaDB / XAMPP).
USE `optica`;

-- Allow guest visitors (non-logged-in) to book appointments with contact details,
-- while still linking logged-in customers via customer_id.
ALTER TABLE `appointments`
  MODIFY COLUMN `customer_id` char(36) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `contact_name` varchar(120) DEFAULT NULL AFTER `customer_id`,
  ADD COLUMN IF NOT EXISTS `contact_email` varchar(254) DEFAULT NULL AFTER `contact_name`,
  ADD COLUMN IF NOT EXISTS `contact_phone` varchar(30) DEFAULT NULL AFTER `contact_email`,
  ADD COLUMN IF NOT EXISTS `booking_reference` varchar(20) DEFAULT NULL AFTER `id`;

ALTER TABLE `appointments`
  ADD UNIQUE KEY IF NOT EXISTS `uq_appointments_booking_ref` (`booking_reference`),
  ADD KEY IF NOT EXISTS `idx_appointments_email` (`contact_email`);

-- Customer preferences in customer_profiles
ALTER TABLE `customer_profiles`
  ADD COLUMN IF NOT EXISTS `preferred_store_id` bigint(20) DEFAULT NULL AFTER `marketing_opt_in`,
  ADD COLUMN IF NOT EXISTS `preferred_contact` varchar(20) NOT NULL DEFAULT 'email' AFTER `preferred_store_id`,
  ADD COLUMN IF NOT EXISTS `appointment_reminders` tinyint(1) NOT NULL DEFAULT 1 AFTER `preferred_contact`;
