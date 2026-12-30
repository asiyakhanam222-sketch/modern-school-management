# Legacy Database Schema

Source: `smart_school_src/application/controllers/install/database.sql`

## Verified installer state

The inventory below describes CREATE columns and extracted keys. The final schema has **2,255 columns**. Apply the [194 AUTO_INCREMENT changes](DATABASE_VERIFICATION.md#final-ddl-overlay) in place of the initial flags below. The installer also adds transfer_certificate_settings.affiliation_no as nullable VARCHAR(255) DEFAULT NULL after tc_no_start. The original JSON remains unchanged. Only migrations lacks a primary key. See [implicit links](KNOWN_ISSUES.md) and [migration plan](DATABASE_MIGRATION_PLAN.md).

## Extraction summary

- Table definitions: 196
- Columns: 2254
- Tables with primary keys: 195
- Foreign key constraints: 232
- Unique constraints: 2
- Secondary indexes: 258
- Parsing warnings: 0
- Unmatched ALTER constraints: 0

Columns retain their original SQL definition in JSON. Inline definitions and constraints added with ALTER TABLE are included.

## `addons`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `product_id` | `int` | no | — | no |
| `image` | `text` | no | — | no |
| `name` | `varchar(500)` | yes | NULL | no |
| `config_name` | `varchar(200)` | no | '' | no |
| `short_name` | `varchar(100)` | no | — | no |
| `directory` | `varchar(500)` | no | — | no |
| `description` | `text` | yes | — | no |
| `price` | `decimal(10,2)` | no | '0.00' | no |
| `current_version` | `varchar(50)` | yes | NULL | no |
| `article_link` | `text` | no | — | no |
| `installation_by` | `int` | yes | NULL | no |
| `uninstall_version` | `varchar(50)` | yes | NULL | no |
| `unistall_by` | `int` | yes | NULL | no |
| `addon_prod` | `text` | yes | — | no |
| `addon_ver` | `text` | yes | — | no |
| `last_update` | `datetime` | yes | NULL | no |
| `current_stage` | `int` | no | '0' | no |
| `product_order` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `addon_versions`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `addon_id` | `int` | yes | NULL | no |
| `version` | `varchar(10)` | yes | NULL | no |
| `version_order` | `int` | yes | NULL | no |
| `folder_path` | `text` | yes | — | no |
| `sort_description` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `addon_versions_ibfk_1` (`addon_id`) → `addons` (`id`)

Unique constraints:
- None declared

Indexes:
- `addon_id` (`addon_id`)

## `alumni_events`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `title` | `text` | no | — | no |
| `event_for` | `varchar(100)` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `class_id` | `int` | yes | NULL | no |
| `section` | `varchar(255)` | no | — | no |
| `from_date` | `datetime` | no | — | no |
| `to_date` | `datetime` | no | — | no |
| `note` | `text` | no | — | no |
| `photo` | `text` | yes | — | no |
| `is_active` | `int` | no | — | no |
| `event_notification_message` | `text` | no | — | no |
| `show_onwebsite` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `alumni_events_ibfk_1` (`session_id`) → `sessions` (`id`)
- `alumni_events_ibfk_2` (`class_id`) → `classes` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)
- `class_id` (`class_id`)

## `alumni_students`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_id` | `int` | no | — | no |
| `current_email` | `varchar(255)` | no | — | no |
| `current_phone` | `varchar(255)` | no | — | no |
| `occupation` | `text` | no | — | no |
| `address` | `text` | no | — | no |
| `photo` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `alumni_students_ibfk_1` (`student_id`) → `students` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_id` (`student_id`)

## `annual_calendar`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `holiday_type` | `int` | no | — | no |
| `from_date` | `datetime` | yes | NULL | no |
| `to_date` | `datetime` | yes | NULL | no |
| `description` | `text` | no | — | no |
| `is_active` | `int` | no | '1' | no |
| `holiday_color` | `varchar(200)` | no | — | no |
| `front_site` | `int` | no | '0' | no |
| `created_by` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `annual_calendar_ibfk_1` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)

## `api_session`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `params` | `text` | no | — | no |
| `createdat` | `timestamp` | yes | NULL | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `attendence_type`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `type` | `varchar(50)` | yes | NULL | no |
| `key_value` | `varchar(50)` | no | — | no |
| `long_lang_name` | `varchar(250)` | yes | NULL | no |
| `long_name_style` | `varchar(250)` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `for_qr_attendance` | `int` | no | '1' | no |
| `for_schedule` | `int` | no | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `books`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `book_title` | `varchar(100)` | no | — | no |
| `book_no` | `varchar(50)` | no | — | no |
| `isbn_no` | `varchar(100)` | no | — | no |
| `subject` | `varchar(100)` | yes | NULL | no |
| `rack_no` | `varchar(100)` | no | — | no |
| `publish` | `varchar(100)` | yes | NULL | no |
| `author` | `varchar(100)` | yes | NULL | no |
| `qty` | `int` | yes | NULL | no |
| `perunitcost` | `decimal(10,2)` | yes | NULL | no |
| `postdate` | `date` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `available` | `varchar(10)` | yes | 'yes' | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `book_issues`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `book_id` | `int` | no | — | no |
| `member_id` | `int` | yes | NULL | no |
| `duereturn_date` | `date` | yes | NULL | no |
| `return_date` | `date` | yes | NULL | no |
| `issue_date` | `date` | yes | NULL | no |
| `is_returned` | `int` | yes | '0' | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `book_issues_ibfk_1` (`book_id`) → `books` (`id`)
- `book_issues_ibfk_2` (`member_id`) → `libarary_members` (`id`)

Unique constraints:
- None declared

Indexes:
- `book_id` (`book_id`)
- `member_id` (`member_id`)

## `captcha`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(250)` | no | — | no |
| `status` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `categories`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `category` | `varchar(100)` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `certificates`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `certificate_name` | `varchar(100)` | no | — | no |
| `certificate_text` | `text` | no | — | no |
| `left_header` | `varchar(100)` | no | — | no |
| `center_header` | `varchar(100)` | no | — | no |
| `right_header` | `varchar(100)` | no | — | no |
| `left_footer` | `varchar(100)` | no | — | no |
| `right_footer` | `varchar(100)` | no | — | no |
| `center_footer` | `varchar(100)` | no | — | no |
| `background_image` | `text` | yes | — | no |
| `created_for` | `tinyint(1)` | no | — | no |
| `status` | `tinyint(1)` | no | — | no |
| `header_height` | `int` | no | — | no |
| `content_height` | `int` | no | — | no |
| `footer_height` | `int` | no | — | no |
| `content_width` | `int` | no | — | no |
| `enable_student_image` | `tinyint(1)` | no | — | no |
| `enable_image_height` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `chat_connections`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `chat_user_one` | `int` | no | — | no |
| `chat_user_two` | `int` | no | — | no |
| `ip` | `varchar(30)` | yes | NULL | no |
| `time` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `chat_connections_ibfk_1` (`chat_user_one`) → `chat_users` (`id`)
- `chat_connections_ibfk_2` (`chat_user_two`) → `chat_users` (`id`)

Unique constraints:
- None declared

Indexes:
- `chat_user_one` (`chat_user_one`)
- `chat_user_two` (`chat_user_two`)

## `chat_messages`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `message` | `text` | yes | — | no |
| `chat_user_id` | `int` | no | — | no |
| `ip` | `varchar(30)` | no | — | no |
| `time` | `int` | no | — | no |
| `is_first` | `int` | yes | '0' | no |
| `is_read` | `int` | no | '0' | no |
| `chat_connection_id` | `int` | no | — | no |
| `created_at` | `datetime` | yes | NULL | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `chat_messages_ibfk_1` (`chat_user_id`) → `chat_users` (`id`)
- `chat_messages_ibfk_2` (`chat_connection_id`) → `chat_connections` (`id`)

Unique constraints:
- None declared

Indexes:
- `chat_user_id` (`chat_user_id`)
- `chat_connection_id` (`chat_connection_id`)

## `chat_users`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `user_type` | `varchar(20)` | yes | NULL | no |
| `staff_id` | `int` | yes | NULL | no |
| `student_id` | `int` | yes | NULL | no |
| `create_staff_id` | `int` | yes | NULL | no |
| `create_student_id` | `int` | yes | NULL | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `chat_users_ibfk_1` (`staff_id`) → `staff` (`id`)
- `chat_users_ibfk_2` (`student_id`) → `students` (`id`)
- `chat_users_ibfk_3` (`create_staff_id`) → `staff` (`id`)
- `chat_users_ibfk_4` (`create_student_id`) → `students` (`id`)

Unique constraints:
- None declared

Indexes:
- `staff_id` (`staff_id`)
- `student_id` (`student_id`)
- `create_staff_id` (`create_staff_id`)
- `create_student_id` (`create_student_id`)

## `classes`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `class` | `varchar(60)` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `class_sections`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `class_id` | `int` | yes | NULL | no |
| `section_id` | `int` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `class_sections_ibfk_1` (`class_id`) → `classes` (`id`)
- `class_sections_ibfk_2` (`section_id`) → `sections` (`id`)

Unique constraints:
- None declared

Indexes:
- `class_id` (`class_id`)
- `section_id` (`section_id`)

## `class_section_times`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `class_section_id` | `int` | yes | NULL | no |
| `time` | `time` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `class_section_times_ibfk_1` (`class_section_id`) → `class_sections` (`id`)

Unique constraints:
- None declared

Indexes:
- `class_section_id` (`class_section_id`)

## `class_teacher`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | no | — | no |
| `class_id` | `int` | no | — | no |
| `section_id` | `int` | no | — | no |
| `staff_id` | `int` | no | — | no |

Primary key: `id`

Foreign keys:
- `class_teacher_ibfk_1` (`class_id`) → `classes` (`id`)
- `class_teacher_ibfk_2` (`section_id`) → `sections` (`id`)
- `class_teacher_ibfk_3` (`session_id`) → `sessions` (`id`)
- `class_teacher_ibfk_4` (`staff_id`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `class_id` (`class_id`)
- `section_id` (`section_id`)
- `session_id` (`session_id`)
- `staff_id` (`staff_id`)

## `complaint`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `complaint_type` | `varchar(255)` | no | — | no |
| `source` | `varchar(255)` | no | — | no |
| `name` | `varchar(100)` | no | — | no |
| `contact` | `varchar(15)` | no | — | no |
| `email` | `varchar(200)` | no | — | no |
| `date` | `date` | no | — | no |
| `description` | `text` | no | — | no |
| `action_taken` | `varchar(200)` | no | — | no |
| `assigned` | `varchar(50)` | no | — | no |
| `note` | `text` | no | — | no |
| `image` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `complaint_type`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `complaint_type` | `varchar(100)` | no | — | no |
| `description` | `text` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `contents`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `title` | `varchar(100)` | yes | NULL | no |
| `type` | `varchar(50)` | yes | NULL | no |
| `is_public` | `varchar(10)` | yes | 'No' | no |
| `class_id` | `int` | yes | NULL | no |
| `cls_sec_id` | `int` | yes | NULL | no |
| `file` | `varchar(250)` | yes | NULL | no |
| `date` | `date` | no | — | no |
| `note` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_by` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `contents_ibfk_1` (`created_by`) → `staff` (`id`)
- `contents_ibfk_2` (`class_id`) → `classes` (`id`)
- `contents_ibfk_3` (`cls_sec_id`) → `class_sections` (`id`)

Unique constraints:
- None declared

Indexes:
- `created_by` (`created_by`)
- `class_id` (`class_id`)
- `cls_sec_id` (`cls_sec_id`)

## `content_for`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `role` | `varchar(50)` | yes | NULL | no |
| `content_id` | `int` | yes | NULL | no |
| `user_id` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `content_for_ibfk_1` (`content_id`) → `contents` (`id`)
- `content_for_ibfk_2` (`user_id`) → `users` (`id`)

Unique constraints:
- None declared

Indexes:
- `content_id` (`content_id`)
- `user_id` (`user_id`)

## `content_types`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(200)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `is_active` | `int` | yes | '1' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `cumulative_fine`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `overdue_day` | `int` | no | — | no |
| `fine_amount` | `decimal(10,2)` | no | — | no |
| `fee_groups_feetype_id` | `int` | no | — | no |
| `fee_session_group_id` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `currencies`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(100)` | yes | NULL | no |
| `short_name` | `varchar(100)` | yes | NULL | no |
| `symbol` | `varchar(10)` | yes | NULL | no |
| `base_price` | `varchar(10)` | no | '1' | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `custom_fields`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(255)` | yes | NULL | no |
| `belong_to` | `varchar(100)` | yes | NULL | no |
| `type` | `varchar(100)` | yes | NULL | no |
| `bs_column` | `int` | yes | NULL | no |
| `validation` | `int` | yes | '0' | no |
| `field_values` | `text` | yes | — | no |
| `show_table` | `varchar(100)` | yes | NULL | no |
| `visible_on_table` | `int` | no | — | no |
| `weight` | `int` | yes | NULL | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- `idx_name` (`name`)
- `idx_belong_to` (`belong_to`)
- `idx_type` (`type`)
- `idx_visible_on_table` (`visible_on_table`)
- `idx_weight` (`weight`)
- `idx_field_values` (`field_values`)

## `custom_field_values`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `belong_table_id` | `int` | yes | NULL | no |
| `custom_field_id` | `int` | yes | NULL | no |
| `field_value` | `varchar(500)` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `custom_field_values_ibfk_1` (`custom_field_id`) → `custom_fields` (`id`)

Unique constraints:
- None declared

Indexes:
- `custom_field_id` (`custom_field_id`)
- `idx_belong_table_id` (`belong_table_id`)
- `idx_field_value` (`field_value`)

## `daily_assignment`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_session_id` | `int` | no | — | no |
| `subject_group_subject_id` | `int` | no | — | no |
| `title` | `varchar(255)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `attachment` | `text` | yes | — | no |
| `evaluated_by` | `int` | yes | NULL | no |
| `date` | `date` | yes | NULL | no |
| `evaluation_date` | `date` | yes | NULL | no |
| `remark` | `text` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `daily_assignment_ibfk_1` (`student_session_id`) → `student_session` (`id`)
- `daily_assignment_ibfk_2` (`evaluated_by`) → `staff` (`id`)
- `daily_assignment_ibfk_3` (`subject_group_subject_id`) → `subject_group_subjects` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_session_id` (`student_session_id`)
- `evaluated_by` (`evaluated_by`)
- `subject_group_subject_id` (`subject_group_subject_id`)

## `department`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `department_name` | `varchar(200)` | no | — | no |
| `is_active` | `varchar(100)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `disable_reason`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `reason` | `varchar(255)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `dispatch_receive`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `reference_no` | `varchar(50)` | no | — | no |
| `to_title` | `varchar(100)` | no | — | no |
| `type` | `varchar(10)` | no | — | no |
| `address` | `varchar(500)` | no | — | no |
| `note` | `varchar(500)` | no | — | no |
| `from_title` | `varchar(200)` | no | — | no |
| `date` | `date` | yes | NULL | no |
| `image` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `email_attachments`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `message_id` | `int` | no | — | no |
| `directory` | `text` | no | — | no |
| `attachment` | `text` | no | — | no |
| `attachment_name` | `varchar(200)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `email_attachments_ibfk_1` (`message_id`) → `messages` (`id`)

Unique constraints:
- None declared

Indexes:
- `message_id` (`message_id`)

## `email_config`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int UNSIGNED` | no | — | no |
| `email_type` | `varchar(100)` | yes | NULL | no |
| `smtp_server` | `varchar(100)` | yes | NULL | no |
| `smtp_port` | `varchar(100)` | yes | NULL | no |
| `smtp_email` | `varchar(255)` | yes | NULL | no |
| `smtp_username` | `varchar(100)` | yes | NULL | no |
| `smtp_password` | `varchar(100)` | yes | NULL | no |
| `ssl_tls` | `varchar(100)` | yes | NULL | no |
| `smtp_auth` | `varchar(10)` | no | — | no |
| `api_key` | `varchar(255)` | yes | NULL | no |
| `api_secret` | `varchar(255)` | yes | NULL | no |
| `region` | `varchar(255)` | yes | NULL | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `email_template`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `title` | `varchar(100)` | no | — | no |
| `message` | `text` | no | — | no |
| `created_at` | `date` | no | — | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `email_template_attachment`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `email_template_id` | `int` | no | — | no |
| `attachment` | `text` | no | — | no |
| `attachment_name` | `text` | no | — | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `enquiry`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(100)` | no | — | no |
| `contact` | `varchar(20)` | no | — | no |
| `address` | `text` | no | — | no |
| `reference` | `varchar(20)` | no | — | no |
| `date` | `date` | no | — | no |
| `description` | `varchar(500)` | no | — | no |
| `follow_up_date` | `date` | no | — | no |
| `note` | `text` | no | — | no |
| `source` | `varchar(50)` | no | — | no |
| `email` | `varchar(50)` | yes | NULL | no |
| `assigned` | `int` | yes | NULL | no |
| `class_id` | `int` | yes | NULL | no |
| `no_of_child` | `varchar(11)` | yes | NULL | no |
| `status` | `varchar(100)` | no | — | no |
| `created_by` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `enquiry_ibfk_2` (`created_by`) → `staff` (`id`)
- `enquiry_ibfk_3` (`assigned`) → `staff` (`id`)
- `enquiry_ibfk_4` (`class_id`) → `classes` (`id`)

Unique constraints:
- None declared

Indexes:
- `created_by` (`created_by`)
- `assigned` (`assigned`)
- `enquiry_ibfk_4` (`class_id`)

## `enquiry_type`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `enquiry_type` | `varchar(100)` | no | — | no |
| `description` | `text` | no | — | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `events`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `event_title` | `varchar(200)` | no | — | no |
| `event_description` | `text` | no | — | no |
| `start_date` | `datetime` | no | — | no |
| `end_date` | `datetime` | no | — | no |
| `event_type` | `varchar(100)` | no | — | no |
| `event_color` | `varchar(200)` | no | — | no |
| `event_for` | `varchar(100)` | no | — | no |
| `role_id` | `int` | yes | NULL | no |
| `is_active` | `varchar(100)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `events_ibfk_1` (`role_id`) → `roles` (`id`)

Unique constraints:
- None declared

Indexes:
- `role_id` (`role_id`)

## `exams`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(200)` | yes | NULL | no |
| `sesion_id` | `int` | no | — | no |
| `note` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `exams_ibfk_1` (`sesion_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `sesion_id` (`sesion_id`)

## `exam_groups`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(250)` | yes | NULL | no |
| `exam_type` | `varchar(250)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `is_active` | `int` | yes | '1' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `exam_group_class_batch_exams`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `exam` | `varchar(250)` | yes | NULL | no |
| `passing_percentage` | `decimal(10,2)` | yes | NULL | no |
| `session_id` | `int` | no | — | no |
| `date_from` | `date` | yes | NULL | no |
| `date_to` | `date` | yes | NULL | no |
| `exam_group_id` | `int` | yes | NULL | no |
| `use_exam_roll_no` | `int` | no | '1' | no |
| `is_publish` | `int` | yes | '0' | no |
| `is_rank_generated` | `int` | no | '0' | no |
| `description` | `text` | yes | — | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `exam_group_class_batch_exams_ibfk_1` (`exam_group_id`) → `exam_groups` (`id`)
- `exam_group_class_batch_exams_ibfk_2` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `exam_group_id` (`exam_group_id`)
- `exam_group_class_batch_exams_ibfk_2` (`session_id`)

## `exam_group_class_batch_exam_students`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `exam_group_class_batch_exam_id` | `int` | no | — | no |
| `student_id` | `int` | no | — | no |
| `student_session_id` | `int` | no | — | no |
| `roll_no` | `int` | yes | NULL | no |
| `teacher_remark` | `text` | yes | — | no |
| `rank` | `int` | no | '0' | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `exam_group_class_batch_exam_students_ibfk_1` (`exam_group_class_batch_exam_id`) → `exam_group_class_batch_exams` (`id`)
- `exam_group_class_batch_exam_students_ibfk_2` (`student_id`) → `students` (`id`)
- `exam_group_class_batch_exam_students_ibfk_3` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `exam_group_class_batch_exam_id` (`exam_group_class_batch_exam_id`)
- `student_id` (`student_id`)
- `student_session_id` (`student_session_id`)

## `exam_group_class_batch_exam_subjects`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `exam_group_class_batch_exams_id` | `int` | yes | NULL | no |
| `subject_id` | `int` | no | — | no |
| `date_from` | `date` | no | — | no |
| `time_from` | `time` | no | — | no |
| `duration` | `varchar(50)` | no | — | no |
| `room_no` | `varchar(100)` | yes | NULL | no |
| `max_marks` | `decimal(10,2)` | yes | NULL | no |
| `min_marks` | `decimal(10,2)` | yes | NULL | no |
| `credit_hours` | `decimal(10,2)` | yes | '0.00' | no |
| `date_to` | `datetime` | yes | NULL | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `exam_group_class_batch_exam_subjects_ibfk_1` (`exam_group_class_batch_exams_id`) → `exam_group_class_batch_exams` (`id`)
- `exam_group_class_batch_exam_subjects_ibfk_2` (`subject_id`) → `subjects` (`id`)

Unique constraints:
- None declared

Indexes:
- `exam_group_class_batch_exams_id` (`exam_group_class_batch_exams_id`)
- `subject_id` (`subject_id`)

## `exam_group_exam_connections`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `exam_group_id` | `int` | yes | NULL | no |
| `exam_group_class_batch_exams_id` | `int` | yes | NULL | no |
| `exam_weightage` | `decimal(10,2)` | yes | '0.00' | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `exam_group_exam_connections_ibfk_1` (`exam_group_id`) → `exam_groups` (`id`)
- `exam_group_exam_connections_ibfk_2` (`exam_group_class_batch_exams_id`) → `exam_group_class_batch_exams` (`id`)

Unique constraints:
- None declared

Indexes:
- `exam_group_id` (`exam_group_id`)
- `exam_group_class_batch_exams_id` (`exam_group_class_batch_exams_id`)

## `exam_group_exam_results`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `exam_group_class_batch_exam_student_id` | `int` | no | — | no |
| `exam_group_class_batch_exam_subject_id` | `int` | yes | NULL | no |
| `exam_group_student_id` | `int` | yes | NULL | no |
| `attendence` | `varchar(10)` | yes | NULL | no |
| `get_marks` | `decimal(10,2)` | yes | '0.00' | no |
| `note` | `text` | yes | — | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `datetime` | yes | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `exam_group_exam_results_ibfk_1` (`exam_group_class_batch_exam_subject_id`) → `exam_group_class_batch_exam_subjects` (`id`)
- `exam_group_exam_results_ibfk_2` (`exam_group_student_id`) → `exam_group_students` (`id`)
- `exam_group_exam_results_ibfk_3` (`exam_group_class_batch_exam_student_id`) → `exam_group_class_batch_exam_students` (`id`)

Unique constraints:
- None declared

Indexes:
- `exam_group_class_batch_exam_subject_id` (`exam_group_class_batch_exam_subject_id`)
- `exam_group_student_id` (`exam_group_student_id`)
- `exam_group_class_batch_exam_student_id` (`exam_group_class_batch_exam_student_id`)

## `exam_group_students`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `exam_group_id` | `int` | yes | NULL | no |
| `student_id` | `int` | yes | NULL | no |
| `student_session_id` | `int` | yes | NULL | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `exam_group_students_ibfk_1` (`exam_group_id`) → `exam_groups` (`id`)
- `exam_group_students_ibfk_2` (`student_id`) → `students` (`id`)
- `exam_group_students_ibfk_3` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `exam_group_id` (`exam_group_id`)
- `student_id` (`student_id`)
- `student_session_id` (`student_session_id`)

## `exam_schedules`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | no | — | no |
| `exam_id` | `int` | yes | NULL | no |
| `teacher_subject_id` | `int` | yes | NULL | no |
| `date_of_exam` | `date` | yes | NULL | no |
| `start_to` | `varchar(50)` | yes | NULL | no |
| `end_from` | `varchar(50)` | yes | NULL | no |
| `room_no` | `varchar(50)` | yes | NULL | no |
| `full_marks` | `int` | yes | NULL | no |
| `passing_marks` | `int` | yes | NULL | no |
| `note` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `exam_schedules_ibfk_1` (`session_id`) → `sessions` (`id`)
- `exam_schedules_ibfk_2` (`exam_id`) → `exams` (`id`)

Unique constraints:
- None declared

Indexes:
- `teacher_subject_id` (`teacher_subject_id`)
- `session_id` (`session_id`)
- `exam_id` (`exam_id`)

## `expenses`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `exp_head_id` | `int` | yes | NULL | no |
| `name` | `varchar(50)` | yes | NULL | no |
| `invoice_no` | `varchar(200)` | yes | NULL | no |
| `date` | `date` | yes | NULL | no |
| `amount` | `decimal(10,2)` | yes | NULL | no |
| `documents` | `text` | yes | — | no |
| `note` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'yes' | no |
| `is_deleted` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `datetime` | yes | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `expenses_ibfk_1` (`exp_head_id`) → `expense_head` (`id`)

Unique constraints:
- None declared

Indexes:
- `exp_head_id` (`exp_head_id`)

## `expense_head`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `exp_category` | `varchar(50)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'yes' | no |
| `is_deleted` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `feemasters`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `feetype_id` | `int` | no | — | no |
| `class_id` | `int` | yes | NULL | no |
| `amount` | `decimal(10,2)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `feemasters_ibfk_1` (`session_id`) → `sessions` (`id`)
- `feemasters_ibfk_2` (`feetype_id`) → `feetype` (`id`)
- `feemasters_ibfk_3` (`class_id`) → `classes` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)
- `feetype_id` (`feetype_id`)
- `class_id` (`class_id`)

## `fees_discounts`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `name` | `varchar(100)` | yes | NULL | no |
| `code` | `varchar(100)` | yes | NULL | no |
| `type` | `varchar(20)` | yes | NULL | no |
| `percentage` | `decimal(10,2)` | yes | NULL | no |
| `amount` | `decimal(10,2)` | yes | NULL | no |
| `discount_limit` | `int` | yes | NULL | no |
| `expire_date` | `date` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `fees_discounts_ibfk_1` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)

## `fees_reminder`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `reminder_type` | `varchar(10)` | yes | NULL | no |
| `day` | `int` | yes | NULL | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `datetime` | yes | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `feetype`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `is_system` | `int` | no | '0' | no |
| `feecategory_id` | `int` | yes | NULL | no |
| `type` | `varchar(50)` | yes | NULL | no |
| `code` | `varchar(100)` | no | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `description` | `text` | yes | — | no |
| `session_id` | `int` | yes | NULL | no |
| `student_session_id` | `int` | yes | NULL | no |
| `nature` | `varchar(255)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `datetime` | yes | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `fee_groups`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(200)` | yes | NULL | no |
| `is_system` | `int` | no | '0' | no |
| `description` | `text` | yes | — | no |
| `nature` | `varchar(255)` | no | — | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `fee_groups_feetype`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `fee_session_group_id` | `int` | yes | NULL | no |
| `fee_groups_id` | `int` | yes | NULL | no |
| `feetype_id` | `int` | yes | NULL | no |
| `session_id` | `int` | yes | NULL | no |
| `amount` | `decimal(10,2)` | yes | NULL | no |
| `fine_type` | `varchar(50)` | no | 'none' | no |
| `due_date` | `date` | yes | NULL | no |
| `fine_percentage` | `decimal(10,2)` | no | '0.00' | no |
| `fine_amount` | `decimal(10,2)` | no | '0.00' | no |
| `fine_per_day` | `int` | no | '0' | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `fee_groups_feetype_ibfk_1` (`fee_session_group_id`) → `fee_session_groups` (`id`)
- `fee_groups_feetype_ibfk_2` (`fee_groups_id`) → `fee_groups` (`id`)
- `fee_groups_feetype_ibfk_3` (`feetype_id`) → `feetype` (`id`)
- `fee_groups_feetype_ibfk_4` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `fee_session_group_id` (`fee_session_group_id`)
- `fee_groups_id` (`fee_groups_id`)
- `feetype_id` (`feetype_id`)
- `session_id` (`session_id`)

## `fee_receipt_no`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `payment` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `fee_session_groups`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `fee_groups_id` | `int` | yes | NULL | no |
| `session_id` | `int` | yes | NULL | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `fee_session_groups_ibfk_1` (`fee_groups_id`) → `fee_groups` (`id`)
- `fee_session_groups_ibfk_2` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `fee_groups_id` (`fee_groups_id`)
- `session_id` (`session_id`)

## `filetypes`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `file_extension` | `text` | yes | — | no |
| `file_mime` | `text` | yes | — | no |
| `file_size` | `int` | no | — | no |
| `image_extension` | `text` | yes | — | no |
| `image_mime` | `text` | yes | — | no |
| `image_size` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `follow_up`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `enquiry_id` | `int` | no | — | no |
| `date` | `date` | no | — | no |
| `next_date` | `date` | no | — | no |
| `response` | `text` | no | — | no |
| `note` | `text` | no | — | no |
| `followup_by` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `follow_up_ibfk_1` (`enquiry_id`) → `enquiry` (`id`)
- `follow_up_ibfk_2` (`followup_by`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `enquiry_id` (`enquiry_id`)
- `followup_by` (`followup_by`)

## `front_cms_media_gallery`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `image` | `text` | yes | — | no |
| `thumb_path` | `text` | yes | — | no |
| `dir_path` | `text` | yes | — | no |
| `img_name` | `text` | yes | — | no |
| `thumb_name` | `text` | yes | — | no |
| `file_type` | `text` | no | — | no |
| `file_size` | `varchar(100)` | no | — | no |
| `vid_url` | `text` | no | — | no |
| `vid_title` | `text` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `front_cms_menus`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `menu` | `varchar(100)` | yes | NULL | no |
| `slug` | `varchar(200)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `open_new_tab` | `int` | no | '0' | no |
| `ext_url` | `text` | no | — | no |
| `ext_url_link` | `text` | no | — | no |
| `publish` | `int` | no | '0' | no |
| `content_type` | `varchar(10)` | no | 'manual' | no |
| `is_active` | `varchar(10)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `front_cms_menu_items`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `menu_id` | `int` | no | — | no |
| `menu` | `varchar(100)` | yes | NULL | no |
| `page_id` | `int` | no | — | no |
| `parent_id` | `int` | no | — | no |
| `ext_url` | `text` | yes | — | no |
| `open_new_tab` | `int` | yes | '0' | no |
| `ext_url_link` | `text` | yes | — | no |
| `slug` | `varchar(200)` | yes | NULL | no |
| `weight` | `int` | yes | NULL | no |
| `publish` | `int` | no | '0' | no |
| `description` | `text` | yes | — | no |
| `is_active` | `varchar(10)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `front_cms_menu_items_ibfk_1` (`menu_id`) → `front_cms_menus` (`id`)

Unique constraints:
- None declared

Indexes:
- `menu_id` (`menu_id`)

## `front_cms_pages`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `page_type` | `varchar(10)` | no | 'manual' | no |
| `is_homepage` | `int` | yes | '0' | no |
| `title` | `varchar(250)` | yes | NULL | no |
| `url` | `varchar(250)` | yes | NULL | no |
| `type` | `varchar(50)` | yes | NULL | no |
| `slug` | `varchar(200)` | yes | NULL | no |
| `meta_title` | `text` | yes | — | no |
| `meta_description` | `text` | yes | — | no |
| `meta_keyword` | `text` | yes | — | no |
| `feature_image` | `text` | no | — | no |
| `description` | `longtext` | yes | — | no |
| `publish_date` | `date` | yes | NULL | no |
| `publish` | `int` | yes | '0' | no |
| `sidebar` | `int` | yes | '0' | no |
| `is_active` | `varchar(10)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `front_cms_page_contents`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `page_id` | `int` | yes | NULL | no |
| `content_type` | `varchar(50)` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `front_cms_page_contents_ibfk_1` (`page_id`) → `front_cms_pages` (`id`)

Unique constraints:
- None declared

Indexes:
- `page_id` (`page_id`)

## `front_cms_programs`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `type` | `varchar(50)` | yes | NULL | no |
| `slug` | `varchar(255)` | yes | NULL | no |
| `url` | `text` | yes | — | no |
| `title` | `varchar(200)` | yes | NULL | no |
| `date` | `date` | yes | NULL | no |
| `event_start` | `date` | yes | NULL | no |
| `event_end` | `date` | yes | NULL | no |
| `event_venue` | `text` | yes | — | no |
| `description` | `text` | yes | — | no |
| `is_active` | `varchar(10)` | yes | 'no' | no |
| `meta_title` | `text` | no | — | no |
| `meta_description` | `text` | no | — | no |
| `meta_keyword` | `text` | no | — | no |
| `feature_image` | `text` | no | — | no |
| `publish_date` | `date` | yes | NULL | no |
| `publish` | `varchar(10)` | yes | '0' | no |
| `sidebar` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `front_cms_program_photos`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `program_id` | `int` | yes | NULL | no |
| `media_gallery_id` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `front_cms_program_photos_ibfk_1` (`program_id`) → `front_cms_programs` (`id`)

Unique constraints:
- None declared

Indexes:
- `program_id` (`program_id`)

## `front_cms_settings`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `theme` | `varchar(50)` | yes | NULL | no |
| `is_active_rtl` | `int` | yes | '0' | no |
| `is_active_front_cms` | `int` | yes | '0' | no |
| `is_active_sidebar` | `int` | yes | '0' | no |
| `logo` | `text` | yes | — | no |
| `contact_us_email` | `varchar(100)` | yes | NULL | no |
| `complain_form_email` | `varchar(100)` | yes | NULL | no |
| `sidebar_options` | `text` | no | — | no |
| `whatsapp_url` | `varchar(255)` | no | — | no |
| `fb_url` | `varchar(200)` | no | — | no |
| `twitter_url` | `varchar(200)` | no | — | no |
| `youtube_url` | `varchar(200)` | no | — | no |
| `google_plus` | `varchar(200)` | no | — | no |
| `instagram_url` | `varchar(200)` | no | — | no |
| `pinterest_url` | `varchar(200)` | no | — | no |
| `linkedin_url` | `varchar(200)` | no | — | no |
| `google_analytics` | `text` | yes | — | no |
| `footer_text` | `varchar(500)` | yes | NULL | no |
| `cookie_consent` | `varchar(255)` | no | — | no |
| `fav_icon` | `varchar(250)` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `gateway_ins`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `online_admission_id` | `int` | yes | NULL | no |
| `gateway_name` | `varchar(50)` | no | — | no |
| `module_type` | `varchar(255)` | no | — | no |
| `unique_id` | `varchar(255)` | no | — | no |
| `parameter_details` | `mediumtext` | no | — | no |
| `payment_status` | `varchar(255)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `gateway_ins_ibfk_1` (`online_admission_id`) → `online_admissions` (`id`)

Unique constraints:
- None declared

Indexes:
- `online_admission_id` (`online_admission_id`)

## `gateway_ins_response`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `gateway_ins_id` | `int` | yes | NULL | no |
| `posted_data` | `text` | yes | — | no |
| `response` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `gateway_ins_response_ibfk_1` (`gateway_ins_id`) → `gateway_ins` (`id`)

Unique constraints:
- None declared

Indexes:
- `gateway_ins_id` (`gateway_ins_id`)

## `general_calls`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(100)` | no | — | no |
| `contact` | `varchar(12)` | no | — | no |
| `date` | `date` | no | — | no |
| `description` | `varchar(500)` | no | — | no |
| `follow_up_date` | `date` | no | — | no |
| `call_duration` | `varchar(50)` | no | — | no |
| `note` | `text` | no | — | no |
| `call_type` | `varchar(20)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `google_drive_setting`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `client_id` | `text` | no | — | no |
| `api_key` | `text` | no | — | no |
| `project_number` | `varchar(255)` | no | — | no |
| `is_enable` | `varchar(255)` | no | — | no |
| `is_student` | `varchar(255)` | no | — | no |
| `is_parent` | `varchar(255)` | no | — | no |
| `is_staff` | `varchar(255)` | no | — | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `grades`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `exam_type` | `varchar(250)` | yes | NULL | no |
| `name` | `varchar(100)` | yes | NULL | no |
| `point` | `float(10,1)` | yes | NULL | no |
| `mark_from` | `decimal(10,2)` | yes | NULL | no |
| `mark_upto` | `decimal(10,2)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `holiday_type`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `type` | `varchar(255)` | yes | NULL | no |
| `is_default` | `int` | no | '0' | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `homework`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `class_id` | `int` | no | — | no |
| `section_id` | `int` | no | — | no |
| `session_id` | `int` | no | — | no |
| `staff_id` | `int` | no | — | no |
| `subject_group_subject_id` | `int` | yes | NULL | no |
| `subject_id` | `int` | yes | NULL | no |
| `homework_date` | `date` | no | — | no |
| `submit_date` | `date` | no | — | no |
| `marks` | `decimal(10,2)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `create_date` | `date` | no | — | no |
| `evaluation_date` | `date` | yes | NULL | no |
| `document` | `text` | yes | — | no |
| `created_by` | `int` | no | — | no |
| `evaluated_by` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `homework_ibfk_1` (`subject_group_subject_id`) → `subject_group_subjects` (`id`)
- `homework_ibfk_2` (`class_id`) → `classes` (`id`)
- `homework_ibfk_3` (`section_id`) → `sections` (`id`)
- `homework_ibfk_4` (`session_id`) → `sessions` (`id`)
- `homework_ibfk_5` (`staff_id`) → `staff` (`id`)
- `homework_ibfk_6` (`subject_id`) → `subjects` (`id`)
- `homework_ibfk_7` (`evaluated_by`) → `staff` (`id`)
- `homework_ibfk_8` (`created_by`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `subject_group_subject_id` (`subject_group_subject_id`)
- `class_id` (`class_id`)
- `section_id` (`section_id`)
- `session_id` (`session_id`)
- `staff_id` (`staff_id`)
- `subject_id` (`subject_id`)
- `evaluated_by` (`evaluated_by`)
- `created_by` (`created_by`)

## `homework_evaluation`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `homework_id` | `int` | no | — | no |
| `student_id` | `int` | no | — | no |
| `student_session_id` | `int` | yes | NULL | no |
| `marks` | `decimal(10,2)` | yes | NULL | no |
| `note` | `varchar(255)` | no | — | no |
| `date` | `date` | no | — | no |
| `status` | `varchar(100)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `homework_evaluation_ibfk_1` (`homework_id`) → `homework` (`id`)
- `homework_evaluation_ibfk_2` (`student_id`) → `students` (`id`)
- `homework_evaluation_ibfk_3` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `homework_id` (`homework_id`)
- `student_id` (`student_id`)
- `student_session_id` (`student_session_id`)

## `hostel`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `hostel_name` | `varchar(100)` | yes | NULL | no |
| `type` | `varchar(50)` | yes | NULL | no |
| `address` | `text` | yes | — | no |
| `intake` | `int` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `hostel_rooms`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `hostel_id` | `int` | yes | NULL | no |
| `room_type_id` | `int` | yes | NULL | no |
| `room_no` | `varchar(200)` | yes | NULL | no |
| `no_of_bed` | `int` | yes | NULL | no |
| `cost_per_bed` | `decimal(10,2)` | yes | '0.00' | no |
| `title` | `varchar(200)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `hostel_rooms_ibfk_1` (`hostel_id`) → `hostel` (`id`)
- `hostel_rooms_ibfk_2` (`room_type_id`) → `room_types` (`id`)

Unique constraints:
- None declared

Indexes:
- `hostel_id` (`hostel_id`)
- `room_type_id` (`room_type_id`)

## `id_card`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `title` | `varchar(100)` | no | — | no |
| `school_name` | `varchar(100)` | no | — | no |
| `school_address` | `varchar(500)` | no | — | no |
| `background` | `text` | no | — | no |
| `logo` | `text` | no | — | no |
| `sign_image` | `text` | no | — | no |
| `enable_vertical_card` | `int` | no | '0' | no |
| `header_color` | `varchar(100)` | no | — | no |
| `enable_admission_no` | `tinyint(1)` | no | — | no |
| `enable_student_name` | `tinyint(1)` | no | — | no |
| `enable_class` | `tinyint(1)` | no | — | no |
| `enable_fathers_name` | `tinyint(1)` | no | — | no |
| `enable_mothers_name` | `tinyint(1)` | no | — | no |
| `enable_address` | `tinyint(1)` | no | — | no |
| `enable_phone` | `tinyint(1)` | no | — | no |
| `enable_dob` | `tinyint(1)` | no | — | no |
| `enable_blood_group` | `tinyint(1)` | no | — | no |
| `enable_student_barcode` | `tinyint` | no | '1' | no |
| `enable_student_rollno` | `tinyint(1)` | no | — | no |
| `enable_student_house_name` | `tinyint(1)` | no | '0' | no |
| `status` | `tinyint(1)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `income`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `income_head_id` | `int` | yes | NULL | no |
| `name` | `varchar(50)` | yes | NULL | no |
| `invoice_no` | `varchar(200)` | yes | NULL | no |
| `date` | `date` | yes | NULL | no |
| `amount` | `decimal(10,2)` | yes | '0.00' | no |
| `note` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'yes' | no |
| `documents` | `text` | yes | — | no |
| `is_deleted` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `income_ibfk_1` (`income_head_id`) → `income_head` (`id`)

Unique constraints:
- None declared

Indexes:
- `income_head_id` (`income_head_id`)

## `income_head`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `income_category` | `varchar(255)` | yes | NULL | no |
| `description` | `varchar(255)` | yes | NULL | no |
| `is_active` | `varchar(255)` | no | 'yes' | no |
| `is_deleted` | `varchar(255)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `item`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `item_category_id` | `int` | yes | NULL | no |
| `item_store_id` | `int` | yes | NULL | no |
| `item_supplier_id` | `int` | yes | NULL | no |
| `name` | `varchar(255)` | no | — | no |
| `unit` | `varchar(100)` | no | — | no |
| `item_photo` | `varchar(225)` | yes | NULL | no |
| `description` | `text` | no | — | no |
| `quantity` | `int` | no | — | no |
| `date` | `date` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `item_ibfk_1` (`item_category_id`) → `item_category` (`id`)
- `item_ibfk_2` (`item_store_id`) → `item_store` (`id`)
- `item_ibfk_3` (`item_supplier_id`) → `item_supplier` (`id`)

Unique constraints:
- None declared

Indexes:
- `item_category_id` (`item_category_id`)
- `item_store_id` (`item_store_id`)
- `item_supplier_id` (`item_supplier_id`)

## `item_category`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `item_category` | `varchar(255)` | no | — | no |
| `is_active` | `varchar(255)` | no | 'yes' | no |
| `description` | `varchar(255)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `item_issue`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `issue_type` | `varchar(15)` | yes | NULL | no |
| `issue_to` | `int` | no | — | no |
| `issue_by` | `int` | yes | NULL | no |
| `issue_date` | `date` | yes | NULL | no |
| `return_date` | `date` | yes | NULL | no |
| `item_category_id` | `int` | yes | NULL | no |
| `item_id` | `int` | yes | NULL | no |
| `quantity` | `int` | no | — | no |
| `note` | `text` | no | — | no |
| `is_returned` | `int` | no | '1' | no |
| `is_active` | `varchar(10)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `item_issue_ibfk_1` (`item_id`) → `item` (`id`)
- `item_issue_ibfk_2` (`item_category_id`) → `item_category` (`id`)
- `item_issue_ibfk_3` (`issue_to`) → `staff` (`id`)
- `item_issue_ibfk_4` (`issue_by`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `item_id` (`item_id`)
- `item_category_id` (`item_category_id`)
- `issue_to` (`issue_to`)
- `issue_by` (`issue_by`)

## `item_stock`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `item_id` | `int` | yes | NULL | no |
| `supplier_id` | `int` | yes | NULL | no |
| `store_id` | `int` | yes | NULL | no |
| `symbol` | `varchar(10)` | no | '+' | no |
| `quantity` | `int` | yes | NULL | no |
| `purchase_price` | `decimal(10,2)` | no | — | no |
| `date` | `date` | no | — | no |
| `attachment` | `text` | yes | — | no |
| `description` | `text` | no | — | no |
| `is_active` | `varchar(10)` | yes | 'yes' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `item_stock_ibfk_1` (`item_id`) → `item` (`id`)
- `item_stock_ibfk_2` (`supplier_id`) → `item_supplier` (`id`)
- `item_stock_ibfk_3` (`store_id`) → `item_store` (`id`)

Unique constraints:
- None declared

Indexes:
- `item_id` (`item_id`)
- `supplier_id` (`supplier_id`)
- `store_id` (`store_id`)

## `item_store`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `item_store` | `varchar(255)` | no | — | no |
| `code` | `varchar(255)` | no | — | no |
| `description` | `text` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `item_supplier`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `item_supplier` | `varchar(255)` | no | — | no |
| `phone` | `varchar(255)` | no | — | no |
| `email` | `varchar(255)` | no | — | no |
| `address` | `varchar(255)` | no | — | no |
| `contact_person_name` | `varchar(255)` | no | — | no |
| `contact_person_phone` | `varchar(255)` | no | — | no |
| `contact_person_email` | `varchar(255)` | no | — | no |
| `description` | `text` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `languages`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `language` | `varchar(50)` | yes | NULL | no |
| `short_code` | `varchar(255)` | no | — | no |
| `country_code` | `varchar(255)` | no | — | no |
| `is_rtl` | `int` | no | — | no |
| `is_deleted` | `varchar(10)` | no | 'yes' | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `leave_types`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `type` | `varchar(200)` | no | — | no |
| `is_active` | `varchar(50)` | no | — | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- `type` (`type`)

Indexes:
- None declared

## `lesson`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | no | — | no |
| `subject_group_subject_id` | `int` | no | — | no |
| `subject_group_class_sections_id` | `int` | no | — | no |
| `name` | `varchar(255)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `lesson_ibfk_1` (`session_id`) → `sessions` (`id`)
- `lesson_ibfk_2` (`subject_group_subject_id`) → `subject_group_subjects` (`id`)
- `lesson_ibfk_3` (`subject_group_class_sections_id`) → `subject_group_class_sections` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)
- `subject_group_subject_id` (`subject_group_subject_id`)
- `subject_group_class_sections_id` (`subject_group_class_sections_id`)

## `lesson_plan_forum`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `subject_syllabus_id` | `int` | no | — | no |
| `type` | `varchar(20)` | no | — | no |
| `staff_id` | `int` | yes | NULL | no |
| `student_id` | `int` | yes | NULL | no |
| `message` | `text` | no | — | no |
| `created_date` | `datetime` | yes | NULL | no |

Primary key: `id`

Foreign keys:
- `lesson_plan_forum_ibfk_1` (`subject_syllabus_id`) → `subject_syllabus` (`id`)
- `lesson_plan_forum_ibfk_2` (`student_id`) → `students` (`id`)
- `lesson_plan_forum_ibfk_3` (`staff_id`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `subject_syllabus_id` (`subject_syllabus_id`)
- `student_id` (`student_id`)
- `staff_id` (`staff_id`)

## `libarary_members`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `library_card_no` | `varchar(50)` | yes | NULL | no |
| `member_type` | `varchar(50)` | yes | NULL | no |
| `member_id` | `int` | yes | NULL | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `logs`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `message` | `text` | yes | — | no |
| `record_id` | `text` | yes | — | no |
| `user_id` | `int` | yes | NULL | no |
| `action` | `varchar(50)` | yes | NULL | no |
| `ip_address` | `varchar(50)` | yes | NULL | no |
| `platform` | `varchar(50)` | yes | NULL | no |
| `agent` | `varchar(50)` | yes | NULL | no |
| `time` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `created_at` | `date` | yes | NULL | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `mark_divisions`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(200)` | yes | NULL | no |
| `percentage_from` | `decimal(10,2)` | yes | NULL | no |
| `percentage_to` | `decimal(10,2)` | yes | NULL | no |
| `is_active` | `int` | yes | '1' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `messages`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `title` | `varchar(200)` | yes | NULL | no |
| `template_id` | `varchar(100)` | yes | NULL | no |
| `email_template_id` | `int` | yes | NULL | no |
| `sms_template_id` | `int` | yes | NULL | no |
| `send_through` | `varchar(20)` | yes | NULL | no |
| `message` | `text` | yes | — | no |
| `send_mail` | `varchar(10)` | yes | '0' | no |
| `send_sms` | `varchar(10)` | yes | '0' | no |
| `is_group` | `varchar(10)` | yes | '0' | no |
| `is_individual` | `varchar(10)` | yes | '0' | no |
| `is_class` | `int` | no | '0' | no |
| `is_schedule` | `int` | no | — | no |
| `sent` | `int` | yes | NULL | no |
| `schedule_date_time` | `datetime` | yes | NULL | no |
| `group_list` | `text` | yes | — | no |
| `user_list` | `text` | yes | — | no |
| `send_to` | `varchar(255)` | yes | NULL | no |
| `schedule_class` | `int` | yes | NULL | no |
| `schedule_section` | `varchar(255)` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `migrations`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `version` | `bigint` | no | — | no |

Primary key: none declared

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `notification_roles`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `send_notification_id` | `int` | yes | NULL | no |
| `role_id` | `int` | yes | NULL | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `notification_roles_ibfk_1` (`send_notification_id`) → `send_notification` (`id`)
- `notification_roles_ibfk_2` (`role_id`) → `roles` (`id`)

Unique constraints:
- None declared

Indexes:
- `send_notification_id` (`send_notification_id`)
- `role_id` (`role_id`)

## `notification_setting`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `type` | `varchar(100)` | yes | NULL | no |
| `is_mail` | `varchar(10)` | yes | '0' | no |
| `is_whatsapp` | `int` | yes | '0' | no |
| `is_sms` | `varchar(10)` | yes | '0' | no |
| `is_notification` | `int` | no | '0' | no |
| `display_notification` | `int` | no | '0' | no |
| `display_sms` | `int` | no | '1' | no |
| `display_whatsapp` | `int` | no | '1' | no |
| `is_student_recipient` | `int` | yes | NULL | no |
| `is_guardian_recipient` | `int` | yes | NULL | no |
| `is_staff_recipient` | `int` | yes | NULL | no |
| `display_student_recipient` | `int` | yes | NULL | no |
| `display_guardian_recipient` | `int` | yes | NULL | no |
| `display_staff_recipient` | `int` | yes | NULL | no |
| `subject` | `varchar(255)` | no | — | no |
| `template_id` | `varchar(100)` | no | — | no |
| `whatsapp_template_id` | `varchar(255)` | no | — | no |
| `template` | `longtext` | no | — | no |
| `variables` | `text` | no | — | no |
| `notification_order` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `offline_fees_payments`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `invoice_id` | `varchar(50)` | yes | NULL | no |
| `student_session_id` | `int` | yes | NULL | no |
| `student_fees_master_id` | `int` | yes | NULL | no |
| `fee_groups_feetype_id` | `int` | yes | NULL | no |
| `student_transport_fee_id` | `int` | yes | NULL | no |
| `payment_date` | `date` | yes | NULL | no |
| `bank_from` | `varchar(200)` | yes | NULL | no |
| `bank_account_transferred` | `varchar(200)` | yes | NULL | no |
| `reference` | `varchar(200)` | yes | NULL | no |
| `amount` | `decimal(10,2)` | yes | NULL | no |
| `submit_date` | `datetime` | yes | NULL | no |
| `approve_date` | `datetime` | yes | NULL | no |
| `attachment` | `text` | yes | — | no |
| `reply` | `text` | yes | — | no |
| `approved_by` | `int` | yes | NULL | no |
| `is_active` | `varchar(1)` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `offline_fees_payments_ibfk_1` (`student_fees_master_id`) → `student_fees_master` (`id`)
- `offline_fees_payments_ibfk_2` (`fee_groups_feetype_id`) → `fee_groups_feetype` (`id`)
- `offline_fees_payments_ibfk_3` (`student_transport_fee_id`) → `student_transport_fees` (`id`)
- `offline_fees_payments_ibfk_4` (`approved_by`) → `staff` (`id`)
- `offline_fees_payments_ibfk_5` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_fees_master_id` (`student_fees_master_id`)
- `fee_groups_feetype_id` (`fee_groups_feetype_id`)
- `student_transport_fee_id` (`student_transport_fee_id`)
- `offline_fees_payments_ibfk_4` (`approved_by`)
- `student_session_id` (`student_session_id`)

## `onlineexam`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `exam` | `text` | yes | — | no |
| `attempt` | `int` | no | — | no |
| `exam_from` | `datetime` | yes | NULL | no |
| `exam_to` | `datetime` | yes | NULL | no |
| `is_quiz` | `int` | no | '0' | no |
| `auto_publish_date` | `datetime` | yes | NULL | no |
| `time_from` | `time` | yes | NULL | no |
| `time_to` | `time` | yes | NULL | no |
| `duration` | `time` | no | — | no |
| `passing_percentage` | `float` | no | '0' | no |
| `description` | `text` | yes | — | no |
| `publish_result` | `int` | no | '0' | no |
| `answer_word_count` | `int` | no | '-1' | no |
| `is_active` | `varchar(1)` | yes | '0' | no |
| `is_marks_display` | `int` | no | '0' | no |
| `is_neg_marking` | `int` | no | '0' | no |
| `is_random_question` | `int` | no | '0' | no |
| `is_rank_generated` | `int` | no | '0' | no |
| `publish_exam_notification` | `int` | no | — | no |
| `publish_result_notification` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `onlineexam_ibfk_1` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)

## `onlineexam_attempts`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `onlineexam_student_id` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `onlineexam_attempts_ibfk_1` (`onlineexam_student_id`) → `onlineexam_students` (`id`)

Unique constraints:
- None declared

Indexes:
- `onlineexam_student_id` (`onlineexam_student_id`)

## `onlineexam_questions`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `question_id` | `int` | yes | NULL | no |
| `onlineexam_id` | `int` | yes | NULL | no |
| `session_id` | `int` | yes | NULL | no |
| `marks` | `decimal(10,2)` | no | '0.00' | no |
| `neg_marks` | `decimal(10,2)` | yes | '0.00' | no |
| `is_active` | `varchar(1)` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `onlineexam_questions_ibfk_1` (`onlineexam_id`) → `onlineexam` (`id`)
- `onlineexam_questions_ibfk_2` (`question_id`) → `questions` (`id`)
- `onlineexam_questions_ibfk_3` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `onlineexam_id` (`onlineexam_id`)
- `question_id` (`question_id`)
- `session_id` (`session_id`)

## `onlineexam_students`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `onlineexam_id` | `int` | yes | NULL | no |
| `student_session_id` | `int` | yes | NULL | no |
| `is_attempted` | `int` | no | '0' | no |
| `rank` | `int` | yes | '0' | no |
| `quiz_attempted` | `int` | no | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `onlineexam_students_ibfk_1` (`onlineexam_id`) → `onlineexam` (`id`)
- `onlineexam_students_ibfk_2` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `onlineexam_id` (`onlineexam_id`)
- `student_session_id` (`student_session_id`)

## `onlineexam_student_results`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `onlineexam_student_id` | `int` | no | — | no |
| `onlineexam_question_id` | `int` | no | — | no |
| `select_option` | `longtext` | yes | — | no |
| `marks` | `decimal(10,2)` | no | '0.00' | no |
| `remark` | `text` | yes | — | no |
| `attachment_name` | `text` | yes | — | no |
| `attachment_upload_name` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `onlineexam_student_results_ibfk_1` (`onlineexam_student_id`) → `onlineexam_students` (`id`)
- `onlineexam_student_results_ibfk_2` (`onlineexam_question_id`) → `onlineexam_questions` (`id`)

Unique constraints:
- None declared

Indexes:
- `onlineexam_student_id` (`onlineexam_student_id`)
- `onlineexam_question_id` (`onlineexam_question_id`)

## `online_admissions`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `admission_no` | `varchar(100)` | yes | NULL | no |
| `roll_no` | `varchar(100)` | yes | NULL | no |
| `reference_no` | `varchar(50)` | no | — | no |
| `admission_date` | `date` | yes | NULL | no |
| `firstname` | `varchar(100)` | yes | NULL | no |
| `middlename` | `varchar(255)` | no | — | no |
| `lastname` | `varchar(100)` | yes | NULL | no |
| `rte` | `varchar(20)` | no | 'No' | no |
| `image` | `text` | yes | — | no |
| `mobileno` | `varchar(100)` | yes | NULL | no |
| `email` | `varchar(100)` | yes | NULL | no |
| `state` | `varchar(100)` | yes | NULL | no |
| `city` | `varchar(100)` | yes | NULL | no |
| `pincode` | `varchar(100)` | yes | NULL | no |
| `religion` | `varchar(100)` | yes | NULL | no |
| `cast` | `varchar(50)` | no | — | no |
| `dob` | `date` | yes | NULL | no |
| `gender` | `varchar(100)` | yes | NULL | no |
| `current_address` | `text` | yes | — | no |
| `permanent_address` | `text` | yes | — | no |
| `category_id` | `int` | yes | NULL | no |
| `class_section_id` | `int` | yes | NULL | no |
| `route_id` | `int` | no | — | no |
| `school_house_id` | `int` | yes | NULL | no |
| `blood_group` | `varchar(200)` | no | — | no |
| `vehroute_id` | `int` | no | — | no |
| `hostel_room_id` | `int` | yes | NULL | no |
| `adhar_no` | `varchar(100)` | yes | NULL | no |
| `samagra_id` | `varchar(100)` | yes | NULL | no |
| `bank_account_no` | `varchar(100)` | yes | NULL | no |
| `bank_name` | `varchar(100)` | yes | NULL | no |
| `ifsc_code` | `varchar(100)` | yes | NULL | no |
| `guardian_is` | `varchar(100)` | no | — | no |
| `father_name` | `varchar(100)` | yes | NULL | no |
| `father_phone` | `varchar(100)` | yes | NULL | no |
| `father_occupation` | `varchar(100)` | yes | NULL | no |
| `mother_name` | `varchar(100)` | yes | NULL | no |
| `mother_phone` | `varchar(100)` | yes | NULL | no |
| `mother_occupation` | `varchar(100)` | yes | NULL | no |
| `guardian_name` | `varchar(100)` | yes | NULL | no |
| `guardian_relation` | `varchar(100)` | yes | NULL | no |
| `guardian_phone` | `varchar(100)` | yes | NULL | no |
| `guardian_occupation` | `varchar(150)` | no | — | no |
| `guardian_address` | `text` | yes | — | no |
| `guardian_email` | `varchar(100)` | no | — | no |
| `father_pic` | `text` | no | — | no |
| `mother_pic` | `text` | no | — | no |
| `guardian_pic` | `text` | no | — | no |
| `is_enroll` | `int` | yes | '0' | no |
| `previous_school` | `text` | yes | — | no |
| `height` | `varchar(100)` | no | — | no |
| `weight` | `varchar(100)` | no | — | no |
| `note` | `text` | no | — | no |
| `form_status` | `int` | no | — | no |
| `paid_status` | `int` | no | — | no |
| `measurement_date` | `date` | yes | NULL | no |
| `app_key` | `text` | yes | — | no |
| `document` | `text` | yes | — | no |
| `submit_date` | `date` | yes | NULL | no |
| `disable_at` | `date` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `online_admissions_ibfk_1` (`class_section_id`) → `class_sections` (`id`)
- `online_admissions_ibfk_2` (`category_id`) → `categories` (`id`)
- `online_admissions_ibfk_3` (`hostel_room_id`) → `hostel_rooms` (`id`)
- `online_admissions_ibfk_4` (`school_house_id`) → `school_houses` (`id`)

Unique constraints:
- None declared

Indexes:
- `class_section_id` (`class_section_id`)
- `category_id` (`category_id`)
- `hostel_room_id` (`hostel_room_id`)
- `school_house_id` (`school_house_id`)
- `idx_reference_no` (`reference_no`)
- `idx_mobileno` (`mobileno`)

## `online_admission_custom_field_value`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `belong_table_id` | `int` | yes | NULL | no |
| `custom_field_id` | `int` | yes | NULL | no |
| `field_value` | `longtext` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `online_admission_custom_field_value_ibfk_1` (`custom_field_id`) → `custom_fields` (`id`)

Unique constraints:
- None declared

Indexes:
- `custom_field_id` (`custom_field_id`)
- `idx_belong_table_id` (`belong_table_id`)
- `idx_field_value` (`field_value`)

## `online_admission_fields`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(250)` | yes | NULL | no |
| `status` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `online_admission_payment`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `online_admission_id` | `int` | no | — | no |
| `paid_amount` | `decimal(10,2)` | no | — | no |
| `payment_mode` | `varchar(50)` | no | — | no |
| `payment_type` | `varchar(100)` | no | — | no |
| `transaction_id` | `varchar(100)` | no | — | no |
| `note` | `varchar(100)` | no | — | no |
| `date` | `datetime` | no | — | no |
| `processing_charge_type` | `varchar(255)` | yes | NULL | no |
| `processing_charge_value` | `decimal(10,2)` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `online_admission_payment_ibfk_1` (`online_admission_id`) → `online_admissions` (`id`)

Unique constraints:
- None declared

Indexes:
- `online_admission_id` (`online_admission_id`)

## `payment_settings`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `payment_type` | `varchar(200)` | no | — | no |
| `api_username` | `varchar(200)` | yes | NULL | no |
| `api_secret_key` | `varchar(200)` | no | — | no |
| `salt` | `varchar(200)` | no | — | no |
| `api_publishable_key` | `varchar(200)` | no | — | no |
| `api_password` | `varchar(200)` | yes | NULL | no |
| `api_signature` | `varchar(200)` | yes | NULL | no |
| `api_email` | `varchar(200)` | yes | NULL | no |
| `paypal_demo` | `varchar(100)` | no | — | no |
| `account_no` | `varchar(200)` | no | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `gateway_mode` | `int` | no | — | no |
| `paytm_website` | `varchar(255)` | no | — | no |
| `paytm_industrytype` | `varchar(255)` | no | — | no |
| `charge_type` | `varchar(255)` | yes | NULL | no |
| `charge_value` | `varchar(255)` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `payslip_allowance`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `payslip_id` | `int` | no | — | no |
| `allowance_type` | `varchar(200)` | no | — | no |
| `amount` | `float` | no | — | no |
| `staff_id` | `int` | no | — | no |
| `cal_type` | `varchar(100)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `payslip_allowance_ibfk_1` (`staff_id`) → `staff` (`id`)
- `payslip_allowance_ibfk_2` (`payslip_id`) → `staff_payslip` (`id`)

Unique constraints:
- None declared

Indexes:
- `staff_id` (`staff_id`)
- `payslip_id` (`payslip_id`)

## `permission_category`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `perm_group_id` | `int` | yes | NULL | no |
| `name` | `varchar(100)` | yes | NULL | no |
| `short_code` | `varchar(100)` | yes | NULL | no |
| `enable_view` | `int` | yes | '0' | no |
| `enable_add` | `int` | yes | '0' | no |
| `enable_edit` | `int` | yes | '0' | no |
| `enable_delete` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `permission_category_ibfk_1` (`perm_group_id`) → `permission_group` (`id`)

Unique constraints:
- None declared

Indexes:
- `idx_short_code` (`short_code`)
- `perm_group_id` (`perm_group_id`)

## `permission_group`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(100)` | yes | NULL | no |
| `short_code` | `varchar(100)` | no | — | no |
| `is_active` | `int` | yes | '0' | no |
| `system` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `permission_student`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(100)` | yes | NULL | no |
| `short_code` | `varchar(100)` | no | — | no |
| `system` | `int` | no | — | no |
| `student` | `int` | no | — | no |
| `parent` | `int` | no | — | no |
| `group_id` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `permission_student_ibfk_1` (`group_id`) → `permission_group` (`id`)

Unique constraints:
- None declared

Indexes:
- `group_id` (`group_id`)

## `pickup_point`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(255)` | no | — | no |
| `latitude` | `varchar(100)` | yes | NULL | no |
| `longitude` | `varchar(100)` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `print_headerfooter`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `print_type` | `varchar(255)` | no | — | no |
| `header_image` | `text` | yes | — | no |
| `footer_content` | `text` | no | — | no |
| `created_by` | `int` | no | — | no |
| `entry_date` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `questions`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `staff_id` | `int` | yes | NULL | no |
| `subject_id` | `int` | yes | NULL | no |
| `question_type` | `varchar(100)` | no | — | no |
| `level` | `varchar(10)` | no | — | no |
| `class_id` | `int` | no | — | no |
| `section_id` | `int` | yes | NULL | no |
| `class_section_id` | `int` | yes | NULL | no |
| `question` | `text` | yes | — | no |
| `opt_a` | `text` | yes | — | no |
| `opt_b` | `text` | yes | — | no |
| `opt_c` | `text` | yes | — | no |
| `opt_d` | `text` | yes | — | no |
| `opt_e` | `text` | yes | — | no |
| `correct` | `text` | yes | — | no |
| `descriptive_word_limit` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `questions_ibfk_1` (`subject_id`) → `subjects` (`id`)
- `questions_ibfk_2` (`staff_id`) → `staff` (`id`)
- `questions_ibfk_3` (`subject_id`) → `subjects` (`id`)
- `questions_ibfk_4` (`class_id`) → `classes` (`id`)
- `questions_ibfk_5` (`section_id`) → `sections` (`id`)
- `questions_ibfk_6` (`class_section_id`) → `class_sections` (`id`)

Unique constraints:
- None declared

Indexes:
- `subject_id` (`subject_id`)
- `staff_id` (`staff_id`)
- `class_id` (`class_id`)
- `section_id` (`section_id`)
- `class_section_id` (`class_section_id`)

## `read_notification`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_id` | `int` | yes | NULL | no |
| `parent_id` | `int` | yes | NULL | no |
| `staff_id` | `int` | yes | NULL | no |
| `notification_id` | `int` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `read_notification_ibfk_1` (`notification_id`) → `send_notification` (`id`)
- `read_notification_ibfk_2` (`staff_id`) → `staff` (`id`)
- `read_notification_ibfk_3` (`student_id`) → `students` (`id`)

Unique constraints:
- None declared

Indexes:
- `notification_id` (`notification_id`)
- `staff_id` (`staff_id`)
- `student_id` (`student_id`)

## `reference`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `reference` | `varchar(100)` | no | — | no |
| `description` | `text` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `resume_additional_fields_settings`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(250)` | yes | NULL | no |
| `status` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `resume_settings_fields`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(250)` | yes | NULL | no |
| `status` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `roles`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(100)` | yes | NULL | no |
| `slug` | `varchar(150)` | yes | NULL | no |
| `is_active` | `int` | yes | '0' | no |
| `is_system` | `int` | no | '0' | no |
| `is_superadmin` | `int` | no | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `roles_permissions`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `role_id` | `int` | yes | NULL | no |
| `perm_cat_id` | `int` | yes | NULL | no |
| `can_view` | `int` | yes | NULL | no |
| `can_add` | `int` | yes | NULL | no |
| `can_edit` | `int` | yes | NULL | no |
| `can_delete` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `roles_permissions_ibfk_1` (`role_id`) → `roles` (`id`)
- `roles_permissions_ibfk_2` (`perm_cat_id`) → `permission_category` (`id`)

Unique constraints:
- None declared

Indexes:
- `role_id` (`role_id`)
- `perm_cat_id` (`perm_cat_id`)

## `room_types`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `room_type` | `varchar(200)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `route_pickup_point`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `transport_route_id` | `int` | no | — | no |
| `pickup_point_id` | `int` | no | — | no |
| `fees` | `decimal(10,2)` | yes | '0.00' | no |
| `destination_distance` | `float(10,1)` | yes | '0.0' | no |
| `pickup_time` | `time` | yes | NULL | no |
| `order_number` | `float` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `route_pickup_point_ibfk_1` (`transport_route_id`) → `transport_route` (`id`)
- `route_pickup_point_ibfk_2` (`pickup_point_id`) → `pickup_point` (`id`)

Unique constraints:
- None declared

Indexes:
- `transport_route_id` (`transport_route_id`)
- `pickup_point_id` (`pickup_point_id`)

## `school_houses`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `house_name` | `varchar(200)` | no | — | no |
| `description` | `varchar(400)` | no | — | no |
| `is_active` | `varchar(50)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `sch_settings`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `base_url` | `varchar(500)` | yes | NULL | no |
| `folder_path` | `text` | yes | — | no |
| `name` | `varchar(100)` | yes | NULL | no |
| `biometric` | `int` | yes | '0' | no |
| `biometric_device` | `text` | yes | — | no |
| `email` | `varchar(100)` | yes | NULL | no |
| `phone` | `varchar(50)` | yes | NULL | no |
| `address` | `text` | yes | — | no |
| `lang_id` | `int` | yes | NULL | no |
| `languages` | `varchar(500)` | no | — | no |
| `dise_code` | `varchar(50)` | yes | NULL | no |
| `date_format` | `varchar(50)` | no | — | no |
| `time_format` | `varchar(255)` | no | — | no |
| `currency` | `varchar(50)` | no | — | no |
| `currency_symbol` | `varchar(50)` | no | — | no |
| `is_rtl` | `varchar(10)` | yes | 'disabled' | no |
| `is_duplicate_fees_invoice` | `varchar(100)` | yes | '0' | no |
| `collect_back_date_fees` | `int` | no | — | no |
| `single_page_print` | `int` | yes | '0' | no |
| `timezone` | `varchar(30)` | yes | 'UTC' | no |
| `session_id` | `int` | yes | NULL | no |
| `cron_secret_key` | `varchar(100)` | no | — | no |
| `currency_place` | `varchar(50)` | no | 'before_number' | no |
| `currency_format` | `varchar(20)` | yes | NULL | no |
| `class_teacher` | `varchar(100)` | no | — | no |
| `start_month` | `varchar(40)` | no | — | no |
| `attendence_type` | `int` | no | '0' | no |
| `low_attendance_limit` | `decimal(10,2)` | no | — | no |
| `image` | `text` | yes | — | no |
| `admin_logo` | `text` | no | — | no |
| `admin_small_logo` | `text` | no | — | no |
| `admin_login_page_background` | `varchar(255)` | no | — | no |
| `user_login_page_background` | `varchar(255)` | no | — | no |
| `theme` | `varchar(200)` | no | 'default.jpg' | no |
| `fee_due_days` | `int` | yes | '0' | no |
| `adm_auto_insert` | `int` | no | '1' | no |
| `adm_prefix` | `varchar(50)` | no | 'ssadm19/20' | no |
| `adm_start_from` | `varchar(11)` | no | — | no |
| `adm_no_digit` | `int` | no | '6' | no |
| `adm_update_status` | `int` | no | '0' | no |
| `staffid_auto_insert` | `int` | no | '1' | no |
| `staffid_prefix` | `varchar(100)` | no | 'staffss/19/20' | no |
| `staffid_start_from` | `varchar(50)` | no | — | no |
| `staffid_no_digit` | `int` | no | '6' | no |
| `staffid_update_status` | `int` | no | '0' | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `online_admission` | `int` | yes | '0' | no |
| `online_admission_payment` | `varchar(50)` | no | — | no |
| `online_admission_amount` | `float` | no | — | no |
| `online_admission_instruction` | `text` | no | — | no |
| `online_admission_conditions` | `text` | no | — | no |
| `online_admission_application_form` | `varchar(255)` | yes | NULL | no |
| `exam_result` | `int` | no | — | no |
| `is_blood_group` | `int` | no | '1' | no |
| `is_student_house` | `int` | no | '1' | no |
| `roll_no` | `int` | no | '1' | no |
| `category` | `int` | no | — | no |
| `religion` | `int` | no | '1' | no |
| `cast` | `int` | no | '1' | no |
| `mobile_no` | `int` | no | '1' | no |
| `student_email` | `int` | no | '1' | no |
| `admission_date` | `int` | no | '1' | no |
| `lastname` | `int` | no | — | no |
| `middlename` | `int` | no | '1' | no |
| `student_photo` | `int` | no | '1' | no |
| `student_height` | `int` | no | '1' | no |
| `student_weight` | `int` | no | '1' | no |
| `measurement_date` | `int` | no | '1' | no |
| `father_name` | `int` | no | '1' | no |
| `father_phone` | `int` | no | '1' | no |
| `father_occupation` | `int` | no | '1' | no |
| `father_pic` | `int` | no | '1' | no |
| `mother_name` | `int` | no | '1' | no |
| `mother_phone` | `int` | no | '1' | no |
| `mother_occupation` | `int` | no | '1' | no |
| `mother_pic` | `int` | no | '1' | no |
| `guardian_name` | `int` | no | — | no |
| `guardian_relation` | `int` | no | '1' | no |
| `guardian_phone` | `int` | no | — | no |
| `guardian_email` | `int` | no | '1' | no |
| `guardian_pic` | `int` | no | '1' | no |
| `guardian_occupation` | `int` | no | — | no |
| `guardian_address` | `int` | no | '1' | no |
| `current_address` | `int` | no | '1' | no |
| `permanent_address` | `int` | no | '1' | no |
| `route_list` | `int` | no | '1' | no |
| `hostel_id` | `int` | no | '1' | no |
| `bank_account_no` | `int` | no | '1' | no |
| `ifsc_code` | `int` | no | — | no |
| `bank_name` | `int` | no | — | no |
| `national_identification_no` | `int` | no | '1' | no |
| `local_identification_no` | `int` | no | '1' | no |
| `rte` | `int` | no | '1' | no |
| `previous_school_details` | `int` | no | '1' | no |
| `student_note` | `int` | no | '1' | no |
| `upload_documents` | `int` | no | '1' | no |
| `student_barcode` | `int` | no | '1' | no |
| `staff_designation` | `int` | no | '1' | no |
| `staff_department` | `int` | no | '1' | no |
| `staff_last_name` | `int` | no | '1' | no |
| `staff_father_name` | `int` | no | '1' | no |
| `staff_mother_name` | `int` | no | '1' | no |
| `staff_date_of_joining` | `int` | no | '1' | no |
| `staff_phone` | `int` | no | '1' | no |
| `staff_emergency_contact` | `int` | no | '1' | no |
| `staff_marital_status` | `int` | no | '1' | no |
| `staff_photo` | `int` | no | '1' | no |
| `staff_current_address` | `int` | no | '1' | no |
| `staff_permanent_address` | `int` | no | '1' | no |
| `staff_qualification` | `int` | no | '1' | no |
| `staff_work_experience` | `int` | no | '1' | no |
| `staff_note` | `int` | no | '1' | no |
| `staff_epf_no` | `int` | no | '1' | no |
| `staff_basic_salary` | `int` | no | '1' | no |
| `staff_contract_type` | `int` | no | '1' | no |
| `staff_work_shift` | `int` | no | '1' | no |
| `staff_work_location` | `int` | no | '1' | no |
| `staff_leaves` | `int` | no | '1' | no |
| `staff_account_details` | `int` | no | '1' | no |
| `staff_social_media` | `int` | no | '1' | no |
| `staff_upload_documents` | `int` | no | '1' | no |
| `staff_barcode` | `int` | no | '1' | no |
| `staff_notification_email` | `varchar(50)` | no | — | no |
| `mobile_api_url` | `tinytext` | no | — | no |
| `app_primary_color_code` | `varchar(20)` | yes | NULL | no |
| `app_secondary_color_code` | `varchar(20)` | yes | NULL | no |
| `admin_mobile_api_url` | `tinytext` | no | — | no |
| `admin_app_primary_color_code` | `varchar(20)` | no | — | no |
| `admin_app_secondary_color_code` | `varchar(20)` | no | — | no |
| `app_logo` | `text` | yes | — | no |
| `student_profile_edit` | `int` | no | '0' | no |
| `start_week` | `varchar(10)` | no | — | no |
| `my_question` | `int` | no | — | no |
| `superadmin_restriction` | `varchar(20)` | no | — | no |
| `student_timeline` | `varchar(20)` | no | — | no |
| `calendar_event_reminder` | `int` | yes | NULL | no |
| `event_reminder` | `varchar(20)` | no | — | no |
| `student_login` | `varchar(100)` | yes | NULL | no |
| `parent_login` | `varchar(100)` | yes | NULL | no |
| `student_panel_login` | `int` | no | '1' | no |
| `parent_panel_login` | `int` | no | '1' | no |
| `is_student_feature_lock` | `int` | no | '0' | no |
| `maintenance_mode` | `int` | no | '0' | no |
| `lock_grace_period` | `int` | no | '0' | no |
| `is_offline_fee_payment` | `int` | no | '0' | no |
| `offline_bank_payment_instruction` | `text` | no | — | no |
| `scan_code_type` | `varchar(50)` | no | 'barcode' | no |
| `display_previous_fees` | `int` | no | '0' | no |
| `student_resume_download` | `int` | no | '1' | no |
| `download_admit_card` | `int` | no | '0' | no |
| `fees_discount` | `int` | no | — | no |
| `front_side_whatsapp` | `int` | no | '0' | no |
| `front_side_whatsapp_mobile` | `varchar(50)` | yes | NULL | no |
| `front_side_whatsapp_from` | `time` | yes | NULL | no |
| `front_side_whatsapp_to` | `time` | yes | NULL | no |
| `admin_panel_whatsapp` | `int` | no | '0' | no |
| `admin_panel_whatsapp_mobile` | `varchar(50)` | yes | NULL | no |
| `admin_panel_whatsapp_from` | `time` | yes | NULL | no |
| `admin_panel_whatsapp_to` | `time` | yes | NULL | no |
| `student_panel_whatsapp` | `int` | no | '0' | no |
| `student_panel_whatsapp_mobile` | `varchar(50)` | yes | NULL | no |
| `student_panel_whatsapp_from` | `time` | yes | NULL | no |
| `student_panel_whatsapp_to` | `time` | yes | NULL | no |
| `saas_key` | `text` | yes | — | no |
| `student_delete_chat` | `int` | no | — | no |
| `guardian_delete_chat` | `int` | no | — | no |
| `student_partial_payment` | `int` | yes | NULL | no |
| `staff_delete_chat` | `int` | no | — | no |
| `theme_color` | `varchar(50)` | no | '#7367f0' | no |
| `theme_shadow` | `varchar(50)` | no | 'shadow-applied' | no |
| `theme_background` | `varchar(50)` | no | 'light-mode' | no |
| `theme_content` | `varchar(50)` | no | 'container-fluid' | no |
| `theme_type` | `varchar(50)` | yes | 'default' | no |
| `theme_navigation` | `varchar(50)` | no | 'expanded' | no |
| `theme_font_color` | `varchar(50)` | no | — | no |
| `student_form_multi_class` | `varchar(50)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- `lang_id` (`lang_id`)
- `session_id` (`session_id`)

## `sections`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `section` | `varchar(60)` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `send_notification`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `title` | `varchar(50)` | yes | NULL | no |
| `publish_date` | `date` | yes | NULL | no |
| `date` | `date` | yes | NULL | no |
| `attachment` | `varchar(500)` | yes | NULL | no |
| `message` | `text` | yes | — | no |
| `visible_student` | `varchar(10)` | no | 'no' | no |
| `visible_staff` | `varchar(10)` | no | 'no' | no |
| `visible_parent` | `varchar(10)` | no | 'no' | no |
| `created_by` | `varchar(60)` | yes | NULL | no |
| `created_id` | `int` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `send_notification_ibfk_1` (`created_id`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `created_id` (`created_id`)

## `sessions`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session` | `varchar(60)` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `share_contents`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `send_to` | `varchar(50)` | yes | NULL | no |
| `title` | `text` | yes | — | no |
| `share_date` | `date` | yes | NULL | no |
| `valid_upto` | `date` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `created_by` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `share_contents_ibfk_1` (`created_by`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `created_by` (`created_by`)

## `share_content_for`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `group_id` | `varchar(20)` | yes | NULL | no |
| `student_id` | `int` | yes | NULL | no |
| `user_parent_id` | `int` | yes | NULL | no |
| `staff_id` | `int` | yes | NULL | no |
| `class_section_id` | `int` | yes | NULL | no |
| `share_content_id` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `share_content_for_ibfk_1` (`share_content_id`) → `share_contents` (`id`)
- `share_content_for_ibfk_2` (`student_id`) → `students` (`id`)
- `share_content_for_ibfk_3` (`staff_id`) → `staff` (`id`)
- `share_content_for_ibfk_4` (`class_section_id`) → `class_sections` (`id`)
- `share_content_for_ibfk_5` (`user_parent_id`) → `users` (`id`)

Unique constraints:
- None declared

Indexes:
- `upload_content_id` (`share_content_id`)
- `student_id` (`student_id`)
- `staff_id` (`staff_id`)
- `class_section_id` (`class_section_id`)
- `user_parent_id` (`user_parent_id`)

## `share_upload_contents`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `upload_content_id` | `int` | yes | NULL | no |
| `share_content_id` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `share_upload_contents_ibfk_1` (`upload_content_id`) → `upload_contents` (`id`)
- `share_upload_contents_ibfk_2` (`share_content_id`) → `share_contents` (`id`)

Unique constraints:
- None declared

Indexes:
- `upload_content_id` (`upload_content_id`)
- `share_content_id` (`share_content_id`)

## `sidebar_menus`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `product_name` | `varchar(50)` | no | — | no |
| `permission_group_id` | `int` | yes | NULL | no |
| `icon` | `varchar(100)` | yes | NULL | no |
| `menu` | `varchar(500)` | yes | NULL | no |
| `activate_menu` | `varchar(100)` | yes | NULL | no |
| `lang_key` | `varchar(250)` | no | — | no |
| `system_level` | `int` | yes | '0' | no |
| `level` | `int` | yes | NULL | no |
| `sidebar_display` | `int` | yes | '0' | no |
| `access_permissions` | `text` | yes | — | no |
| `is_active` | `int` | no | '1' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `sidebar_menus_ibfk_1` (`permission_group_id`) → `permission_group` (`id`)

Unique constraints:
- None declared

Indexes:
- `permission_group_id` (`permission_group_id`)

## `sidebar_sub_menus`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `sidebar_menu_id` | `int` | yes | NULL | no |
| `menu` | `varchar(500)` | yes | NULL | no |
| `key` | `varchar(500)` | yes | NULL | no |
| `lang_key` | `varchar(250)` | yes | NULL | no |
| `url` | `text` | yes | — | no |
| `level` | `int` | yes | NULL | no |
| `access_permissions` | `varchar(500)` | yes | NULL | no |
| `permission_group_id` | `int` | yes | NULL | no |
| `activate_controller` | `varchar(100)` | yes | NULL | no |
| `activate_methods` | `varchar(500)` | yes | NULL | no |
| `addon_permission` | `varchar(100)` | yes | NULL | no |
| `is_active` | `int` | yes | '1' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `sidebar_sub_menus_ibfk_1` (`sidebar_menu_id`) → `sidebar_menus` (`id`)
- `sidebar_sub_menus_ibfk_2` (`permission_group_id`) → `permission_group` (`id`)

Unique constraints:
- None declared

Indexes:
- `sidebar_menu_id` (`sidebar_menu_id`)
- `permission_group_id` (`permission_group_id`)

## `sms_config`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `type` | `varchar(50)` | no | — | no |
| `name` | `varchar(100)` | no | — | no |
| `api_id` | `varchar(100)` | no | — | no |
| `authkey` | `varchar(100)` | no | — | no |
| `senderid` | `varchar(100)` | no | — | no |
| `contact` | `text` | yes | — | no |
| `username` | `varchar(150)` | yes | NULL | no |
| `url` | `varchar(150)` | yes | NULL | no |
| `password` | `varchar(150)` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'disabled' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `sms_template`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `title` | `varchar(100)` | no | — | no |
| `message` | `text` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `source`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `source` | `varchar(100)` | no | — | no |
| `description` | `text` | no | — | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `staff`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `employee_id` | `varchar(200)` | no | — | no |
| `lang_id` | `int` | no | — | no |
| `currency_id` | `int` | yes | '0' | no |
| `department` | `int` | yes | NULL | no |
| `designation` | `int` | yes | NULL | no |
| `qualification` | `varchar(200)` | no | — | no |
| `work_exp` | `varchar(200)` | no | — | no |
| `name` | `varchar(200)` | no | — | no |
| `surname` | `varchar(200)` | no | — | no |
| `father_name` | `varchar(200)` | no | — | no |
| `mother_name` | `varchar(200)` | no | — | no |
| `contact_no` | `varchar(200)` | no | — | no |
| `emergency_contact_no` | `varchar(200)` | no | — | no |
| `email` | `varchar(200)` | no | — | no |
| `dob` | `date` | no | — | no |
| `marital_status` | `varchar(100)` | no | — | no |
| `date_of_joining` | `date` | yes | NULL | no |
| `date_of_leaving` | `date` | yes | NULL | no |
| `local_address` | `varchar(300)` | no | — | no |
| `permanent_address` | `varchar(200)` | no | — | no |
| `note` | `varchar(200)` | no | — | no |
| `image` | `text` | no | — | no |
| `password` | `varchar(250)` | no | — | no |
| `gender` | `varchar(50)` | no | — | no |
| `account_title` | `varchar(200)` | no | — | no |
| `bank_account_no` | `varchar(200)` | no | — | no |
| `bank_name` | `varchar(200)` | no | — | no |
| `ifsc_code` | `varchar(200)` | no | — | no |
| `bank_branch` | `varchar(100)` | no | — | no |
| `payscale` | `varchar(200)` | no | — | no |
| `basic_salary` | `int` | yes | NULL | no |
| `epf_no` | `varchar(200)` | no | — | no |
| `contract_type` | `varchar(100)` | no | — | no |
| `shift` | `varchar(100)` | no | — | no |
| `location` | `varchar(100)` | no | — | no |
| `facebook` | `varchar(200)` | no | — | no |
| `twitter` | `varchar(200)` | no | — | no |
| `linkedin` | `varchar(200)` | no | — | no |
| `instagram` | `varchar(200)` | no | — | no |
| `resume` | `text` | no | — | no |
| `joining_letter` | `text` | no | — | no |
| `resignation_letter` | `text` | no | — | no |
| `other_document_name` | `varchar(200)` | no | — | no |
| `other_document_file` | `text` | no | — | no |
| `user_id` | `int` | no | — | no |
| `is_active` | `int` | no | — | no |
| `verification_code` | `varchar(100)` | no | — | no |
| `disable_at` | `date` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `staff_ibfk_1` (`designation`) → `staff_designation` (`id`)
- `staff_ibfk_2` (`department`) → `department` (`id`)

Unique constraints:
- `employee_id` (`employee_id`)

Indexes:
- `designation` (`designation`)
- `department` (`department`)

## `staff_attendance`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `date` | `date` | no | — | no |
| `staff_id` | `int` | no | — | no |
| `staff_attendance_type_id` | `int` | no | — | no |
| `biometric_attendence` | `int` | yes | '0' | no |
| `qrcode_attendance` | `int` | no | '0' | no |
| `biometric_device_data` | `text` | yes | — | no |
| `user_agent` | `varchar(250)` | yes | NULL | no |
| `remark` | `varchar(200)` | no | — | no |
| `is_active` | `int` | no | — | no |
| `in_time` | `time` | yes | NULL | no |
| `out_time` | `time` | yes | NULL | no |
| `created_at` | `datetime` | no | — | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `FK_staff_attendance_staff` (`staff_id`) → `staff` (`id`)
- `FK_staff_attendance_staff_attendance_type` (`staff_attendance_type_id`) → `staff_attendance_type` (`id`)

Unique constraints:
- None declared

Indexes:
- `FK_staff_attendance_staff` (`staff_id`)
- `FK_staff_attendance_staff_attendance_type` (`staff_attendance_type_id`)

## `staff_attendance_type`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `type` | `varchar(200)` | no | — | no |
| `key_value` | `varchar(200)` | no | — | no |
| `is_active` | `varchar(50)` | no | — | no |
| `for_qr_attendance` | `int` | no | '1' | no |
| `long_lang_name` | `varchar(250)` | yes | NULL | no |
| `long_name_style` | `varchar(250)` | yes | NULL | no |
| `for_schedule` | `int` | no | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `staff_attendence_schedules`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `staff_attendence_type_id` | `int` | yes | NULL | no |
| `role_id` | `int` | yes | NULL | no |
| `entry_time_from` | `time` | yes | NULL | no |
| `entry_time_to` | `time` | yes | NULL | no |
| `total_institute_hour` | `time` | yes | '00:00:00' | no |
| `is_active` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `staff_designation`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `designation` | `varchar(200)` | no | — | no |
| `is_active` | `varchar(100)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `staff_id_card`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `title` | `varchar(255)` | no | — | no |
| `school_name` | `varchar(255)` | no | — | no |
| `school_address` | `varchar(255)` | no | — | no |
| `background` | `text` | no | — | no |
| `logo` | `text` | no | — | no |
| `sign_image` | `text` | no | — | no |
| `header_color` | `varchar(100)` | no | — | no |
| `enable_vertical_card` | `int` | no | '0' | no |
| `enable_staff_role` | `tinyint(1)` | no | — | no |
| `enable_staff_id` | `tinyint(1)` | no | — | no |
| `enable_staff_department` | `tinyint(1)` | no | — | no |
| `enable_designation` | `tinyint(1)` | no | — | no |
| `enable_name` | `tinyint(1)` | no | — | no |
| `enable_fathers_name` | `tinyint(1)` | no | — | no |
| `enable_mothers_name` | `tinyint(1)` | no | — | no |
| `enable_date_of_joining` | `tinyint(1)` | no | — | no |
| `enable_permanent_address` | `tinyint(1)` | no | — | no |
| `enable_staff_dob` | `tinyint(1)` | no | — | no |
| `enable_staff_phone` | `tinyint(1)` | no | — | no |
| `enable_staff_barcode` | `tinyint(1)` | no | — | no |
| `status` | `tinyint(1)` | no | — | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `staff_leave_details`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `staff_id` | `int` | no | — | no |
| `leave_type_id` | `int` | no | — | no |
| `alloted_leave` | `decimal(10,2)` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `FK_staff_leave_details_leave_types` (`leave_type_id`) → `leave_types` (`id`)
- `FK_staff_leave_details_staff` (`staff_id`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `FK_staff_leave_details_staff` (`staff_id`)
- `FK_staff_leave_details_leave_types` (`leave_type_id`)

## `staff_leave_request`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `staff_id` | `int` | no | — | no |
| `leave_type_id` | `int` | no | — | no |
| `leave_from` | `date` | no | — | no |
| `leave_to` | `date` | no | — | no |
| `leave_days` | `decimal(10,2)` | no | — | no |
| `employee_remark` | `varchar(200)` | no | — | no |
| `admin_remark` | `varchar(200)` | no | — | no |
| `approve_date` | `date` | yes | NULL | no |
| `status` | `varchar(50)` | no | — | no |
| `applied_by` | `int` | yes | NULL | no |
| `document_file` | `text` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `date` | `date` | no | — | no |
| `half_day_leave` | `varchar(50)` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `FK_staff_leave_request_staff` (`staff_id`) → `staff` (`id`)
- `staff_leave_request_ibfk_1` (`applied_by`) → `staff` (`id`)
- `staff_leave_request_ibfk_2` (`leave_type_id`) → `leave_types` (`id`)

Unique constraints:
- None declared

Indexes:
- `FK_staff_leave_request_staff` (`staff_id`)
- `FK_staff_leave_request_leave_types` (`leave_type_id`)
- `applied_by` (`applied_by`)

## `staff_payroll`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `basic_salary` | `int` | no | — | no |
| `pay_scale` | `varchar(200)` | no | — | no |
| `grade` | `varchar(50)` | no | — | no |
| `is_active` | `varchar(50)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `staff_payslip`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `staff_id` | `int` | no | — | no |
| `basic` | `decimal(10,2)` | no | — | no |
| `total_allowance` | `decimal(10,2)` | no | — | no |
| `total_deduction` | `decimal(10,2)` | no | — | no |
| `leave_deduction` | `int` | no | — | no |
| `tax` | `varchar(200)` | no | — | no |
| `net_salary` | `decimal(10,2)` | no | — | no |
| `status` | `varchar(100)` | no | — | no |
| `month` | `varchar(200)` | no | — | no |
| `year` | `varchar(200)` | no | — | no |
| `payment_mode` | `varchar(200)` | no | — | no |
| `payment_date` | `date` | no | — | no |
| `remark` | `varchar(200)` | no | — | no |
| `generated_by` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `FK_staff_payslip_staff` (`staff_id`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `FK_staff_payslip_staff` (`staff_id`)

## `staff_rating`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `staff_id` | `int` | no | — | no |
| `comment` | `text` | no | — | no |
| `rate` | `int` | no | — | no |
| `user_id` | `int` | no | — | no |
| `role` | `varchar(255)` | no | — | no |
| `status` | `int` | no | — | no |
| `entrydt` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `FK_staff_rating_staff` (`staff_id`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `FK_staff_rating_staff` (`staff_id`)

## `staff_roles`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `role_id` | `int` | yes | NULL | no |
| `staff_id` | `int` | yes | NULL | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `FK_staff_roles_roles` (`role_id`) → `roles` (`id`)
- `FK_staff_roles_staff` (`staff_id`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `role_id` (`role_id`)
- `staff_id` (`staff_id`)

## `staff_timeline`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `staff_id` | `int` | no | — | no |
| `title` | `varchar(200)` | no | — | no |
| `timeline_date` | `date` | no | — | no |
| `description` | `varchar(300)` | no | — | no |
| `document` | `text` | no | — | no |
| `status` | `varchar(200)` | no | — | no |
| `date` | `date` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `FK_staff_timeline_staff` (`staff_id`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `FK_staff_timeline_staff` (`staff_id`)

## `students`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `parent_id` | `int` | no | — | no |
| `admission_no` | `varchar(100)` | yes | NULL | no |
| `roll_no` | `varchar(100)` | yes | NULL | no |
| `admission_date` | `date` | yes | NULL | no |
| `firstname` | `varchar(100)` | yes | NULL | no |
| `middlename` | `varchar(255)` | yes | NULL | no |
| `lastname` | `varchar(100)` | yes | NULL | no |
| `rte` | `varchar(20)` | yes | NULL | no |
| `image` | `text` | yes | — | no |
| `mobileno` | `varchar(100)` | yes | NULL | no |
| `email` | `varchar(100)` | yes | NULL | no |
| `state` | `varchar(100)` | yes | NULL | no |
| `city` | `varchar(100)` | yes | NULL | no |
| `pincode` | `varchar(100)` | yes | NULL | no |
| `religion` | `varchar(100)` | yes | NULL | no |
| `cast` | `varchar(50)` | yes | NULL | no |
| `dob` | `date` | yes | NULL | no |
| `gender` | `varchar(100)` | yes | NULL | no |
| `current_address` | `text` | yes | — | no |
| `permanent_address` | `text` | yes | — | no |
| `category_id` | `varchar(100)` | yes | NULL | no |
| `school_house_id` | `int` | yes | NULL | no |
| `blood_group` | `varchar(200)` | no | — | no |
| `hostel_room_id` | `int` | yes | NULL | no |
| `adhar_no` | `varchar(100)` | yes | NULL | no |
| `samagra_id` | `varchar(100)` | yes | NULL | no |
| `bank_account_no` | `varchar(100)` | yes | NULL | no |
| `bank_name` | `varchar(100)` | yes | NULL | no |
| `ifsc_code` | `varchar(100)` | yes | NULL | no |
| `guardian_is` | `varchar(100)` | no | — | no |
| `father_name` | `varchar(100)` | yes | NULL | no |
| `father_phone` | `varchar(100)` | yes | NULL | no |
| `father_occupation` | `varchar(100)` | yes | NULL | no |
| `mother_name` | `varchar(100)` | yes | NULL | no |
| `mother_phone` | `varchar(100)` | yes | NULL | no |
| `mother_occupation` | `varchar(100)` | yes | NULL | no |
| `guardian_name` | `varchar(100)` | yes | NULL | no |
| `guardian_relation` | `varchar(100)` | yes | NULL | no |
| `guardian_phone` | `varchar(100)` | yes | NULL | no |
| `guardian_occupation` | `varchar(150)` | no | — | no |
| `guardian_address` | `text` | yes | — | no |
| `guardian_email` | `varchar(100)` | yes | NULL | no |
| `father_pic` | `text` | no | — | no |
| `mother_pic` | `text` | no | — | no |
| `guardian_pic` | `text` | no | — | no |
| `is_active` | `varchar(255)` | yes | 'yes' | no |
| `previous_school` | `text` | yes | — | no |
| `height` | `varchar(100)` | no | — | no |
| `weight` | `varchar(100)` | no | — | no |
| `measurement_date` | `date` | yes | NULL | no |
| `dis_reason` | `int` | no | — | no |
| `note` | `varchar(200)` | yes | NULL | no |
| `dis_note` | `text` | no | — | no |
| `about` | `text` | yes | — | no |
| `designation` | `varchar(255)` | yes | NULL | no |
| `app_key` | `text` | yes | — | no |
| `parent_app_key` | `text` | yes | — | no |
| `created_by` | `int` | yes | NULL | no |
| `disable_at` | `date` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- `idx_admission_no` (`admission_no`)
- `idx_roll_no` (`roll_no`)
- `idx_mobileno` (`mobileno`)
- `idx_email` (`email`)
- `idx_firstname` (`firstname`)

## `student_applied_discounts`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_fees_deposite_id` | `int` | yes | NULL | no |
| `student_fees_discount_id` | `int` | yes | NULL | no |
| `date` | `date` | yes | NULL | no |
| `invoice_id` | `int` | yes | NULL | no |
| `sub_invoice_id` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_applied_discounts_ibfk_1` (`student_fees_deposite_id`) → `student_fees_deposite` (`id`)
- `student_applied_discounts_ibfk_2` (`student_fees_discount_id`) → `student_fees_discounts` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_fees_deposite_id` (`student_fees_deposite_id`)
- `student_fees_discount_id` (`student_fees_discount_id`)

## `student_applyleave`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_session_id` | `int` | no | — | no |
| `from_date` | `date` | no | — | no |
| `to_date` | `date` | no | — | no |
| `apply_date` | `date` | no | — | no |
| `status` | `int` | no | — | no |
| `docs` | `text` | yes | — | no |
| `reason` | `text` | no | — | no |
| `approve_by` | `int` | yes | NULL | no |
| `approve_date` | `date` | yes | NULL | no |
| `request_type` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_applyleave_ibfk_1` (`student_session_id`) → `student_session` (`id`)
- `student_applyleave_ibfk_2` (`approve_by`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_session_id` (`student_session_id`)
- `approve_by` (`approve_by`)

## `student_attendences`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_session_id` | `int` | yes | NULL | no |
| `biometric_attendence` | `int` | no | '0' | no |
| `qrcode_attendance` | `int` | no | '0' | no |
| `date` | `date` | yes | NULL | no |
| `attendence_type_id` | `int` | yes | NULL | no |
| `remark` | `varchar(200)` | no | — | no |
| `biometric_device_data` | `text` | yes | — | no |
| `user_agent` | `varchar(250)` | yes | NULL | no |
| `in_time` | `time` | yes | NULL | no |
| `out_time` | `time` | yes | NULL | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_attendences_ibfk_1` (`attendence_type_id`) → `attendence_type` (`id`)
- `student_attendences_ibfk_2` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_session_id` (`student_session_id`)
- `attendence_type_id` (`attendence_type_id`)

## `student_attendence_schedules`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `attendence_type_id` | `int` | yes | NULL | no |
| `class_section_id` | `int` | yes | NULL | no |
| `entry_time_from` | `time` | yes | NULL | no |
| `entry_time_to` | `time` | yes | NULL | no |
| `total_institute_hour` | `time` | yes | NULL | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `student_dashboard_settings`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(250)` | yes | NULL | no |
| `short_code` | `varchar(255)` | no | — | no |
| `is_student` | `int` | yes | NULL | no |
| `is_parent` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `student_doc`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_id` | `int` | yes | NULL | no |
| `title` | `varchar(200)` | yes | NULL | no |
| `doc` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- `idx_student_id` (`student_id`)

## `student_edit_fields`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(250)` | yes | NULL | no |
| `status` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `student_educational_details`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `course` | `varchar(255)` | no | — | no |
| `university` | `varchar(255)` | no | — | no |
| `education_year` | `varchar(255)` | no | — | no |
| `education_detail` | `varchar(255)` | no | — | no |
| `student_id` | `varchar(255)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `student_fees`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_session_id` | `int` | yes | NULL | no |
| `feemaster_id` | `int` | yes | NULL | no |
| `amount` | `decimal(10,2)` | yes | NULL | no |
| `amount_discount` | `decimal(10,2)` | no | — | no |
| `amount_fine` | `decimal(10,2)` | no | '0.00' | no |
| `description` | `text` | yes | — | no |
| `date` | `date` | yes | NULL | no |
| `payment_mode` | `varchar(50)` | no | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_fees_ibfk_1` (`feemaster_id`) → `feemasters` (`id`)
- `student_fees_ibfk_2` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `feemaster_id` (`feemaster_id`)
- `student_session_id` (`student_session_id`)

## `student_fees_deposite`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_fees_master_id` | `int` | yes | NULL | no |
| `fee_groups_feetype_id` | `int` | yes | NULL | no |
| `student_transport_fee_id` | `int` | yes | NULL | no |
| `amount_detail` | `text` | yes | — | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_fees_deposite_ibfk_1` (`student_transport_fee_id`) → `student_transport_fees` (`id`)
- `student_fees_deposite_ibfk_2` (`student_fees_master_id`) → `student_fees_master` (`id`)
- `student_fees_deposite_ibfk_3` (`fee_groups_feetype_id`) → `fee_groups_feetype` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_fees_master_id` (`student_fees_master_id`)
- `fee_groups_feetype_id` (`fee_groups_feetype_id`)
- `student_transport_fee_id` (`student_transport_fee_id`)

## `student_fees_discounts`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_session_id` | `int` | yes | NULL | no |
| `fees_discount_id` | `int` | yes | NULL | no |
| `status` | `varchar(20)` | yes | 'assigned' | no |
| `payment_id` | `varchar(50)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_fees_discounts_ibfk_1` (`fees_discount_id`) → `fees_discounts` (`id`)
- `student_fees_discounts_ibfk_2` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_session_id` (`student_session_id`)
- `fees_discount_id` (`fees_discount_id`)

## `student_fees_master`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `is_system` | `int` | no | '0' | no |
| `student_session_id` | `int` | yes | NULL | no |
| `fee_session_group_id` | `int` | yes | NULL | no |
| `amount` | `decimal(10,2)` | yes | '0.00' | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_fees_master_ibfk_1` (`fee_session_group_id`) → `fee_session_groups` (`id`)
- `student_fees_master_ibfk_2` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_session_id` (`student_session_id`)
- `fee_session_group_id` (`fee_session_group_id`)

## `student_fees_processing`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `gateway_ins_id` | `int` | no | — | no |
| `fee_category` | `varchar(255)` | no | — | no |
| `student_fees_master_id` | `int` | yes | NULL | no |
| `fee_groups_feetype_id` | `int` | yes | NULL | no |
| `student_transport_fee_id` | `int` | yes | NULL | no |
| `amount_detail` | `text` | yes | — | no |
| `is_active` | `varchar(10)` | no | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_fees_processing_ibfk_1` (`student_fees_master_id`) → `student_fees_master` (`id`)
- `student_fees_processing_ibfk_2` (`student_transport_fee_id`) → `student_transport_fees` (`id`)
- `student_fees_processing_ibfk_3` (`fee_groups_feetype_id`) → `fee_groups_feetype` (`id`)
- `student_fees_processing_ibfk_4` (`gateway_ins_id`) → `gateway_ins` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_fees_master_id` (`student_fees_master_id`)
- `fee_groups_feetype_id` (`fee_groups_feetype_id`)
- `student_transport_fee_id` (`student_transport_fee_id`)
- `gateway_ins_id` (`gateway_ins_id`)

## `student_refrence`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(255)` | no | — | no |
| `relation` | `varchar(255)` | no | — | no |
| `age` | `varchar(255)` | no | — | no |
| `profession` | `varchar(255)` | no | — | no |
| `contact` | `varchar(255)` | no | — | no |
| `student_id` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `student_session`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `student_id` | `int` | yes | NULL | no |
| `class_id` | `int` | yes | NULL | no |
| `section_id` | `int` | yes | NULL | no |
| `hostel_room_id` | `int` | yes | NULL | no |
| `vehroute_id` | `int` | yes | NULL | no |
| `route_pickup_point_id` | `int` | yes | NULL | no |
| `transport_fees` | `decimal(10,2)` | no | '0.00' | no |
| `fees_discount` | `decimal(10,2)` | no | '0.00' | no |
| `is_leave` | `int` | no | '0' | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `is_alumni` | `int` | no | — | no |
| `default_login` | `int` | no | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_session_ibfk_1` (`session_id`) → `sessions` (`id`)
- `student_session_ibfk_2` (`student_id`) → `students` (`id`)
- `student_session_ibfk_3` (`class_id`) → `classes` (`id`)
- `student_session_ibfk_4` (`section_id`) → `sections` (`id`)
- `student_session_ibfk_5` (`vehroute_id`) → `vehicle_routes` (`id`)
- `student_session_ibfk_6` (`route_pickup_point_id`) → `route_pickup_point` (`id`)
- `student_session_ibfk_7` (`hostel_room_id`) → `hostel_rooms` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)
- `student_id` (`student_id`)
- `class_id` (`class_id`)
- `section_id` (`section_id`)
- `student_session_ibfk_5` (`vehroute_id`)
- `hostel_room_id` (`hostel_room_id`)
- `student_session_ibfk_6` (`route_pickup_point_id`)

## `student_skills_detail`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `skill_category` | `varchar(255)` | no | — | no |
| `skill_detail` | `varchar(255)` | no | — | no |
| `student_id` | `varchar(255)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `student_subject_attendances`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_session_id` | `int` | yes | NULL | no |
| `subject_timetable_id` | `int` | yes | NULL | no |
| `attendence_type_id` | `int` | yes | NULL | no |
| `date` | `date` | yes | NULL | no |
| `remark` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_subject_attendances_ibfk_1` (`attendence_type_id`) → `attendence_type` (`id`)
- `student_subject_attendances_ibfk_2` (`student_session_id`) → `student_session` (`id`)
- `student_subject_attendances_ibfk_3` (`subject_timetable_id`) → `subject_timetable` (`id`)

Unique constraints:
- None declared

Indexes:
- `attendence_type_id` (`attendence_type_id`)
- `student_session_id` (`student_session_id`)
- `subject_timetable_id` (`subject_timetable_id`)

## `student_timeline`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_id` | `int` | no | — | no |
| `title` | `varchar(200)` | no | — | no |
| `timeline_date` | `date` | no | — | no |
| `description` | `text` | no | — | no |
| `document` | `text` | yes | — | no |
| `status` | `varchar(200)` | no | — | no |
| `created_student_id` | `int` | no | — | no |
| `date` | `date` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_timeline_ibfk_1` (`student_id`) → `students` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_id` (`student_id`)

## `student_transport_fees`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `transport_feemaster_id` | `int` | no | — | no |
| `student_session_id` | `int` | no | — | no |
| `route_pickup_point_id` | `int` | no | — | no |
| `generated_by` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `student_transport_fees_ibfk_1` (`student_session_id`) → `student_session` (`id`)
- `student_transport_fees_ibfk_2` (`route_pickup_point_id`) → `route_pickup_point` (`id`)
- `student_transport_fees_ibfk_3` (`transport_feemaster_id`) → `transport_feemaster` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_session_id` (`student_session_id`)
- `route_pickup_point_id` (`route_pickup_point_id`)
- `transport_feemaster_id` (`transport_feemaster_id`)

## `student_work_experience`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `institute` | `text` | no | — | no |
| `designation` | `text` | no | — | no |
| `year` | `varchar(255)` | no | — | no |
| `location` | `text` | no | — | no |
| `detail` | `text` | no | — | no |
| `student_id` | `varchar(255)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `subjects`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(100)` | yes | NULL | no |
| `code` | `varchar(100)` | no | — | no |
| `type` | `varchar(100)` | no | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- `idx_name` (`name`)
- `idx_code` (`code`)

## `subject_groups`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `varchar(250)` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `session_id` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `subject_groups_ibfk_1` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)

## `subject_group_class_sections`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `subject_group_id` | `int` | yes | NULL | no |
| `class_section_id` | `int` | yes | NULL | no |
| `session_id` | `int` | yes | NULL | no |
| `description` | `text` | yes | — | no |
| `is_active` | `int` | yes | '0' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `subject_group_class_sections_ibfk_1` (`class_section_id`) → `class_sections` (`id`)
- `subject_group_class_sections_ibfk_2` (`subject_group_id`) → `subject_groups` (`id`)
- `subject_group_class_sections_ibfk_3` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `class_section_id` (`class_section_id`)
- `subject_group_id` (`subject_group_id`)
- `session_id` (`session_id`)

## `subject_group_subjects`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `subject_group_id` | `int` | yes | NULL | no |
| `session_id` | `int` | yes | NULL | no |
| `subject_id` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `subject_group_subjects_ibfk_1` (`subject_group_id`) → `subject_groups` (`id`)
- `subject_group_subjects_ibfk_2` (`session_id`) → `sessions` (`id`)
- `subject_group_subjects_ibfk_3` (`subject_id`) → `subjects` (`id`)

Unique constraints:
- None declared

Indexes:
- `subject_group_id` (`subject_group_id`)
- `session_id` (`session_id`)
- `subject_id` (`subject_id`)

## `subject_syllabus`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `topic_id` | `int` | no | — | no |
| `session_id` | `int` | no | — | no |
| `created_by` | `int` | no | — | no |
| `created_for` | `int` | no | — | no |
| `date` | `date` | no | — | no |
| `time_from` | `varchar(255)` | no | — | no |
| `time_to` | `varchar(255)` | no | — | no |
| `presentation` | `text` | no | — | no |
| `attachment` | `text` | no | — | no |
| `lacture_youtube_url` | `varchar(255)` | no | — | no |
| `lacture_video` | `text` | no | — | no |
| `sub_topic` | `text` | no | — | no |
| `teaching_method` | `text` | no | — | no |
| `general_objectives` | `text` | no | — | no |
| `previous_knowledge` | `text` | no | — | no |
| `comprehensive_questions` | `text` | no | — | no |
| `status` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `subject_syllabus_ibfk_1` (`topic_id`) → `topic` (`id`)
- `subject_syllabus_ibfk_2` (`session_id`) → `sessions` (`id`)
- `subject_syllabus_ibfk_3` (`created_by`) → `staff` (`id`)
- `subject_syllabus_ibfk_4` (`created_for`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `topic_id` (`topic_id`)
- `session_id` (`session_id`)
- `created_by` (`created_by`)
- `created_for` (`created_for`)

## `subject_timetable`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | yes | NULL | no |
| `class_id` | `int` | yes | NULL | no |
| `section_id` | `int` | yes | NULL | no |
| `subject_group_id` | `int` | yes | NULL | no |
| `subject_group_subject_id` | `int` | yes | NULL | no |
| `staff_id` | `int` | yes | NULL | no |
| `day` | `varchar(20)` | yes | NULL | no |
| `time_from` | `varchar(20)` | yes | NULL | no |
| `time_to` | `varchar(20)` | yes | NULL | no |
| `start_time` | `time` | yes | NULL | no |
| `end_time` | `time` | yes | NULL | no |
| `room_no` | `varchar(20)` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `subject_timetable_ibfk_1` (`class_id`) → `classes` (`id`)
- `subject_timetable_ibfk_2` (`section_id`) → `sections` (`id`)
- `subject_timetable_ibfk_3` (`subject_group_id`) → `subject_groups` (`id`)
- `subject_timetable_ibfk_4` (`subject_group_subject_id`) → `subject_group_subjects` (`id`)
- `subject_timetable_ibfk_5` (`staff_id`) → `staff` (`id`)
- `subject_timetable_ibfk_6` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `class_id` (`class_id`)
- `section_id` (`section_id`)
- `subject_group_id` (`subject_group_id`)
- `subject_group_subject_id` (`subject_group_subject_id`)
- `staff_id` (`staff_id`)
- `session_id` (`session_id`)

## `submit_assignment`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `homework_id` | `int` | no | — | no |
| `student_id` | `int` | no | — | no |
| `message` | `text` | no | — | no |
| `docs` | `text` | no | — | no |
| `file_name` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `submit_assignment_ibfk_1` (`student_id`) → `students` (`id`)
- `submit_assignment_ibfk_2` (`homework_id`) → `homework` (`id`)

Unique constraints:
- None declared

Indexes:
- `student_id` (`student_id`)
- `homework_id` (`homework_id`)

## `template_admitcards`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `template` | `varchar(250)` | yes | NULL | no |
| `heading` | `text` | yes | — | no |
| `title` | `text` | yes | — | no |
| `left_logo` | `text` | yes | — | no |
| `right_logo` | `text` | yes | — | no |
| `exam_name` | `varchar(200)` | yes | NULL | no |
| `school_name` | `varchar(200)` | yes | NULL | no |
| `exam_center` | `varchar(200)` | yes | NULL | no |
| `sign` | `text` | yes | — | no |
| `background_img` | `text` | yes | — | no |
| `is_name` | `int` | no | '1' | no |
| `is_father_name` | `int` | no | '1' | no |
| `is_mother_name` | `int` | no | '1' | no |
| `is_dob` | `int` | no | '1' | no |
| `is_admission_no` | `int` | no | '1' | no |
| `is_roll_no` | `int` | no | '1' | no |
| `is_address` | `int` | no | '1' | no |
| `is_gender` | `int` | no | '1' | no |
| `is_photo` | `int` | no | — | no |
| `is_class` | `int` | no | '0' | no |
| `is_section` | `int` | no | '0' | no |
| `is_active` | `int` | yes | '0' | no |
| `content_footer` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `template_marksheets`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `header_image` | `text` | yes | — | no |
| `template` | `varchar(200)` | yes | NULL | no |
| `heading` | `text` | yes | — | no |
| `title` | `text` | yes | — | no |
| `left_logo` | `text` | yes | — | no |
| `right_logo` | `text` | yes | — | no |
| `exam_name` | `varchar(200)` | yes | NULL | no |
| `school_name` | `varchar(200)` | yes | NULL | no |
| `exam_center` | `varchar(200)` | yes | NULL | no |
| `left_sign` | `text` | yes | — | no |
| `middle_sign` | `text` | yes | — | no |
| `right_sign` | `text` | yes | — | no |
| `exam_session` | `int` | yes | '1' | no |
| `is_name` | `int` | yes | '1' | no |
| `is_father_name` | `int` | yes | '1' | no |
| `is_mother_name` | `int` | yes | '1' | no |
| `is_dob` | `int` | yes | '1' | no |
| `is_admission_no` | `int` | yes | '1' | no |
| `is_roll_no` | `int` | yes | '1' | no |
| `is_photo` | `int` | yes | '1' | no |
| `is_division` | `int` | no | '1' | no |
| `is_rank` | `int` | no | '0' | no |
| `is_customfield` | `int` | no | — | no |
| `background_img` | `text` | yes | — | no |
| `date` | `varchar(20)` | yes | NULL | no |
| `is_class` | `int` | no | '0' | no |
| `is_teacher_remark` | `int` | no | '1' | no |
| `is_section` | `int` | no | '0' | no |
| `content` | `text` | yes | — | no |
| `content_footer` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `topic`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | no | — | no |
| `lesson_id` | `int` | no | — | no |
| `name` | `varchar(255)` | no | — | no |
| `status` | `int` | no | — | no |
| `complete_date` | `date` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `topic_ibfk_1` (`session_id`) → `sessions` (`id`)
- `topic_ibfk_2` (`lesson_id`) → `lesson` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)
- `lesson_id` (`lesson_id`)

## `transfer_certificate_fields`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `name` | `text` | yes | — | no |
| `lang_key` | `text` | yes | — | no |
| `status` | `int` | yes | NULL | no |
| `position` | `int` | no | — | no |
| `is_default` | `int` | no | '0' | no |
| `is_active` | `int` | no | '1' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `transfer_certificate_no`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `student_session_id` | `int` | no | — | no |
| `tc_no` | `int` | no | — | no |
| `is_regenerte` | `int` | no | — | no |
| `create_at` | `datetime` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `transfer_certificate_settings`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `tc_no_start` | `int` | no | — | no |
| `header_image` | `text` | yes | — | no |
| `footer_content` | `text` | yes | — | no |
| `class_teacher_signature` | `text` | yes | — | no |
| `checked_by` | `text` | yes | — | no |
| `signature_of_principle` | `text` | yes | — | no |
| `create_at` | `datetime` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `transport_feemaster`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `session_id` | `int` | no | — | no |
| `month` | `varchar(50)` | yes | NULL | no |
| `due_date` | `date` | yes | NULL | no |
| `fine_amount` | `decimal(10,2)` | yes | '0.00' | no |
| `fine_type` | `varchar(50)` | yes | NULL | no |
| `fine_percentage` | `decimal(10,2)` | yes | '0.00' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `transport_feemaster_ibfk_1` (`session_id`) → `sessions` (`id`)

Unique constraints:
- None declared

Indexes:
- `session_id` (`session_id`)

## `transport_route`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `route_title` | `varchar(100)` | yes | NULL | no |
| `no_of_vehicle` | `int` | yes | NULL | no |
| `note` | `text` | yes | — | no |
| `is_active` | `varchar(255)` | yes | 'no' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `upload_contents`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `content_type_id` | `int` | no | — | no |
| `image` | `text` | yes | — | no |
| `thumb_path` | `text` | yes | — | no |
| `dir_path` | `text` | yes | — | no |
| `real_name` | `text` | no | — | no |
| `img_name` | `text` | yes | — | no |
| `thumb_name` | `text` | yes | — | no |
| `file_type` | `varchar(100)` | no | — | no |
| `mime_type` | `text` | no | — | no |
| `file_size` | `varchar(100)` | no | — | no |
| `vid_url` | `text` | no | — | no |
| `vid_title` | `varchar(250)` | no | — | no |
| `upload_by` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `upload_contents_ibfk_1` (`upload_by`) → `staff` (`id`)
- `upload_contents_ibfk_2` (`content_type_id`) → `content_types` (`id`)

Unique constraints:
- None declared

Indexes:
- `upload_by` (`upload_by`)
- `upload_contents_ibfk_2` (`content_type_id`)
- `idx_file_type` (`file_type`)

## `userlog`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `user` | `varchar(100)` | yes | NULL | no |
| `role` | `varchar(100)` | yes | NULL | no |
| `class_section_id` | `int` | yes | NULL | no |
| `ipaddress` | `varchar(100)` | yes | NULL | no |
| `user_agent` | `varchar(500)` | yes | NULL | no |
| `login_datetime` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `userlog_ibfk_1` (`class_section_id`) → `class_sections` (`id`)

Unique constraints:
- None declared

Indexes:
- `class_section_id` (`class_section_id`)

## `users`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `user_id` | `int` | no | — | no |
| `username` | `varchar(50)` | yes | NULL | no |
| `password` | `varchar(50)` | yes | NULL | no |
| `childs` | `text` | no | — | no |
| `role` | `varchar(30)` | no | — | no |
| `lang_id` | `int` | no | — | no |
| `currency_id` | `int` | yes | '0' | no |
| `verification_code` | `varchar(200)` | no | — | no |
| `login_token` | `varchar(255)` | no | — | no |
| `is_active` | `varchar(255)` | yes | 'yes' | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `users_authentication`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `users_id` | `int` | no | — | no |
| `token` | `varchar(255)` | no | — | no |
| `staff_id` | `int` | yes | NULL | no |
| `expired_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared

## `vehicles`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `vehicle_no` | `varchar(20)` | yes | NULL | no |
| `vehicle_model` | `varchar(100)` | no | 'None' | no |
| `vehicle_photo` | `text` | yes | — | no |
| `manufacture_year` | `varchar(4)` | yes | NULL | no |
| `registration_number` | `varchar(50)` | no | — | no |
| `chasis_number` | `varchar(100)` | no | — | no |
| `max_seating_capacity` | `varchar(255)` | no | — | no |
| `driver_name` | `varchar(50)` | yes | NULL | no |
| `driver_licence` | `varchar(50)` | no | 'None' | no |
| `driver_contact` | `varchar(20)` | yes | NULL | no |
| `note` | `text` | yes | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- `idx_vehicle_no` (`vehicle_no`)

## `vehicle_routes`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `route_id` | `int` | yes | NULL | no |
| `vehicle_id` | `int` | yes | NULL | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `vehicle_routes_ibfk_1` (`route_id`) → `transport_route` (`id`)
- `vehicle_routes_ibfk_2` (`vehicle_id`) → `vehicles` (`id`)

Unique constraints:
- None declared

Indexes:
- `route_id` (`route_id`)
- `vehicle_id` (`vehicle_id`)

## `video_tutorial`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `title` | `varchar(100)` | no | — | no |
| `vid_title` | `text` | yes | — | no |
| `description` | `text` | no | — | no |
| `thumb_path` | `varchar(500)` | yes | NULL | no |
| `dir_path` | `varchar(500)` | yes | NULL | no |
| `img_name` | `text` | no | — | no |
| `thumb_name` | `text` | no | — | no |
| `video_link` | `varchar(100)` | no | — | no |
| `created_by` | `int` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `video_tutorial_ibfk_1` (`created_by`) → `staff` (`id`)

Unique constraints:
- None declared

Indexes:
- `created_by` (`created_by`)
- `idx_title` (`title`)

## `video_tutorial_class_sections`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `video_tutorial_id` | `int` | no | — | no |
| `class_section_id` | `int` | no | — | no |
| `created_date` | `date` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `video_tutorial_class_sections_ibfk_1` (`class_section_id`) → `class_sections` (`id`)
- `video_tutorial_class_sections_ibfk_2` (`video_tutorial_id`) → `video_tutorial` (`id`)

Unique constraints:
- None declared

Indexes:
- `class_section_id` (`class_section_id`)
- `video_tutorial_id` (`video_tutorial_id`)

## `visitors_book`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `staff_id` | `int` | yes | NULL | no |
| `student_session_id` | `int` | yes | NULL | no |
| `source` | `varchar(100)` | yes | NULL | no |
| `purpose` | `varchar(255)` | no | — | no |
| `name` | `varchar(100)` | no | — | no |
| `email` | `varchar(100)` | yes | NULL | no |
| `contact` | `varchar(12)` | no | — | no |
| `id_proof` | `varchar(50)` | no | — | no |
| `no_of_people` | `int` | no | — | no |
| `date` | `date` | no | — | no |
| `in_time` | `varchar(20)` | no | — | no |
| `out_time` | `varchar(20)` | no | — | no |
| `note` | `text` | no | — | no |
| `image` | `text` | yes | — | no |
| `meeting_with` | `varchar(20)` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- `visitors_book_ibfk_1` (`staff_id`) → `staff` (`id`)
- `visitors_book_ibfk_2` (`student_session_id`) → `student_session` (`id`)

Unique constraints:
- None declared

Indexes:
- `staff_id` (`staff_id`)
- `student_session_id` (`student_session_id`)

## `visitors_purpose`

Engine: InnoDB; charset: utf8mb3; collation: unspecified

| Column | Type | Nullable | Default | Auto increment |
|---|---|---:|---|---:|
| `id` | `int` | no | — | no |
| `visitors_purpose` | `varchar(100)` | no | — | no |
| `description` | `text` | no | — | no |
| `created_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |
| `updated_at` | `timestamp` | no | CURRENT_TIMESTAMP | no |

Primary key: `id`

Foreign keys:
- None declared

Unique constraints:
- None declared

Indexes:
- None declared
