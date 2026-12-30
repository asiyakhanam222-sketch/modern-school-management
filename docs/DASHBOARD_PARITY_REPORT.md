# Dashboard parity report — 2026-12-23

Compared smart_school_src/application/controllers/admin/Admin.php::dashboard and views/admin/dashboard.php with the modern dashboard.

- Restored monthly fees (principal and fines) and expenses, enrollment and distinct student headcounts, staff/role breakdowns, payment coverage, approved leaves, converted enquiries, staff/student attendance, daily fees/expenses, academic-session trends, income/expense by head, fee statuses, enquiry statuses and library overview.
- Added permission-aware calendar events, holidays, task completion, and unread notice dismissal; event deletion requires confirmation and reports through toast notifications.
- Actual stored records are queried by school, session, role and applicable module permission; financial figures exclude void payments and archived records and use FeeLedger arithmetic.
- GET /api/dashboard/overview?month=YYYY-MM and GET /api/dashboard/events?month=YYYY-MM; calendar mutations and notice dismissal use encrypted, record-specific ref query parameters. Existing /api/dashboard remains compatible.
- Frontend uses compact responsive blue/gold cards, real data charts, month search parameter, calendar and notices.
- Existing schema used; no migration or live database changes. Legacy SaaS storage quota/SQL-mode warning are not applicable to this single-school installation. Separate sidebar modules are not claimed complete.
- Verification: earlier full feature suite passed 59 tests/2518 assertions; final DashboardOverviewTest passed 3 tests/78 assertions, production build passed all 99 pages. Desktop/mobile synthetic layout checked; live authenticated browser workflow was not exercised.
