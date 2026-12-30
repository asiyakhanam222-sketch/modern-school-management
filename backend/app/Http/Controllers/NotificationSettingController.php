<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NotificationSettingController extends Controller
{
    private const FLAGS = [
        'is_mail' => null,
        'is_sms' => 'display_sms',
        'is_notification' => 'display_notification',
        'is_whatsapp' => 'display_whatsapp',
        'is_student_recipient' => 'display_student_recipient',
        'is_guardian_recipient' => 'display_guardian_recipient',
        'is_staff_recipient' => 'display_staff_recipient',
    ];

    private const CREDENTIAL_EVENTS = ['staff_login_credential', 'student_login_credential'];

    public function __construct(
        private AcademicContext $context,
        private AcademicReference $references,
    ) {}

    private function can(string $ability): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has($ability);
    }

    private function authorizeEdit(): void
    {
        abort_unless($this->can('notification_setting.view') && $this->can('notification_setting.edit'), 403);
    }

    private function reference(): array
    {
        return json_decode(file_get_contents(database_path('seeders/reference.json')), true, 512, JSON_THROW_ON_ERROR)['notification_setting'];
    }

    private function whatsappEnabled(): bool
    {
        return DB::table('permission_group')->where('short_code', 'whatsapp_messaging')->where('is_active', 1)->exists();
    }

    private function supportedFlags(object $row, bool $whatsapp): array
    {
        $supported = [];
        foreach (self::FLAGS as $field => $display) {
            $supported[$field] = ($display === null || (bool) $row->{$display}) && ($field !== 'is_whatsapp' || $whatsapp);
        }

        return $supported;
    }

    private function revision(object $row): string
    {
        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }

    private function record(object $row, bool $whatsapp): array
    {
        $flags = [];
        foreach (self::FLAGS as $field => $_) {
            $flags[$field] = (bool) $row->{$field};
        }
        $credential = in_array($row->type, self::CREDENTIAL_EVENTS, true);

        return [
            'ref' => $this->references->make('notification-setting', $row->id),
            'revision' => $this->revision($row),
            'type' => $row->type,
            'label' => ucwords(str_replace('_', ' ', str_replace('attendence', 'attendance', $row->type ?? 'Unknown event'))),
            'flags' => $flags,
            'supported' => $this->supportedFlags($row, $whatsapp),
            'subject' => (string) $row->subject,
            'template' => (string) $row->template,
            'template_id' => (string) $row->template_id,
            'whatsapp_template_id' => (string) $row->whatsapp_template_id,
            'variables' => (string) $row->variables,
            'credential_event' => $credential,
            'delivery' => match ($row->type) {
                'fees_reminder' => 'Fee Reminders integration; separate delivery approval required',
                'forgot_password' => 'Password recovery uses the secure authentication workflow independently',
                'staff_login_credential', 'student_login_credential' => 'Legacy password delivery blocked; secure account setup only',
                default => 'Preferences saved; automatic event delivery pending verification',
            },
        ];
    }

    public function index(): JsonResponse
    {
        abort_unless($this->can('notification_setting.view'), 403);
        $whatsapp = $this->whatsappEnabled();
        $rows = DB::table('notification_setting')->orderBy('notification_order')->orderBy('id')->get();
        $missing = array_values(array_diff(array_column($this->reference(), 'type'), $rows->pluck('type')->all()));
        $headerFooter = DB::table('print_headerfooter')->where('print_type', 'email')->orderBy('id')->first(['header_image', 'footer_content']);

        return response()->json([
            'rows' => $rows->map(fn ($row) => $this->record($row, $whatsapp))->all(),
            'missing_count' => count($missing),
            'missing_events' => array_map(fn ($type) => ucwords(str_replace('_', ' ', str_replace('attendence', 'attendance', $type))), $missing),
            'can_edit' => $this->can('notification_setting.edit'),
            'can_initialize' => $this->can('notification_setting.edit') && $this->can('superadmin.view'),
            'whatsapp_enabled' => $whatsapp,
            'email_header_configured' => ! empty($headerFooter?->header_image),
            'email_footer' => (string) ($headerFooter?->footer_content ?? ''),
        ]);
    }

    public function initialize(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        abort_unless($this->can('superadmin.view'), 403);
        $request->validate(['confirmed' => 'accepted']);
        $count = DB::transaction(function () {
            $this->context->lock();
            $existing = DB::table('notification_setting')->pluck('type')->all();
            $count = 0;
            foreach ($this->reference() as $row) {
                if (in_array($row['type'], $existing, true)) {
                    continue;
                }
                $id = DB::table('notification_setting')->insertGetId(array_merge($row, [
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
                $this->audit('create', $id);
                $count++;
            }

            return $count;
        });

        return response()->json(['message' => $count ? "$count legacy notification templates initialized; delivery disabled." : 'All legacy events already exist.']);
    }

    private function audit(string $action, int $id): void
    {
        DB::table('logs')->insert([
            'action' => $action,
            'message' => 'System Settings / Notification Setting',
            'record_id' => (string) $id,
            'user_id' => request()->user()->staff_id,
            'ip_address' => request()->ip(),
            'created_at' => today(),
        ]);
    }

    private function locked(string $ref, string $revision): object
    {
        $id = $this->references->resolve('notification-setting', $ref);
        $row = DB::table('notification_setting')->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);
        abort_unless(hash_equals($this->revision($row), $revision), 409, 'Notification settings changed. Reload before saving.');

        return $row;
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        $rules = [
            'confirmed' => 'accepted',
            'rows' => 'required|array|min:1|max:200',
            'rows.*' => 'required|array:ref,revision,flags',
            'rows.*.ref' => 'required|string|max:250|distinct',
            'rows.*.revision' => 'required|string|size:64',
            'rows.*.flags' => 'required|array:'.implode(',', array_keys(self::FLAGS)),
        ];
        foreach (array_keys(self::FLAGS) as $field) {
            $rules['rows.*.flags.'.$field] = 'sometimes|required|boolean';
        }
        $data = $request->validate($rules);
        DB::transaction(function () use ($data) {
            $this->context->lock();
            $whatsapp = $this->whatsappEnabled();
            foreach ($data['rows'] as $change) {
                $row = $this->locked($change['ref'], $change['revision']);
                $supported = $this->supportedFlags($row, $whatsapp);
                $updates = [];
                foreach ($change['flags'] as $field => $value) {
                    if ((bool) $row->{$field} === (bool) $value) {
                        continue;
                    }
                    abort_unless($supported[$field], 422, 'This channel or recipient is not available for the event.');
                    if (in_array($row->type, self::CREDENTIAL_EVENTS, true)
                        && in_array($field, ['is_mail', 'is_sms', 'is_notification', 'is_whatsapp'], true) && $value) {
                        abort(422, 'Password credentials cannot be sent through notification templates.');
                    }
                    $updates[$field] = (int) $value;
                }
                if ($updates !== []) {
                    DB::table('notification_setting')->where('id', $row->id)->update($updates + ['updated_at' => now()]);
                    $this->audit('update', $row->id);
                }
            }
        });

        return response()->json(['message' => 'Notification preferences saved. No messages were sent.']);
    }

    public function updateTemplate(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate([
            'confirmed' => 'accepted',
            'ref' => 'required|string|max:250',
            'revision' => 'required|string|size:64',
            'subject' => ['required', 'string', 'max:255', 'not_regex:/[\r\n]/'],
            'template' => 'required|string|max:20000',
            'template_id' => 'nullable|string|max:100',
            'whatsapp_template_id' => 'nullable|string|max:255',
        ]);
        DB::transaction(function () use ($data) {
            $this->context->lock();
            $row = $this->locked($data['ref'], $data['revision']);
            $content = $data['subject'].' '.$data['template'];
            if (preg_match('/\{\{\s*password\s*\}\}/i', $content)) {
                throw ValidationException::withMessages(['template' => 'Plaintext password variables cannot be used.']);
            }
            // Never render executable user HTML in the browser. Reject active markup
            // in new edits while retaining existing legacy content for read-only previews.
            if (preg_match('/<\s*\/?\s*(script|iframe|object|embed|form|svg|math)\b|\bon[a-z]+\s*=|javascript\s*:/i', $content)) {
                throw ValidationException::withMessages(['template' => 'Active HTML is not allowed in notification templates.']);
            }
            $updates = [
                'subject' => $data['subject'],
                'template' => $data['template'],
                'template_id' => $data['template_id'] ?? '',
                'updated_at' => now(),
            ];
            if ($this->whatsappEnabled() && $row->display_whatsapp) {
                $updates['whatsapp_template_id'] = $data['whatsapp_template_id'] ?? '';
            }
            DB::table('notification_setting')->where('id', $row->id)->update($updates);
            $this->audit('update template', $row->id);
        });

        return response()->json(['message' => 'Notification template saved. No messages were sent.']);
    }
}
