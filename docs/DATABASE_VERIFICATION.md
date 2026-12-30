# Installer verification

Run `node tools/verify_database_schema.mjs` from the workspace. Static installer DDL only. No records or live schema inspected. A failed run exits nonzero and leaves this last successful snapshot unchanged.

~~~json
{
  "finalColumns": 2255,
  "tables": 196,
  "columns": 2254,
  "primary_keys": 195,
  "foreign_keys": 232,
  "unique_constraints": 2,
  "indexes": 258,
  "warnings": 0,
  "keyless": [
    "migrations"
  ],
  "additions": [
    "transfer_certificate_settings ADD `affiliation_no` VARCHAR(255) NULL DEFAULT NULL AFTER `tc_no_start`"
  ],
  "modifies": 194,
  "cycles": [],
  "conflicts": [
    "users",
    "sessions",
    "migrations"
  ],
  "errors": 0
}
~~~

Compared ordered columns, definitions, parsed attributes, engine, charset, collation, primary columns and complete secondary, unique and foreign clauses including actions. Checked local columns, FK names, child index prefixes, referenced candidate keys, arity and matching types. Cycles include self references and mutually reachable groups. Laravel names checked against installed migrations and repository config.

## Creation waves

Apply in order. Defer internal cycle constraints until every member exists. Names are original, before conflict resolution.

1. `addons`, `api_session`, `attendence_type`, `books`, `captcha`, `categories`, `certificates`, `classes`, `complaint`, `complaint_type`, `content_types`, `cumulative_fine`, `currencies`, `custom_fields`, `department`, `disable_reason`, `dispatch_receive`, `email_config`, `email_template`, `email_template_attachment`, `enquiry_type`, `exam_groups`, `expense_head`, `fee_groups`, `fee_receipt_no`, `fees_reminder`, `feetype`, `filetypes`, `front_cms_media_gallery`, `front_cms_menus`, `front_cms_pages`, `front_cms_programs`, `front_cms_settings`, `general_calls`, `google_drive_setting`, `grades`, `holiday_type`, `hostel`, `id_card`, `income_head`, `item_category`, `item_store`, `item_supplier`, `languages`, `leave_types`, `libarary_members`, `logs`, `mark_divisions`, `messages`, `migrations`, `notification_setting`, `online_admission_fields`, `payment_settings`, `permission_group`, `pickup_point`, `print_headerfooter`, `reference`, `resume_additional_fields_settings`, `resume_settings_fields`, `roles`, `room_types`, `sch_settings`, `school_houses`, `sections`, `sessions`, `sms_config`, `sms_template`, `source`, `staff_attendance_type`, `staff_attendence_schedules`, `staff_designation`, `staff_id_card`, `staff_payroll`, `student_attendence_schedules`, `student_dashboard_settings`, `student_doc`, `student_edit_fields`, `student_educational_details`, `student_refrence`, `student_skills_detail`, `student_work_experience`, `students`, `subjects`, `template_admitcards`, `template_marksheets`, `transfer_certificate_fields`, `transfer_certificate_no`, `transfer_certificate_settings`, `transport_route`, `users`, `users_authentication`, `vehicles`, `visitors_purpose`
2. `addon_versions`, `alumni_events`, `alumni_students`, `annual_calendar`, `book_issues`, `class_sections`, `custom_field_values`, `email_attachments`, `events`, `exam_group_class_batch_exams`, `exams`, `expenses`, `fee_session_groups`, `feemasters`, `fees_discounts`, `front_cms_menu_items`, `front_cms_page_contents`, `front_cms_program_photos`, `hostel_rooms`, `income`, `item`, `online_admission_custom_field_value`, `onlineexam`, `permission_category`, `permission_student`, `route_pickup_point`, `sidebar_menus`, `staff`, `student_timeline`, `subject_groups`, `transport_feemaster`, `vehicle_routes`
3. `chat_users`, `class_section_times`, `class_teacher`, `contents`, `enquiry`, `exam_group_class_batch_exam_subjects`, `exam_group_exam_connections`, `exam_schedules`, `fee_groups_feetype`, `item_issue`, `item_stock`, `online_admissions`, `questions`, `roles_permissions`, `send_notification`, `share_contents`, `sidebar_sub_menus`, `staff_attendance`, `staff_leave_details`, `staff_leave_request`, `staff_payslip`, `staff_rating`, `staff_roles`, `staff_timeline`, `student_session`, `subject_group_class_sections`, `subject_group_subjects`, `upload_contents`, `userlog`, `video_tutorial`
4. `chat_connections`, `content_for`, `daily_assignment`, `exam_group_class_batch_exam_students`, `exam_group_students`, `follow_up`, `gateway_ins`, `homework`, `lesson`, `notification_roles`, `online_admission_payment`, `onlineexam_questions`, `onlineexam_students`, `payslip_allowance`, `read_notification`, `share_content_for`, `share_upload_contents`, `student_applyleave`, `student_attendences`, `student_fees`, `student_fees_discounts`, `student_fees_master`, `student_transport_fees`, `subject_timetable`, `video_tutorial_class_sections`, `visitors_book`
5. `chat_messages`, `exam_group_exam_results`, `gateway_ins_response`, `homework_evaluation`, `offline_fees_payments`, `onlineexam_attempts`, `onlineexam_student_results`, `student_fees_deposite`, `student_fees_processing`, `student_subject_attendances`, `submit_assignment`, `topic`
6. `student_applied_discounts`, `subject_syllabus`
7. `lesson_plan_forum`

## Final DDL overlay

JSON matches CREATE columns plus ADD constraints. Apply AUTO_INCREMENT to each column below for final installer semantics. Explicit installer counters are metadata only. Recalculate after import.

| Table | Column | Counter |
|---|---|---|
| addons | id | 11 |
| addon_versions | id | default |
| alumni_events | id | default |
| alumni_students | id | default |
| annual_calendar | id | default |
| api_session | id | default |
| attendence_type | id | 7 |
| books | id | default |
| book_issues | id | default |
| captcha | id | 6 |
| categories | id | default |
| certificates | id | 2 |
| chat_connections | id | default |
| chat_messages | id | default |
| chat_users | id | default |
| classes | id | default |
| class_sections | id | default |
| class_section_times | id | default |
| class_teacher | id | default |
| complaint | id | default |
| complaint_type | id | default |
| contents | id | default |
| content_for | id | default |
| content_types | id | default |
| cumulative_fine | id | default |
| currencies | id | 180 |
| custom_fields | id | default |
| custom_field_values | id | default |
| daily_assignment | id | default |
| department | id | default |
| disable_reason | id | default |
| dispatch_receive | id | default |
| email_attachments | id | default |
| email_config | id | 2 |
| email_template | id | default |
| email_template_attachment | id | default |
| enquiry | id | default |
| enquiry_type | id | default |
| events | id | default |
| exams | id | default |
| exam_groups | id | default |
| exam_group_class_batch_exams | id | default |
| exam_group_class_batch_exam_students | id | default |
| exam_group_class_batch_exam_subjects | id | default |
| exam_group_exam_connections | id | default |
| exam_group_exam_results | id | default |
| exam_group_students | id | default |
| exam_schedules | id | default |
| expenses | id | default |
| expense_head | id | default |
| feemasters | id | default |
| fees_discounts | id | default |
| fees_reminder | id | 5 |
| feetype | id | default |
| fee_groups | id | default |
| fee_groups_feetype | id | default |
| fee_receipt_no | id | default |
| fee_session_groups | id | default |
| filetypes | id | 2 |
| follow_up | id | default |
| front_cms_media_gallery | id | default |
| front_cms_menus | id | 3 |
| front_cms_menu_items | id | 5 |
| front_cms_pages | id | 5 |
| front_cms_page_contents | id | default |
| front_cms_programs | id | default |
| front_cms_program_photos | id | default |
| front_cms_settings | id | 2 |
| gateway_ins | id | default |
| gateway_ins_response | id | default |
| general_calls | id | default |
| google_drive_setting | id | 2 |
| grades | id | default |
| holiday_type | id | 4 |
| homework | id | default |
| homework_evaluation | id | default |
| hostel | id | default |
| hostel_rooms | id | default |
| id_card | id | 3 |
| income | id | default |
| income_head | id | default |
| item | id | default |
| item_category | id | default |
| item_issue | id | default |
| item_stock | id | default |
| item_store | id | default |
| item_supplier | id | default |
| languages | id | 95 |
| leave_types | id | default |
| lesson | id | default |
| lesson_plan_forum | id | default |
| libarary_members | id | default |
| logs | id | default |
| mark_divisions | id | default |
| messages | id | default |
| notification_roles | id | default |
| notification_setting | id | 23 |
| offline_fees_payments | id | default |
| onlineexam | id | default |
| onlineexam_attempts | id | default |
| onlineexam_questions | id | default |
| onlineexam_students | id | default |
| onlineexam_student_results | id | default |
| online_admissions | id | default |
| online_admission_custom_field_value | id | default |
| online_admission_fields | id | 42 |
| online_admission_payment | id | default |
| payment_settings | id | default |
| payslip_allowance | id | default |
| permission_category | id | 295 |
| permission_group | id | 32 |
| permission_student | id | 26 |
| pickup_point | id | default |
| print_headerfooter | id | 7 |
| questions | id | default |
| read_notification | id | default |
| reference | id | default |
| resume_additional_fields_settings | id | 6 |
| resume_settings_fields | id | 36 |
| roles | id | 8 |
| roles_permissions | id | 1487 |
| room_types | id | default |
| route_pickup_point | id | default |
| school_houses | id | default |
| sections | id | default |
| send_notification | id | default |
| sessions | id | 26 |
| share_contents | id | default |
| share_content_for | id | default |
| share_upload_contents | id | default |
| sidebar_menus | id | 38 |
| sidebar_sub_menus | id | 231 |
| sms_config | id | default |
| sms_template | id | default |
| source | id | default |
| staff | id | default |
| staff_attendance | id | default |
| staff_attendance_type | id | 7 |
| staff_attendence_schedules | id | default |
| staff_designation | id | default |
| staff_id_card | id | 3 |
| staff_leave_details | id | default |
| staff_leave_request | id | default |
| staff_payroll | id | default |
| staff_payslip | id | default |
| staff_rating | id | default |
| staff_roles | id | default |
| staff_timeline | id | default |
| students | id | default |
| student_applied_discounts | id | default |
| student_applyleave | id | default |
| student_attendences | id | default |
| student_attendence_schedules | id | default |
| student_dashboard_settings | id | 9 |
| student_doc | id | default |
| student_edit_fields | id | default |
| student_educational_details | id | default |
| student_fees | id | default |
| student_fees_deposite | id | default |
| student_fees_discounts | id | default |
| student_fees_master | id | default |
| student_fees_processing | id | default |
| student_refrence | id | default |
| student_session | id | default |
| student_skills_detail | id | default |
| student_subject_attendances | id | default |
| student_timeline | id | default |
| student_transport_fees | id | default |
| student_work_experience | id | default |
| subjects | id | default |
| subject_groups | id | default |
| subject_group_class_sections | id | default |
| subject_group_subjects | id | default |
| subject_syllabus | id | default |
| subject_timetable | id | default |
| submit_assignment | id | default |
| template_admitcards | id | 2 |
| template_marksheets | id | 2 |
| topic | id | default |
| transfer_certificate_fields | id | 42 |
| transfer_certificate_no | id | default |
| transfer_certificate_settings | id | 2 |
| transport_feemaster | id | default |
| transport_route | id | default |
| upload_contents | id | default |
| userlog | id | default |
| users | id | default |
| users_authentication | id | default |
| vehicles | id | default |
| vehicle_routes | id | default |
| video_tutorial | id | default |
| video_tutorial_class_sections | id | default |
| visitors_book | id | default |
| visitors_purpose | id | default |
