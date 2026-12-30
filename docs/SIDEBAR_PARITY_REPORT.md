# Smart School — Sidebar parity and Front Office checkpoint

Date: 23 December 2026. Project: D:\smart_school_modern.

## Scope and evidence

Source of truth: smart_school_src/application/controllers/install/database.sql (sidebar_menus and sidebar_sub_menus), application/models/Sidebarmenu_model.php, application/views/layout/sidebar.php, and the original English system_lang.php. The original shows 25 active top-level modules, 163 submenu records including 161 active and two disabled Period Attendance entries. Sorting uses original level, then ID for deterministic ties. Dashboard is a separate workspace link, not counted in the 25. The original source remains unchanged. A single reviewed forward-only nullable date migration was applied to the modern database; no records were reset or deleted.

- 25 original module groups and 161 active submenu labels, IDs and order verified against source.
- 60 active legacy destinations mapped to modern pages or modals, including all seven Front Office, nine Student Information, ten Fees Collection, three Income and three Expenses menu destinations. Mapping is NOT a declaration of complete feature parity.
- 101 active legacy destinations not yet directly migrated or mapped. They remain visible to the Super Admin with a Pending label and no fake route.
- 24 additional modern destinations are retained separately under Workspace tools. These preserve existing navigation including report screens and three additional Front Office setup tabs.
- Other staff only receive mapped destinations with original and modern grants; backend authorization is unchanged. Student/parent navigation retains the existing restrictions.
- Modern navy/gold sidebar, distinct module icons, mobile navigation, active-page highlighting, search for working destinations and breadcrumb labels are preserved. No complete visual browser pass was run in this checkpoint.
- Mapped routes can still be partial: role permissions is read-only, communication email/SMS currently covers individual parent contacts, exams and payment workflows have limitations documented in DEVELOPMENT_PROGRESS.md. Report category hubs are pending even if individual reports exist under Workspace tools.

## Module inventory

| Original module | Active dropdowns | Mapped | Pending |
|---|---:|---:|---:|
| Front Office | 7 | 7 | 0 |
| Student Information | 9 | 9 | 0 |
| Fees Collection | 10 | 10 | 0 |
| Income | 3 | 3 | 0 |
| Expenses | 3 | 3 | 0 |
| Examinations | 9 | 5 | 4 |
| Attendance | 3 | 1 | 2 |
| Online Examinations | 2 | 0 | 2 |
| Academics | 8 | 8 | 0 |
| Lesson Plan | 5 | 0 | 5 |
| Annual Calendar | 2 | 0 | 2 |
| Human Resource | 10 | 8 | 2 |
| Communicate | 8 | 4 | 4 |
| Download Center | 4 | 0 | 4 |
| Homework | 2 | 0 | 2 |
| Library | 4 | 0 | 4 |
| Inventory | 6 | 0 | 6 |
| Transport | 7 | 0 | 7 |
| Student CV | 2 | 0 | 2 |
| Hostel | 3 | 0 | 3 |
| Certificate | 7 | 0 | 7 |
| Front CMS | 7 | 0 | 7 |
| Alumni | 2 | 0 | 2 |
| Reports | 15 | 0 | 15 |
| System Setting | 23 | 2 | 21 |

## Destination-by-destination comparison

Mapped = existing destination with source/catalog evidence, not independently verified parity for all workflows. Pending = no equivalent direct route yet; no fake links.

### Front Office

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 1 | Admission Enquiry | `admin/enquiry` | `/office/front-office/enquiries` | Mapped; core workflow tested |
| 2 | Visitor Book | `admin/visitors` | `/office/front-office/visitors` | Mapped; core workflow tested |
| 3 | Phone Call Log | `admin/generalcall` | `/office/front-office/calls` | Mapped; core workflow tested |
| 4 | Postal Dispatch | `admin/dispatch` | `/office/front-office/dispatch` | Mapped; core workflow tested |
| 5 | Postal Receive | `admin/receive` | `/office/front-office/receive` | Mapped; core workflow tested |
| 6 | Complain | `admin/complaint` | `/office/front-office/complaints` | Mapped; core workflow tested |
| 7 | Setup Front Office | `admin/visitorspurpose` | `/office/front-office/purpose` | Mapped; four setup resources tested |

### Student Information

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 20 | Student Details | `student/search` | `/students` | Mapped; expanded profile, view/edit and scoped withdrawal tested; full legacy parity unverified |
| 9 | Student Admission | `student/create` | `/students/admissions` | Mapped; expanded original profile, real category/house, ID/bank and photo/document upload; linked workflows pending |
| 10 | Online Admission | `admin/onlinestudent` | `/office/student-information/online-admissions` | Mapped; expanded admin review, secure files and guarded enrollment with attachment transfer; linked workflows pending |
| 11 | Disabled Students | `student/disablestudentslist` | `/office/student-information/disabled` | Mapped; reason/date and secure disable/re-enable tested |
| 21 | Multi Class Student | `student/multiclass` | `/office/student-information/multi-class` | Mapped; scoped add/restore/withdraw enrollment tested |
| 22 | Bulk Delete | `student/bulkdelete` | `/office/student-information/bulk-delete` | Mapped; unused records only, history and account protection tested |
| 23 | Student Categories | `category` | `/office/student-information/categories` | Mapped; CRUD and dependency guard tested |
| 24 | Student House | `admin/schoolhouse` | `/office/student-information/houses` | Mapped; CRUD and dependency guard tested |
| 25 | Disable Reason | `admin/disable_reason` | `/office/student-information/disable-reasons` | Mapped; CRUD and dependency guard tested |

See STUDENT_INFORMATION_PARITY.md for the complete nine-screen source comparison and remaining workflow gaps.

### Fees Collection

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 12 | Collect Fees | `studentfee` | `/office/finance/collect` | Mapped; full feature parity unverified |
| 190 | Offline Bank Payments | `admin/offlinepayment` | `/office/finance/offline-payments` | Mapped; review and verified regular/transport ledger integration |
| 13 | Search Fees Payment | `studentfee/searchpayment` | `/office/finance/history` | Mapped; full feature parity unverified |
| 14 | Search Due Fees | `studentfee/feesearch` | `/office/finance/dues` | Mapped; full feature parity unverified |
| 15 | Fees Master | `admin/feemaster` | `/office/finance/structures` | Mapped; full feature parity unverified |
| 16 | Fees Group | `admin/feegroup` | `/office/finance/groups` | Mapped; full feature parity unverified |
| 32 | Fees Type | `admin/feetype` | `/office/finance/types` | Mapped; full feature parity unverified |
| 181 | Fees Discount | `admin/feediscount` | `/office/finance/discounts` | Mapped; full feature parity unverified |
| 182 | Fees Carry Forward | `admin/feesforward` | `/office/finance/carry-forward` | Mapped; preview works; provenance migration approval required for writes |
| 183 | Fees Reminder | `admin/feereminder/setting` | `/office/finance/reminders` | Mapped; dynamic settings and real preview; delivery not activated |

See FEES_COLLECTION_PARITY_REPORT.md for source-verified workflow details and financial safeguards.

### Income

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 17 | Add Income | `admin/income` | `/office/finance/income` | Modern income register, document and CRUD workflows |
| 18 | Search Income | `admin/income/incomesearch` | `/office/finance/income-search` | Live period and keyword search, totals and exports |
| 19 | Income Head | `admin/incomehead` | `/office/finance/income-heads` | Modern CRUD, dependency guard and export |

### Expenses

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 29 | Add Expense | `admin/expense` | `/office/finance/expenses` | Real expense register, document and CRUD workflows |
| 98 | Search Expense | `admin/expense/expensesearch` | `/office/finance/expense-search` | Live period and keyword search, totals and exports |
| 99 | Expense Head | `admin/expensehead` | `/office/finance/expense-heads` | Modern scoped CRUD, dependency guard and exports |

### Examinations

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 36 | Exam Group | `admin/examgroup` | `/office/exams/groups` | Mapped; full feature parity unverified |
| 37 | Exam Schedule | `admin/exam_schedule` | `/office/exams/papers` | Mapped; full feature parity unverified |
| 38 | Exam Result | `admin/examresult` | `/office/exams/results` | Mapped; full feature parity unverified |
| 39 | Design Admit Card | `admin/admitcard` | — | Pending |
| 40 | Print Admit Card | `admin/examresult/admitcard` | — | Pending |
| 41 | Design Marksheet | `admin/marksheet` | — | Pending |
| 42 | Print Marksheet | `admin/examresult/marksheet` | `/office/exams/marksheets` | Mapped; full feature parity unverified |
| 43 | Marks Grade | `admin/grade` | `/office/exams/grades` | Mapped; full feature parity unverified |
| 44 | Marks Division | `admin/marksdivision` | — | Pending |

### Attendance

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 34 | Student Attendance | `admin/stuattendence` | `/students/attendance` | Mapped; full feature parity unverified |
| 35 | Approve Leave | `admin/approve_leave` | — | Pending |
| 33 | Attendance By Date | `admin/stuattendence/attendencereport` | — | Pending |

### Online Examinations

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 45 | Online Exam | `admin/onlineexam` | — | Pending |
| 46 | Question Bank | `admin/question` | — | Pending |

### Academics

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 51 | Class Timetable | `admin/timetable/classreport` | `/academics/timetable` | Mapped; full feature parity unverified |
| 52 | Teachers Timetable | `admin/timetable/mytimetable` | `/academics/teacher-timetable` | Mapped; full feature parity unverified |
| 53 | Assign Class Teacher | `admin/teacher/assign_class_teacher` | `/academics/class-teachers` | Mapped; full feature parity unverified |
| 54 | Promote Students | `admin/stdtransfer` | `/academics/promotions` | Mapped; full feature parity unverified |
| 55 | Subject Group | `admin/subjectgroup` | `/academics/subject-groups` | Mapped; full feature parity unverified |
| 56 | Subjects | `admin/subject` | `/academics/subjects` | Mapped; full feature parity unverified |
| 57 | Class | `classes` | `/academics/classes` | Mapped; full feature parity unverified |
| 58 | Sections | `sections` | `/academics/sections` | Mapped; full feature parity unverified |

### Lesson Plan

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 191 | Copy Old Lessons | `admin/lessonplan/copylesson` | — | Pending |
| 47 | Manage Lesson Plan | `admin/syllabus` | — | Pending |
| 48 | Manage Syllabus Status | `admin/syllabus/status` | — | Pending |
| 49 | Lesson | `admin/lessonplan/lesson` | — | Pending |
| 50 | Topic | `admin/lessonplan/topic` | — | Pending |

### Annual Calendar

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 215 | Annual Calendar | `admin/holiday/index` | — | Pending |
| 216 | Holiday Type | `admin/holiday/holidaytype` | — | Pending |

### Human Resource

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 59 | Staff Directory | `admin/staff` | `/office/hr/staff` | Mapped; full feature parity unverified |
| 60 | Staff Attendance | `admin/staffattendance` | `/office/hr/attendance` | Mapped; full feature parity unverified |
| 61 | Payroll | `admin/payroll` | `/office/hr/payroll` | Mapped; full feature parity unverified |
| 62 | Approve Leave Request | `admin/leaverequest/leaverequest` | `/office/hr/leave` | Mapped; full feature parity unverified |
| 74 | Apply Leave | `admin/staff/leaverequest` | `/office/hr/requests` | Mapped; full feature parity unverified |
| 75 | Leave Type | `admin/leavetypes` | `/office/hr/leave-types` | Mapped; full feature parity unverified |
| 76 | Teachers Rating | `admin/staff/rating` | — | Pending |
| 77 | Department | `admin/department/department` | `/office/hr/departments` | Mapped; full feature parity unverified |
| 78 | Designation | `admin/designation/designation` | `/office/hr/designations` | Mapped; full feature parity unverified |
| 79 | Disabled Staff | `admin/staff/disablestafflist` | — | Pending |

### Communicate

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 80 | Notice Board | `admin/notification` | `/office/communication/announcements` | Mapped; full feature parity unverified |
| 81 | Send Email | `admin/mailsms/compose` | `/office/communication/email` | Mapped; full feature parity unverified |
| 82 | Send SMS | `admin/mailsms/compose_sms` | `/office/communication/sms` | Mapped; full feature parity unverified |
| 83 | Email / SMS Log | `admin/mailsms/index` | `/office/communication/history` | Mapped; full feature parity unverified |
| 84 | Schedule Email SMS Log | `admin/mailsms/schedule` | — | Pending |
| 85 | Login Credentials Send | `student/bulkmail` | — | Pending |
| 86 | Email Template | `admin/mailsms/email_template` | — | Pending |
| 87 | SMS Template | `admin/mailsms/sms_template` | — | Pending |

### Download Center

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 90 | Upload/Share Content | `admin/content/upload` | — | Pending |
| 89 | Content Share List | `admin/content/list` | — | Pending |
| 88 | Content Type | `admin/contenttype` | — | Pending |
| 91 | Video Tutorial | `admin/video_tutorial` | — | Pending |

### Homework

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 92 | Add Homework | `homework` | — | Pending |
| 93 | Daily Assignment | `homework/dailyassignment` | — | Pending |

### Library

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 94 | Book List | `admin/book/getall` | — | Pending |
| 95 | Issue - Return | `admin/member` | — | Pending |
| 96 | Add Student | `admin/member/student` | — | Pending |
| 97 | Add Staff Member | `admin/member/teacher` | — | Pending |

### Inventory

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 100 | Issue Item | `admin/issueitem` | — | Pending |
| 101 | Add Item Stock | `admin/itemstock` | — | Pending |
| 102 | Add Item | `admin/item` | — | Pending |
| 103 | Item Category | `admin/itemcategory` | — | Pending |
| 104 | Item Store | `admin/itemstore` | — | Pending |
| 105 | Item Supplier | `admin/itemsupplier` | — | Pending |

### Transport

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 106 | Fees Master | `admin/transport/feemaster` | — | Pending |
| 107 | Pickup Point | `admin/pickuppoint` | — | Pending |
| 108 | Routes | `admin/route` | — | Pending |
| 109 | Vehicles | `admin/vehicle` | — | Pending |
| 110 | Assign Vehicle | `admin/vehroute` | — | Pending |
| 111 | Route Pickup Point | `admin/pickuppoint/assign` | — | Pending |
| 112 | Student Transport Fees | `admin/pickuppoint/student_fees` | — | Pending |

### Student CV

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 218 | Build CV | `admin/resume/index` | — | Pending |
| 217 | Download CV | `admin/resume/download` | — | Pending |

### Hostel

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 113 | Hostel Rooms | `admin/hostelroom` | — | Pending |
| 114 | Room Type | `admin/roomtype` | — | Pending |
| 115 | Hostel | `admin/hostel` | — | Pending |

### Certificate

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 116 | Student Certificate | `admin/certificate` | — | Pending |
| 117 | Generate Certificate | `admin/generatecertificate` | — | Pending |
| 118 | Student ID Card | `admin/studentidcard` | — | Pending |
| 119 | Generate ID Card | `admin/generateidcard/search` | — | Pending |
| 120 | Staff ID Card | `admin/staffidcard` | — | Pending |
| 121 | Generate Staff ID Card | `admin/generatestaffidcard` | — | Pending |
| 230 | Transfer Certificate | `admin/transfercertificate/download` | — | Pending |

### Front CMS

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 122 | Event | `admin/front/events` | — | Pending |
| 123 | Gallery | `admin/front/gallery` | — | Pending |
| 124 | News | `admin/front/notice` | — | Pending |
| 125 | Media Manager | `admin/front/media` | — | Pending |
| 126 | Pages | `admin/front/page` | — | Pending |
| 127 | Menus | `admin/front/menus/additem/main-menu` | — | Pending |
| 128 | Banner Images | `admin/front/banner` | — | Pending |

### Alumni

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 129 | Manage Alumni | `admin/alumni/alumnilist` | — | Pending |
| 130 | Events | `admin/alumni/events` | — | Pending |

### Reports

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 131 | Student Information | `report/studentinformation` | — | Pending |
| 132 | Finance | `financereports/finance` | — | Pending |
| 133 | Attendance | `attendencereports/attendance` | — | Pending |
| 134 | Examinations | `admin/examresult/examinations` | — | Pending |
| 143 | Online Examinations | `admin/onlineexam/report` | — | Pending |
| 135 | Lesson Plan | `report/lesson_plan` | — | Pending |
| 136 | Human Resource | `report/human_resource` | — | Pending |
| 144 | Homework | `homework/homeworkordailyassignmentreport` | — | Pending |
| 137 | Library | `report/library` | — | Pending |
| 138 | Inventory | `report/inventory` | — | Pending |
| 145 | Transport | `admin/route/studenttransportdetails` | — | Pending |
| 139 | Hostel | `admin/hostelroom/studenthosteldetails` | — | Pending |
| 140 | Alumni | `report/alumnireport` | — | Pending |
| 141 | User Log | `admin/userlog` | — | Pending |
| 142 | Audit Trail Report | `admin/audit` | — | Pending |

### System Setting

| Legacy ID | Exact English label | Original destination | Modern destination | Status |
|---:|---|---|---|---|
| 146 | General Setting | `schsettings` | — | Pending |
| 147 | Session Setting | `sessions` | `/academics/sessions` | Mapped; full feature parity unverified |
| 148 | Notification Setting | `admin/notification/setting` | — | Pending |
| 149 | SMS Setting | `smsconfig` | — | Pending |
| 150 | Email Setting | `emailconfig` | — | Pending |
| 151 | Payment Methods | `admin/paymentsettings` | — | Pending |
| 152 | Print Header Footer | `admin/print_headerfooter` | — | Pending |
| 153 | Front CMS Setting | `admin/frontcms` | — | Pending |
| 154 | Roles Permissions | `admin/roles` | Permissions modal (read-only) | Mapped; full feature parity unverified |
| 155 | Backup Restore | `admin/admin/backup` | — | Pending |
| 157 | Languages | `admin/language` | — | Pending |
| 184 | Currency | `admin/currency` | — | Pending |
| 156 | Users | `admin/users` | — | Pending |
| 219 | Addons | `admin/addons` | — | Pending |
| 158 | Modules | `admin/module` | — | Pending |
| 159 | Custom Fields | `admin/customfield` | — | Pending |
| 160 | Captcha Setting | `admin/captcha` | — | Pending |
| 161 | System Fields | `admin/systemfield` | — | Pending |
| 162 | Student Profile Update | `student/profilesetting` | — | Pending |
| 163 | Online Admission | `admin/onlineadmission/admissionsetting` | — | Pending |
| 164 | File Types | `admin/admin/filetype` | — | Pending |
| 166 | Sidebar Menu | `admin/sidemenu` | — | Pending |
| 165 | System Update | `admin/updater` | — | Pending |

## New Front Office setup

The legacy Setup Front Office page has four tabs: Purpose, Complaint Type, Source, Reference. The new Laravel controller/service/model uses existing visitors_purpose, complaint_type, source and reference tables. Each tab supports listing, search, create, edit, delete, validation and permission checks through the existing Office workspace. In-use reference labels cannot be renamed or deleted because historical records store the names directly; descriptions remain editable. No migrations, new production school records or external messages were created.

New resources: GET/POST /api/front-office/{purpose,complaint-types,sources,references}; PATCH/DELETE on /{id}. All are protected by the existing authenticated API group and setup_font_office permissions.

## Verified

- `node tools/verify-sidebar.cjs` from the project root: exact source inventory order/labels and destinations, 25/161 counts, mapped and pending states, all 77 working route references retained, restricted staff and parent navigation checks passed.
- TypeScript noEmit and ESLint for changed frontend files passed.
- Next.js production build: 94 generated pages, passed.
- FrontOfficeTest: 1 isolated SQLite test, 50 assertions, passed.
- Laravel Feature test suite: 31 tests, 967 assertions, passed on isolated in-memory SQLite. The final targeted StudentInformationTest (including the extra attendance history guard) passed 66 assertions; FrontOfficeOperationsTest covers all six new resources with 58 assertions.
- Unauthenticated live page redirected (307), API returned 401, and the targeted MySQL schema migration was verified (general_calls.follow_up_date nullable YES). No live record mutations or authenticated visual browser check were performed.

## Remaining development

All seven Front Office destinations are now mapped. The six operational pages support actual Laravel CRUD, search/filter/pagination, permission checks, details modals, toast notifications and delete confirmations. Enquiries have follow-up history and duplicate-phone warnings; visitors support staff and enrolled-student targets; postal and complaint attachments use private authenticated downloads. The original legacy upload types are limited to safe document/image types (5 MB), and enquiries with follow-ups are guarded against accidental cascade deletion. Complete feature-for-feature parity (including any legacy export controls and authenticated desktop/mobile visual behavior) still needs a comparative live review. Student Information now has all nine original destinations mapped, with tested core CRUD, disabled/active student workflow, multi-class assignment with history retention, guarded bulk deletion and basic online applicant review/enrollment. Complex legacy online applicant documents, custom-field transfers, fee assignment, portal credential provisioning, and remaining advanced admission fields/import/export still require separate parity work. Next, work through the remaining Fees Collection destinations and subsequent pending modules in source order, testing each legacy workflow before marking it mapped. Also verify every mapped feature against the original UI, not solely the presence of a page or API. When remapping a destination, update this report and run the reusable checker again.

- Latest Examinations checkpoint: 9/9 mapped; overall 64/161 mapped, 97 pending, 87 working route references, 25 supplemental destinations. See EXAMINATIONS_PARITY_REPORT.md.

- Attendance module checkpoint: 3/3 active destinations mapped; total 66/161 mapped, 95 pending, 89 working route references, 25 supplemental destinations. See ATTENDANCE_PARITY_REPORT.md.

- Online Examinations module checkpoint: 2/2 active destinations mapped; overall 68/161 mapped, 93 pending, 91 working route references, 25 supplemental destinations. See ONLINE_EXAMINATIONS_PARITY_REPORT.md.

- Lesson Plan checkpoint: all 5 active original destinations mapped; overall 73/161 mapped, 88 pending, 96 working route references and 25 supplemental destinations. See LESSON_PLAN_PARITY_REPORT.md.

- Annual Calendar: both original active items mapped; overall 75 mapped, 86 pending; 98 route references verified, 25 supplemental destinations.

- Human Resource: all 10 original active dropdowns mapped (Ratings and Disabled Staff added); overall 77 mapped, 84 pending; 100 routes verified with 25 extras.

- Communicate: all eight original active dropdowns mapped. Overall 81 mapped, 80 pending, 104 route refs verified and 25 supplemental.

- Download Center: 4 original active destinations mapped. Overall 85 mapped, 76 pending, 108 route references verified and 25 supplemental.

- Homework: both original staff dropdowns mapped; overall 87/161 mapped, 74 pending; 110 route refs verified. Student/parent My Homework portal restricted by original grant.
