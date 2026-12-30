<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SystemSettingController extends Controller
{
    private const FIELDS = [
        'name', 'dise_code', 'address', 'phone', 'email',
        'start_month', 'date_format', 'timezone', 'start_week',
        'currency_format', 'currency_place',
    ];

    private const DATE_FORMATS = [
        'd-m-Y' => 'dd-mm-yyyy',
        'd-M-Y' => 'dd-mmm-yyyy',
        'd/m/Y' => 'dd/mm/yyyy',
        'd.m.Y' => 'dd.mm.yyyy',
        'm-d-Y' => 'mm-dd-yyyy',
        'm/d/Y' => 'mm/dd/yyyy',
        'm.d.Y' => 'mm.dd.yyyy',
        'Y/m/d' => 'yyyy/mm/dd',
    ];

    private const CURRENCY_FORMATS = [
        '####.##' => '12345678.00',
        '#,###.##' => '12,345,678.00',
        '#,##,###.##' => '1,23,45,678.00',
        '#.###.##' => '12.345.678.00',
        '#.###,##' => '12.345.678,00',
        '# ###.##' => '12 345 678.00',
    ];

    private const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    public function __construct(
        private AcademicContext $context,
        private AcademicReference $references,
    ) {}

    private function can(string $ability): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has($ability);
    }

    public function general(): JsonResponse
    {
        abort_unless($this->can('general_setting.view'), 403);

        $school = DB::table('sch_settings')->orderBy('id')->first(array_merge(self::FIELDS, ['session_id']));
        $sessions = DB::table('academic_sessions')->orderByDesc('session')->get(['id', 'session']);
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = (string) ($school?->{$field} ?? '');
        }
        if (! $school) {
            $values = array_replace($values, [
                'start_month' => '4',
                'date_format' => 'd-m-Y',
                'timezone' => 'Asia/Kolkata',
                'start_week' => 'Monday',
                'currency_format' => '#,##,###.##',
                'currency_place' => 'before_number',
            ]);
        }
        $values['currency_ref'] = '';
        $session = $school?->session_id ?? $this->context->standard();
        $values['session_ref'] = $session ? $this->references->make('session', $session) : '';

        return response()->json([
            'configured' => $school !== null,
            'values' => $values,
            'can_edit' => $this->can('general_setting.edit') && ($school !== null || $this->can('superadmin.view')),
            'can_change_session' => $this->context->policy->allows('sessions', 'edit'),
            'options' => [
                'sessions' => $sessions->map(fn ($row) => [
                    'value' => $this->references->make('session', $row->id),
                    'label' => $row->session,
                ])->all(),
                'currencies' => DB::table('currencies')->orderBy('name')->get(['id', 'name', 'symbol'])->map(fn ($currency) => [
                    'value' => $this->references->make('currency', $currency->id),
                    'label' => $currency->name.' ('.$currency->symbol.')',
                ])->all(),
                'months' => collect(range(1, 12))->map(fn ($month) => [
                    'value' => (string) $month,
                    'label' => date('F', mktime(0, 0, 0, $month, 1)),
                ])->all(),
                'days' => array_map(fn ($day) => ['value' => $day, 'label' => $day], self::DAYS),
                'timezones' => array_map(fn ($zone) => ['value' => $zone, 'label' => $zone], timezone_identifiers_list()),
                'date_formats' => $this->options(self::DATE_FORMATS),
                'currency_formats' => $this->options(self::CURRENCY_FORMATS),
                'currency_places' => $this->options(['before_number' => 'Before number', 'after_number' => 'After number']),
            ],
        ]);
    }

    private function options(array $values): array
    {
        return collect($values)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all();
    }

    public function updateGeneral(Request $request): JsonResponse
    {
        abort_unless($this->can('general_setting.view') && $this->can('general_setting.edit'), 403);
        $data = $request->validate([
            'confirmed' => 'accepted',
            'name' => 'required|string|max:100',
            'dise_code' => 'nullable|string|max:50',
            'address' => 'required|string|max:2000',
            'phone' => 'required|string|digits:10',
            'email' => 'required|email:rfc|max:100',
            'start_month' => 'required|integer|min:1|max:12',
            'date_format' => ['required', Rule::in(array_keys(self::DATE_FORMATS))],
            'timezone' => 'required|timezone|max:30',
            'start_week' => ['required', Rule::in(self::DAYS)],
            'currency_format' => ['required', Rule::in(array_keys(self::CURRENCY_FORMATS))],
            'currency_place' => ['required', Rule::in(['before_number', 'after_number'])],
            'session_ref' => 'nullable|string|max:250',
            'currency_ref' => 'nullable|string|max:250',
        ]);
        $sessionId = isset($data['session_ref']) ? $this->references->resolve('session', $data['session_ref']) : null;
        $currencyRef = $data['currency_ref'] ?? null;
        unset($data['confirmed'], $data['session_ref'], $data['currency_ref']);

        $changedSession = DB::transaction(function () use ($data, $sessionId, $currencyRef) {
            $this->context->lock();
            $school = DB::table('sch_settings')->orderBy('id')->lockForUpdate()->first();
            if (! $school) {
                abort_unless($this->can('superadmin.view'), 403);
                $this->context->policy->require('sessions', 'edit');
                abort_unless($sessionId && DB::table('academic_sessions')->where('id', $sessionId)->exists(), 422, 'Choose an existing session.');
                abort_unless($currencyRef, 422, 'Choose the school currency for initial setup.');
                $currency = DB::table('currencies')->where('id', $this->references->resolve('currency', $currencyRef))->firstOrFail();
                $language = DB::table('languages')->where('short_code', 'en')->firstOrFail();
                // Initialize only on explicit first save. Do not import legacy secrets or sample identity.
                $defaults = [
                    'lang_id' => $language->id,
                    'languages' => json_encode([(string) $language->id]),
                    'time_format' => '12-hour',
                    'currency' => (string) $currency->id,
                    'currency_symbol' => $currency->symbol,
                    'collect_back_date_fees' => 0,
                    'cron_secret_key' => bin2hex(random_bytes(32)),
                    'class_teacher' => 'no',
                    'low_attendance_limit' => 0,
                    'admin_logo' => '',
                    'admin_small_logo' => '',
                    'admin_login_page_background' => '',
                    'user_login_page_background' => '',
                    'adm_start_from' => '',
                    'staffid_start_from' => '',
                    'online_admission_payment' => '',
                    'online_admission_amount' => 0,
                    'online_admission_instruction' => '',
                    'online_admission_conditions' => '',
                    'exam_result' => 0,
                    'category' => 1,
                    'lastname' => 1,
                    'guardian_name' => 1,
                    'guardian_phone' => 1,
                    'guardian_occupation' => 1,
                    'ifsc_code' => 1,
                    'bank_name' => 1,
                    'staff_notification_email' => '',
                    'mobile_api_url' => '',
                    'admin_mobile_api_url' => '',
                    'admin_app_primary_color_code' => '',
                    'admin_app_secondary_color_code' => '',
                    'my_question' => 0,
                    'superadmin_restriction' => 'enabled',
                    'student_timeline' => 'disabled',
                    'event_reminder' => 'disabled',
                    'offline_bank_payment_instruction' => '',
                    'fees_discount' => 0,
                    'student_delete_chat' => 0,
                    'guardian_delete_chat' => 0,
                    'staff_delete_chat' => 0,
                    'theme_font_color' => '#fff',
                    'student_form_multi_class' => 'disabled',
                    'session_id' => $sessionId,
                ];
                DB::table('academic_sessions')->where('is_active', 'yes')->update(['is_active' => 'no']);
                DB::table('academic_sessions')->where('id', $sessionId)->update(['is_active' => 'yes']);
                $id = DB::table('sch_settings')->insertGetId(array_replace($defaults, $data));
                $this->context->audit('create', 'initial-school-settings', $id);

                return true;
            }

            $changed = $sessionId !== null && $sessionId !== (int) ($school->session_id ?? $this->context->standard());
            if ($changed) {
                $this->context->policy->require('sessions', 'edit');
                abort_unless(DB::table('academic_sessions')->where('id', $sessionId)->exists(), 422, 'Choose an existing session.');
                DB::table('academic_sessions')->where('is_active', 'yes')->update(['is_active' => 'no']);
                DB::table('academic_sessions')->where('id', $sessionId)->update(['is_active' => 'yes']);
                $data['session_id'] = $sessionId;
            }

            DB::table('sch_settings')->where('id', $school->id)->update($data);
            DB::table('logs')->insert([
                'action' => 'update',
                'message' => 'System Settings / General',
                'record_id' => (string) $school->id,
                'user_id' => request()->user()->staff_id,
                'ip_address' => request()->ip(),
                'created_at' => today(),
            ]);

            return $changed;
        });

        if ($changedSession) {
            $request->session()->forget('academic_session');
        }

        return response()->json(['message' => 'General settings saved.']);
    }
}
