# Smart School authentication API

## Local setup

Use localhost consistently in the browser. The UI runs at http://localhost:3000/login and Laravel at http://localhost:8000. The only development database is smart_school_modern. The local migrations and reference roles are already installed. Use an interactive PowerShell terminal for administrator setup.

~~~powershell
Set-Location D:\smart_school_modern\backend
$php = 'C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe'
& $php artisan school:create-admin
~~~

The original school:first-admin name remains an alias. The command verifies the database and system role 7, activates the role and verifies full staff access before commit. It prompts for name, unique email, date of birth (required by staff.dob), hidden password and confirmation. Use at least 12 characters and at most 72 UTF-8 bytes. No registration endpoint exists. The command refuses a second Super Admin. It creates the staff record, assignment and password-hashed Laravel identity in one transaction. The required legacy password field stays empty. Profile edits update only the Laravel display name.

At http://localhost:3000/login choose **Staff, teacher or administrator** and use the email and password entered above. Select the appropriate academic session in the header for session-specific pages. The first sign-in does not change the school default.

For an existing active non-super account, use **school:link-account** with the portal and verified numeric source ID. For staff use staff.id. For student or parent use portal_users.id, never students.id. Verify ownership of the unique recovery address before linking. The CLI prompts for new credentials. It does not import a legacy password. This is an operator action, separate from future admission and HR workflows.

If the local servers have stopped, start each in its own terminal.

~~~powershell
Set-Location D:\smart_school_modern\backend
& 'C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe' artisan serve --host=127.0.0.1 --port=8000
~~~

~~~powershell
Set-Location D:\smart_school_modern\frontend
npm.cmd run dev
~~~

Local password recovery uses a separate loopback Mailpit instance. If stopped, restart it before requesting a link.

~~~powershell
& 'C:\laragon\bin\mailpit\1.22.3\mailpit.exe' --listen 127.0.0.1:18025 --smtp 127.0.0.1:11025
~~~

Local backend .env now selects smtp, 127.0.0.1 and port 11025. Open http://127.0.0.1:18025 on this machine. This catches local messages without external delivery. Treat the inbox and links as private. Use a real mail transport, HTTPS, secure cookies, debug disabled and explicit trusted origins before deployment. Keep Laravel FRONTEND_URL, SANCTUM_STATEFUL_DOMAINS (host and port), Next FRONTEND_URL, NEXT_PUBLIC_API_URL and SESSION_COOKIE consistent if changing defaults. Never put passwords in CLI arguments or URLs.

## SPA protocol

Use Accept application/json, the browser origin http://localhost:3000 and credentials on all requests. Start with GET /sanctum/csrf-cookie (204). The client keeps the HTTP-only school_session cookie and returns the decoded XSRF-TOKEN cookie as X-XSRF-TOKEN on writes. Axios refreshes CSRF on a 419 and retries once. No bearer token or password is stored in browser storage. Next proxy validates the session with Laravel before rendering the protected workspace. Laravel rechecks linked account status, session stamp and permissions on each protected API call.

Routes below use /api. Success returns JSON with HTTP 200 unless noted.

| Method and path | Request and result |
|---|---|
| GET /login-challenge?portal=staff | Use staff, student or parent. Returns image, a PNG data URL or null. Enabled codes expire after three minutes and are consumed on verification. |
| POST /login | login, password, portal and captcha when enabled. Staff includes Admin, Teacher, Super Admin and other staff roles. Returns id, name, email, role, portal, permissions and linked children. Login rotates the session. |
| POST /forgot-password | email. Generic response for unknown, inactive and eligible accounts. Reset tokens expire after 60 minutes and issuance is throttled. |
| POST /reset-password | email, token, password, password_confirmation. The frontend reads email and token from the link fragment. Single use. |
| GET /user or /profile | Current identity with selected_student_id. All remaining routes require a valid session. |
| PATCH /profile | name only, up to 100 characters. No changes to roles, recovery address or academic records. |
| POST /profile/child | student_id must be an active child of the current parent. |
| POST /change-password | current_password, password, password_confirmation. Rotates the session and invalidates other sessions on their next request. |
| GET /sessions | Current user's unexpired database sessions with current, ip and last_activity (Unix seconds). No raw session IDs. |
| POST /sessions/revoke-others | Expires other session payloads belonging to this identity. |
| GET /profile/activity | Own paginated login activity. User labels use identity IDs. |
| GET /login-activity | Paginated activity for user_log.view, including unresolved failed attempts. |
| GET /roles | Role catalog. Requires superadmin.view or Super Admin wildcard. |
| GET /roles/{role}/permissions | Raw role grants in original ID order, same restriction. |
| GET /permissions | Permission groups, categories and portal flags, same restriction. |
| POST /logout | Invalidates the current session and renews CSRF. |

Errors include 401 invalid credentials, inactive account or expired session, 403 missing grant or unrelated child, 409 already signed in, 419 stale CSRF, 422 field validation, 429 throttling and 503 unavailable challenge or mail configuration. Login limits are five submissions per normalized identifier and IP per minute plus 30 per IP. Error bodies use message and, for validation, errors keyed by field.

## Access decisions

- Laravel users has nullable unique staff_id and portal_user_id with restrictive foreign keys. Exactly one link must resolve. Passwords use Laravel hashing. A unique Laravel recovery email is required even for a shared household.
- Staff uses email. Original roles.is_active and staff_roles.is_active default to zero and the legacy lookup does not treat these as suspension flags. staff.is_active controls suspension. The first staff assignment by ID determines the role. Only the flagged system role 7 named Super Admin gets wildcard access. Other grants use active groups and category.action with view, add, edit or delete. Original duplicate grants for Admin categories 108 and 109 remain intact. Lowest ID wins, making the legacy first-row rule deterministic.
- Students and parents require active portal and student links. Student login uses username plus configured admission number, email or mobile aliases. Parent login supports username plus configured guardian email or phone. Ambiguous aliases fail. The school panel flags are enforced when configured. With no school settings row, username is the only portal identifier. The child selector uses students.parent_id and rechecks active links. Authorization for future student data endpoints must scope each query to the selected authorized student.
- Role and permission endpoints are read-only. Settings → Permissions displays grants. A configured Google Authenticator module blocks password-only login until that optional integration is available. No such active module was seeded. Dashboard business statistics and academic-session controls remain disconnected.

## Verification

~~~powershell
Set-Location D:\smart_school_modern
$php = 'C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe'
& $php tools/check_school_access.php
node tools/check_auth_http.mjs
node tools/check_frontend.mjs
Set-Location backend
& $php vendor/bin/phpunit --colors=never
Set-Location ..\frontend
.\node_modules\.bin\tsc.cmd --noEmit
npm.cmd run lint
npm.cmd run build
~~~

The HTTP scripts require both local servers. The feature suite guards an isolated SQLite in-memory connection, builds a scoped legacy schema from verified definitions, applies the users and identity migrations there and uses generated test credentials. Notification assertions cover the reset link and token flow without sending to real addresses. The suite does not exercise the full MySQL installer or a live administrator browser session.
