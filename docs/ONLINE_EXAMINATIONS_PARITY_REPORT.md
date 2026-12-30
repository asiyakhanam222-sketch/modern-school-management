# Online Examinations parity checkpoint — 2026-12-23

## Original active navigation (2/2 mapped)
| Legacy destination | Modern route | Covered |
|---|---|---|
| Online Exam (45, admin/onlineexam) | /office/online-exams/exams | Draft/open/closed exam management, schedule, duration, attempts, passing percentage, descriptive word limit, active/quiz/publication/marks visibility/negative/random options, auto-publish date, attached question marks and negative marks, class-section candidate assignment, attempt counts, paper/assignment exports, evaluation and ranks |
| Question Bank (46, admin/question) | /office/online-exams/questions | Dynamic class, section, subject, creator, type and difficulty filters; single/multi choice, true/false, descriptive; A–E options, correct answer, word limit, View/Edit/Delete, confirmed bulk delete and original nine-column CSV import |
| Student/parent exam portal | /online-exams | Scoped assignments, availability, server-enforced attempt count/deadline; save/resume/submit, private descriptive attachment, released results and read-only parent access |

## Implementation and safeguards
- Laravel services OnlineExamBase, QuestionBankWorkspace, OnlineExamWorkspace and OnlineExamAttemptWorkspace; authenticated routes under /api/online-exams. The original legacy tables remain the source of operational records. An additive onlineexam_attempt_states table holds immutable attempt snapshots and per-attempt answers. The migration was applied only to the confirmed smart_school_modern database; the new table was empty at verification.
- Purpose-bound encrypted references in query strings and request payloads, staff permissions and teacher class scope, current session checks, portal child scope. Raw numerical record routes are not accepted by these new endpoints.
- Server-side UTC attempt expirations bounded by exam closing time; repeated start resumes the same attempt, late submissions finish only saved answers, objective answers marked automatically, manual descriptive grading with remarks. No correct answers exposed while taking an exam. Quiz results and published/auto-published results follow visibility controls.
- Transactional writes; attached questions locked against unsafe edits, used assignments and exam history protected. Imported result rows are kept rather than overwritten when legacy history lacks modern snapshots. New attempt projection uses legacy result rows only when safe. No live candidate/answer/grade fixture inserted.
- Responsive compact slate-blue/champagne glass theme, neutral arrows, colored action and export controls; confirmations, toast messages, dynamic options, modal details/forms. Copy/CSV/PDF/XLSX/Print on record screens; question paper omits the answer key; assignment exports and staff result exports scoped by filters. Page-based bank/exam/assignment exports use the current page.

## Verification
- 64 Laravel Feature tests / 2,791 assertions, isolated SQLite in-memory, passed. OnlineExaminationTest 69 assertions: staff setup/grants, question types and original CSV sample, exam schedule/attachment/assignment, no raw refs, PDF/XLSX output, student start/resume and answer secrecy, save/submit, manual grade, parent read-only, deadline ignoring late answers, retry limits.
- Targeted ESLint/TypeScript and final Next production build passed (111 generated pages).
- Sidebar checker matched 25 original modules, 161 original active destinations, 68 mapped / 93 pending, 91 existing working route references, and 25 supplemental destinations. Restricted navigation checks passed.
- No real exam or student data was created and no external messages sent. Authenticated visual browser workflow was not performed.

## Follow-up limitations
- Original outbound email/SMS exam publication and result notifications are not enabled; these require a configured and separately verified delivery integration.
- Original question rich-text/image/math editor content is rendered as safe text rather than recreating embedded editor assets. New question editing is plain text; descriptive answer document upload is private.
- Historical legacy attempts without modern snapshots cannot be reconstructed as individual timed attempt histories; legacy result data is preserved, and rank generation stops for incompatible imported history. Dedicated Reports > Online Examinations is a separate pending sidebar module, not included in these two dropdowns.


## 24 December 2026 — shared Tailwind premium UI refresh

The two legacy Online Examinations dropdowns and student/parent portal now reuse the existing shared Tailwind theme. Removed the separate normal online.css and office.css dependency from Online Exam UI. Online-specific selectors use 134 @apply rules and zero direct CSS declarations. Compact 82px search, reset, session badge, responsive question/candidate/result filters, colored export/action icons and semantic status/difficulty pills, compact flagged settings and exam cards, responsive modal/editor/mark controls, and a compact sticky countdown with selected-option styling. No backend routes, database schema, assessment logic, permissions, or encrypted query reference contracts changed. Added reset controls for assignment and result filters.

TypeScript, changed-file ESLint, optimized production build (138 pages) and isolated PHPUnit OnlineExaminationTest + AttendanceWorkspaceTest (3 tests / 148 assertions) passed. Development-only synthetic browser fixtures checked the exam list, Question Bank and portal at 1366px and 390px without document overflow; responsive exam edit, question attachment, candidates, evaluation, question editor/import, and timed attempt dialogs. Confirmed exam edit and save toast, question filter reset, candidate selection, start confirmation, answer save toast, submit confirmation and completion state. The temporary synthetic preview route was removed; no real exam, student, grade or database record changed. Actual production/network latency was not benchmarked.

## 24 December — live workflow and list performance
- Actual local Chrome verified draft exam save toast/editor dismissal, question attachment, candidate list and results screen. Final Question Bank feedback visual check stopped when computer control ended. Online exam list uses SQL pagination, grouped visible-page counts, bounded timezone queries and regression checks. 76 tests / 3,459 assertions pass. Local fixtures include four unpublished exams with synthetic candidate links; no live publication or delivery.
