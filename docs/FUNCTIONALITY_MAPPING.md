# Functionality mapping

Static controller batches. Paths below are proposals under /api/v1 and /academics respectively. Model names omit _model. Permissions are explicit controller checks only. Test each operation for unauthenticated, denied and allowed access. No tests have run against a database.

## Batch 1 — Sections.php

| Method | Model and tables | Behavior, validation and permission | API | Page | Required tests |
|---|---|---|---|---|---|
| index | Section.get/add, sections | section.can_view lists by ID and accepts create. Trim, required, xss_clean. Log mutation. | GET/POST /sections | /sections | whitespace, duplicates, view-only submission, audit rollback |
| view(id) | Section.get, sections | section.can_view, single ID | GET /sections/{id} | /sections/[id] | missing and valid ID |
| edit(id) | Section.get/add, sections | section.can_edit, same name rules, update by ID and log | PATCH /sections/{id} | /sections/[id]/edit | unchanged, invalid, failed write |
| delete(id) | Section.remove, sections and cleanup below | section.can_delete, delete and log before cleanup | DELETE /sections/{id} | /sections | cascade, cleanup failure |
| getByClass | Section.getClassBySection, Teacher.get_teacherrestricted_modesections, class_sections, sections, subject_timetable, class_teacher | GET class_id, no local rule or privilege. Role 2 with class_teacher yes combines current-session assignments, others receive class links | GET /classes/{id}/sections | /classes/[id] selector | duplicate assignments, empty list, cross-session visibility |
| getClassTeacherSection | Section.getClassTeacherSection/getSubjectTeacherSection, class_teacher, sections, class_sections, teacher_subjects | GET class_id, no local rule or privilege. Restricted teacher with class assignment uses grouped sections, otherwise subject fallback. Other roles use getClassBySection | GET /classes/{id}/teacher-sections | /classes/[id] teacher selector | prior-session assignment, fallback missing table, unauthorized class |

## Batch 2 — Classes.php

| Method | Model and tables | Behavior, validation and permission | API | Page | Required tests |
|---|---|---|---|---|---|
| index | Class.class_exists, Classsection.getByID/add, Section.get, classes, class_sections, sections | class.can_view lists and accepts create. Required class, cleaned duplicate check, trimmed required sections[] with xss_clean. Batch link sections | GET/POST /classes | /classes | duplicate name, empty sections, partial insert |
| edit(id) | Class.class_exists, Classsection.getByID/add/update/remove, Section.get, Route.get, classes, class_sections, sections, transport_route | class.can_edit, same rules except matching pre_class_id allowed. Diff sections against prev_sections, add or rename and remove dropped links. Route lookup on form display | PATCH /classes/{id} | /classes/[id]/edit | unchanged name, mixed changes, tampered IDs, stale link set |
| delete(id) | Class.remove, classes and cleanup below | class.can_delete, remove then cleanup | DELETE /classes/{id} | /classes | linked enrollments, shared parent, failure between transactions |
| get_section(id) | Class.get_section, class_sections, sections | No local validation or privilege. Render class/_section_list with section IDs and names | GET /classes/{id}/section-list | /classes expanded row | empty, missing, restricted teacher visibility |

## Shared deletion workflow

student_session cascades on class or section deletion. Student.getUndefinedStudent uses a global left join to find students without any student_session. When nonempty, Student.bulkdelete deletes those students, student-role users by user_id, student custom_field_values via custom_fields and all parent-role users without remaining students via parent_id. Test pre-existing orphans, surviving enrollment in another session, shared parents, unrelated custom fields, empty cleanup and rollback. See [risk review](KNOWN_ISSUES.md).

## Batch 3 — Staff entry and workspace

Static trace of Site.php, admin/Admin.php and admin/Staff.php plus admin/login, admin/forgotpassword, admin/dashboard and admin/staff/staffprofile views. Proposed API paths are unimplemented. The frontend presents disconnected previews only.

| Controller | Source models and tables | Rules and visibility | Proposed endpoint and page | Required parity tests |
|---|---|---|---|---|
| Site.login | Staff.checkLogin/getByEmail, Staffroles.getStaffRoles, staff, staff_roles, roles | Trimmed required username and password, email lookup, optional CAPTCHA callback, password verification, active status, role and redirect handling including Google authentication path | POST /api/v1/staff/login → /login | invalid credentials, inactive, CAPTCHA on/off, role isolation, safe redirect, Google flow |
| Site.forgotpassword | Staff.getByEmail/add, staff.verification_code | Required trimmed valid email, active account, generate code and send reset link. Separate portal recovery | POST /api/v1/staff/forgot-password → /forgot-password | invalid email, unknown and inactive addresses, delivery failure, code reuse |
| admin/Admin.dashboard | Notification.getUnreadStaffNotification, Setting.getCurrentSessionName, send_notification, notification_roles, read_notification, sessions → academic_sessions | Staff role and current session. Filter staff-visible messages by role, exclude own and read notices. Widget-specific can_view including fees_awaiting_payment_widegts and student_present_today_widegts | GET /api/v1/dashboard → /dashboard | session isolation, absent grants, read and self exclusions, empty state |
| admin/Staff.profile(id) | Staff.getProfile/getStaffPayroll, Timeline.getStaffTimeline, Leaverequest.staff_leave_request, staff, staff_designation, department, staff_roles, roles, staff_timeline, staff_payroll, staff_leave_request | Own profile disables enable/disable control. Others require staff.can_view. View also checks can_see_other_users_profile, staff_timeline and disable_staff privileges | GET /api/v1/me → /profile | self versus another staff ID, hidden timeline, payroll isolation, missing role |

Before integration trace all dashboard totals, widget grants, recovery completion, session creation, portal-specific login and third-party authentication. Proposed security changes for review include uniform recovery responses, rate limits, expiring single-use codes and server-side widget authorization. Never echo submitted passwords. See KNOWN_ISSUES.md for the proposed deletion policy.

## Batch 4 — Access implementation

Site.login and Site.userlogin with admin/login.php and userlogin.php now share /login with explicit staff, student or parent choice. Staff_model.checkLogin and Staffroles_model.getStaffRoles map to SchoolAccess.resolve and context. User_model.checkLogin and checkLoginParent map to portal_users joined to active students. Site.userlogin child selection maps to POST /api/profile/child. Captchalib and Captcha_model settings map to LoginChallenge. Rbac.hasPrivilege, Module_lib and Rolepermission_model.getPermissionByRoleandCategory map to category action grants, active groups and RequirePermission. admin/Roles.php checks superadmin.can_view. See [API contracts](AUTH_API.md) for account links, role precedence, status gates and reset behavior.

Security changes include hashed Laravel credentials instead of legacy portal password comparison, unique verified recovery identities, ambiguity rejection and role checks on every protected request. The active Google Authenticator extension cannot be bypassed through a password login. Its challenge implementation remains pending. Staff display-name editing does not modify official records.

## Academics — session management

Sessions.index/view/create/edit/delete and Session_model map to /api/academics/sessions and /academics/sessions. Admin quick_session_change uses a personal session override, separate from setting the school default. Setting_model reads sch_settings.session_id. When that row is absent the new service uses the explicitly activated academic_sessions row, without fabricating a settings record. Require session_setting CRUD grants and quick_session_change.view for the personal switch. Guard all session references including exams.sesion_id. Verify duplicate labels, default activation, personal scope and removal restrictions.

### Classes, sections and their links

Classes.index/edit/delete/get_section, Sections.index/edit/view/delete/getByClass and Classsection_model now use classes, sections and class-sections routes. Class creation requires section_ids. Link edits compare persisted selections and guard the last section. Class and section grants control catalog actions, class.edit controls link changes. Direct and implicit history references block removals. No call to getUndefinedStudent or bulkdelete exists. This also applies when replacing child selections.

### Subjects, groups and assignments

admin/Subject.index/edit/view/delete, Subject_model, Subjectgroup.index/edit/addsubjectgroup and Subjectgroup_model map to subjects, subject-groups and group-assignments. The theory and practical types follow Customlib.subjectType. Nonempty codes and names must be unique. Groups require subjects and one or more sections from one class. Preserve subject_group_subjects IDs when unchanged. Enforce one group per class section per session and guard lesson, daily assignment, homework and timetable references. Use subject and subject_group grants. Standalone assignment changes require group edit.

### Teachers and timings

admin/Teacher.assign_class_teacher/update_class_teacher/classteacherdelete and Classteacher_model map to class-teachers. Add several active role-2 staff in one transaction. Each assignment is individually editable and removable. Schsettings.attendancetype, setting/attendancetype Ajax, admin/Stuattendence.saveclasstime and Class_section_time_model map to timings. One non-session attendance cutoff per class_section_id, using general_setting view and edit.

### Timetables and reports

admin/Timetable.classreport/create/savegroup/mytimetable/getteachertimetable/printclasstimetable/printteachertimetable and Subjecttimetable_model use subject_timetable plus subject_group_subjects and staff. Use class_timetable.view and edit for class periods including row removal. Teachers with teachers_time_table.view see their own report. Portal timetable reads require class_timetable and an authorized child enrollment. Validate course membership, teacher role, school week order, start and end times, required room and interval conflicts. Preserve display times and SQL TIME columns. The earlier unused index path referencing absent teacher_subjects is superseded by the installed classreport workflow.

### Promotions

admin/Stdtransfer.index/promote and the stdtransfer form submit selected enrollments. Student_model.searchNonPromotedStudents/add_student_session, Studentsession_model.updatePromote and alumni_student_status map to promotions under promote_student.view. Pass advances to the destination, repeat keeps the original class and leave marks only that enrollment as left and alumni. New enrollments start with zero transport and discount. A conflicting destination is rejected atomically instead of rewriting historical financial values.

### Student subject-group membership

The source has admin/Subjectgroup.addsubjectgroup, views/admin/subjectgroup/assign.php and Studentsubjectgroup_model.searchAssignGroupByClassSection/add/delete, but no assign controller method or student_subject_groups installer table. The approved additive migration restores the model's pair of enrollment and group foreign keys. Subject groups → Students reads and updates explicit memberships under subject_group.view and edit. Only active, eligible enrollments in the group's assigned sections and session are accepted. Filter by section, name, admission number, category, gender and RTE. Save only changed IDs across pages. Enrollment and group deletion is restricted. Removing membership never removes enrollment.
