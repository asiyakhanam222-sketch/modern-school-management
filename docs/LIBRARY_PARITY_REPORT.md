# Library parity report — 24 December 2026

Reviewed original Smart School CodeIgniter admin Book.php, Member.php, Book_model.php, Librarymember_model.php, user Book.php and admin book, member and librarian views. Reused imported books, libarary_members and book_issues tables, without schema or live data changes.

- Book List: title, book number, ISBN, subject, rack, publisher, author, quantity, price, post date, description and available flag; derived issued/available stock, search, view/edit/delete, CSV import with template, PDF/Excel/CSV/copy/print. Existing issued or returned history is protected rather than cascaded away.
- Issue - Return: member search and type filter; per-member book search, available quantity, issue and due dates, return date and borrowing history. Confirmed mutations serialized; no stock over-issue, duplicate open loan, cross-member return or invalid dates.
- Add Student and Add Staff Member: active scoped student/class/section and staff lists, original names, DOB, father name, gender, contact/email, admission/employee number, library card, add and surrender; duplicate card guard. Internal ID replaced by purpose-bound encrypted query references, never a numeric route ID. Student/staff members with borrowing history cannot be deleted to preserve history. Staff visibility honors superadmin restriction. Paginated list queries.
- Student/parent My Library: catalogue and own/selected child history only, read-only.
- Shared blue/gold glass theme with Tailwind utility classes and @apply, compact filters/records, action icons, import/book/member/borrowing modals, shared confirmation and success/error toast.
- Existing legacy report hub (Reports > Library) remains separate migration scope; inactive/unenrolled students are excluded from active member lists; past loan history remains in the database.
- Isolated Laravel feature test: 62 assertions passed after final data pagination and original member field changes. Production build generated 144 routes. No live records were deleted or changed by tests.
