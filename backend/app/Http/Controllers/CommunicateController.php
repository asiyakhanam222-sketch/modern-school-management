<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\SchoolAccess;
use App\Services\StudentRegister;
use App\Support\SmsPhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CommunicateController extends Controller
{
    private const GRANTS = ['announcements' => 'notice_board', 'email' => 'email', 'sms' => 'sms', 'history' => 'email_sms_log', 'schedule' => 'schedule_email_sms_log', 'credentials' => 'login_credentials_send', 'email-template' => 'email_template', 'sms-template' => 'sms_template'];

    public function __construct(private StudentRegister $register, private AcademicReference $refs) {}

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('communicate-'.$kind, $id);
    }

    private function id(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('communicate-'.$kind, $ref);
    }

    private function grant(string $mode, string $operation = 'view'): void
    {
        abort_unless(isset(self::GRANTS[$mode]), 404);
        $this->register->authorize(self::GRANTS[$mode].'.view');
        if ($operation !== 'view') {
            $this->register->authorize(self::GRANTS[$mode].'.'.$operation);
        }
    }

    private function check(bool $ok, string $error): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['record' => $error]);
        }
    }

    private function plain($v): string
    {
        return trim(html_entity_decode(strip_tags((string) $v)));
    }

    private function roles()
    {
        return DB::table('roles')->orderBy('name');
    }

    private function templateTable(string $mode): string
    {
        return str_replace('-', '_', $mode);
    }

    private function files(string $mode, int $id): array
    {
        $result = match ($mode) {
            'announcements' => collect(json_decode((string) DB::table('send_notification')->where('id', $id)->value('attachment'), true) ?? [])->filter(fn ($x) => is_array($x) && isset($x['path'],$x['name']))->map(fn ($x, $i) => ['ref' => $this->ref('notice-file-'.$id, $i + 1), 'name' => $x['name']])->values(),
            'email-template' => DB::table('email_template_attachment')->where('email_template_id', $id)->get()->map(fn ($a) => ['ref' => $this->ref('template-file-'.$id, $a->id), 'name' => $a->attachment_name]),
            'history','schedule' => DB::table('email_attachments')->where('message_id', $id)->get()->map(fn ($a) => ['ref' => $this->ref('message-file-'.$id, $a->id), 'name' => $a->attachment_name]),default => collect()
        };

        return $result->all();
    }

    private function templateRow($r, string $mode): array
    {
        return ['ref' => $this->ref($mode, $r->id), 'title' => $r->title, 'message' => $this->plain($r->message), 'date' => substr((string) $r->created_at, 0, 10), 'files' => $this->files($mode, $r->id)];
    }

    private function messageRow($r): array
    {
        $meta = json_decode((string) $r->group_list, true);
        $modern = is_array($meta) && ($meta['schema'] ?? null) === 'modern-communication';
        $state = $modern ? ($meta['state'] ?? 'queued') : ($r->sent ? 'Accepted' : ($r->is_schedule ? 'Legacy scheduled' : 'Unconfirmed'));

        return ['ref' => $this->ref('message', $r->id), 'title' => $r->title, 'message' => $modern ? $this->plain($r->message) : 'Legacy message body hidden (may contain credentials).', 'channel' => $r->send_through, 'date' => (string) $r->created_at, 'schedule_at' => $r->schedule_date_time, 'status' => ($modern && ($meta['simulation'] ?? false) && $state === 'queued') ? 'simulation-queued' : $state, 'simulation' => (bool) ($modern && ($meta['simulation'] ?? false)), 'audience' => $modern ? ($meta['audience'] ?? '').'/'.($meta['style'] ?? 'individual') : 'Legacy recipients', 'count' => $modern ? count($meta['recipients'] ?? []) : null, 'editable' => $modern && $state === 'queued', 'files' => $this->files($r->is_schedule ? 'schedule' : 'history', $r->id)];
    }

    private function recipients(Request $r, string $channel): array
    {
        $data = $r->validate(['audience' => 'nullable|in:student,parent,staff', 'pair' => 'nullable|string', 'role' => 'nullable|string', 'recipient_search' => 'nullable|string|max:100', 'birthday' => 'nullable|date_format:Y-m-d']);
        $aud = $data['audience'] ?? 'student';
        $search = trim($data['recipient_search'] ?? '');
        $birth = $data['birthday'] ?? null;
        if ($aud === 'staff') {
            abort_if($this->register->context->restricted(), 403, 'Staff audiences require unrestricted scope.');
            $q = DB::table('staff as s')->join('staff_roles as sr', 'sr.staff_id', '=', 's.id')->join('roles as r', 'r.id', '=', 'sr.role_id')->where('s.is_active', 1)->where('sr.is_active', 1);
            if (! empty($data['role'])) {
                $q->where('r.id', $this->id('role', $data['role']));
            }
            if ($search) {
                $q->where(fn ($x) => $x->where('s.name', 'like', '%'.$search.'%')->orWhere('s.surname', 'like', '%'.$search.'%')->orWhere('s.employee_id', 'like', '%'.$search.'%'));
            }
            if ($birth) {
                $q->whereMonth('s.dob', substr($birth, 5, 2))->whereDay('s.dob', substr($birth, 8, 2));
            }
            $rows = $q->distinct()->get(['s.id', 's.name', 's.surname', 's.email', 's.contact_no', 's.employee_id']);

            return $rows->map(fn ($x) => ['ref' => $this->ref('staff-'.hash('sha256', (string) ($channel === 'sms' ? $x->contact_no : $x->email)), $x->id), 'name' => trim($x->name.' '.$x->surname).' · '.$x->employee_id, 'address' => $channel === 'sms' ? $x->contact_no : $x->email, 'kind' => 'staff', 'id' => $x->id])->values()->all();
        }
        $q = $this->register->enrolled();
        if (! empty($data['pair'])) {
            $p = $this->register->context->pair($this->id('pair', $data['pair']));
            $q->where('e.class_id', $p->class_id)->where('e.section_id', $p->section_id);
        }
        if ($search) {
            $q->where(fn ($x) => $x->where('s.firstname', 'like', '%'.$search.'%')->orWhere('s.lastname', 'like', '%'.$search.'%')->orWhere('s.admission_no', 'like', '%'.$search.'%')->orWhere('s.guardian_name', 'like', '%'.$search.'%'));
        }
        if ($birth) {
            $q->whereMonth('s.dob', substr($birth, 5, 2))->whereDay('s.dob', substr($birth, 8, 2));
        }
        $rows = $q->distinct()->get(['s.id', 's.firstname', 's.lastname', 's.guardian_name', 's.admission_no', 's.email', 's.mobileno', 's.guardian_email', 's.guardian_phone', 's.parent_id', 'p.class', 'p.section'])->unique('id');

        return $rows->map(function ($s) use ($aud, $channel) {
            $parent = $aud === 'parent';

            return ['ref' => $this->ref($aud.'-'.hash('sha256', (string) ($parent ? ($channel === 'sms' ? $s->guardian_phone : $s->guardian_email) : ($channel === 'sms' ? $s->mobileno : $s->email))), $s->id), 'name' => ($parent ? ($s->guardian_name ?: 'Guardian').' · ' : '').trim($s->firstname.' '.$s->lastname).' · '.$s->admission_no.' · '.$s->class.' / '.$s->section, 'address' => $parent ? ($channel === 'sms' ? $s->guardian_phone : $s->guardian_email) : ($channel === 'sms' ? $s->mobileno : $s->email), 'kind' => $aud, 'id' => $s->id];
        })->values()->all();
    }

    private function valid(string $channel, ?string $address): bool
    {
        return $channel === 'sms' ? (SmsPhoneNumber::normalize($address) !== null) : (bool) filter_var($address, FILTER_VALIDATE_EMAIL);
    }

    private function options(Request $r, string $mode): array
    {
        $pairs = $this->register->pairs()->get(['cs.id', 'c.class', 'sec.section'])->map(fn ($p) => ['ref' => $this->ref('pair', $p->id), 'name' => $p->class.' / '.$p->section]);
        $roles = $this->roles()->get(['id', 'name'])->map(fn ($p) => ['ref' => $this->ref('role', $p->id), 'name' => $p->name]);
        $channel = $mode === 'sms' ? 'sms' : 'email';
        $recipients = in_array($mode, ['email', 'sms', 'credentials']) ? $this->recipients($r, $channel) : [];
        $templates = in_array($mode, ['email', 'sms']) ? DB::table($channel.'_template')->orderBy('title')->get()->map(fn ($t) => $this->templateRow($t, $channel.'-template')) : [];

        return ['pairs' => $pairs, 'roles' => $roles, 'recipients' => array_map(fn ($v) => ['ref' => $v['ref'], 'name' => $v['name'], 'eligible' => $this->valid($channel, $v['address'])], $recipients), 'templates' => $templates, 'session_ref' => $this->register->context->current() ? $this->ref('session', $this->register->context->current()) : null, 'delivery_enabled' => $this->ready($channel), 'simulation_enabled' => $this->simulated(), 'today' => today()->toDateString(), 'restricted' => $this->register->context->restricted()];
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

        return $channel === 'sms' ? str_starts_with((string) config('services.school_sms.endpoint'), 'https://') && (bool) config('services.school_sms.token') : in_array(config('mail.default'), ['smtp', 'sendmail', 'ses', 'postmark', 'resend', 'mailgun'], true);
    }

    public function index(Request $r, string $mode): JsonResponse
    {
        return response()->json($this->indexData($r, $mode));
    }

    private function indexData(Request $r, string $mode): array
    {
        $this->grant($mode);
        $v = $r->validate(['q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1|max:10000', 'channel' => 'nullable|in:email,sms']);
        $actions = array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $this->register->context->policy->has(self::GRANTS[$mode].'.'.$a)));
        if (in_array($mode, ['email', 'sms', 'credentials'])) {
            return ['rows' => [], 'actions' => ['add'], 'total' => 0, 'page' => 1, 'last_page' => 1] + $this->options($r, $mode);
        }
        $q = match ($mode) {
            'announcements' => DB::table('send_notification'), 'email-template','sms-template' => DB::table($this->templateTable($mode)),default => DB::table('messages')->when($mode === 'schedule', fn ($q) => $q->where('is_schedule', 1), fn ($q) => $q->where(fn ($x) => $x->where('is_schedule', 0)->orWhereNotNull('sent')))
        };
        if (! empty($v['q'])) {
            $q->where('title', 'like', '%'.$v['q'].'%');
        }
        if (in_array($mode, ['history', 'schedule']) && ! empty($v['channel'])) {
            $q->where('send_through', $v['channel']);
        }
        $total = $q->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($v['page'] ?? 1, $last);
        $rows = $q->orderByDesc('id')->forPage($page, 25)->get()->map(function ($n) use ($mode) {
            if ($mode === 'announcements') {
                return ['ref' => $this->ref($mode, $n->id), 'title' => $n->title, 'message' => $this->plain($n->message), 'date' => $n->date, 'publish_date' => $n->publish_date, 'student' => $n->visible_student === 'yes', 'parent' => $n->visible_parent === 'yes', 'roles' => DB::table('notification_roles')->where('send_notification_id', $n->id)->pluck('role_id')->filter()->map(fn ($id) => $this->ref('role', $id))->values()->all(), 'status' => $n->is_active, 'files' => $this->files($mode, $n->id)];
            }
            if (str_ends_with($mode, 'template')) {
                return $this->templateRow($n, $mode);
            }

            return $this->messageRow($n);
        })->all();

        return ['rows' => $rows, 'actions' => $actions, 'total' => $total, 'page' => $page, 'last_page' => $last] + $this->options($r, $mode);
    }

    private function upload(Request $r): array
    {
        $r->validate(['files' => 'nullable|array|max:5', 'files.*' => 'file|max:10240|mimes:pdf,png,jpg,jpeg,doc,docx,xls,xlsx,txt,csv']);

        return array_map(fn ($f) => ['path' => $f->store('communicate', 'local'), 'name' => mb_substr(basename($f->getClientOriginalName()), 0, 180)], $r->file('files', []));
    }

    public function change(Request $r, string $mode): JsonResponse
    {
        $this->grant($mode);
        $r->validate(['confirmed' => 'accepted']);
        if (in_array($mode, ['email', 'sms', 'credentials'])) {
            return response()->json($this->compose($r, $mode));
        }
        $ref = $r->query('ref');
        $id = $ref ? $this->id(in_array($mode, ['history', 'schedule']) ? 'message' : $mode, $ref) : null;
        $delete = $r->isMethod('DELETE');
        abort_if(($delete || $r->isMethod('PATCH')) && ! $id, 404);
        $this->grant($mode, $delete ? 'delete' : ($id ? 'edit' : 'add'));
        if ($mode === 'schedule') {
            return response()->json($this->scheduleChange($r, $id, $delete));
        }
        abort_if($mode === 'history', 403, 'Delivery history is retained.');

        return response()->json(DB::transaction(function () use ($r, $mode, $id, $delete) {
            $ctx = $this->register->context;
            $ctx->lock();
            $table = $mode === 'announcements' ? 'send_notification' : $this->templateTable($mode);
            $old = $id ? DB::table($table)->where('id', $id)->lockForUpdate()->firstOrFail() : null;
            if ($delete) {
                if ($mode === 'announcements') {
                    $this->check(! DB::table('read_notification')->where('notification_id', $id)->exists(), 'Read notices are retained.');
                    DB::table('notification_roles')->where('send_notification_id', $id)->delete();
                } else {
                    $this->check(! DB::table('messages')->where($table.'_id', $id)->exists(), 'Template is linked to delivery records.');
                    if ($mode === 'email-template') {
                        DB::table('email_template_attachment')->where('email_template_id', $id)->delete();
                    }
                }
                DB::table($table)->where('id', $id)->delete();
                $ctx->audit('delete', 'communicate '.$mode, $id);

                return ['message' => 'Record deleted'];
            }
            $v = $r->validate(['title' => 'required|string|max:'.($mode === 'announcements' ? 50 : 100), 'message' => 'required|string|max:8000']);
            $data = ['title' => trim($v['title']), 'message' => $this->plain($v['message'])];
            $this->check($data['title'] !== '' && $data['message'] !== '', 'Title and message required.');
            $files = $this->upload($r);
            if ($mode === 'announcements') {
                $x = $r->validate(['date' => 'required|date_format:Y-m-d', 'publish_date' => 'required|date_format:Y-m-d', 'student' => 'required|boolean', 'parent' => 'required|boolean', 'roles' => 'nullable|array|max:100', 'roles.*' => 'string']);
                $roles = collect($x['roles'] ?? [])->map(fn ($v) => $this->id('role', $v))->unique()->values();
                $this->check($x['student'] || $x['parent'] || $roles->isNotEmpty(), 'Select an audience.');
                $this->check($this->roles()->whereIn('id', $roles)->count() === $roles->count(), 'Unknown role.');
                $data += ['date' => $x['date'], 'publish_date' => $x['publish_date'], 'visible_student' => $x['student'] ? 'yes' : 'no', 'visible_parent' => $x['parent'] ? 'yes' : 'no', 'visible_staff' => $roles->isNotEmpty() ? 'yes' : 'no', 'is_active' => 'yes'];
                if ($old) {
                    $this->check(! DB::table('read_notification')->where('notification_id', $id)->exists(), 'Read notices cannot be changed.');
                } else {
                    $data += ['created_by' => mb_substr($r->user()->name, 0, 60), 'created_id' => $r->user()->staff_id];
                }
                if ($files) {
                    $existing = json_decode((string) ($old->attachment ?? ''), true);
                    $data['attachment'] = json_encode(array_merge(is_array($existing) ? $existing : [], $files));
                    $this->check(strlen($data['attachment']) <= 500, 'Notice attachment metadata exceeds legacy limit.');
                }
            } else {
                $this->check($mode === 'email-template' || ! $files, 'SMS templates cannot have files.');
                $this->check(! DB::table($table)->whereRaw('LOWER(title)=LOWER(?)', [$data['title']])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists(), 'Template title already exists.');
            }
            if ($id) {
                DB::table($table)->where('id', $id)->update($data);
            } else {
                $id = DB::table($table)->insertGetId($data + ['created_at' => now()]);
            }
            if ($mode === 'announcements') {
                DB::table('notification_roles')->where('send_notification_id', $id)->delete();
                foreach ($roles as $role) {
                    DB::table('notification_roles')->insert(['send_notification_id' => $id, 'role_id' => $role, 'is_active' => 1]);
                }
            } elseif ($mode === 'email-template') {
                foreach ($files as $file) {
                    DB::table('email_template_attachment')->insert(['email_template_id' => $id, 'attachment' => $file['path'], 'attachment_name' => $file['name']]);
                }
            }
            $ctx->audit($old ? 'update' : 'create', 'communicate '.$mode, $id);

            return ['message' => 'Record saved', 'ref' => $this->ref($mode, $id)];
        }));
    }

    private function compose(Request $r, string $mode): array
    {
        $v = $r->validate(['session_ref' => 'required|string', 'audience' => 'required|in:student,parent,staff', 'style' => 'nullable|in:individual,group,class,birthday', 'selection' => 'required|array|min:1|max:500', 'selection.*' => 'required|string', 'title' => 'required|string|max:200', 'message' => 'required|string|max:8000', 'schedule_at' => 'nullable|date|after:now', 'template_ref' => 'nullable|string', 'template_id' => 'nullable|string|max:100']);
        abort_unless($this->id('session', $v['session_ref']) === $this->register->context->required(), 409, 'Session changed.');
        $channel = $mode === 'sms' ? 'sms' : 'email';
        $all = collect($this->recipients($r, $channel))->keyBy('ref');
        $selected = collect($v['selection'])->unique()->map(fn ($ref) => $all->get($ref) ?? abort(404))->values();
        $this->check($selected->every(fn ($x) => $this->valid($channel, $x['address'])), 'One or more recipients have invalid contact details.');
        if ($mode === 'credentials') {
            $this->check($v['audience'] !== 'staff', 'Credential recovery is for student and parent accounts.');
            abort_unless($this->simulated() || $this->ready('email'), 503, 'Secure recovery requires an enabled mail provider.');
            $this->check(! isset($v['schedule_at']), 'Credential recovery is never scheduled.');
            $count = 0;
            foreach ($selected->unique('address') as $rec) {
                $q = User::where('email', strtolower($rec['address']));
                if ($rec['kind'] === 'staff') {
                    $q->where('staff_id', $rec['id']);
                } else {
                    $sid = $rec['kind'] === 'parent' ? DB::table('students')->where('id', $rec['id'])->value('parent_id') : DB::table('portal_users')->where('role', 'student')->where('user_id', $rec['id'])->value('id');
                    $q->where('portal_user_id', $sid);
                    if (! $sid) {
                        continue;
                    }
                }
                $u = $q->first();
                if ($u && app(SchoolAccess::class)->context($u) && ($this->simulated() || Password::sendResetLink(['email' => $u->email]) === Password::RESET_LINK_SENT)) {
                    $count++;
                }
            }

return ['message' => $this->simulated() ? "Simulation only: $count eligible recovery accounts. No reset tokens or links created." : "$count secure recovery links requested. No passwords exposed.", 'simulated' => $this->simulated(), 'eligible_count' => $count];
        }
        $scheduled = ! empty($v['schedule_at']);
        if (! $scheduled) {
            abort_unless($this->simulated() || $this->ready($channel), 503, 'Enable and configure the delivery provider first or choose a schedule.');
        }
        $files = $this->upload($r);
        $this->check($channel === 'email' || ! $files, 'SMS does not support attachments.');
        $template = null;
        if (! empty($v['template_ref'])) {
            $template = $this->id($channel.'-template', $v['template_ref']);
            DB::table($channel.'_template')->where('id', $template)->firstOrFail();
        }
        $meta = ['schema' => 'modern-communication', 'simulation' => $this->simulated(), 'state' => $scheduled ? 'queued' : 'processing', 'audience' => $v['audience'], 'style' => $v['style'] ?? 'individual', 'session' => $this->register->context->required(), 'creator' => $r->user()->staff_id, 'recipients' => $selected->map(fn ($x) => ['kind' => $x['kind'], 'id' => $x['id'], 'address' => $x['address']])->all()];
        $id = DB::transaction(function () use ($v, $channel, $scheduled, $meta, $files, $template) {
            $id = DB::table('messages')->insertGetId(['title' => $v['title'], 'message' => $this->plain($v['message']), 'template_id' => $v['template_id'] ?? null, $channel.'_template_id' => $template, 'send_through' => $channel, 'send_mail' => $channel === 'email' ? '1' : '0', 'send_sms' => $channel === 'sms' ? '1' : '0', 'is_individual' => ($v['style'] ?? 'individual') === 'individual' ? '1' : '0', 'is_group' => ($v['style'] ?? 'individual') === 'group' ? '1' : '0', 'is_class' => ($v['style'] ?? 'individual') === 'class' ? 1 : 0, 'is_schedule' => $scheduled ? 1 : 0, 'sent' => null, 'schedule_date_time' => $scheduled ? date('Y-m-d H:i:s', strtotime($v['schedule_at'])) : null, 'group_list' => json_encode($meta), 'created_at' => now()]);
            foreach ($files as $f) {
                DB::table('email_attachments')->insert(['message_id' => $id, 'directory' => 'communicate', 'attachment' => $f['path'], 'attachment_name' => $f['name']]);
            }
            if ($channel === 'email' && $template) {
                foreach (DB::table('email_template_attachment')->where('email_template_id', $template)->get() as $f) {
                    if (str_starts_with($f->attachment, 'communicate/') && Storage::disk('local')->exists($f->attachment)) {
                        DB::table('email_attachments')->insert(['message_id' => $id, 'directory' => 'communicate', 'attachment' => $f->attachment, 'attachment_name' => $f->attachment_name]);
                    }
                }
            }
            $this->register->context->audit('create', 'communicate message', $id);

            return $id;
        });
        if (! $scheduled) {
            $this->deliver($id, $meta);
        }

        return ['message' => $meta['simulation'] ? ($scheduled ? 'Simulation-only schedule saved. It can never be delivered externally.' : 'Simulation recorded; no message was sent.') : ($scheduled ? 'Message scheduled; delivery requires enabled transport and explicit dispatch.' : 'Delivery attempt recorded. Review history.'), 'ref' => $this->ref('message', $id)];
    }

    private function deliver(int $id, array $meta): void
    {
        $row = DB::table('messages')->where('id', $id)->firstOrFail();
        $channel = $row->send_through;
        $simulation = (bool) ($meta['simulation'] ?? false);
        abort_unless($simulation === $this->simulated(), 409, 'Delivery mode changed. Cancel and recreate this schedule.');
        abort_unless($simulation || $this->ready($channel), 503, 'Delivery provider is disabled.');
        $count = 0;
        $total = 0;
        // Confirm current recipient addresses after scheduler/user delay; no silent substitution.
        foreach (collect($meta['recipients'])->unique('address') as $rec) {
            $total++;
            try {
                if ($rec['kind'] === 'staff') {
                    $field = $channel === 'sms' ? 'contact_no' : 'email';
                    $address = DB::table('staff')->where('id', $rec['id'])->where('is_active', 1)->value($field);
                } else {
                    $field = $rec['kind'] === 'parent' ? ($channel === 'sms' ? 'guardian_phone' : 'guardian_email') : ($channel === 'sms' ? 'mobileno' : 'email');
                    $address = DB::table('students')->where('id', $rec['id'])->where('is_active', 'yes')->value($field);
                    if (! DB::table('student_session')->where('student_id', $rec['id'])->where('session_id', $meta['session'])->where('is_leave', 0)->exists()) {
                        continue;
                    }
                }
                if ($address !== $rec['address'] || ! $this->valid($channel, $address)) {
                    continue;
                }if ($simulation) {
                    $count++;

                    continue;
                }
                if ($channel === 'email') {
                    $files = DB::table('email_attachments')->where('message_id', $id)->get();
                    $ok = Mail::raw($row->message, function ($m) use ($address, $row, $files) {
                        $m->to($address)->subject($row->title);
                        foreach ($files as $f) {
                            if (str_starts_with($f->attachment, 'communicate/') && Storage::disk('local')->exists($f->attachment)) {
                                $m->attach(Storage::disk('local')->path($f->attachment), ['as' => $f->attachment_name]);
                            }
                        }
                    });
                    if (! $ok) {
                        continue;
                    }
                } else {
                    $response = Http::asJson()->withToken(config('services.school_sms.token'))->withoutRedirecting()->timeout(10)->post(config('services.school_sms.endpoint'), ['to' => SmsPhoneNumber::normalize($address), 'message' => $row->message]);
                    if (! $response->successful() || $response->json('accepted') !== true) {
                        continue;
                    }
                }
                $count++;
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $meta['state'] = $simulation ? 'simulated' : ($count === $total ? 'accepted' : 'not-confirmed');
        $meta['accepted'] = $simulation ? 0 : $count;
        $meta['attempted'] = $simulation ? 0 : $total;
        if ($simulation) {
            $meta['eligible'] = $count;
        }
        DB::table('messages')->where('id', $id)->update(['sent' => ! $simulation && $count === $total ? 1 : 0, 'group_list' => json_encode($meta)]);
    }

    private function scheduleChange(Request $r, ?int $id, bool $delete): array
    {
        abort_unless($id, 404);
        $dispatch = $r->boolean('dispatch');
        $meta = DB::transaction(function () use ($r, $id, $delete, $dispatch) {
            $row = DB::table('messages')->where('id', $id)->where('is_schedule', 1)->lockForUpdate()->firstOrFail();
            $meta = json_decode((string) $row->group_list, true);
            $this->check(($meta['schema'] ?? null) === 'modern-communication' && ($meta['state'] ?? null) === 'queued', 'Only pending modern schedules can be changed.');
            abort_unless((int) $meta['creator'] === (int) $r->user()->staff_id || $this->register->context->policy->has('*'), 403);
            if ($delete) {
                $meta['state'] = 'cancelled';
                DB::table('messages')->where('id', $id)->update(['group_list' => json_encode($meta), 'sent' => 0]);
            } elseif ($dispatch) {
                $this->grant($row->send_through);
                abort_unless((bool) ($meta['simulation'] ?? false) === $this->simulated(), 409, 'Delivery mode changed. Cancel and recreate this schedule.');
                abort_unless($this->simulated() || $this->ready($row->send_through), 503, 'Provider disabled.');
                $this->check(strtotime($row->schedule_date_time) <= time(), 'Schedule is not due.');
                $this->check((int) $meta['creator'] === (int) $r->user()->staff_id || $this->register->context->policy->has('*'), 'Only original sender or super admin can dispatch.');
                $this->check((int) $meta['session'] === $this->register->context->required(), 'Switch to the original academic session.');
                if ($this->register->context->restricted()) {
                    foreach ($meta['recipients'] as $rec) {
                        $this->check($rec['kind'] !== 'staff' && $this->register->enrolled()->where('s.id', $rec['id'])->exists(), 'Recipient access has changed.');
                    }
                }$meta['state'] = 'processing';
                DB::table('messages')->where('id', $id)->update(['group_list' => json_encode($meta)]);
            } else {
                $v = $r->validate(['title' => 'required|string|max:200', 'message' => 'required|string|max:8000', 'schedule_at' => 'required|date|after:now']);
                DB::table('messages')->where('id', $id)->update(['title' => $v['title'], 'message' => $this->plain($v['message']), 'schedule_date_time' => date('Y-m-d H:i:s', strtotime($v['schedule_at']))]);
            }

            return $meta;
        });
        if ($dispatch && ! $delete) {
            $this->deliver($id, $meta);
        }

        return ['message' => $delete ? 'Schedule cancelled' : ($dispatch ? (($meta['simulation'] ?? false) ? 'Simulation recorded; no message was sent.' : 'Delivery attempt recorded') : 'Schedule saved')];
    }

    public function attachment(Request $r, string $mode)
    {
        $this->grant($mode);
        $id = $this->id(in_array($mode, ['history', 'schedule']) ? 'message' : $mode, $r->query('ref'));
        if ($mode === 'announcements') {
            $files = json_decode((string) DB::table('send_notification')->where('id', $id)->value('attachment'), true);
            $f = $files[$this->id('notice-file-'.$id, $r->query('file')) - 1] ?? abort(404);
            $path = $f['path'];
            $name = $f['name'];
        } elseif ($mode === 'email-template') {
            $f = DB::table('email_template_attachment')->where('email_template_id', $id)->where('id', $this->id('template-file-'.$id, $r->query('file')))->firstOrFail();
            $path = $f->attachment;
            $name = $f->attachment_name;
        } else {
            abort_unless(in_array($mode, ['history', 'schedule']), 404);
            DB::table('messages')->where('id', $id)->when($mode === 'schedule', fn ($q) => $q->where('is_schedule', 1), fn ($q) => $q->where(fn ($x) => $x->where('is_schedule', 0)->orWhereNotNull('sent')))->firstOrFail();
            $f = DB::table('email_attachments')->where('message_id', $id)->where('id', $this->id('message-file-'.$id, $r->query('file')))->firstOrFail();
            $path = $f->attachment;
            $name = $f->attachment_name;
        }
        abort_unless(preg_match('~^communicate/[A-Za-z0-9_.-]+$~D', $path) && Storage::disk('local')->exists($path), 404, 'Legacy file must be imported first.');

        return Storage::disk('local')->download($path, basename($name));
    }

    public function dispatchDue(): int
    {
        if ($this->simulated() || ! filter_var(config('communicate.schedule_enabled'), FILTER_VALIDATE_BOOLEAN)) {
            return 0;
        }
        $count = 0;
        foreach (DB::table('messages')->where('is_schedule', 1)->where('schedule_date_time', '<=', now())->whereNull('sent')->orderBy('id')->limit(50)->get() as $candidate) {
            if (! $this->ready($candidate->send_through)) {
                continue;
            }
            $claimed = DB::transaction(function () use ($candidate) {
                $row = DB::table('messages')->where('id', $candidate->id)->lockForUpdate()->firstOrFail();
                $meta = json_decode((string) $row->group_list, true);
                if (($meta['schema'] ?? null) !== 'modern-communication' || ($meta['simulation'] ?? false) || ($meta['state'] ?? null) !== 'queued' || strtotime($row->schedule_date_time) > time()) {
                    return null;
                }
                $account = User::where('staff_id', $meta['creator'])->first();
                $context = $account ? app(SchoolAccess::class)->context($account) : null;
                if (! $context || (! in_array('*',$context['permissions'],true) && ! in_array($row->send_through.'.view',$context['permissions'],true))) {
                    return null;
                }
                // Restricted class teachers must explicitly re-open and confirm due schedules.
                if ($context['role'] === 'Teacher' && DB::table('sch_settings')->value('class_teacher') === 'yes') {
                    return null;
                }
                $meta['state'] = 'processing';
                DB::table('messages')->where('id',$row->id)->update(['group_list' => json_encode($meta)]);

                return $meta;
            });
            if ($claimed) {
                $this->deliver($candidate->id,$claimed);
                $count++;
            }
        }

        return $count;
    }

    public function export(Request $r,string $mode,string $format,ReportExport $export)
    {
        $d = $this->indexData($r,$mode);
        $rows = array_map(fn ($x) => ['Title' => $x['title'], 'Message' => $x['message'], 'Date' => $x['date'], 'Status' => $x['status'] ?? ''],$d['rows']);

        return $export->download('communicate-'.$mode,$format,['rows' => $rows],[]);
    }
}
