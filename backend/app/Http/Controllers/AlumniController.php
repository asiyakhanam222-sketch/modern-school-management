<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use App\Support\SmsPhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AlumniController extends Controller
{
    public function __construct(private StudentRegister $register, private AcademicReference $references) {}

    private function ref(string $kind, int $id): string
    {
        return $this->references->make('alumni-'.$kind, $id);
    }

    private function resolve(string $kind, mixed $ref): int
    {
        return $this->references->resolve('alumni-'.$kind, $ref);
    }

    private function authorize(string $kind, string $action = 'view'): void
    {
        $grant = $kind === 'students' ? 'manage_alumni' : 'events';
        $this->register->authorize($grant.'.view');
        $this->register->authorize($grant.'.'.$action);
    }

    private function actions(string $kind): array
    {
        $grant = $kind === 'students' ? 'manage_alumni' : 'events';

        return array_values(array_filter(['add', 'edit', 'delete'],
            fn ($action) => $this->register->context->policy->has($grant.'.'.$action)));
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['record' => $message]);
        }
    }

    private function alumniQuery()
    {
        $query = DB::table('student_session as e')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('classes as c', 'c.id', '=', 'e.class_id')
            ->join('sections as sec', 'sec.id', '=', 'e.section_id')
            ->where('e.is_alumni', 1)->where('s.is_active', 'yes');

        if ($this->register->context->restricted()) {
            $query->joinSub($this->register->pairs()->select('cs.class_id', 'cs.section_id')->distinct(),
                'scope', fn ($join) => $join->on('scope.class_id', '=', 'e.class_id')->on('scope.section_id', '=', 'e.section_id'));
        }

        return $query;
    }

    private function options(): array
    {
        $pairs = $this->register->pairs()->get(['cs.class_id', 'cs.section_id', 'c.class', 'sec.section']);

        return [
            'sessions' => DB::table('academic_sessions')->orderByDesc('session')->get(['id', 'session'])
                ->map(fn ($row) => ['ref' => $this->ref('session', $row->id), 'name' => $row->session])->all(),
            'classes' => $pairs->unique('class_id')->values()->map(fn ($row) => ['ref' => $this->ref('class', $row->class_id), 'name' => $row->class])->all(),
            'sections' => $pairs->map(fn ($row) => [
                'ref' => $this->ref('section', $row->section_id),
                'class_ref' => $this->ref('class', $row->class_id),
                'name' => $row->section,
            ])->unique(fn ($row) => $row['class_ref'].$row['ref'])->values()->all(),
            'restricted' => $this->register->context->restricted(),
            'simulation' => $this->simulated(),
            'email_enabled' => $this->ready('email'),
            'sms_enabled' => $this->ready('sms'),
        ];
    }

    private function studentSearch(Request $request)
    {
        $filter = $request->validate([
            'session' => 'nullable|string', 'class' => 'nullable|string',
            'section' => 'nullable|string', 'q' => 'nullable|string|max:150',
        ]);
        $query = $this->alumniQuery();

        if (! empty($filter['session'])) {
            $query->where('e.session_id', $this->resolve('session', $filter['session']));
        } elseif (! empty($filter['q'])) {
            $query->where('e.session_id', $this->register->context->required());
        }
        if (! empty($filter['class'])) {
            $query->where('e.class_id', $this->resolve('class', $filter['class']));
        }
        if (! empty($filter['section'])) {
            $query->where('e.section_id', $this->resolve('section', $filter['section']));
        }
        if (! empty($filter['q'])) {
            $term = '%'.trim($filter['q']).'%';
            $query->where(fn ($where) => $where->where('s.admission_no', 'like', $term)
                ->orWhere('s.firstname', 'like', $term)->orWhere('s.lastname', 'like', $term));
        }

        return $query;
    }

    private function students(Request $request, bool $export = false): array
    {
        $matches = $this->studentSearch($request);
        $students = DB::table('students as s')->whereIn('s.id', (clone $matches)->select('s.id')->distinct())
            ->orderBy('s.admission_no')->orderBy('s.id');
        $total = $students->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, max(1, $request->integer('page', 1)));
        $records = $export ? $students->limit(5000)->get() : $students->forPage($page, 25)->get();
        $ids = $records->pluck('id');
        $enrollments = $matches->whereIn('s.id', $ids)->get(['s.id', 'c.class', 'sec.section'])->groupBy('id');
        $profiles = DB::table('alumni_students')->whereIn('student_id', $ids)->orderBy('id')->get()->keyBy('student_id');
        $rows = $records->map(function ($student) use ($enrollments, $profiles) {
            $profile = $profiles->get($student->id);

            return [
                'ref' => $this->ref('student', $student->id),
                'admission_no' => $student->admission_no,
                'name' => trim(implode(' ', array_filter([$student->firstname, $student->middlename, $student->lastname]))),
                'class_name' => $enrollments->get($student->id, collect())->map(fn ($row) => $row->class.' ('.$row->section.')')->unique()->implode(', '),
                'gender' => $student->gender,
                'dob' => $student->dob,
                'national_id' => $student->adhar_no,
                'city' => $student->city,
                'original_address' => $student->current_address,
                'registered' => (bool) $profile,
                'current_phone' => $profile->current_phone ?? '',
                'current_email' => $profile->current_email ?? '',
                'occupation' => $profile->occupation ?? '',
                'address' => $profile->address ?? '',
                'has_photo' => ! empty($profile->photo) || ! empty($student->image),
            ];
        })->all();

        return compact('rows', 'total', 'page') + ['last_page' => $last];
    }

    private function eventsQuery()
    {
        $query = DB::table('alumni_events as a')
            ->leftJoin('classes as c', 'c.id', '=', 'a.class_id')
            ->leftJoin('academic_sessions as sess', 'sess.id', '=', 'a.session_id');

        // All-alumni events and cross-class notifications are school-wide records.
        if ($this->register->context->restricted()) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    private function events(Request $request, bool $export = false): array
    {
        $filter = $request->validate(['q' => 'nullable|string|max:150', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $query = $this->eventsQuery()->when(! empty($filter['q']), fn ($q) => $q->where('a.title', 'like', '%'.$filter['q'].'%'))
            ->when(! empty($filter['from']), fn ($q) => $q->whereDate('a.to_date', '>=', $filter['from']))
            ->when(! empty($filter['to']), fn ($q) => $q->whereDate('a.from_date', '<=', $filter['to']))
            ->orderByDesc('a.from_date')->orderByDesc('a.id');
        $total = $query->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, max(1, $request->integer('page', 1)));
        $sections = DB::table('sections')->pluck('section', 'id');
        $rows = ($export ? $query->limit(5000) : $query->forPage($page, 25))
            ->get(['a.*', 'c.class', 'sess.session'])->map(function ($event) use ($sections) {
                $ids = collect(json_decode((string) $event->section, true) ?: [])->filter(fn ($id) => is_numeric($id) && (int) $id > 0);

                return [
                    'ref' => $this->ref('event', $event->id),
                    'title' => $event->title,
                    'event_for' => $event->event_for,
                    'session_ref' => $event->session_id ? $this->ref('session', $event->session_id) : '',
                    'class_ref' => $event->class_id ? $this->ref('class', $event->class_id) : '',
                    'sections' => $ids->map(fn ($id) => $this->ref('section', (int) $id))->values()->all(),
                    'class_name' => $event->event_for === 'all' ? 'All alumni' : trim($event->class.' / '.$ids->map(fn ($id) => $sections[$id] ?? '')->filter()->implode(', ')),
                    'session_name' => $event->session ?? '',
                    'from_date' => substr($event->from_date, 0, 10),
                    'to_date' => substr($event->to_date, 0, 10),
                    'note' => $event->note,
                    'event_notification_message' => $event->event_notification_message,
                    'has_photo' => ! empty($event->photo),
                ];
            })->all();

        return compact('rows', 'total', 'page') + ['last_page' => $last];
    }

    public function calendar(Request $request): JsonResponse
    {
        $this->authorize('events');
        $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        abort_if(strtotime($request->query('to')) - strtotime($request->query('from')) > 32 * 86400, 422);
        $data = $this->events($request, true);
        abort_if($data['total'] > 5000, 422, 'Too many events for this month.');

        return response()->json(['rows' => $data['rows']]);
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        $this->authorize($kind);

        return response()->json(($kind === 'students' ? $this->students($request) : $this->events($request))
            + ['options' => $this->options(), 'actions' => $this->actions($kind)]);
    }

    public function saveStudent(Request $request): JsonResponse
    {
        $this->authorize('students');
        $studentId = $this->resolve('student', $request->query('ref'));
        $delete = $request->isMethod('DELETE');
        $request->validate(['confirmed' => 'accepted']);
        $fields = $delete ? [] : $request->validate([
            'current_phone' => 'required|string|digits:10',
            'current_email' => 'nullable|email|max:255',
            'occupation' => 'nullable|string|max:5000',
            'address' => 'nullable|string|max:10000',
            'photo' => 'nullable|image|mimes:jpeg,jpg,png,webp,gif|max:5120',
        ]);
        unset($fields['photo']);
        $this->validatePhoto($request);

        return response()->json(DB::transaction(function () use ($request, $studentId, $delete, $fields) {
            $this->register->context->lock();
            abort_unless($this->alumniQuery()->where('s.id', $studentId)->exists(), 404);
            $profile = DB::table('alumni_students')->where('student_id', $studentId)->lockForUpdate()->first();
            $this->authorize('students', $delete ? 'delete' : ($profile ? 'edit' : 'add'));
            if ($delete) {
                abort_unless($profile, 404);
                DB::table('alumni_students')->where('student_id', $studentId)->delete();
            } else {
                $data = ['student_id' => $studentId, 'updated_at' => now()];
                foreach (['current_phone', 'current_email', 'occupation', 'address'] as $name) {
                    $data[$name] = trim((string) ($fields[$name] ?? ''));
                }
                if ($request->hasFile('photo')) {
                    $data['photo'] = $request->file('photo')->store('alumni/students', 'local');
                }
                if ($profile) {
                    DB::table('alumni_students')->where('id', $profile->id)->update($data);
                } else {
                    DB::table('alumni_students')->insert($data + ['created_at' => now()]);
                }
            }
            $this->register->context->audit($delete ? 'delete' : ($profile ? 'update' : 'create'), 'alumni profile', $studentId);

            return ['message' => $delete ? 'Alumni profile removed. Student record retained.' : 'Alumni profile saved'];
        }));
    }

    public function saveEvent(Request $request): JsonResponse
    {
        $this->authorize('events');
        abort_if($this->register->context->restricted(), 403);
        $ref = $request->query('ref');
        $id = $ref ? $this->resolve('event', $ref) : null;
        $delete = $request->isMethod('DELETE');
        $this->authorize('events', $delete ? 'delete' : ($id ? 'edit' : 'add'));
        $request->validate(['confirmed' => 'accepted']);
        if ($delete) {
            abort_unless($id, 404);
            DB::transaction(function () use ($id) {
                DB::table('alumni_events')->where('id', $id)->lockForUpdate()->firstOrFail();
                DB::table('alumni_events')->where('id', $id)->delete();
                $this->register->context->audit('delete', 'alumni event', $id);
            });

            return response()->json(['message' => 'Alumni event deleted']);
        }
        $data = $request->validate([
            'title' => 'required|string|max:200', 'event_for' => 'required|in:all,class',
            'session_ref' => 'required_if:event_for,class|nullable|string',
            'class_ref' => 'required_if:event_for,class|nullable|string',
            'sections' => 'required_if:event_for,class|array|max:100', 'sections.*' => 'string|distinct',
            'from_date' => 'required|date_format:Y-m-d', 'to_date' => 'required|date_format:Y-m-d|after_or_equal:from_date',
            'note' => 'nullable|string|max:10000', 'event_notification_message' => 'nullable|string|max:8000',
            'photo' => 'nullable|image|mimes:jpeg,jpg,png,webp,gif|max:5120',
            'email' => 'nullable|boolean', 'sms' => 'nullable|boolean',
            'template_id' => 'nullable|string|max:100',
        ]);
        $this->validatePhoto($request);
        $session = null;
        $class = null;
        $sections = [];
        if ($data['event_for'] === 'class') {
            $session = $this->resolve('session', $data['session_ref']);
            $class = $this->resolve('class', $data['class_ref']);
            $sections = array_map(fn ($section) => $this->resolve('section', $section), $data['sections']);
            $this->check(DB::table('academic_sessions')->where('id', $session)->exists(), 'Invalid pass out session.');
            $this->check(DB::table('class_sections')->where('class_id', $class)->whereIn('section_id', $sections)->distinct()->count('section_id') === count($sections), 'Select valid sections for this class.');
            $this->check(strlen(json_encode($sections)) <= 255, 'Too many sections.');
        }
        $channels = array_values(array_filter(['email', 'sms'], fn ($channel) => $request->boolean($channel)));
        foreach ($channels as $channel) {
            $this->check(trim($data['event_notification_message'] ?? '') !== '', 'Notification message is required.');
            abort_unless($this->simulated() || $this->ready($channel), 503, ucfirst($channel).' provider is disabled. Save without sending or enable the configured provider.');
        }
        $record = DB::transaction(function () use ($id, $request, $data, $session, $class, $sections) {
            $this->register->context->lock();
            $old = $id ? DB::table('alumni_events')->where('id', $id)->lockForUpdate()->firstOrFail() : null;
            $values = [
                'title' => trim($data['title']), 'event_for' => $data['event_for'],
                'session_id' => $session, 'class_id' => $class, 'section' => json_encode($sections),
                'from_date' => $data['from_date'].' 00:00:00', 'to_date' => $data['to_date'].' 23:59:59',
                'note' => $data['note'] ?? '', 'event_notification_message' => $data['event_notification_message'] ?? '',
                'updated_at' => now(),
            ];
            if ($request->hasFile('photo')) {
                $values['photo'] = $request->file('photo')->store('alumni/events', 'local');
            }
            if ($old) {
                DB::table('alumni_events')->where('id', $id)->update($values);
            } else {
                $id = DB::table('alumni_events')->insertGetId($values + ['is_active' => 0, 'show_onwebsite' => 0, 'created_at' => now()]);
            }
            $this->register->context->audit($old ? 'update' : 'create', 'alumni event', $id);

            return DB::table('alumni_events')->where('id', $id)->firstOrFail();
        });
        $outcomes = [];
        foreach ($channels as $channel) {
            $outcomes[] = $this->notify($record, $channel, $sections, $data['template_id'] ?? null);
        }

        return response()->json(['message' => implode(' ', ['Event saved.', ...$outcomes]), 'ref' => $this->ref('event', $record->id)]);
    }

    private function validatePhoto(Request $request): void
    {
        if (! $request->hasFile('photo')) {
            return;
        }
        $configuration = DB::table('filetypes')->first();
        $photo = $request->file('photo');
        $extensions = array_filter(array_map(fn ($value) => strtolower(trim($value)), explode(',', $configuration->image_extension ?? '')));
        $mimes = array_filter(array_map('trim', explode(',', $configuration->image_mime ?? '')));
        $this->check(! $extensions || in_array(strtolower($photo->getClientOriginalExtension()), $extensions, true), 'Image extension is not allowed by school settings.');
        $this->check(! $mimes || in_array($photo->getMimeType(), $mimes, true), 'Image type is not allowed by school settings.');
        $this->check(empty($configuration->image_size) || $photo->getSize() <= (int) $configuration->image_size, 'Image exceeds the school upload size limit.');
    }

    private function simulated(): bool
    {
        return app()->environment(['local', 'testing']) && filter_var(config('communicate.simulation'), FILTER_VALIDATE_BOOLEAN);
    }

    private function ready(string $channel): bool
    {
        if ($this->simulated() || ! filter_var(config('communicate.enabled'), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        return $channel === 'sms'
            ? str_starts_with((string) config('services.school_sms.endpoint'), 'https://') && (bool) config('services.school_sms.token')
            : in_array(config('mail.default'), ['smtp', 'sendmail', 'ses', 'postmark', 'resend', 'mailgun'], true);
    }

    private function notify(object $event, string $channel, array $sections, ?string $template): string
    {
        $simulation = $this->simulated();
        $query = DB::table('alumni_students as a')->whereIn('a.student_id', $this->alumniQuery()
            ->when($event->event_for === 'class', fn ($q) => $q->where('e.session_id', $event->session_id)
                ->where('e.class_id', $event->class_id)->whereIn('e.section_id', $sections))->select('s.id'));
        $field = $channel === 'sms' ? 'current_phone' : 'current_email';
        $recipients = $query->get(['a.student_id', 'a.'.$field])->map(fn ($row) => [
            'kind' => 'alumni', 'id' => $row->student_id, 'address' => trim((string) $row->$field),
        ])->filter(fn ($row) => $channel === 'sms'
            ? (SmsPhoneNumber::normalize($row['address']) !== null)
            : (bool) filter_var($row['address'], FILTER_VALIDATE_EMAIL))->unique('address')->values();
        $meta = ['schema' => 'modern-communication', 'simulation' => $simulation, 'state' => 'processing',
            'audience' => 'alumni', 'style' => $event->event_for, 'creator' => request()->user()->staff_id,
            'session' => $event->session_id, 'recipients' => $recipients->all()];
        $body = trim(strip_tags($event->event_notification_message));
        $id = DB::table('messages')->insertGetId([
            'title' => $event->title, 'message' => $body, 'template_id' => $template,
            'send_through' => $channel, 'send_mail' => $channel === 'email' ? '1' : '0', 'send_sms' => $channel === 'sms' ? '1' : '0',
            'is_individual' => '0', 'is_group' => '1', 'is_class' => $event->event_for === 'class' ? 1 : 0,
            'is_schedule' => 0, 'sent' => 0, 'group_list' => json_encode($meta), 'created_at' => now(),
        ]);
        $accepted = 0;
        if (! $simulation) {
            foreach ($recipients as $recipient) {
                try {
                    if ($channel === 'email') {
                        $sent = Mail::raw($body, function ($message) use ($recipient, $event) {
                            $message->to($recipient['address'])->subject($event->title);
                            if ($event->photo && str_starts_with($event->photo, 'alumni/events/') && Storage::disk('local')->exists($event->photo)) {
                                $message->attach(Storage::disk('local')->path($event->photo));
                            }
                        });
                        $accepted += (int) (bool) $sent;
                    } else {
                        $response = Http::asJson()->withToken(config('services.school_sms.token'))->withoutRedirecting()->timeout(10)
                            ->post(config('services.school_sms.endpoint'), ['to' => SmsPhoneNumber::normalize($recipient['address']), 'message' => $body, 'template_id' => $template]);
                        $accepted += (int) ($response->successful() && $response->json('accepted') === true);
                    }
                } catch (\Throwable $error) {
                    report($error);
                }
            }
        }
        $meta['state'] = $simulation ? 'simulated' : ($accepted === $recipients->count() ? 'accepted' : 'not-confirmed');
        $meta['accepted'] = $accepted;
        $meta['attempted'] = $simulation ? 0 : $recipients->count();
        $meta['eligible'] = $recipients->count();
        DB::table('messages')->where('id', $id)->update(['group_list' => json_encode($meta), 'sent' => ! $simulation && $accepted > 0 && $accepted === $recipients->count() ? 1 : 0]);

        return $simulation ? ucfirst($channel).' simulation: '.$recipients->count().' eligible recipients; nothing sent.' : ucfirst($channel).": $accepted/".$recipients->count().' accepted; see communication history.';
    }

    public function photo(Request $request, string $kind)
    {
        $this->authorize($kind);
        if ($kind === 'students') {
            $id = $this->resolve('student', $request->query('ref'));
            abort_unless($this->alumniQuery()->where('s.id', $id)->exists(), 404);
            $photo = DB::table('alumni_students')->where('student_id', $id)->value('photo');
            $legacy = 'alumni_student_images';
            if (! $photo) {
                $original = DB::table('students')->where('id', $id)->value('image');
                $photo = $original && str_starts_with($original, 'uploads/student_images/') ? basename($original) : null;
                $legacy = 'student_images';
            }
        } else {
            $id = $this->resolve('event', $request->query('ref'));
            $photo = $this->eventsQuery()->where('a.id', $id)->value('a.photo');
            $legacy = 'alumni_event_images';
        }
        abort_unless($photo, 404);
        if (str_starts_with($photo, 'alumni/'.$kind.'/') && Storage::disk('local')->exists($photo)) {
            return Storage::disk('local')->download($photo);
        }
        abort_unless(basename($photo) === $photo && ! str_contains($photo, '..'), 404);
        foreach ([public_path('uploads/'.$legacy.'/'.$photo), base_path('../smart_school_src/uploads/'.$legacy.'/'.$photo)] as $path) {
            if (is_file($path)) {
                return response()->download($path);
            }
        }
        abort(404);
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        $this->authorize($kind);
        $data = $kind === 'students' ? $this->students($request, true) : $this->events($request, true);
        abort_if($data['total'] > 5000, 422, 'Narrow the filters before exporting more than 5000 records.');
        $rows = array_map(fn ($row) => $kind === 'students'
            ? ['Admission no' => $row['admission_no'], 'Name' => $row['name'], 'Class' => $row['class_name'], 'Gender' => $row['gender'], 'Current email' => $row['current_email'], 'Current phone' => $row['current_phone']]
            : ['Event title' => $row['title'], 'Class/section' => $row['class_name'], 'Pass out session' => $row['session_name'], 'From' => $row['from_date'], 'To' => $row['to_date']], $data['rows']);

        return $export->download('alumni-'.$kind, $format, ['rows' => $rows], []);
    }
}
