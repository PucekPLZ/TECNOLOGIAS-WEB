<?php

/*
|--------------------------------------------------------------------------
| Email & SMTP configuration
|--------------------------------------------------------------------------
| Update these values for your local mail catcher (Mailpit / MailHog on
| 127.0.0.1:1025) or a real SMTP server (port 587 with STARTTLS or 465 SSL).
|
| When MAIL_SAVE_OUTBOX_COPY is true, every generated email (with its PDF
| attachment) is also saved as a .eml file in optica/storage/outbox/ so you
| can inspect and verify attachments even when no SMTP server is running.
|--------------------------------------------------------------------------
*/

const MAIL_FROM_ADDRESS = 'noreply@optica.test';
const MAIL_FROM_NAME = 'Optica';

// Transport: 'smtp' | 'mail' | 'outbox'
const MAIL_TRANSPORT = 'smtp';

// SMTP settings (defaults match local Mailpit / MailHog)
const MAIL_SMTP_HOST = '127.0.0.1';
const MAIL_SMTP_PORT = 1025;
const MAIL_SMTP_ENCRYPTION = 'none'; // 'none' | 'tls' | 'ssl'
const MAIL_SMTP_USERNAME = '';
const MAIL_SMTP_PASSWORD = '';
const MAIL_SMTP_TIMEOUT = 5;

// Save a copy in optica/storage/outbox/ (and succeed via outbox if local SMTP is offline)
const MAIL_SAVE_OUTBOX_COPY = true;
const MAIL_FALLBACK_TO_OUTBOX = true;
