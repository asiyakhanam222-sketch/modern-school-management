# Completed-module QA — 24 December 2026

- Isolated SQLite regression: 76 Laravel Feature tests, 3,459 assertions passed.
- Latest frontend TypeScript, focused ESLint and production build passed (138 generated pages).
- Sidebar: 25 original modules, 161 destinations; 87 mapped, 74 pending; 110 existing route references and authorization checks passed.
- Live browser: earlier draft exam save toast/editor close, attachment, candidate list, results screen verified. Final Question Bank save/close visual check and full live walkthrough not performed after visible control stopped.
- Local HTTP smoke: login 200; authenticated routes redirect unauthenticated requests to login (307). First login response ~2.5s, warmed 111–250 ms including body; not full authenticated-page latency.

## Demo fixtures

Opt-in backend/database/seeders/LocalDemoDataSeeder.php requires local MySQL smart_school_modern and explicit academic session (25 = 2029-30). Inserts missing QA records only; repeated same-day runs inserted nothing. No existing data deleted or overwritten.

- Four classes, sections, subjects and students (QA-DEMO-001 through 004), linked enrollments in QA Demo Class 1 / QA Demo A; four subject groups, links and three attendance records.
- Four draft online exams, questions, question links and synthetic candidate links; four unpublished traditional exams/groups.
- Four homework records, daily assignments, lessons/topics, fee groups/types/structures, income/expense heads.
- Four synthetic income and expense entries each, total 100 each; these demo amounts appear in dashboard totals. Original two income entries remain. No actual payment or receipt delivery.
- Four each Front Office enquiries, visitors, calls, dispatches, receipts, complaints and master options.
- Four each internal calendar drafts/types, HR departments/designations/leave types, Download Center content types, unsent email/SMS templates.
- No real external delivery, paid payroll, real staff/student credential creation, or actual exam publishing. No upload/share files fabricated.

## Performance

Online Exam list uses SQL page limit when unfiltered, with school-time status filtering retained, only visible row encryption/serialization, two grouped counts for questions/students/attempts/marks and bounded timezone lookups. New regression with 26 exams and another session covers pagination, clamped pages, status, session isolation, and at most two timezone lookups. Duplicate save guard, editor close before list reload and success/error feedback improved. Direct local sample-count queries usually took single-digit milliseconds after connection setup. No promise of zero loading.

Remaining: full authenticated UI walkthrough of every mapped dropdown and integration/load testing. Further module development paused at user request.


## Live browser follow-up (24 December)
67 mapped dropdown screens rendered, including all mapped pages through Online Exam. Question Bank Add and Edit: QA browser-save entry created and edited; confirmation, success toast and editor closure verified. Search returned the added test entry; delete confirmation was canceled. Dependent admission class/section selector verified. No data deleted. User stopped live browser control and narrowed subsequent checks to Tailwind-converted modules. Remaining live walkthrough deferred.
