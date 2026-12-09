CREATE DATABASE IF NOT EXISTS `optica`
DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `optica`;

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";

CREATE TABLE `addresses` (
  `id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `label` varchar(50) DEFAULT 'Principal',
  `recipient_name` varchar(160) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `street` varchar(180) NOT NULL,
  `street_extra` varchar(180) DEFAULT NULL,
  `city` varchar(100) NOT NULL,
  `region` varchar(100) DEFAULT NULL,
  `postal_code` varchar(20) NOT NULL,
  `country_code` char(2) NOT NULL DEFAULT 'ES',
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `appointments` (
  `id` char(36) NOT NULL,
  `customer_id` char(36) NOT NULL,
  `store_id` bigint(20) NOT NULL,
  `assigned_to` char(36) DEFAULT NULL,
  `appointment_type` varchar(50) NOT NULL DEFAULT 'eye_exam',
  `status` enum('requested','confirmed','completed','cancelled','no_show') NOT NULL DEFAULT 'requested',
  `starts_at` datetime(6) NOT NULL,
  `ends_at` datetime(6) NOT NULL,
  `reason` text DEFAULT NULL,
  `internal_notes` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ;



CREATE TABLE `brands` (
  `id` bigint(20) NOT NULL,
  `name` varchar(100) NOT NULL,
  `slug` varchar(120) NOT NULL,
  `website` text DEFAULT NULL,
  `description` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `carts` (
  `id` char(36) NOT NULL,
  `user_id` char(36) DEFAULT NULL,
  `session_token` varchar(120) DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'EUR',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ;

DELIMITER $$
CREATE TRIGGER `trg_carts_updated` BEFORE UPDATE ON `carts` FOR EACH ROW BEGIN
  SET NEW.updated_at = CURRENT_TIMESTAMP(6);
END
$$
DELIMITER ;



CREATE TABLE `cart_items` (
  `id` char(36) NOT NULL,
  `cart_id` char(36) NOT NULL,
  `variant_id` char(36) NOT NULL,
  `quantity` int(11) NOT NULL CHECK (`quantity` > 0),
  `prescription_id` char(36) DEFAULT NULL,
  `added_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `categories` (
  `id` bigint(20) NOT NULL,
  `parent_id` bigint(20) DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `slug` varchar(120) NOT NULL,
  `description` text DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `coupons` (
  `id` char(36) NOT NULL,
  `promotion_id` char(36) NOT NULL,
  `code` varchar(40) NOT NULL,
  `usage_limit` int(11) DEFAULT NULL CHECK (`usage_limit` is null or `usage_limit` > 0),
  `usage_count` int(11) NOT NULL DEFAULT 0 CHECK (`usage_count` >= 0),
  `min_order_amount` decimal(10,2) NOT NULL DEFAULT 0.00 CHECK (`min_order_amount` >= 0),
  `active` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `customer_profiles` (
  `user_id` char(36) NOT NULL,
  `birth_date` date DEFAULT NULL,
  `marketing_opt_in` tinyint(1) NOT NULL DEFAULT 0,
  `notes` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER `trg_customer_profiles_updated` BEFORE UPDATE ON `customer_profiles` FOR EACH ROW BEGIN
  SET NEW.updated_at = CURRENT_TIMESTAMP(6);
END
$$
DELIMITER ;



CREATE TABLE `employee_profiles` (
  `user_id` char(36) NOT NULL,
  `employee_code` varchar(30) NOT NULL,
  `job_title` varchar(100) DEFAULT NULL,
  `hired_at` date DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `eye_exams` (
  `id` char(36) NOT NULL,
  `appointment_id` char(36) DEFAULT NULL,
  `customer_id` char(36) NOT NULL,
  `optician_id` char(36) DEFAULT NULL,
  `prescription_id` char(36) DEFAULT NULL,
  `exam_date` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `notes` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `inventory` (
  `id` bigint(20) NOT NULL,
  `store_id` bigint(20) NOT NULL,
  `variant_id` char(36) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 0 CHECK (`quantity` >= 0),
  `reserved_quantity` int(11) NOT NULL DEFAULT 0 CHECK (`reserved_quantity` >= 0),
  `reorder_level` int(11) NOT NULL DEFAULT 0 CHECK (`reorder_level` >= 0)
) ;



CREATE TABLE `inventory_movements` (
  `id` bigint(20) NOT NULL,
  `inventory_id` bigint(20) NOT NULL,
  `movement_type` enum('purchase','sale','return','adjustment','reservation','reservation_release') NOT NULL,
  `quantity_change` int(11) NOT NULL CHECK (`quantity_change` <> 0),
  `reference_type` varchar(40) DEFAULT NULL,
  `reference_id` char(36) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` char(36) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `orders` (
  `id` char(36) NOT NULL,
  `order_number` bigint(20) NOT NULL,
  `customer_id` char(36) DEFAULT NULL,
  `billing_address_id` char(36) DEFAULT NULL,
  `shipping_address_id` char(36) DEFAULT NULL,
  `status` enum('pending','confirmed','processing','ready','shipped','delivered','cancelled','refunded') NOT NULL DEFAULT 'pending',
  `currency` char(3) NOT NULL DEFAULT 'EUR',
  `subtotal` decimal(10,2) NOT NULL DEFAULT 0.00 CHECK (`subtotal` >= 0),
  `discount_total` decimal(10,2) NOT NULL DEFAULT 0.00 CHECK (`discount_total` >= 0),
  `shipping_total` decimal(10,2) NOT NULL DEFAULT 0.00 CHECK (`shipping_total` >= 0),
  `tax_total` decimal(10,2) NOT NULL DEFAULT 0.00 CHECK (`tax_total` >= 0),
  `grand_total` decimal(10,2) NOT NULL DEFAULT 0.00 CHECK (`grand_total` >= 0),
  `coupon_id` char(36) DEFAULT NULL,
  `customer_email` varchar(254) NOT NULL,
  `customer_note` text DEFAULT NULL,
  `placed_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER `trg_order_status_history` AFTER UPDATE ON `orders` FOR EACH ROW BEGIN
  IF NOT (NEW.status <=> OLD.status) THEN
    INSERT INTO order_status_history(order_id, old_status, new_status)
    VALUES (NEW.id, OLD.status, NEW.status);
  END IF;
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `trg_orders_updated` BEFORE UPDATE ON `orders` FOR EACH ROW BEGIN
  SET NEW.updated_at = CURRENT_TIMESTAMP(6);
END
$$
DELIMITER ;



CREATE TABLE `order_items` (
  `id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `variant_id` char(36) DEFAULT NULL,
  `product_name` varchar(180) NOT NULL,
  `sku` varchar(80) DEFAULT NULL,
  `variant_description` varchar(180) DEFAULT NULL,
  `quantity` int(11) NOT NULL CHECK (`quantity` > 0),
  `unit_price` decimal(10,2) NOT NULL CHECK (`unit_price` >= 0),
  `discount_total` decimal(10,2) NOT NULL DEFAULT 0.00 CHECK (`discount_total` >= 0),
  `line_total` decimal(10,2) NOT NULL CHECK (`line_total` >= 0),
  `prescription_id` char(36) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `order_status_history` (
  `id` bigint(20) NOT NULL,
  `order_id` char(36) NOT NULL,
  `old_status` enum('pending','confirmed','processing','ready','shipped','delivered','cancelled','refunded') DEFAULT NULL,
  `new_status` enum('pending','confirmed','processing','ready','shipped','delivered','cancelled','refunded') NOT NULL,
  `changed_by` char(36) DEFAULT NULL,
  `note` text DEFAULT NULL,
  `changed_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `payments` (
  `id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `provider` varchar(60) NOT NULL,
  `provider_reference` varchar(180) DEFAULT NULL,
  `method` varchar(40) DEFAULT NULL,
  `status` enum('pending','authorized','paid','failed','partially_refunded','refunded') NOT NULL DEFAULT 'pending',
  `amount` decimal(10,2) NOT NULL CHECK (`amount` >= 0),
  `currency` char(3) NOT NULL DEFAULT 'EUR',
  `paid_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `prescriptions` (
  `id` char(36) NOT NULL,
  `customer_id` char(36) NOT NULL,
  `created_by` char(36) DEFAULT NULL,
  `issued_at` date NOT NULL,
  `expires_at` date DEFAULT NULL,
  `prescriber_name` varchar(160) DEFAULT NULL,
  `clinic_name` varchar(160) DEFAULT NULL,
  `pd_distance_mm` decimal(5,2) DEFAULT NULL CHECK (`pd_distance_mm` is null or `pd_distance_mm` between 40 and 80),
  `notes` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ;



CREATE TABLE `prescription_eyes` (
  `id` bigint(20) NOT NULL,
  `prescription_id` char(36) NOT NULL,
  `eye` char(2) NOT NULL CHECK (`eye` in ('OD','OI')),
  `sphere` decimal(5,2) DEFAULT NULL,
  `cylinder` decimal(5,2) DEFAULT NULL,
  `axis` smallint(6) DEFAULT NULL CHECK (`axis` between 0 and 180),
  `addition` decimal(5,2) DEFAULT NULL,
  `prism` decimal(5,2) DEFAULT NULL,
  `base_direction` varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `products` (
  `id` char(36) NOT NULL,
  `category_id` bigint(20) NOT NULL,
  `brand_id` bigint(20) DEFAULT NULL,
  `name` varchar(180) NOT NULL,
  `slug` varchar(200) NOT NULL,
  `short_description` varchar(300) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `product_type` varchar(40) NOT NULL CHECK (`product_type` in ('eyeglasses','sunglasses','contact_lenses','lenses','accessory','other')),
  `status` enum('draft','active','inactive','discontinued') NOT NULL DEFAULT 'draft',
  `requires_prescription` tinyint(1) NOT NULL DEFAULT 0,
  `featured` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER `trg_products_updated` BEFORE UPDATE ON `products` FOR EACH ROW BEGIN
  SET NEW.updated_at = CURRENT_TIMESTAMP(6);
END
$$
DELIMITER ;



CREATE TABLE `product_images` (
  `id` char(36) NOT NULL,
  `product_id` char(36) NOT NULL,
  `variant_id` char(36) DEFAULT NULL,
  `image_url` text NOT NULL,
  `alt_text` varchar(180) DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_primary` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `product_variants` (
  `id` char(36) NOT NULL,
  `product_id` char(36) NOT NULL,
  `sku` varchar(80) NOT NULL,
  `barcode` varchar(80) DEFAULT NULL,
  `variant_name` varchar(120) DEFAULT NULL,
  `color` varchar(60) DEFAULT NULL,
  `size` varchar(60) DEFAULT NULL,
  `material` varchar(80) DEFAULT NULL,
  `frame_shape` varchar(80) DEFAULT NULL,
  `lens_type` varchar(80) DEFAULT NULL,
  `sphere` decimal(5,2) DEFAULT NULL,
  `cylinder` decimal(5,2) DEFAULT NULL,
  `axis` smallint(6) DEFAULT NULL CHECK (`axis` between 0 and 180),
  `add_power` decimal(5,2) DEFAULT NULL,
  `price` decimal(10,2) NOT NULL CHECK (`price` >= 0),
  `compare_at_price` decimal(10,2) DEFAULT NULL CHECK (`compare_at_price` is null or `compare_at_price` >= `price`),
  `cost_price` decimal(10,2) DEFAULT NULL CHECK (`cost_price` is null or `cost_price` >= 0),
  `weight_grams` int(11) DEFAULT NULL CHECK (`weight_grams` is null or `weight_grams` >= 0),
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER `trg_variants_updated` BEFORE UPDATE ON `product_variants` FOR EACH ROW BEGIN
  SET NEW.updated_at = CURRENT_TIMESTAMP(6);
END
$$
DELIMITER ;



CREATE TABLE `promotions` (
  `id` char(36) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` text DEFAULT NULL,
  `discount_type` varchar(10) NOT NULL CHECK (`discount_type` in ('percent','fixed')),
  `discount_value` decimal(10,2) NOT NULL CHECK (`discount_value` > 0),
  `starts_at` datetime(6) NOT NULL,
  `ends_at` datetime(6) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1
) ;



CREATE TABLE `purchase_orders` (
  `id` char(36) NOT NULL,
  `supplier_id` bigint(20) NOT NULL,
  `store_id` bigint(20) NOT NULL,
  `status` enum('draft','ordered','partially_received','received','cancelled') NOT NULL DEFAULT 'draft',
  `ordered_at` datetime(6) DEFAULT NULL,
  `expected_at` date DEFAULT NULL,
  `received_at` datetime(6) DEFAULT NULL,
  `total` decimal(10,2) NOT NULL DEFAULT 0.00 CHECK (`total` >= 0),
  `notes` text DEFAULT NULL,
  `created_by` char(36) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `purchase_order_items` (
  `id` bigint(20) NOT NULL,
  `purchase_order_id` char(36) NOT NULL,
  `variant_id` char(36) NOT NULL,
  `quantity_ordered` int(11) NOT NULL CHECK (`quantity_ordered` > 0),
  `quantity_received` int(11) NOT NULL DEFAULT 0 CHECK (`quantity_received` >= 0),
  `unit_cost` decimal(10,2) NOT NULL CHECK (`unit_cost` >= 0)
) ;



CREATE TABLE `reviews` (
  `id` char(36) NOT NULL,
  `product_id` char(36) NOT NULL,
  `customer_id` char(36) NOT NULL,
  `order_item_id` char(36) DEFAULT NULL,
  `rating` smallint(6) NOT NULL CHECK (`rating` between 1 and 5),
  `title` varchar(120) DEFAULT NULL,
  `body` text DEFAULT NULL,
  `approved` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `roles` (
  `id` bigint(20) NOT NULL,
  `code` varchar(40) NOT NULL,
  `name` varchar(80) NOT NULL,
  `description` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


INSERT INTO `roles` (`id`, `code`, `name`, `description`) VALUES
(1, 'customer', 'Customer', 'Registered customer of the optical shop'),
(2, 'admin', 'Administrator', 'Full access to administration'),
(3, 'optician', 'Optician', 'Management of prescriptions and appointments'),
(4, 'staff', 'Staff', 'Operational management of the store and orders');



CREATE TABLE `shipments` (
  `id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `carrier` varchar(80) DEFAULT NULL,
  `tracking_number` varchar(120) DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'pending',
  `shipped_at` datetime(6) DEFAULT NULL,
  `delivered_at` datetime(6) DEFAULT NULL,
  `shipping_cost` decimal(10,2) NOT NULL DEFAULT 0.00 CHECK (`shipping_cost` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `stores` (
  `id` bigint(20) NOT NULL,
  `name` varchar(120) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `email` varchar(254) DEFAULT NULL,
  `street` varchar(180) NOT NULL,
  `city` varchar(100) NOT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `country_code` char(2) NOT NULL DEFAULT 'ES',
  `active` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `suppliers` (
  `id` bigint(20) NOT NULL,
  `name` varchar(160) NOT NULL,
  `tax_id` varchar(40) DEFAULT NULL,
  `email` varchar(254) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `contact_name` varchar(120) DEFAULT NULL,
  `street` varchar(180) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `country_code` char(2) DEFAULT 'ES',
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `users` (
  `id` char(36) NOT NULL,
  `role_id` bigint(20) NOT NULL,
  `email` varchar(254) NOT NULL,
  `password_hash` text NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `status` enum('active','pending','blocked','deleted') NOT NULL DEFAULT 'pending',
  `email_verified_at` datetime(6) DEFAULT NULL,
  `last_login_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER `trg_users_updated` BEFORE UPDATE ON `users` FOR EACH ROW BEGIN
  SET NEW.updated_at = CURRENT_TIMESTAMP(6);
END
$$
DELIMITER ;


CREATE TABLE `v_available_stock` (
`store_id` bigint(20)
,`store_name` varchar(120)
,`variant_id` char(36)
,`sku` varchar(80)
,`quantity` int(11)
,`reserved_quantity` int(11)
,`available_quantity` bigint(12)
,`reorder_level` int(11)
);


CREATE TABLE `v_product_catalog` (
`id` char(36)
,`name` varchar(180)
,`slug` varchar(200)
,`product_type` varchar(40)
,`short_description` varchar(300)
,`category_name` varchar(100)
,`brand_name` varchar(100)
,`min_price` decimal(10,2)
,`max_price` decimal(10,2)
,`active_variants` bigint(21)
);


DROP TABLE IF EXISTS `v_available_stock`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_available_stock`  AS SELECT `i`.`store_id` AS `store_id`, `s`.`name` AS `store_name`, `i`.`variant_id` AS `variant_id`, `v`.`sku` AS `sku`, `i`.`quantity` AS `quantity`, `i`.`reserved_quantity` AS `reserved_quantity`, `i`.`quantity`- `i`.`reserved_quantity` AS `available_quantity`, `i`.`reorder_level` AS `reorder_level` FROM ((`inventory` `i` join `stores` `s` on(`s`.`id` = `i`.`store_id`)) join `product_variants` `v` on(`v`.`id` = `i`.`variant_id`)) ;


DROP TABLE IF EXISTS `v_product_catalog`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_product_catalog`  AS SELECT `p`.`id` AS `id`, `p`.`name` AS `name`, `p`.`slug` AS `slug`, `p`.`product_type` AS `product_type`, `p`.`short_description` AS `short_description`, `c`.`name` AS `category_name`, `b`.`name` AS `brand_name`, min(`v`.`price`) AS `min_price`, max(`v`.`price`) AS `max_price`, count(`v`.`id`) AS `active_variants` FROM (((`products` `p` join `categories` `c` on(`c`.`id` = `p`.`category_id`)) left join `brands` `b` on(`b`.`id` = `p`.`brand_id`)) left join `product_variants` `v` on(`v`.`product_id` = `p`.`id` and `v`.`active` = 1)) WHERE `p`.`status` = 'active' GROUP BY `p`.`id`, `p`.`name`, `p`.`slug`, `p`.`product_type`, `p`.`short_description`, `c`.`name`, `b`.`name` ;


ALTER TABLE `addresses`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_addresses_user` (`user_id`);

ALTER TABLE `appointments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_appointments_store_time` (`store_id`,`starts_at`),
  ADD KEY `idx_appointments_customer` (`customer_id`);

ALTER TABLE `brands`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `name` (`name`),
  ADD UNIQUE KEY `slug` (`slug`);

ALTER TABLE `carts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `session_token` (`session_token`);

ALTER TABLE `cart_items`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `cart_id` (`cart_id`,`variant_id`);

ALTER TABLE `categories`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `slug` (`slug`);

ALTER TABLE `coupons`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `code` (`code`);

ALTER TABLE `customer_profiles`
  ADD PRIMARY KEY (`user_id`);

ALTER TABLE `employee_profiles`
  ADD PRIMARY KEY (`user_id`),
  ADD UNIQUE KEY `employee_code` (`employee_code`);

ALTER TABLE `eye_exams`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `appointment_id` (`appointment_id`),
  ADD UNIQUE KEY `prescription_id` (`prescription_id`);

ALTER TABLE `inventory`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `store_id` (`store_id`,`variant_id`);

ALTER TABLE `inventory_movements`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_inventory_movements_inventory` (`inventory_id`,`created_at`);

ALTER TABLE `orders`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `order_number` (`order_number`),
  ADD KEY `idx_orders_customer` (`customer_id`),
  ADD KEY `idx_orders_status` (`status`),
  ADD KEY `idx_orders_placed_at` (`placed_at`);

ALTER TABLE `order_items`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_order_items_order` (`order_id`);

ALTER TABLE `order_status_history`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `payments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `provider` (`provider`,`provider_reference`);

ALTER TABLE `prescriptions`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `prescription_eyes`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `prescription_id` (`prescription_id`,`eye`);

ALTER TABLE `products`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `slug` (`slug`),
  ADD KEY `idx_products_category` (`category_id`),
  ADD KEY `idx_products_brand` (`brand_id`),
  ADD KEY `idx_products_status` (`status`),
  ADD KEY `idx_products_type` (`product_type`);

ALTER TABLE `product_images`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_product_images_product` (`product_id`);

ALTER TABLE `product_variants`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `sku` (`sku`),
  ADD UNIQUE KEY `barcode` (`barcode`),
  ADD KEY `idx_variants_product` (`product_id`),
  ADD KEY `idx_variants_active` (`active`);

ALTER TABLE `promotions`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `purchase_orders`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `purchase_order_items`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `reviews`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `product_id` (`product_id`,`customer_id`),
  ADD UNIQUE KEY `order_item_id` (`order_item_id`),
  ADD KEY `idx_reviews_product` (`product_id`,`approved`);

ALTER TABLE `roles`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `code` (`code`);

ALTER TABLE `shipments`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `stores`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `suppliers`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`),
  ADD KEY `idx_users_role` (`role_id`),
  ADD KEY `idx_users_status` (`status`);


ALTER TABLE `brands`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `categories`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `inventory`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `inventory_movements`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `orders`
  MODIFY `order_number` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `order_status_history`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `prescription_eyes`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `purchase_order_items`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `roles`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

ALTER TABLE `stores`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

ALTER TABLE `suppliers`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;
COMMIT;