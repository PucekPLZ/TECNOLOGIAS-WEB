<?php

/*
|--------------------------------------------------------------------------
| Email & SMTP configuration
|--------------------------------------------------------------------------
| Use the OPTICA_MAIL_* environment variables for your local mail catcher (Mailpit / MailHog on
| 127.0.0.1:1025) or a real SMTP server (port 587 with STARTTLS or 465 SSL).
|
| When MAIL_SAVE_OUTBOX_COPY is true, every generated email (with its PDF
| attachment) is also saved as a .eml file in optica/storage/outbox/ so you
| can inspect and verify attachments even when no SMTP server is running.
|--------------------------------------------------------------------------
*/

define('MAIL_FROM_ADDRESS', (getenv('OPTICA_MAIL_FROM_ADDRESS') !== false ? getenv('OPTICA_MAIL_FROM_ADDRESS') : 'noreply@optica.test'));
const MAIL_FROM_NAME = 'Optica';

// Transport: 'smtp' | 'mail' | 'outbox'
const MAIL_TRANSPORT = 'smtp';

// SMTP settings (defaults match local Mailpit / MailHog)
define('MAIL_SMTP_HOST', (getenv('OPTICA_MAIL_SMTP_HOST') !== false ? getenv('OPTICA_MAIL_SMTP_HOST') : '127.0.0.1'));
define('MAIL_SMTP_PORT', (int) (getenv('OPTICA_MAIL_SMTP_PORT') !== false ? getenv('OPTICA_MAIL_SMTP_PORT') : 1025));
define('MAIL_SMTP_ENCRYPTION', (getenv('OPTICA_MAIL_SMTP_ENCRYPTION') !== false ? getenv('OPTICA_MAIL_SMTP_ENCRYPTION') : 'none')); // 'none' | 'tls' | 'ssl'
define('MAIL_SMTP_USERNAME', (getenv('OPTICA_MAIL_SMTP_USERNAME') !== false ? getenv('OPTICA_MAIL_SMTP_USERNAME') : ''));
define('MAIL_SMTP_PASSWORD', (getenv('OPTICA_MAIL_SMTP_PASSWORD') !== false ? getenv('OPTICA_MAIL_SMTP_PASSWORD') : ''));
const MAIL_SMTP_TIMEOUT = 5;

// Keep local development copies by default only for the local mail catcher.
define('MAIL_SAVE_OUTBOX_COPY', MAIL_SMTP_HOST === '127.0.0.1' && MAIL_SMTP_PORT === 1025);
define('MAIL_FALLBACK_TO_OUTBOX', MAIL_SAVE_OUTBOX_COPY);
