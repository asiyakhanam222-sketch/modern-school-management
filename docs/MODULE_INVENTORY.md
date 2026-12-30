# Module Inventory

Status definitions follow the requested lifecycle. All discovered modules are **Audited** only as inventory candidates; functionality is not verified yet.

| Module / domain | Evidence | Status |
|---|---|---|
| Authentication, users, roles, permissions, audit | User_model, Role_model, Rolepermission_model, Userpermission_model, Audit_model, Userlog_model | Audited |
| Student information, admission, sessions, promotion candidates | Student_model, Studentsession_model, online_admissions tables, student views/controllers | Audited |
| Academics, classes, sections, subjects, timetable, syllabus | Class/Section/Subject/Timetable/Syllabus models | Audited |
| Attendance (student, subject, staff, biometric) | attendance models; Biometric controller | Audited |
| Fees, discounts, receipts, reminders, offline payments, gateways | fee models, Paymentsetting_model, OfflinePayment_model, gateway tables | Audited |
| Income, expenses, finance reports | Income/Expense models, Financereports controller | Audited |
| Exams, marks, grades, admit cards, marksheets, online exam | Exam*, Mark*, Admitcard/Marksheet models | Audited |
| HR, staff, payroll, leave, staff attendance | Staff/Payroll/Leave models | Audited |
| Front office: enquiry, visitors, calls, complaints, dispatch | Enquiry/Visitors/General_call/Complaint/Dispatch models | Audited |
| Homework, assignments, lesson plans | Homework/Lessonplan models and tables | Audited |
| Library, inventory | Book/Bookissue/Item* models | Audited |
| Transport, hostel | Route/Vehicle/Transportfee/Hostel models | Audited |
| Communication, chat, notifications, email, SMS | Chat/Message/Notification/Emailconfig/Smsconfig models and libraries | Audited |
| Downloads/content, video tutorials | Uploadcontent/Sharecontent/Video_tutorial models | Audited |
| Certificates, ID cards, transfer certificates | Certificate/Generatecertificate/Generateidcard/Transfercertificate models | Audited |
| Front CMS, alumni, calendar, custom fields | Cms*, Alumni, Calendar, Customfield models | Audited |
| Reports, settings, addons, API/webhooks, cron | Report/Schsettings/Addons models; Cron/Webhooks controllers | Audited |

Inventory is provisional until controller methods, nested views, permission checks and SQL workflows are mapped.
