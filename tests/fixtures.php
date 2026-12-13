<?php
// Only the disposable CI database. Never seed a privileged login on the website.
if (PHP_SAPI !== 'cli' || getenv('GITHUB_ACTIONS') !== 'true' || getenv('OPTICA_DB_PASSWORD') !== 'isolated-demo') exit(1);
require __DIR__.'/../optica/php/database.php';
$pass=bin2hex(random_bytes(24));
$pdo->prepare("INSERT INTO users (id,role_id,email,password_hash,first_name,last_name,status)
 VALUES (UUID(),2,'admin@example.test',?,'Demo','Manager','active')")->execute([password_hash($pass,PASSWORD_DEFAULT)]);
$variant=$pdo->query("SELECT v.id FROM product_variants v JOIN products p ON p.id=v.product_id JOIN inventory i ON i.variant_id=v.id
 WHERE v.active=1 AND p.status='active' AND p.requires_prescription=0 AND i.quantity>i.reserved_quantity LIMIT 1")->fetchColumn();
if (!$variant) throw new Exception('Missing stock fixture');
$rx=$pdo->query("SELECT v.id FROM product_variants v JOIN products p ON p.id=v.product_id JOIN inventory i ON i.variant_id=v.id
 WHERE v.active=1 AND p.status='active' AND p.requires_prescription=1 AND i.quantity>i.reserved_quantity LIMIT 1")->fetchColumn();
if (!$rx) throw new Exception('Missing stock fixture');
file_put_contents(getenv('GITHUB_ENV'),"DEMO_PASS=$pass\nRX_VARIANT=$rx\nVARIANT=$variant\n",FILE_APPEND);
