# Inventory migration parity

Legacy Smart School Inventory: Issue Item, Add Item Stock, Add Item, Item Category, Item Store, Item Supplier.

- All six dropdowns are mapped to modern Next.js pages and Laravel endpoints, reusing the original tables.
- Category, item, supplier, store, role and active staff selections are dynamic. All legacy input fields are included, including image/attachment, contact details and signed stock movements.
- Available stock is signed stock total minus outstanding issue quantities; the legacy is_returned flag is inverted (1 issued, 0 returned). Return updates the actual return date. Records with dependent history are protected.
- View details, add, edit, delete and return actions enforce permissions and confirmation. Success closes the form, refreshes the list and displays a toast.
- Search, category, date and status filters, pagination and page exports; record references are authenticated encrypted query parameters rather than raw route IDs.
- Shared compact responsive Tailwind styles used; no Inventory-specific CSS file.
- Tests: 53 assertions passed on isolated SQLite (stock add/deduct, availability, issuance, return, permissions through admin, validation, raw ref rejection, file upload/download, dependency guards, export). Next.js production build passed (151 routes). No existing school data deleted or altered by tests.
- Legacy attachments must be imported separately where only historical file names exist. Separate legacy Reports > Inventory screens are outside these six dropdowns.
- Browser visual review on the user's active school session remains pending.

## Workflow recheck (2026-12-24)
- Live read-only check: one category, item, supplier, and store; zero stock movements and zero issue records. Existing book has unit "2" and available quantity zero. Legacy also requires recorded stock before issuance; no fake stock was added.
- Added workflow navigation and direct preselected Add Stock links via encrypted query parameters, dependent item/recipient guidance, a default issuer, no-stock validation, inline error and unit-vs-quantity guidance. Existing toast/confirmation and shared Tailwind retained.
- Verified all six API pages and CRUD/stock movement/issue edit/return guards with 88 assertions on isolated SQLite, including multipart form submissions and zero-stock rejection. TypeScript, targeted ESLint and production Next.js build (159 pages) passed.
- Live Issue Item modal and existing category/item selection checked before changes. Final save/return tested in isolation, not against the existing school database.
