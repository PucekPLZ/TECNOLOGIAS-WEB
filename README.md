# Optica

## Technologies
- HTML, CSS, JavaScript
- Bootstrap 5.3.8
- PHP
- MariaDB / MySQL

## How to run it

1. Start Apache and MySQL in XAMPP.
2. Copy the `optica` folder into `htdocs`.
3. Create a database called `optica` in phpMyAdmin (collation `utf8mb4_unicode_ci`).
4. Import these files **in this order** (details in `optica/database/README.md`):
   1. `optica/database/optica.sql` - schema
   2. `optica/database/migrations/001_checkout_delivery.sql`
   3. `optica/database/migrations/002_contact_messages.sql`
   4. `optica/database/migrations/003_person3_features.sql`
   5. `optica/database/seed.sql` - sample products, stock, coupons and a demo customer
5. Check the database settings in `optica/php/database.php`.
6. Open: `http://localhost/optica/`

Demo customer (from `seed.sql`, **delete it before going live**):
`customer@optica.test` / `Customer123!`
Sample coupons: `WELCOME10` (10% off, min. 30 EUR), `SAVE20` (min. 100 EUR), `SUMMER5`.

## What's included
- Registration and login
- Session handling and logout
- Role-based access (customer/admin)
- Admin dashboard
- Product listing, searching and filtering
- Adding, editing and deleting products
- Shop: home with featured products and offers, catalog (search, filters, sorting), product pages
- Brands, stores, contact and "About us" pages
- Cart (guest and customer), quantity changes and coupons
- Checkout (address, delivery or store pickup), order confirmation, order history
- Simulated payment step (no real payment is made); stock is reserved when the order is placed and
  becomes a sale when it is paid. Unpaid orders are cancelled after 30 minutes and their stock released.
- Customer account (`account.html`): personal details, password update, saved addresses, preferences, and prescriptions
- Prescriptions (`OD`/`OI`) linked to prescription products in cart, checkout, and order items
- Appointment booking (`appointments.html`) with service, store, date, live slot availability, confirmation, upcoming & history
- Order & shipment tracking (`orders.html`, `order-confirmation.html`) and product reviews (`product.html`)
- PDF invoice generation (`php/invoice.php`) and automatic email attachment (`php/mail_lib.php`, `php/mail_config.php`)

## Shop settings
`optica/php/shop_config.php` holds the delivery methods and prices, the VAT rates per product type,
the payment window, appointment services/hours, review settings, and invoice company details. Change them there only.
Local development uses Mailpit/MailHog at `127.0.0.1:1025`. Inspect the PDF in the catcher. A local `.eml` copy in `optica/storage/outbox/` alone does not count as a sent email.

For delivery to real inboxes, set these environment variables for the PHP server and restart it. Keep credentials outside Git.

- `OPTICA_MAIL_SMTP_HOST` and `OPTICA_MAIL_SMTP_PORT` (usually 587)
- `OPTICA_MAIL_SMTP_ENCRYPTION` (`tls` for STARTTLS or `ssl` for port 465)
- `OPTICA_MAIL_SMTP_USERNAME` and `OPTICA_MAIL_SMTP_PASSWORD`
- `OPTICA_MAIL_FROM_ADDRESS` (a sender authorized by the provider)

Use **Email invoice (PDF)** on a test order and open the attachment in the recipient inbox. SMTP acceptance alone does not prove delivery.

## Known limitations
- **Email-based password reset is not implemented yet.** I couldn't get this part working, so it still needs to be completed.
- The payment step is a demo (`PAYMENT_DEMO_MODE`): to take real payments, replace the block marked
  `PROVIDER` in `optica/php/payment.php`.
- Messages sent from the contact page are saved in the `contact_messages` table; the admin screen to read
  them is not built yet.
- The "About us" page uses sample text that must be replaced.
