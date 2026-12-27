# OCN: Quick Order

## Short description

Take a single-product order with selected options and confirm it by phone.

## Description

Customers select options and quantity on a product page, then enter their name and phone number. The order appears under Sales → Orders and the existing cart stays intact. A manager calls to confirm delivery and payment. Use regular checkout for subscriptions and file uploads.

Select a consent page, configure form fields and set request limits. Insert variables into English and Russian manager notifications and preview them with sample data without sending email. An SMTP failure leaves the order in place.

**Requirements** — OpenCart 4.1.0.4 (minimum and tested version), PHP 8.1 or later.

[User guide (Russian)](https://opencart.name/projects/ai-simple/modules/quick-order) · [GitHub](https://github.com/ruOpenCart/ocn-quick-order)

## Before installation

Check recipient addresses and confirm that the order appears in the admin panel. By default, a new request for the same product and phone number within two minutes is rejected.

Keep an independent backup of the store files and database. Test on a staging store first. Before making changes to a live store, confirm that you have tested them and understand the consequences.

You use this software at your own risk. The author accepts no liability whatsoever.
