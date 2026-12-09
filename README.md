# Optica

## Technologies
- HTML, CSS, JavaScript
- Bootstrap 5.3.8
- PHP
- MariaDB / MySQL

## How to run it

1. Start Apache and MySQL in XAMPP.
2. Copy the `optica` folder into `htdocs`.
3. Create a database called `optica` in phpMyAdmin.
4. Import `optica/database/optica.sql`.
5. Check the database settings in `optica/php/database.php`.
6. Open: `http://localhost/optica/`

## What's included
- Registration and login
- Session handling and logout
- Role-based access (customer/admin)
- Admin dashboard
- Product listing, searching and filtering
- Adding, editing and deleting products

## Known limitations
- **Email-based password reset is not implemented yet.** I couldn't get this part working, so it still needs to be completed.