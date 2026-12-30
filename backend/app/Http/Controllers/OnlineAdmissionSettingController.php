<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\SystemFieldPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class OnlineAdmissionSettingController extends Controller
{
    public const FIELDS = [
        'middlename' => ['middlename', 'Middle name'],
        'lastname' => ['lastname', 'Last name'],
        'category' => ['category_id', 'Category'],
        'religion' => ['religion', 'Religion'],
        'cast' => ['cast', 'Caste'],
        'mobile_no' => ['mobileno', 'Mobile number'],
        'student_email' => ['email', 'Student email'],
        'student_photo' => ['image', 'Student photo'],
        'is_student_house' => ['school_house_id', 'House'],
        'is_blood_group' => ['blood_group', 'Blood group'],
        'student_height' => ['height', 'Height'],
        'student_weight' => ['weight', 'Weight'],
        'measurement_date' => ['measurement_date', 'Measurement date'],
        'father_name' => ['father_name', 'Father name'],
        'father_phone' => ['father_phone', 'Father phone'],
        'father_occupation' => ['father_occupation', 'Father occupation'],
        'father_pic' => ['father_pic', 'Father photo'],
        'mother_name' => ['mother_name', 'Mother name'],
        'mother_phone' => ['mother_phone', 'Mother phone'],
        'mother_occupation' => ['mother_occupation', 'Mother occupation'],
        'mother_pic' => ['mother_pic', 'Mother photo'],
        'if_guardian_is' => ['guardian_is', 'Guardian is'],
        'guardian_name' => ['guardian_name', 'Guardian name'],
        'guardian_relation' => ['guardian_relation', 'Guardian relation'],
        'guardian_phone' => ['guardian_phone', 'Guardian phone'],
        'guardian_email' => ['guardian_email', 'Guardian email'],
        'guardian_occupation' => ['guardian_occupation', 'Guardian occupation'],
        'guardian_photo' => ['guardian_pic', 'Guardian photo'],
        'guardian_address' => ['guardian_address', 'Guardian address'],
        'current_address' => ['current_address', 'Current address'],
        'permanent_address' => ['permanent_address', 'Permanent address'],
        'bank_account_no' => ['bank_account_no', 'Bank account number'],
        'bank_name' => ['bank_name', 'Bank name'],
        'ifsc_code' => ['ifsc_code', 'IFSC code'],
        'national_identification_no' => ['adhar_no', 'National identification number'],
        'local_identification_no' => ['samagra_id', 'Local identification number'],
        'rte' => ['rte', 'RTE'],
        'previous_school_details' => ['previous_school', 'Previous school details'],
        'student_note' => ['note', 'Student note'],
        'upload_documents' => ['documents', 'Upload documents'],
    ];

    private const GUARDIAN = ['guardian_name', 'guardian_relation', 'guardian_phone', 'guardian_email', 'guardian_occupation', 'guardian_photo', 'guardian_address'];

    public function __construct(private AcademicContext $context) {}

    private function authorizeSettings(string $action): void
    {
        abort_unless($this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('online_admission.view')
            && $this->context->policy->has('online_admission.'.$action), 403);
    }

    public static function fields(): array
    {
        $hidden = app(SystemFieldPolicy::class)->hidden('student');
        $statuses = DB::table('online_admission_fields')->orderBy('id')->pluck('status', 'name');
        $fields = [];
        foreach (self::FIELDS as $code => [$column, $label]) {
            $fields[] = ['code' => $code, 'label' => $label, 'column' => $column,
                'available' => ! in_array($column, $hidden, true),
                'enabled' => (bool) ($statuses[$code] ?? false), 'custom' => false];
        }
        $definitions = DB::table('custom_fields')->where('belong_to', 'students')->orderBy('weight')->orderBy('id')->get();
        $counts = $definitions->countBy('name');
        foreach ($definitions as $definition) {
            $fields[] = ['code' => $definition->name, 'label' => $definition->name,
                'available' => $definition->name !== '' && ! isset(self::FIELDS[$definition->name])
                    && $counts[$definition->name] === 1
                    && in_array($definition->type, ['input', 'number', 'textarea', 'select', 'multiselect', 'checkbox', 'date_picker', 'date_picker_time', 'colorpicker', 'link'], true),
                'enabled' => (bool) ($statuses[$definition->name] ?? false), 'custom' => true, 'definition_id' => (int) $definition->id];
        }

        return $fields;
    }

    public function index(): JsonResponse
    {
        $this->authorizeSettings('view');
        $school = DB::table('sch_settings')->orderBy('id')->firstOrFail();

        return response()->json(['enabled' => (bool) $school->online_admission,
            'payment_required' => $school->online_admission_payment === 'yes',
            'amount' => (float) $school->online_admission_amount,
            'instruction' => (string) $school->online_admission_instruction,
            'conditions' => (string) $school->online_admission_conditions,
            'has_form' => self::formPath((string) $school->online_admission_application_form) !== null,
            'public_connected' => true,
            'can_edit' => $this->context->policy->has('online_admission.edit'),
            'fields' => self::fields()]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeSettings('edit');
        $data = $request->validate([
            'enabled' => 'nullable|boolean',
            'instruction' => 'nullable|string|max:30000',
            'conditions' => 'nullable|string|max:30000',
            'form' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp|max:5120',
            'confirmed' => 'required|accepted',
        ]);
        $stored = null;
        try {
            DB::transaction(function () use ($request, $data, &$stored) {
                $this->context->lock();
                $school = DB::table('sch_settings')->orderBy('id')->lockForUpdate()->firstOrFail();
                $changes = [
                    'online_admission_instruction' => $data['instruction'] ?? '',
                    'online_admission_conditions' => $data['conditions'] ?? '',
                ];
                if (array_key_exists('enabled', $data)) {
                    if ($data['enabled'] && $school->online_admission_payment === 'yes') {
                        throw ValidationException::withMessages(['enabled' => 'Connect a verified payment gateway before enabling paid public admission.']);
                    }
                    $changes['online_admission'] = (int) $data['enabled'];
                }
                if ($file = $request->file('form')) {
                    $settings = DB::table('filetypes')->orderBy('id')->first();
                    if ($settings) {
                        $prefix = $file->getMimeType() === 'application/pdf' ? 'file' : 'image';
                        $list = fn ($value) => array_map(fn ($part) => strtolower(trim($part)), explode(',', (string) $value));
                        if (! in_array(strtolower($file->getClientOriginalExtension()), $list($settings->{$prefix.'_extension'}), true)
                            || ! in_array(strtolower($file->getMimeType()), $list($settings->{$prefix.'_mime'}), true)
                            || $file->getSize() > (int) $settings->{$prefix.'_size'}) {
                            throw ValidationException::withMessages(['form' => 'The application form does not meet school file settings.']);
                        }
                    }
                    $stored = $file->store('online-admission/forms', 'local');
                    abort_unless($stored, 503, 'Unable to store application form.');
                    $changes['online_admission_application_form'] = $stored;
                }
                DB::table('sch_settings')->where('id', $school->id)->update($changes);
                $this->context->audit('update', 'Online Admission settings', $school->id);
            });
        } catch (Throwable $error) {
            if ($stored) {
                Storage::disk('local')->delete($stored);
            }
            throw $error;
        }

        return response()->json(['message' => 'Admission instructions and application form saved.']);
    }

    public function field(Request $request): JsonResponse
    {
        $this->authorizeSettings('edit');
        $data = $request->validate(['code' => 'required|string|max:250', 'definition_id' => 'nullable|integer',
            'enabled' => 'required|boolean', 'confirmed' => 'required|accepted']);
        DB::transaction(function () use ($data) {
            $this->context->lock();
            $school = DB::table('sch_settings')->orderBy('id')->lockForUpdate()->firstOrFail(['id']);
            $fields = collect(self::fields());
            $field = $fields->first(fn ($field) => $field['code'] === $data['code'] && ($field['definition_id'] ?? null) === ($data['definition_id'] ?? null));
            if (! $field || ! $field['available']) {
                throw ValidationException::withMessages(['code' => 'Choose an available admission field.']);
            }
            DB::table('online_admission_fields')->updateOrInsert(['name' => $field['code']], ['status' => (int) $data['enabled']]);
            if ($field['code'] === 'if_guardian_is') {
                foreach ($fields->whereIn('code', self::GUARDIAN) as $guardian) {
                    DB::table('online_admission_fields')->updateOrInsert(['name' => $guardian['code']],
                        ['status' => (int) ($data['enabled'] && $guardian['available'])]);
                }
            }
            $this->context->audit('update', 'Online Admission fields / '.$field['code'], $school->id);
        });

        return response()->json(['message' => 'Admission field saved.']);
    }

    public static function formPath(string $path): ?string
    {
        if (preg_match('#^online-admission/forms/[A-Za-z0-9._-]+$#D', $path) && Storage::disk('local')->exists($path)) {
            return Storage::disk('local')->path($path);
        }
        if (! preg_match('/^[A-Za-z0-9._-]+$/D', $path) || str_contains($path, '..') || ! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
            return null;
        }
        foreach ([base_path('../smart_school_src/uploads/admission_form'), base_path('../../smart_school_src/smart_school_src/uploads/admission_form')] as $directory) {
            $root = realpath($directory);
            $file = $root ? realpath($root.DIRECTORY_SEPARATOR.$path) : false;
            if ($file && dirname($file) === $root && is_file($file)) {
                return $file;
            }
        }

        return null;
    }

    public function form()
    {
        $this->authorizeSettings('view');
        $file = self::formPath((string) DB::table('sch_settings')->orderBy('id')->value('online_admission_application_form'));
        abort_unless($file, 404, 'Stored form unavailable.');

        return response()->download($file, 'application-form.'.strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['X-Content-Type-Options' => 'nosniff']);
    }
}
