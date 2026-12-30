# Academics original-source parity audit — 2026-12-23

Compared original active menu IDs 51–58 and controllers admin/Timetable.php, admin/Teacher.php (class teacher), admin/Stdtransfer.php, admin/Subjectgroup.php, admin/Subject.php, Classes.php, Sections.php and their views. All eight modern destinations were present before this pass; gaps were in fields, interactions and record references rather than missing sidebar entries.

| Original dropdown | Modern coverage and repaired gaps |
| --- | --- |
| 51 Class Timetable | Dynamic separate class/section picker, subject group / subject / teacher / day filtering, subject/teacher/start/end/room fields, multiple-entry creation, individual view/update/delete, overlap protection, weekly and table view, filtered print/export. |
| 52 Teachers Timetable | Teacher-dependent schedules, week/table views, optional class/section/day/subject filters, school/teacher scope, printable schedule and export. Read-only for this original destination. |
| 53 Assign Class Teacher | Class and section, multiple active teacher choices, original class-section roster edit including adding/removing assignments atomically. Individual assignment view/delete retained. |
| 54 Promote Students | Source and destination class/section and target session, admission number/name/father name/DOB, checkbox selection, separate current result and next-session status controls. Pass/continue promotes to destination; fail/continue repeats source; leave preserves history and marks source enrollment alumni. Duplicate target and stale enrollment guards. |
| 55 Subject Group | Group name, one class and selected sections, subjects and description; dynamic student membership (class/section, category, gender, RTE and keyword), confirmed bulk selection/assignment. |
| 56 Subjects | Subject name, required unique code, theory/practical; CRUD and duplicate/history validation. |
| 57 Classes | Class name, multiple existing section choices, CRUD and linked-history safeguards. |
| 58 Sections | Section name, CRUD and linked-history safeguards. |

## Modernization
- The new browser Academics workspace uses authenticated purpose-bound opaque references with query parameters, including list, detail, edit/delete, teacher roster, subject group membership, session/filter selections and exports. Stable references use authenticated encryption with separate key derivation for nonce and encryption key; raw numeric refs and wrong-purpose refs are rejected. Existing numeric compatibility endpoints remain for prior code/tests, not used by the revised Academics UI. Internal database keys and relations remain unchanged.
- Updated compact slate-blue/champagne glass hero and controls, separate dependent class/section fields, responsive weekly schedule and lists, distinct colored View/Edit/Delete/Copy/CSV/Excel/PDF/Print actions, neutral pagination/sort arrows, confirmation dialogs and toasts.
- PDF and XLSX exports use the filtered current page, with array relationships rendered by label. The timetable print action fetches all filtered pages.
- Session/teacher authorization, history guards, duplicate/conflict checks retained. Legacy inactive/alumni-null enrollment compatibility improved. No schema changes or actual student, staff, grade or schedule records modified.
- Original grouped teacher editing is implemented in the roster editor, while the table retains individual assignment rows for visibility and safe deletion. Week layout is modern rather than pixel-identical. Authenticated browser visual walkthrough and real school data workflow were not performed.

## Verification
- Isolated full Laravel Feature suite passed: 65 tests, 2,864 assertions. Focused AcademicWorkspaceTest passed 73 assertions after final export refinement; existing AcademicsTest also passed.
- Targeted ESLint and TypeScript passed; final 111-page Next production build passed.
- Original sidebar checker: 25 modules, 161 active original entries, 68 mapped, 93 pending, 91 working route references and 25 supplemental routes; authorization checks passed. This audit changes no mapping counts.


## Visual QA follow-up
- Rendered the real Academics React components inside the actual SchoolShell using temporary synthetic-data fixture at 1366x850 desktop and 390x844 mobile. All eight populated lists rendered at both sizes without document horizontal overflow; timetable/teacher timetable and promotion tables scroll horizontally only inside their table on narrow screens.
- Observed and corrected double-bordered search inputs, unaligned filter columns, awkward word splits in timetable cells, full-width eyebrow, tall mobile header and filter stack, and checkbox-layout density in subject group and teacher roster editors. Mobile timetable hero reduced from 174 to 141px; mobile filters from 464 to 291px. Desktop schedule search border 0px for the inner input and table content matched its 1001px viewport.
- Visually checked weekly timetable, add/edit modal, subject-group multiple selection, class-teacher roster, promotion dependent selectors and mobile confirmation; synthetic confirmation produced success toast. Checked dark theme contrast, export and row action colors, neutral pagination. Real school records were not used or changed.
- Removed the temporary QA route; existing user dev server remained running and untouched.

## Tailwind conversion (24 December)
All 732 existing Academics style declarations converted to Tailwind @apply and compiled against the original selectors/values. Existing functionality, query refs, responsive styling and feedback unchanged. TypeScript, focused lint, 6 isolated tests / 343 assertions and 138-page build passed. Live browser visual recheck stopped by the user; no records changed.
