# Database setup

Run these files in this order on an empty database (phpMyAdmin > Import, or the `mysql` client):

1. `optica.sql` - schema
2. `migrations/*.sql` - schema changes made after `optica.sql`, in numeric order.
   Each one can be run again without harm.
   (001 = delivery columns for orders, 002 = contact messages table, 003 = guest appointments & customer preferences)
3. `seed.sql` - sample data (products, stock, coupons, one demo customer).
   Remove the demo customer before going live.

When you add a schema change, put it in a new numbered file in `migrations/`
instead of editing `optica.sql`, so everyone can apply it to their own database.
