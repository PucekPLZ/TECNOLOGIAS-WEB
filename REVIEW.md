# Optica client review

Use a fresh demonstration database and fictitious information. Do not collect customer or clinical data. This build simulates payments, prices, shop identity and fulfilment.

## Start the walkthrough

1. Follow the [setup instructions](README.md). Open the site through Apache, not by opening HTML files directly. Run migration 004 before opening the catalog.
2. Register a separate demonstration manager using an address you control. In the **demo database only**, verify the address and grant that account administrator access. Replace the example address before running this query. Never promote the shared sample customer.

   ```sql
   UPDATE users SET role_id=(SELECT id FROM roles WHERE code='admin')
   WHERE email='replace-with-your-demo-manager@example.test' AND status='active';
   ```

3. Use separate browser profiles for the guest, sample buyer and manager. Sign in again after changing roles. Start Mailpit locally on SMTP port 1025 and open its inbox on port 8025.
4. For a read-only review, download the **optica-review** artifact from a successful GitHub Actions run. Extract it and open **index.html**. It contains the captured pages at three widths. For live interaction use the local site.

## Seven demonstration criteria

| Criterion | What to show | Evidence |
| --- | --- | --- |
| Validation | Submit an empty contact form, then correct each highlighted field. Try a negative stock quantity or reversed opening hours. | Contact screenshots and server rejection tests |
| Product CRUD | Create a draft with a unique SKU, search for it, edit its price, activate it, filter by status and delete the unused sample. | Products screen and automated lifecycle test |
| Accessibility | Tab from the skip link through navigation, use labelled controls, open a record, then close with Escape. | Per-screen axe reports for selected WCAG A/AA rules. Keyboard and assistive-technology review remains a human check. |
| Responsive design | Compare the storefront, customer account and operations screens at 390, 768 and 1440 pixels. | Gallery and document-width assertions |
| PDF and email | Pay a demonstration order. Inspect the invoice attachment in Mailpit and compare the order number, amount and PDF download. | Mailpit message and PDF signature test. No public mailbox is used. |
| Security | Demonstrate a rejected non-admin request and an invalid form token. Review role checks, password hashing, session ID renewal, HttpOnly/SameSite cookies, parameterized SQL, escaped output and order ownership checks. | Access tests and PHP handlers. This is a functional review, not a penetration test. |
| Cookies and legal notices | Open Cookie settings, remember the choice, then switch to session only. Follow Privacy, Terms and Legal notice. | Footer, browser storage and local link check |

## Three profiles in one demonstration

1. **Visitor** — Browse the catalog, book a future time, copy the booking reference and show that the same slot cannot be booked again.
2. **Buyer** — Sign in with the seeded customer. Review the saved address. Use a sample prescription for an item that requires one, or choose an accessory for a quick checkout. Pay with the simulated provider. Open My orders and inspect the invoice.
3. **Administrator** — Open Calendar and select the booking day. Confirm the request. Open Orders & shipping and advance a paid delivery through Processing, Ready, Shipped and Delivered. Enter a carrier and tracking number before shipping. Pickup proceeds from Ready to Delivered. Return to the buyer session and refresh tracking.
4. **Operations** — Show a stock adjustment, the contact inbox, review approval, staff assignment, categories, brands, promotions and coupons. Configuration controls opening and closing hours, booking horizon and automatic review approval. Staff and optician roles are assignable, but only administrators enter this panel.
5. **Optional purchasing** — Enable only for an agreed supplier demonstration. Add a supplier, order one SKU and receive it. Compare inventory before and after. Receiving the same order twice is rejected.

## Before public use

Confirm the actual seller, contact information, privacy arrangements, retention schedule and sale/return terms with the client. Replace the sample copy and test users. Configure real mail delivery, verified account recovery and a payment provider. Review HTTPS, database permissions and backups. Never serve database dumps, project tests or local invoice copies publicly. Test accessibility with real users and devices and obtain client approval before publishing.
